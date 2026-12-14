<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use App\Services\ExcelExportService;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Inertia\Inertia;
use Inertia\Response;

class EdpDashboardController extends Controller
{
    protected ExcelExportService $excelExportService;

    public function __construct(ExcelExportService $excelExportService)
    {
        $this->excelExportService = $excelExportService;
    }

    public function index(Request $request): Response
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';
        $userRegion = $user->region_code ?? null;
        $userEntity = $user->entity_code_principal ?? null;

        $cleanRegionCode = preg_replace('/^ADMIN\./i', '', $userRegion ?? '');
        $regionList = array_filter(array_map('trim', explode(',', $cleanRegionCode)));

        // Base Query NOO Submissions
        $query = DB::table('noo_submissions');

        // Apply Data Isolation based on Role
        if ($userRole !== 'SUPERADMIN') {
            if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                $query->whereIn('region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                $query->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                if (!empty($userRegion)) {
                    $query->where('region_code', $userRegion);
                }
            } elseif ($userRole === 'ASM') {
                if (!empty($userEntity)) {
                    $matchingBranchIds = DB::table('master_branches')
                        ->where('entity_code_principal', $userEntity)
                        ->orWhere('principal_code', $userEntity)
                        ->pluck('branch_id')
                        ->filter()
                        ->toArray();

                    $query->where(function ($q) use ($userEntity, $matchingBranchIds) {
                        $q->where('principal', 'ILIKE', "%{$userEntity}%")
                          ->orWhere('principal_code', $userEntity);
                        if (!empty($matchingBranchIds)) {
                            $q->orWhereIn('branch_id', $matchingBranchIds);
                        }
                    });
                } elseif (!empty($userRegion)) {
                    $query->where('region_code', $userRegion);
                }
            }
        }
        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($userEntity)) {
            $query->where(function ($q) use ($userEntity) {
                $q->where('principal', 'ILIKE', "%{$userEntity}%")
                  ->orWhere('principal_code', $userEntity);
            });
        }

        // Apply Interactive Filters from Request
        if ($request->filled('region_code')) {
            $query->where('region_code', $request->input('region_code'));
        }
        if ($request->filled('principal')) {
            $p = $request->input('principal');
            $matchingBranchIds = DB::table('master_branches')
                ->where('entity_code_principal', $p)
                ->orWhere('principal_code', $p)
                ->pluck('branch_id')
                ->filter()
                ->toArray();

            $query->where(function ($q) use ($p, $matchingBranchIds) {
                $q->where('principal', 'ILIKE', "%{$p}%")
                  ->orWhere('principal_code', $p);
                if (!empty($matchingBranchIds)) {
                    $q->orWhereIn('branch_id', $matchingBranchIds);
                }
            });
        }
        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->input('branch_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $globalYear = $request->input('year');
        $globalMonth = $request->input('month');

        if ($request->filled('year')) {
            $query->whereYear(DB::raw("COALESCE(submitted_at, created_at)"), $globalYear);
        }
        if ($request->filled('months')) {
            $rawMonths = explode(',', (string) $request->input('months'));
            $monthsArray = array_values(array_filter(array_map('intval', $rawMonths)));
            if (!empty($monthsArray)) {
                $query->whereRaw("EXTRACT(MONTH FROM COALESCE(submitted_at, created_at)) IN (" . implode(',', $monthsArray) . ")");
            }
        } elseif ($request->filled('month')) {
            $query->whereMonth(DB::raw("COALESCE(submitted_at, created_at)"), (int)$globalMonth);
        }

        // 1. Single Aggregation Query for 9 Metric Cards (< 5ms)
        $m = (clone $query)->selectRaw("
            COUNT(*) as total_submitted_se,
            COUNT(CASE WHEN status = 'SE_SUBMITTED' THEN 1 END) as pending_admin,
            COUNT(CASE WHEN status IN ('PUSHED_TO_SPV', 'APPROVED_SPV', 'PUSHED_TO_EDP', 'APPROVED_EDP', 'INJECTED', 'EDP_APPROVED', 'SPV_REJECTED', 'REJECTED_SPV', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as approved_admin,
            COUNT(CASE WHEN status IN ('ADMIN_REJECTED', 'REJECTED_ADMIN') THEN 1 END) as rejected_admin,
            COUNT(CASE WHEN status = 'PUSHED_TO_SPV' THEN 1 END) as pending_spv,
            COUNT(CASE WHEN status IN ('APPROVED_SPV', 'PUSHED_TO_EDP', 'APPROVED_EDP', 'INJECTED', 'EDP_APPROVED', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as approved_spv,
            COUNT(CASE WHEN status IN ('SPV_REJECTED', 'REJECTED_SPV') THEN 1 END) as rejected_spv,
            COUNT(CASE WHEN status IN ('APPROVED_SPV', 'PUSHED_TO_EDP') THEN 1 END) as pending_principal,
            COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal,
            COUNT(CASE WHEN status IN ('EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as rejected_principal
        ")->first();

        $totalSubmittedSE  = (int)($m->total_submitted_se ?? 0);
        $pendingAdmin      = (int)($m->pending_admin ?? 0);
        $approvedAdmin     = (int)($m->approved_admin ?? 0);
        $rejectedAdmin     = (int)($m->rejected_admin ?? 0);
        $pendingSpv        = (int)($m->pending_spv ?? 0);
        $approvedSpv       = (int)($m->approved_spv ?? 0);
        $rejectedSpv       = (int)($m->rejected_spv ?? 0);
        $pendingPrincipal  = (int)($m->pending_principal ?? 0);
        $approvedPrincipal = (int)($m->approved_principal ?? 0);
        $rejectedPrincipal = (int)($m->rejected_principal ?? 0);

        // Chart 1: Perbandingan Submit SE vs Rejected Principal vs Approved Principal
        $m1 = (clone $query)->selectRaw("
            COUNT(*) as total_submitted_se,
            COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal,
            COUNT(CASE WHEN status IN ('EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as rejected_principal
        ")->first();

        $c1TotalSubmitted = (int)($m1->total_submitted_se ?? 0);
        $c1Approved       = (int)($m1->approved_principal ?? 0);
        $c1Rejected       = (int)($m1->rejected_principal ?? 0);

        $comparisonChart = [
            'total_submitted_se' => $c1TotalSubmitted,
            'approved_principal' => $c1Approved,
            'rejected_principal' => $c1Rejected,
        ];

        // 2. Direct SQL GroupBy for Chart 2: Top 10 Principal Area
        $top10PrincipalAreas = (clone $query)
            ->selectRaw("
                REGEXP_REPLACE(COALESCE(region_code, 'OTHER'), '[0-9]+$', '') as area_code,
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal
            ")
            ->groupBy(DB::raw("REGEXP_REPLACE(COALESCE(region_code, 'OTHER'), '[0-9]+$', '')"))
            ->orderByDesc('total_submitted')
            ->limit(10)
            ->get();

        // 3. Direct SQL GroupBy for Chart 3: Sebaran Tipe Outlet
        $outletTypeDistribution = (clone $query)
            ->selectRaw("
                COALESCE(type_outlet_desc, type_outlet_code, 'UNSPECIFIED') as outlet_type,
                COUNT(*) as total,
                COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved
            ")
            ->groupBy(DB::raw("COALESCE(type_outlet_desc, type_outlet_code, 'UNSPECIFIED')"))
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        // 4. Direct SQL GroupBy for Chart 4: Top 10 Cabang Submisi Terbanyak
        $top10Branches = (clone $query)
            ->selectRaw("
                COALESCE(branch_name, branch_id, 'Cabang Unknown') as branch_name,
                MAX(region_code) as region_code,
                MAX(principal) as entity_name,
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal
            ")
            ->groupBy(DB::raw("COALESCE(branch_name, branch_id, 'Cabang Unknown')"))
            ->orderByDesc('total_submitted')
            ->limit(10)
            ->get();

        // 5. Monitoring Target RO Salesman (P2 = Target 150 RO/bulan, P4 = Target 300 RO/bulan)
        $salesmenQuery = DB::table('master_salesmen')
            ->leftJoin('master_branches', 'master_salesmen.branch_id', '=', 'master_branches.branch_id')
            ->select(
                'master_salesmen.salesman_code',
                'master_salesmen.salesman_name',
                'master_salesmen.branch_id',
                DB::raw("COALESCE(master_branches.branch_name, master_salesmen.branch_id) as branch_name"),
                DB::raw("COALESCE(master_branches.region_code, master_salesmen.region_code) as region_code"),
                DB::raw("COALESCE(master_branches.entity_code_principal, master_salesmen.entity_code_principal) as entity_code_principal")
            )
            ->where('master_salesmen.is_active', true);

        if ($userRole !== 'SUPERADMIN') {
            if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                $salesmenQuery->where(function ($q) use ($regionList) {
                    $q->whereIn('master_branches.region_code', $regionList)
                      ->orWhereIn('master_salesmen.region_code', $regionList);
                });
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                $salesmenQuery->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('master_branches.region_code', 'LIKE', "{$r}%")
                          ->orWhere('master_salesmen.region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                if (!empty($userRegion)) {
                    $salesmenQuery->where(function ($q) use ($userRegion) {
                        $q->where('master_branches.region_code', $userRegion)
                          ->orWhere('master_salesmen.region_code', $userRegion);
                    });
                }
            } elseif ($userRole === 'ASM') {
                if (!empty($userEntity)) {
                    $salesmenQuery->where(function ($q) use ($userEntity) {
                        $q->where('master_branches.entity_code_principal', $userEntity)
                          ->orWhere('master_salesmen.entity_code_principal', $userEntity);
                    });
                } elseif (!empty($userRegion)) {
                    $salesmenQuery->where(function ($q) use ($userRegion) {
                        $q->where('master_branches.region_code', $userRegion)
                          ->orWhere('master_salesmen.region_code', $userRegion);
                    });
                }
            }
        }
        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($userEntity)) {
            $salesmenQuery->where(function ($q) use ($userEntity) {
                $q->where('master_branches.entity_code_principal', $userEntity)
                  ->orWhere('master_salesmen.entity_code_principal', $userEntity);
            });
        }

        if ($request->filled('region_code')) {
            $rCode = $request->input('region_code');
            $salesmenQuery->where(function ($q) use ($rCode) {
                $q->where('master_branches.region_code', $rCode)
                  ->orWhere('master_salesmen.region_code', $rCode);
            });
        }
        if ($request->filled('principal')) {
            $pCode = $request->input('principal');
            $salesmenQuery->where(function ($q) use ($pCode) {
                $q->where('master_branches.entity_code_principal', $pCode)
                  ->orWhere('master_salesmen.entity_code_principal', $pCode);
            });
        }
        if ($request->filled('branch_id')) {
            $salesmenQuery->where('master_salesmen.branch_id', $request->input('branch_id'));
        }

        $salesmenList = $salesmenQuery->orderBy('master_salesmen.salesman_code', 'asc')->get();

        $subStatsQuery = DB::table('noo_submissions');
        if ($request->filled('year')) {
            $subStatsQuery->whereYear(DB::raw("COALESCE(submitted_at, created_at)"), $globalYear);
        }
        if ($request->filled('month')) {
            $subStatsQuery->whereMonth(DB::raw("COALESCE(submitted_at, created_at)"), (int)$globalMonth);
        }

        $salesmanStats = $subStatsQuery
            ->selectRaw("
                branch_id,
                salesman_code,
                COUNT(CASE WHEN status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_ro_count,
                MAX(
                    CASE WHEN m1 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m2 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m3 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m4 IN ('Y', 'YES') THEN 1 ELSE 0 END
                ) as max_active_weeks
            ")
            ->whereNotNull('salesman_code')
            ->groupBy('branch_id', 'salesman_code')
            ->get();

        $statsMapByBranchAndCode = [];
        $statsMapByCodeFallback = [];
        foreach ($salesmanStats as $st) {
            $b = strtoupper(trim((string)$st->branch_id));
            $c = strtoupper(trim((string)$st->salesman_code));
            $statsMapByBranchAndCode["{$b}_{$c}"] = $st;
            if (!isset($statsMapByCodeFallback[$c])) {
                $statsMapByCodeFallback[$c] = $st;
            }
        }

        $salesmanTargetsData = $salesmenList->map(function ($s) use ($statsMapByBranchAndCode, $statsMapByCodeFallback) {
            $code = $s->salesman_code;
            $rawBranch = strtoupper(trim((string)$s->branch_id));
            $rawCode = strtoupper(trim((string)$code));
            $stat = $statsMapByBranchAndCode["{$rawBranch}_{$rawCode}"] ?? $statsMapByCodeFallback[$rawCode] ?? null;

            $approvedRo = (int)($stat->approved_ro_count ?? 0);
            $maxWeeks = (int)($stat->max_active_weeks ?? 0);

            $visitType = ($maxWeeks >= 4) ? 'P4' : 'P2';
            $targetRo = ($visitType === 'P4') ? 300 : 150;

            $percentage = $targetRo > 0 ? round(($approvedRo / $targetRo) * 100, 1) : 0;
            $isAchieved = $approvedRo >= $targetRo;

            return [
                'salesman_code' => $code,
                'salesman_name' => $s->salesman_name ?: $code,
                'branch_id' => $s->branch_id,
                'branch_name' => $s->branch_name ?: $s->branch_id,
                'region_code' => $s->region_code,
                'entity_code_principal' => $s->entity_code_principal,
                'visit_type' => $visitType,
                'approved_ro' => $approvedRo,
                'target_ro' => $targetRo,
                'percentage' => $percentage,
                'is_achieved' => $isAchieved,
            ];
        })->values();

        // 6. Recent Audit Logs (Top 5 Recent Activities - Fast Index Query)
        $auditLogs = [];
        try {
            $auditLogs = DB::table('audit_logs')
                ->orderBy('id', 'desc')
                ->limit(5)
                ->get();
        } catch (\Throwable $e) {
            $auditLogs = collect();
        }

        if (empty($auditLogs) || (is_object($auditLogs) && method_exists($auditLogs, 'isEmpty') && $auditLogs->isEmpty())) {
            // Fallback to recent submission activities using Primary Key Index (id DESC)
            $recentSubs = (clone $query)->select('id', 'updated_at', 'created_at', 'approved_by_edp', 'approved_by_spv', 'approved_by_admin', 'status', 'custcode_distributor', 'nama_noo', 'branch_name')
                ->orderBy('id', 'desc')
                ->limit(5)
                ->get();

            $auditLogs = $recentSubs->map(function ($s) {
                return (object)[
                    'id' => $s->id ?? rand(100, 999),
                    'timestamp' => $s->updated_at ?? $s->created_at ?? now()->toDateTimeString(),
                    'username' => $s->approved_by_edp ?? $s->approved_by_spv ?? $s->approved_by_admin ?? 'Sales Executive',
                    'role' => $s->status === 'APPROVED_EDP' ? 'EDP_PRINCIPAL' : ($s->status === 'APPROVED_SPV' ? 'SPV_AREA' : 'ADMIN_DISTRIBUTOR'),
                    'action' => $s->status ?? 'SUBMIT_NOO',
                    'table_name' => 'noo_submissions',
                    'row_key' => $s->custcode_distributor ?? (string)$s->id,
                    'notes' => "Aktivitas pengajuan toko '{$s->nama_noo}' (Cabang: {$s->branch_name}) status '{$s->status}'",
                ];
            });
        }

        // Available Years Dynamic Query
        $availableYears = DB::table('noo_submissions')
            ->selectRaw("DISTINCT EXTRACT(YEAR FROM COALESCE(submitted_at, created_at)) as yr")
            ->whereNotNull('created_at')
            ->pluck('yr')
            ->map(fn($y) => (int)$y)
            ->filter()
            ->sortDesc()
            ->values()
            ->toArray();

        if (empty($availableYears)) {
            $availableYears = [(int)date('Y')];
        }

        // Filter Options List (< 3ms)
        $hasRegionsTable = Schema::hasTable('master_regions') && DB::table('master_regions')->exists();
        if ($hasRegionsTable) {
            $regionsQuery = DB::table('master_regions')->select('region_code', 'region_name')->where('is_active', true);
        } else {
            $regionsQuery = DB::table('master_branches')->select('region_code', 'region_name')->distinct()->whereNotNull('region_code')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        }
        $entitiesQuery = DB::table('master_branches')->select('entity_code_principal', 'entity_name_principal', 'region_code')->distinct()->whereNotNull('entity_code_principal')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        $branchesQuery = DB::table('master_branches')->select('branch_id', 'branch_name', 'region_code', 'entity_code_principal')->whereNotNull('branch_id')->where('branch_id', '!=', '');

        if ($userRole !== 'SUPERADMIN') {
            if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                $regionsQuery->whereIn('region_code', $regionList);
                $entitiesQuery->whereIn('region_code', $regionList);
                $branchesQuery->whereIn('region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                $regionsQuery->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
                $entitiesQuery->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
                $branchesQuery->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                if (!empty($userRegion)) {
                    $regionsQuery->where('region_code', $userRegion);
                    $entitiesQuery->where('region_code', $userRegion);
                    $branchesQuery->where('region_code', $userRegion);
                }
            } elseif ($userRole === 'ASM') {
                if (!empty($userEntity)) {
                    $entitiesQuery->where('entity_code_principal', $userEntity);
                    $branchesQuery->where('entity_code_principal', $userEntity);
                    if (!empty($userRegion)) {
                        $regionsQuery->where('region_code', $userRegion);
                    } else {
                        $entRegion = DB::table('master_entities')->where('entity_code_principal', $userEntity)->value('region_code');
                        if ($entRegion) {
                            $regionsQuery->where('region_code', $entRegion);
                        }
                    }
                } elseif (!empty($userRegion)) {
                    $regionsQuery->where('region_code', $userRegion);
                    $entitiesQuery->where('region_code', $userRegion);
                    $branchesQuery->where('region_code', $userRegion);
                }
            }
        }

        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($userEntity)) {
            $entitiesQuery->where(function ($q) use ($userEntity) {
                $q->where('entity_code_principal', 'ILIKE', "%{$userEntity}%")
                  ->orWhere('entity_name_principal', 'ILIKE', "%{$userEntity}%");
            });
            $branchesQuery->where(function ($q) use ($userEntity) {
                $q->where('entity_code_principal', 'ILIKE', "%{$userEntity}%")
                  ->orWhere('principal_code', $userEntity)
                  ->orWhere('principal_name', 'ILIKE', "%{$userEntity}%");
            });
        }

        $regions = $regionsQuery->orderBy('region_code')->get();
        $entities = $entitiesQuery->orderBy('entity_code_principal')->get();
        $branches = $branchesQuery->orderBy('branch_id', 'asc')->get();

        if ($entities->isEmpty()) {
            $fallbackEntities = DB::table('master_branches')
                ->select('entity_code_principal', 'entity_name_principal', 'region_code')
                ->distinct()
                ->whereNotNull('entity_code_principal');
            if ($userRole !== 'SUPERADMIN') {
                if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                    $fallbackEntities->whereIn('region_code', $regionList);
                } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                    $fallbackEntities->where(function ($q) use ($regionList) {
                        foreach ($regionList as $r) {
                            $q->orWhere('region_code', 'LIKE', "{$r}%");
                        }
                    });
                } elseif ($userRole === 'RSM' && !empty($userRegion)) {
                    $fallbackEntities->where('region_code', $userRegion);
                } elseif ($userRole === 'ASM') {
                    if (!empty($userEntity)) {
                        $fallbackEntities->where('entity_code_principal', $userEntity);
                    } elseif (!empty($userRegion)) {
                        $fallbackEntities->where('region_code', $userRegion);
                    }
                }
            }
            $entities = $fallbackEntities->orderBy('entity_code_principal')->get();
        }

        if ($branches->isEmpty()) {
            $fallbackBranches = DB::table('master_branches')
                ->select('branch_id', 'branch_name', 'region_code', 'entity_code_principal');
            if ($userRole !== 'SUPERADMIN') {
                if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                    $fallbackBranches->whereIn('region_code', $regionList);
                } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                    $fallbackBranches->where(function ($q) use ($regionList) {
                        foreach ($regionList as $r) {
                            $q->orWhere('region_code', 'LIKE', "{$r}%");
                        }
                    });
                } elseif ($userRole === 'RSM' && !empty($userRegion)) {
                    $fallbackBranches->where('region_code', $userRegion);
                } elseif ($userRole === 'ASM') {
                    if (!empty($userEntity)) {
                        $fallbackBranches->where('entity_code_principal', $userEntity);
                    } elseif (!empty($userRegion)) {
                        $fallbackBranches->where('region_code', $userRegion);
                    }
                }
            }
            $branches = $fallbackBranches->orderBy('branch_id', 'asc')->get();
        }

        return Inertia::render('Edp/Dashboard', [
            'metrics' => [
                'total_submitted_se' => $totalSubmittedSE,
                'pending_admin' => $pendingAdmin,
                'approved_admin' => $approvedAdmin,
                'rejected_admin' => $rejectedAdmin,
                'pending_spv' => $pendingSpv,
                'approved_spv' => $approvedSpv,
                'rejected_spv' => $rejectedSpv,
                'pending_principal' => $pendingPrincipal,
                'approved_principal' => $approvedPrincipal,
                'rejected_principal' => $rejectedPrincipal,
            ],
            'charts' => [
                'salesman_targets' => $salesmanTargetsData,
                'comparison' => $comparisonChart,
                'top_principal_areas' => $top10PrincipalAreas,
                'outlet_types' => $outletTypeDistribution,
                'top_branches' => $top10Branches,
            ],
            'recentLogs' => $auditLogs,
            'filters' => [
                'region_code' => $request->input('region_code', ''),
                'principal' => $request->input('principal', ''),
                'branch_id' => $request->input('branch_id', ''),
                'month' => $globalMonth ?? '',
                'months' => $request->input('months', ''),
                'year' => $globalYear ?? '',
            ],
            'filterOptions' => [
                'regions' => $regions,
                'entities' => $entities,
                'branches' => $branches,
                'years' => $availableYears,
            ],
            'userRole' => $userRole,
        ]);
    }

    /**
     * Ekspor Laporan Grafik Dashboard Principal ke format Excel (.xlsx) dengan Judul Besar dan Detail Data.
     */
    public function exportChartExcel(Request $request, string $chartType): StreamedResponse
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);

        $data = $this->prepareChartExportData($request, $chartType);
        $chartImage = $request->input('chart_image');
        $binary = $this->excelExportService->generateDashboardChartExcel(
            $data['chartType'],
            $data['chartTitle'],
            $data['filterInfo'],
            $data['summaryRows'],
            $data['details'],
            $chartImage
        );

        $cleanTitle = preg_replace('/[^A-Za-z0-9_]/', '_', strtoupper($chartType));
        $filename = "LAPORAN_GRAFIK_{$cleanTitle}_" . date('Ymd_His') . ".xlsx";

        return response()->stream(function () use ($binary) {
            echo $binary;
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Tampilan Pratinjau Cetak / Ekspor PDF Resmi untuk Laporan Grafik Dashboard Principal (Fit to Width).
     */
    public function exportChartPdf(Request $request, string $chartType)
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);

        $data = $this->prepareChartExportData($request, $chartType);
        $data['chart_image'] = $request->input('chart_image');
        return view('edp.dashboard_chart_pdf', $data);
    }

    /**
     * Format status submisi menjadi teks bahasa Indonesia yang rapi dan mudah dibaca tanpa garis bawah (underscore).
     */
    private function formatReadableStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'SE_SUBMITTED', 'SUBMITTED' => 'Submisi SE (Menunggu Admin)',
            'PUSHED_TO_SPV', 'ADMIN_APPROVED' => 'Disetujui Admin (Menunggu SPV)',
            'APPROVED_SPV', 'APPROVED_BY_SPV', 'PUSHED_TO_EDP' => 'Disetujui SPV (Menunggu EDP)',
            'APPROVED_EDP', 'EDP_APPROVED', 'INJECTED' => 'Disetujui EDP Principal (Final)',
            'ADMIN_REJECTED', 'REJECTED_ADMIN' => 'Ditolak Admin Distributor',
            'SPV_REJECTED', 'REJECTED_SPV' => 'Ditolak SPV Area',
            'EDP_REJECTED', 'REJECTED_EDP' => 'Ditolak EDP Principal',
            default => ucwords(strtolower(str_replace('_', ' ', $status))),
        };
    }

    /**
     * Helper untuk menyiapkan data filter, metrik ringkasan, dan tabel detail pengajuan NOO untuk ekspor.
     */
    private function prepareChartExportData(Request $request, string $chartType): array
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';
        $userRegion = $user->region_code ?? null;
        $userEntity = $user->entity_code_principal ?? null;

        $cleanRegionCode = preg_replace('/^ADMIN\./i', '', $userRegion ?? '');
        $regionList = array_filter(array_map('trim', explode(',', $cleanRegionCode)));

        $query = DB::table('noo_submissions')
            ->leftJoin('master_branches', 'noo_submissions.branch_id', '=', 'master_branches.branch_id');

        if ($userRole !== 'SUPERADMIN') {
            if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                $query->whereIn('noo_submissions.region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                $query->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('noo_submissions.region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                if (!empty($userRegion)) {
                    $query->where('noo_submissions.region_code', $userRegion);
                }
            } elseif ($userRole === 'ASM') {
                if (!empty($userEntity)) {
                    $matchingBranchIds = DB::table('master_branches')
                        ->where('entity_code_principal', $userEntity)
                        ->orWhere('principal_code', $userEntity)
                        ->pluck('branch_id')
                        ->filter()
                        ->toArray();

                    $query->where(function ($q) use ($userEntity, $matchingBranchIds) {
                        $q->where('noo_submissions.principal', 'ILIKE', "%{$userEntity}%")
                          ->orWhere('noo_submissions.principal_code', $userEntity);
                        if (!empty($matchingBranchIds)) {
                            $q->orWhereIn('noo_submissions.branch_id', $matchingBranchIds);
                        }
                    });
                } elseif (!empty($userRegion)) {
                    $query->where('noo_submissions.region_code', $userRegion);
                }
            }
        }
        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($userEntity)) {
            $query->where(function ($q) use ($userEntity) {
                $q->where('noo_submissions.principal', 'ILIKE', "%{$userEntity}%")
                  ->orWhere('noo_submissions.principal_code', $userEntity);
            });
        }

        if ($request->filled('region_code')) {
            $query->where('noo_submissions.region_code', $request->input('region_code'));
        }
        if ($request->filled('principal')) {
            $p = $request->input('principal');
            $matchingBranchIds = DB::table('master_branches')
                ->where('entity_code_principal', $p)
                ->orWhere('principal_code', $p)
                ->pluck('branch_id')
                ->filter()
                ->toArray();

            $query->where(function ($q) use ($p, $matchingBranchIds) {
                $q->where('noo_submissions.principal', 'ILIKE', "%{$p}%")
                  ->orWhere('noo_submissions.principal_code', $p);
                if (!empty($matchingBranchIds)) {
                    $q->orWhereIn('noo_submissions.branch_id', $matchingBranchIds);
                }
            });
        }
        if ($request->filled('branch_id')) {
            $query->where('noo_submissions.branch_id', $request->input('branch_id'));
        }
        if ($request->filled('status')) {
            $query->where('noo_submissions.status', $request->input('status'));
        }

        $globalYear = $request->input('year');
        $globalMonth = $request->input('month');

        if ($request->filled('year')) {
            $query->whereYear(DB::raw("COALESCE(noo_submissions.submitted_at, noo_submissions.created_at)"), $globalYear);
        }
        if ($request->filled('months')) {
            $rawMonths = explode(',', (string) $request->input('months'));
            $monthsArray = array_values(array_filter(array_map('intval', $rawMonths)));
            if (!empty($monthsArray)) {
                $query->whereRaw("EXTRACT(MONTH FROM COALESCE(noo_submissions.submitted_at, noo_submissions.created_at)) IN (" . implode(',', $monthsArray) . ")");
            }
        } elseif ($request->filled('month')) {
            $query->whereMonth(DB::raw("COALESCE(noo_submissions.submitted_at, noo_submissions.created_at)"), (int)$globalMonth);
        }

        $chartTitle = 'Laporan Pengajuan NOO';
        $summaryRows = [];

        if ($chartType === 'comparison') {
            $chartTitle = 'Perbandingan Status Submisi NOO';
            $m1 = (clone $query)->selectRaw("
                COUNT(*) as total_submitted_se,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal,
                COUNT(CASE WHEN noo_submissions.status IN ('EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as rejected_principal,
                COUNT(CASE WHEN noo_submissions.status NOT IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as pending_process
            ")->first();

            $tot = (int)($m1->total_submitted_se ?? 0);
            $app = (int)($m1->approved_principal ?? 0);
            $rej = (int)($m1->rejected_principal ?? 0);
            $pen = (int)($m1->pending_process ?? 0);

            $summaryRows = [
                ['label' => 'Total NOO Disubmit SE', 'count' => $tot, 'percentage' => 100],
                ['label' => 'Disetujui EDP Principal (Final)', 'count' => $app, 'percentage' => $tot > 0 ? round(($app / $tot) * 100, 1) : 0],
                ['label' => 'Ditolak EDP Principal', 'count' => $rej, 'percentage' => $tot > 0 ? round(($rej / $tot) * 100, 1) : 0],
                ['label' => 'Sedang Dalam Proses Verifikasi', 'count' => $pen, 'percentage' => $tot > 0 ? round(($pen / $tot) * 100, 1) : 0],
            ];
        } elseif ($chartType === 'admin_distributor') {
            $chartTitle = 'Laporan Verifikasi Tahap 1 - Admin Distributor';
            $mAdmin = (clone $query)->selectRaw("
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN noo_submissions.status = 'SE_SUBMITTED' THEN 1 END) as pending_admin,
                COUNT(CASE WHEN noo_submissions.status IN ('PUSHED_TO_SPV', 'APPROVED_SPV', 'PUSHED_TO_EDP', 'APPROVED_EDP', 'INJECTED', 'EDP_APPROVED', 'SPV_REJECTED', 'REJECTED_SPV', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as approved_admin,
                COUNT(CASE WHEN noo_submissions.status IN ('ADMIN_REJECTED', 'REJECTED_ADMIN') THEN 1 END) as rejected_admin
            ")->first();

            $tot = (int)($mAdmin->total_submitted ?? 0);
            $pen = (int)($mAdmin->pending_admin ?? 0);
            $app = (int)($mAdmin->approved_admin ?? 0);
            $rej = (int)($mAdmin->rejected_admin ?? 0);

            $summaryRows = [
                ['label' => 'Total NOO Masuk Admin Distributor', 'count' => $tot, 'percentage' => 100],
                ['label' => 'Belum Diproses (Menunggu Verifikasi Admin)', 'count' => $pen, 'percentage' => $tot > 0 ? round(($pen / $tot) * 100, 1) : 0],
                ['label' => 'Disetujui Admin Distributor (Diteruskan)', 'count' => $app, 'percentage' => $tot > 0 ? round(($app / $tot) * 100, 1) : 0],
                ['label' => 'Ditolak Admin Distributor', 'count' => $rej, 'percentage' => $tot > 0 ? round(($rej / $tot) * 100, 1) : 0],
            ];
        } elseif ($chartType === 'spv_area') {
            $chartTitle = 'Laporan Verifikasi Tahap 2 - SPV Area';
            $mSpv = (clone $query)->selectRaw("
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN noo_submissions.status = 'PUSHED_TO_SPV' THEN 1 END) as pending_spv,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_SPV', 'PUSHED_TO_EDP', 'APPROVED_EDP', 'INJECTED', 'EDP_APPROVED', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as approved_spv,
                COUNT(CASE WHEN noo_submissions.status IN ('SPV_REJECTED', 'REJECTED_SPV') THEN 1 END) as rejected_spv
            ")->first();

            $tot = (int)($mSpv->total_submitted ?? 0);
            $pen = (int)($mSpv->pending_spv ?? 0);
            $app = (int)($mSpv->approved_spv ?? 0);
            $rej = (int)($mSpv->rejected_spv ?? 0);
            // Total yang masuk tahap SPV adalah total yang disetujui Admin
            $tot = $pen + $app + $rej;

            $summaryRows = [
                ['label' => 'Total NOO Masuk SPV Area', 'count' => $tot, 'percentage' => 100],
                ['label' => 'Belum Diproses (Menunggu Verifikasi SPV)', 'count' => $pen, 'percentage' => $tot > 0 ? round(($pen / $tot) * 100, 1) : 0],
                ['label' => 'Disetujui SPV Area (Diteruskan ke EDP)', 'count' => $app, 'percentage' => $tot > 0 ? round(($app / $tot) * 100, 1) : 0],
                ['label' => 'Ditolak SPV Area', 'count' => $rej, 'percentage' => $tot > 0 ? round(($rej / $tot) * 100, 1) : 0],
            ];
        } elseif ($chartType === 'principal_edp') {
            $chartTitle = 'Laporan Verifikasi Tahap Final - Principal (EDP)';
            $mEdp = (clone $query)->selectRaw("
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_SPV', 'PUSHED_TO_EDP') THEN 1 END) as pending_principal,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal,
                COUNT(CASE WHEN noo_submissions.status IN ('EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as rejected_principal
            ")->first();

            $tot = (int)($mEdp->total_submitted ?? 0);
            $pen = (int)($mEdp->pending_principal ?? 0);
            $app = (int)($mEdp->approved_principal ?? 0);
            $rej = (int)($mEdp->rejected_principal ?? 0);
            // Total yang masuk tahap Principal EDP adalah total yang disetujui SPV
            $tot = $pen + $app + $rej;

            $summaryRows = [
                ['label' => 'Total NOO Masuk Verifikasi EDP', 'count' => $tot, 'percentage' => 100],
                ['label' => 'Belum Diproses (Menunggu Verifikasi EDP)', 'count' => $pen, 'percentage' => $tot > 0 ? round(($pen / $tot) * 100, 1) : 0],
                ['label' => 'Disetujui EDP Principal (Final)', 'count' => $app, 'percentage' => $tot > 0 ? round(($app / $tot) * 100, 1) : 0],
                ['label' => 'Ditolak EDP Principal', 'count' => $rej, 'percentage' => $tot > 0 ? round(($rej / $tot) * 100, 1) : 0],
            ];
        } elseif ($chartType === 'areas') {
            $chartTitle = 'Analisis Submisi vs Approval per Region Area';
            $areas = (clone $query)->selectRaw("
                REGEXP_REPLACE(COALESCE(noo_submissions.region_code, 'OTHER'), '[0-9]+$', '') as area_code,
                COUNT(*) as total_submitted,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved_principal
            ")
            ->groupBy(DB::raw("REGEXP_REPLACE(COALESCE(noo_submissions.region_code, 'OTHER'), '[0-9]+$', '')"))
            ->orderByDesc('total_submitted')
            ->limit(15)
            ->get();

            foreach ($areas as $a) {
                $summaryRows[] = [
                    'area_code' => $a->area_code,
                    'total_submitted' => (int)$a->total_submitted,
                    'approved_principal' => (int)$a->approved_principal,
                ];
            }
        } elseif ($chartType === 'outlet_types') {
            $chartTitle = 'Sebaran Submisi per Tipe Outlet / Channel';
            $outlets = (clone $query)->selectRaw("
                COALESCE(noo_submissions.type_outlet_desc, noo_submissions.type_outlet_code, 'UNSPECIFIED') as outlet_type,
                COUNT(*) as total,
                COUNT(CASE WHEN noo_submissions.status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED') THEN 1 END) as approved
            ")
            ->groupBy(DB::raw("COALESCE(noo_submissions.type_outlet_desc, noo_submissions.type_outlet_code, 'UNSPECIFIED')"))
            ->orderByDesc('total')
            ->limit(15)
            ->get();

            foreach ($outlets as $o) {
                $summaryRows[] = [
                    'outlet_type' => $o->outlet_type,
                    'total' => (int)$o->total,
                    'approved' => (int)$o->approved,
                ];
            }
        }

        $detailQuery = clone $query;
        if ($chartType === 'spv_area') {
            // Hanya NOO yang sudah disetujui Admin (masuk tahap SPV)
            $detailQuery->whereNotIn('noo_submissions.status', ['SE_SUBMITTED', 'SUBMITTED', 'ADMIN_REJECTED', 'REJECTED_ADMIN']);
        } elseif ($chartType === 'principal_edp') {
            // Hanya NOO yang sudah disetujui SPV (masuk tahap Principal EDP)
            $detailQuery->whereIn('noo_submissions.status', [
                'APPROVED_SPV', 'PUSHED_TO_EDP',
                'APPROVED_EDP', 'INJECTED', 'EDP_APPROVED',
                'EDP_REJECTED', 'REJECTED_EDP'
            ]);
        }

        $details = $detailQuery->select([
            'noo_submissions.region_code',
            DB::raw("COALESCE(master_branches.entity_code_principal, noo_submissions.principal, '-') as entity_code"),
            'noo_submissions.branch_id',
            DB::raw("COALESCE(master_branches.branch_name, noo_submissions.branch_name, noo_submissions.branch_id) as branch_name"),
            'noo_submissions.nama_noo',
            'noo_submissions.salesman_code',
            'noo_submissions.salesman_name',
            DB::raw("COALESCE(noo_submissions.submitted_at, noo_submissions.created_at) as submitted_at"),
            'noo_submissions.status',
            DB::raw("COALESCE(noo_submissions.type_outlet_desc, noo_submissions.type_outlet_code, '-') as type_outlet"),
        ])
        ->orderByDesc(DB::raw("COALESCE(noo_submissions.submitted_at, noo_submissions.created_at)"))
        ->limit(10000)
        ->get()
        ->map(function ($item) use ($chartType) {
            $arr = (array)$item;
            $rawStatus = strtoupper(trim((string)($arr['status'] ?? '')));

            $stageStatus = 'Belum Diproses';
            if ($chartType === 'admin_distributor') {
                if (in_array($rawStatus, ['SE_SUBMITTED', 'SUBMITTED'])) {
                    $stageStatus = 'Belum Diproses';
                } elseif (in_array($rawStatus, ['ADMIN_REJECTED', 'REJECTED_ADMIN'])) {
                    $stageStatus = 'Rejected';
                } else {
                    $stageStatus = 'Approved';
                }
            } elseif ($chartType === 'spv_area') {
                if (in_array($rawStatus, ['PUSHED_TO_SPV'])) {
                    $stageStatus = 'Belum Diproses';
                } elseif (in_array($rawStatus, ['SPV_REJECTED', 'REJECTED_SPV'])) {
                    $stageStatus = 'Rejected';
                } else {
                    $stageStatus = 'Approved';
                }
            } elseif ($chartType === 'principal_edp') {
                if (in_array($rawStatus, ['APPROVED_SPV', 'PUSHED_TO_EDP'])) {
                    $stageStatus = 'Belum Diproses';
                } elseif (in_array($rawStatus, ['EDP_REJECTED', 'REJECTED_EDP'])) {
                    $stageStatus = 'Rejected';
                } else {
                    $stageStatus = 'Approved';
                }
            } else {
                $stageStatus = in_array($rawStatus, ['APPROVED_EDP', 'INJECTED', 'EDP_APPROVED']) ? 'Approved' : (str_contains($rawStatus, 'REJECT') ? 'Rejected' : 'Belum Diproses');
            }

            $arr['raw_status'] = $rawStatus;
            $arr['stage_status'] = $stageStatus;
            $arr['status'] = $stageStatus;
            $arr['current_status'] = $this->formatReadableStatus($rawStatus);
            return $arr;
        })
        ->toArray();


        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
        ];
        $monthLabel = 'Semua Bulan';
        if ($request->filled('months')) {
            $mList = array_map('intval', explode(',', (string)$request->input('months')));
            $mNames = array_map(fn($m) => $monthNames[$m] ?? (string)$m, $mList);
            $monthLabel = implode(', ', $mNames);
        } elseif ($request->filled('month')) {
            $m = (int)$request->input('month');
            $monthLabel = $monthNames[$m] ?? (string)$m;
        }

        $filterInfo = [
            'year' => $request->input('year') ?: 'Semua Tahun',
            'months' => $monthLabel,
            'region' => $request->input('region_code') ?: 'Semua Region',
            'entity' => $request->input('principal') ?: 'Semua Entity',
            'branch' => $request->input('branch_id') ?: 'Semua Cabang',
            'printed_at' => date('d/m/Y H:i:s'),
        ];

        return [
            'chartType' => $chartType,
            'chartTitle' => $chartTitle,
            'filterInfo' => $filterInfo,
            'summaryRows' => $summaryRows,
            'details' => $details,
        ];
    }

    /**
     * Helper untuk memastikan tabel target_ros ada di database PostgreSQL.
     */
    private function ensureTargetRosTableExists(): void
    {
        if (!Schema::hasTable('target_ros')) {
            Schema::create('target_ros', function (Blueprint $table) {
                $table->id();
                $table->integer('period_year');
                $table->integer('period_month');
                $table->string('branch_id', 50);
                $table->string('salesman_code', 50);
                $table->string('visit_type', 10)->default('F2');
                $table->integer('target_ro')->default(0);
                $table->string('region_code', 50)->nullable();
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->timestamps();

                $table->unique(['period_year', 'period_month', 'branch_id', 'salesman_code'], 'target_ros_unique_period_branch_salesman');
                $table->index(['period_year', 'period_month']);
                $table->index(['branch_id', 'salesman_code']);
            });
        }
    }

    /**
     * Download Template Excel Target RO yang Rapi & User-Friendly.
     */
    public function downloadTargetRoTemplate()
    {
        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template Target RO');

        // Font default
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

        // Header Names rapi
        $headers = [
            'A1' => 'Kode Cabang (branch_id)',
            'B1' => 'Kode Salesman (salesman_code)',
            'C1' => 'Tipe Kunjungan (F2 / F4)',
            'D1' => 'Target RO Bulanan',
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }

        // Header Styling
        $headerStyle = [
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF'],
                'size' => 11,
            ],
            'fill' => [
                'fillType' => \PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1E3A8A'], // Royal Navy Blue
            ],
            'alignment' => [
                'horizontal' => \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER,
                'vertical' => \PhpOffice\PhpSpreadsheet\Style\Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => \PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN,
                    'color' => ['rgb' => '0F172A'],
                ],
            ],
        ];
        $sheet->getStyle('A1:D1')->applyFromArray($headerStyle);
        $sheet->getRowDimension(1)->setRowHeight(30);

        // Sample Rows
        $sampleData = [
            ['A01', 'SLS-001', 'F4', 300],
            ['A01', 'SLS-002', 'F2', 150],
            ['B02', 'SLS-003', 'F4', 300],
            ['B02', 'SLS-004', 'F2', 150],
        ];

        $rowNum = 2;
        foreach ($sampleData as $row) {
            $sheet->setCellValue("A{$rowNum}", $row[0]);
            $sheet->setCellValue("B{$rowNum}", $row[1]);
            $sheet->setCellValue("C{$rowNum}", $row[2]);
            $sheet->setCellValue("D{$rowNum}", $row[3]);

            $sheet->getStyle("A{$rowNum}:C{$rowNum}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("D{$rowNum}")->getAlignment()->setHorizontal(\PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("A{$rowNum}:D{$rowNum}")->getBorders()->getAllBorders()->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN)->getColor()->setRGB('CBD5E1');
            $rowNum++;
        }

        // Instructions note below sample rows
        $sheet->setCellValue("A7", "* Petunjuk Pengisian Target RO Bulanan:");
        $sheet->setCellValue("A8", "1. 'Kode Cabang (branch_id)' : Diisi kode branch resmi distributor (contoh: A01, B02).");
        $sheet->setCellValue("A9", "2. 'Kode Salesman (salesman_code)' : Diisi kode unik salesman (contoh: SLS-001).");
        $sheet->setCellValue("A10", "3. 'Tipe Kunjungan (F2 / F4)' : Diisi F2 (dua mingguan) atau F4 (mingguan).");
        $sheet->setCellValue("A11", "4. 'Target RO Bulanan' : Diisi angka jumlah kuota target RO di bulan tersebut.");

        $sheet->getStyle('A7:A11')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('475569');

        // Auto width columns
        foreach (range('A', 'D') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $fileName = "Template_Target_RO_Bulanan.xlsx";
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);

        return response()->stream(function () use ($writer) {
            $writer->save('php://output');
        }, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Fitur Upload Berkas Target RO oleh EDP per Bulan & Tahun.
     */
    public function uploadTargetRo(Request $request): RedirectResponse
    {
        $this->ensureTargetRosTableExists();

        $request->validate([
            'year' => 'required|integer|min:2020|max:2050',
            'month' => 'required|integer|min:1|max:12',
            'file' => 'required|file|mimes:xls,xlsx,csv,txt|max:10240',
        ]);

        try {
            $user = Auth::user();
            $userRole = $user->role ?? 'EDP_REGION';
            $userRegion = $user->region_code ?? null;

            $year = (int)$request->input('year');
            $month = (int)$request->input('month');
            $file = $request->file('file');

            // Scoped Branch IDs for non-superadmin users
            $allowedBranchIds = [];
            $cleanUserRegion = preg_replace('/^ADMIN\./i', '', $userRegion ?? '');
            $uploadRegionList = array_filter(array_map('trim', explode(',', $cleanUserRegion)));
            if ($userRole !== 'SUPERADMIN' && !empty($uploadRegionList)) {
                $allowedBranchIds = DB::table('master_branches')
                    ->where(function ($q) use ($uploadRegionList) {
                        foreach ($uploadRegionList as $r) {
                            $q->orWhere('region_code', 'LIKE', "{$r}%");
                        }
                    })
                    ->pluck('branch_id')
                    ->toArray();
            }

            // Build map of known valid salesmen in database per branch
            $knownMaster = DB::table('master_salesmen')->select('branch_id', 'salesman_code')->get();
            $knownSubmissions = DB::table('noo_submissions')->select('branch_id', 'salesman_code')->whereNotNull('salesman_code')->where('salesman_code', '!=', '')->get();

            $knownSalesmenMap = [];
            foreach ($knownMaster as $km) {
                $b = trim((string)$km->branch_id);
                $c = trim((string)$km->salesman_code);
                $knownSalesmenMap["{$b}:{$c}"] = true;
            }
            foreach ($knownSubmissions as $ks) {
                $b = trim((string)$ks->branch_id);
                $c = trim((string)$ks->salesman_code);
                $knownSalesmenMap["{$b}:{$c}"] = true;
            }

            $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($file->getRealPath());
            $sheet = $spreadsheet->getActiveSheet();
            $rows = $sheet->toArray();

            if (empty($rows) || count($rows) < 2) {
                return back()->with('error', 'Berkas Excel kosong atau tidak memiliki baris data.');
            }

            // Detect column indices from header (Row 0)
            $header = array_map(fn($val) => strtolower(trim((string)$val)), $rows[0]);

            $colBranch = 0;
            $colSalesman = 1;
            $colVisit = 2;
            $colTarget = 3;

            foreach ($header as $idx => $hText) {
                if (str_contains($hText, 'branch') || str_contains($hText, 'cabang')) {
                    $colBranch = $idx;
                } elseif (str_contains($hText, 'sales') || str_contains($hText, 'salesman')) {
                    $colSalesman = $idx;
                } elseif (str_contains($hText, 'visit') || str_contains($hText, 'f2') || str_contains($hText, 'tipe') || str_contains($hText, 'kunjungan')) {
                    $colVisit = $idx;
                } elseif (str_contains($hText, 'target') || str_contains($hText, 'ro')) {
                    $colTarget = $idx;
                }
            }

            $savedCount = 0;
            $skippedCount = 0;
            $unmatchedSalesmen = [];

            for ($i = 1; $i < count($rows); $i++) {
                $r = $rows[$i];
                $branchId = trim((string)($r[$colBranch] ?? ''));
                $salesmanCode = trim((string)($r[$colSalesman] ?? ''));
                $rawVisit = strtoupper(trim((string)($r[$colVisit] ?? '')));
                $rawTarget = trim((string)($r[$colTarget] ?? ''));

                if (empty($branchId) || empty($salesmanCode)) {
                    continue; // Skip empty rows
                }

                // Scope validation
                if (!empty($allowedBranchIds) && !in_array($branchId, $allowedBranchIds, true)) {
                    $skippedCount++;
                    continue;
                }

                // Check exact match in database
                if (!isset($knownSalesmenMap["{$branchId}:{$salesmanCode}"])) {
                    $unmatchedSalesmen[] = "Kode '{$salesmanCode}' di Cabang {$branchId}";
                }

                $visitType = str_contains($rawVisit, '4') ? 'F4' : 'F2';
                $targetRo = is_numeric($rawTarget) ? (int)$rawTarget : ($visitType === 'F4' ? 300 : 150);

                DB::table('target_ros')->updateOrInsert(
                    [
                        'period_year' => $year,
                        'period_month' => $month,
                        'branch_id' => $branchId,
                        'salesman_code' => $salesmanCode,
                    ],
                    [
                        'visit_type' => $visitType,
                        'target_ro' => $targetRo,
                        'region_code' => $userRegion,
                        'uploaded_by' => $user->id ?? null,
                        'updated_at' => now(),
                        'created_at' => now(),
                    ]
                );

                $savedCount++;
            }

            $msg = "Target RO bulan {$month}/{$year} berhasil di-upload ({$savedCount} salesman tersimpan).";
            if (!empty($unmatchedSalesmen)) {
                $uniqueUnmatched = array_values(array_unique($unmatchedSalesmen));
                $sampleList = implode(', ', array_slice($uniqueUnmatched, 0, 5));
                $msg .= " ⚠️ PERINGATAN: Terdapat " . count($uniqueUnmatched) . " kode salesman yang tidak cocok dengan master database: [{$sampleList}]. Harap pastikan penulisan kode salesman pada file Excel sama persis dengan master data.";
                return back()->with('warning', $msg);
            }

            if ($skippedCount > 0) {
                $msg .= " ({$skippedCount} baris dilewati karena di luar wilayah hak akses)";
            }

            return back()->with('success', $msg);
        } catch (\Throwable $e) {
            return back()->with('error', "Gagal upload target RO: {$e->getMessage()}");
        }
    }

    /**
     * Halaman Khusus Monitoring Target RO vs Realisasi Approved Salesman.
     * Realisasi NOO berdasarkan status APPROVED pada edp_decision & terpisah per bulan sesuai submitted_at.
     */
    public function monitoringRo(Request $request): Response
    {
        $this->ensureTargetRosTableExists();

        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';
        if ($userRole !== 'SUPERADMIN' && !$user->hasPermission('monitoring_ro_view', false)) {
            abort(403, 'Akses Ditolak. Anda tidak memiliki hak akses ke halaman Monitoring RO.');
        }
        $userRegion = $user->region_code ?? null;
        $userEntity = $user->entity_code_principal ?? null;

        // Default to current year & month if empty
        $globalYear = $request->filled('year') ? (int)$request->input('year') : (int)date('Y');
        $globalMonth = $request->filled('month') ? (int)$request->input('month') : (int)date('n');

        // 1. Query Uploaded Target RO for the selected month & year (strict exact salesman_code matching)
        $uploadedTargetsRaw = DB::table('target_ros')
            ->where('period_year', $globalYear)
            ->where('period_month', $globalMonth)
            ->get();

        $uploadedTargets = [];
        $uploadedBranchIds = [];
        foreach ($uploadedTargetsRaw as $tObj) {
            $uploadedBranchIds[] = $tObj->branch_id;
            $rawBranch = strtoupper(trim((string)$tObj->branch_id));
            $rawCode = strtoupper(trim((string)$tObj->salesman_code));
            $uploadedTargets["{$rawBranch}_{$rawCode}"] = $tObj;
            if (!isset($uploadedTargets[$rawCode])) {
                $uploadedTargets[$rawCode] = $tObj;
            }
        }
        $uploadedBranchIds = array_values(array_unique($uploadedBranchIds));
        $hasAnyTargetUploaded = count($uploadedTargets) > 0;

        // 2. Fetch Active Branches Only (is_active = 1 and branch_name NOT LIKE '%(NON ACTIVE)%')
        $masterBranches = DB::table('master_branches')
            ->select(
                'branch_id',
                'branch_name',
                'region_code',
                'region_name',
                'entity_code_principal',
                'entity_name_principal'
            )
            ->where('is_active', 1)
            ->where(function ($q) {
                $q->whereNull('branch_name')
                  ->orWhere('branch_name', 'NOT LIKE', '%(NON ACTIVE)%');
            })
            ->get();

        $submissionBranches = DB::table('noo_submissions')
            ->select(
                'branch_id',
                DB::raw("MAX(branch_name) as branch_name"),
                DB::raw("MAX(region_code) as region_code"),
                DB::raw("MAX(principal) as entity_name_principal")
            )
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '')
            ->where(function ($q) {
                $q->whereNull('branch_name')
                  ->orWhere('branch_name', 'NOT LIKE', '%(NON ACTIVE)%');
            })
            ->groupBy('branch_id')
            ->get();

        $branchesMap = [];
        foreach ($masterBranches as $mb) {
            $branchesMap[$mb->branch_id] = [
                'branch_id' => $mb->branch_id,
                'branch_name' => $mb->branch_name ?: $mb->branch_id,
                'region_code' => $mb->region_code ?: 'REGIONAL',
                'region_name' => $mb->region_name ?: $mb->region_code,
                'entity_code_principal' => $mb->entity_code_principal ?: 'ASW',
                'entity_name_principal' => $mb->entity_name_principal ?: 'ASWFOODS',
            ];
        }
        foreach ($submissionBranches as $sb) {
            if (!isset($branchesMap[$sb->branch_id])) {
                $branchesMap[$sb->branch_id] = [
                    'branch_id' => $sb->branch_id,
                    'branch_name' => $sb->branch_name ?: $sb->branch_id,
                    'region_code' => $sb->region_code ?: 'REGIONAL',
                    'region_name' => $sb->region_code ?: 'REGIONAL',
                    'entity_code_principal' => 'ASW',
                    'entity_name_principal' => $sb->entity_name_principal ?: 'ASWFOODS',
                ];
            }
        }

        // Apply Data Isolation / Filtering on Branches Map
        $cleanMonitoringRegion = preg_replace('/^ADMIN\./i', '', $userRegion ?? '');
        $monitoringRegionList = array_filter(array_map('trim', explode(',', $cleanMonitoringRegion)));
        if ($userRole !== 'SUPERADMIN' && !empty($monitoringRegionList)) {
            $branchesMap = array_filter($branchesMap, function ($b) use ($monitoringRegionList) {
                $rc = (string) ($b['region_code'] ?? '');
                foreach ($monitoringRegionList as $r) {
                    if ($rc === $r || str_starts_with($rc, $r)) {
                        return true;
                    }
                }
                return false;
            });
        }

        if ($request->filled('region_code')) {
            $rCode = $request->input('region_code');
            $branchesMap = array_filter($branchesMap, function ($b) use ($rCode) {
                return $b['region_code'] === $rCode;
            });
        }
        if ($request->filled('principal')) {
            $p = $request->input('principal');
            $branchesMap = array_filter($branchesMap, function ($b) use ($p) {
                return str_contains(strtolower((string)$b['entity_name_principal']), strtolower($p)) ||
                       $b['entity_code_principal'] === $p;
            });
        }
        if ($request->filled('branch_id')) {
            $bId = $request->input('branch_id');
            $branchesMap = array_filter($branchesMap, function ($b) use ($bId) {
                return $b['branch_id'] === $bId;
            });
        }

        // Sort branches by branch_id
        usort($branchesMap, function ($a, $b) {
            return strcmp((string)$a['branch_id'], (string)$b['branch_id']);
        });

        // Track missing target branches for warning alert
        $missingTargetBranches = [];
        foreach ($branchesMap as $bItem) {
            if (!in_array($bItem['branch_id'], $uploadedBranchIds, true)) {
                $missingTargetBranches[] = [
                    'branch_id' => $bItem['branch_id'],
                    'branch_name' => $bItem['branch_name'],
                ];
            }
        }

        // 3. Query Salesmen (Combination from master_salesmen and noo_submissions)
        $salesmenFromMaster = DB::table('master_salesmen')
            ->select('salesman_code', 'salesman_name', 'branch_id', 'region_code')
            ->whereNotNull('salesman_code')
            ->get();

        $salesmenFromSubmissions = DB::table('noo_submissions')
            ->select(
                'salesman_code',
                DB::raw("MAX(salesman_name) as salesman_name"),
                'branch_id',
                DB::raw("MAX(region_code) as region_code")
            )
            ->whereNotNull('salesman_code')
            ->where('salesman_code', '!=', '')
            ->groupBy('salesman_code', 'branch_id')
            ->get();

        $salesmenMap = [];
        foreach ($salesmenFromMaster as $s) {
            $key = strtoupper(trim((string)$s->branch_id)) . '_' . strtoupper(trim((string)$s->salesman_code));
            $salesmenMap[$key] = [
                'salesman_code' => $s->salesman_code,
                'salesman_name' => $s->salesman_name ?: $s->salesman_code,
                'branch_id' => $s->branch_id,
                'region_code' => $s->region_code,
            ];
        }
        foreach ($salesmenFromSubmissions as $s) {
            $key = strtoupper(trim((string)$s->branch_id)) . '_' . strtoupper(trim((string)$s->salesman_code));
            if (!isset($salesmenMap[$key])) {
                $salesmenMap[$key] = [
                    'salesman_code' => $s->salesman_code,
                    'salesman_name' => $s->salesman_name ?: $s->salesman_code,
                    'branch_id' => $s->branch_id,
                    'region_code' => $s->region_code,
                ];
            }
        }

        // 4. Query Realisasi NOO Approved based on edp_decision = 'APPROVED' & grouped per month by submitted_at
        $subStatsQuery = DB::table('noo_submissions')
            ->selectRaw("
                salesman_code,
                branch_id,
                EXTRACT(MONTH FROM COALESCE(submitted_at, created_at)) as sub_month,
                EXTRACT(YEAR FROM COALESCE(submitted_at, created_at)) as sub_year,
                COUNT(CASE WHEN (edp_decision = 'APPROVED' OR status IN ('APPROVED_EDP', 'INJECTED', 'EDP_APPROVED')) AND COALESCE(is_ro, true) = true THEN 1 END) as approved_ro_count,
                MAX(
                    CASE WHEN m1 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m2 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m3 IN ('Y', 'YES') THEN 1 ELSE 0 END +
                    CASE WHEN m4 IN ('Y', 'YES') THEN 1 ELSE 0 END
                ) as max_active_weeks
            ")
            ->whereNotNull('salesman_code')
            ->groupBy('salesman_code', 'branch_id', 'sub_month', 'sub_year')
            ->get();

        $statsLookupBySalesman = [];
        foreach ($subStatsQuery as $st) {
            $key = strtoupper(trim((string)$st->branch_id)) . '_' . strtoupper(trim((string)$st->salesman_code));
            $code = strtoupper(trim((string)$st->salesman_code));
            if (!isset($statsLookupBySalesman[$key])) {
                $statsLookupBySalesman[$key] = [];
            }
            $statsLookupBySalesman[$key][] = [
                'month' => (int)$st->sub_month,
                'year' => (int)$st->sub_year,
                'approved_count' => (int)$st->approved_ro_count,
                'max_weeks' => (int)$st->max_active_weeks,
            ];

            // Simpan juga versi code-only sebagai fallback
            if (!isset($statsLookupBySalesman[$code])) {
                $statsLookupBySalesman[$code] = [];
            }
            $statsLookupBySalesman[$code][] = [
                'month' => (int)$st->sub_month,
                'year' => (int)$st->sub_year,
                'approved_count' => (int)$st->approved_ro_count,
                'max_weeks' => (int)$st->max_active_weeks,
            ];
        }

        // 5. Group Salesmen under each Branch
        $totalSalesmenGlobal = 0;
        $totalAchievedGlobal = 0;
        $totalApprovedRoGlobal = 0;
        $totalTargetRoGlobal = 0;

        $branchesData = array_map(function ($b) use ($salesmenMap, $statsLookupBySalesman, $uploadedTargets, $globalMonth, $globalYear, &$totalSalesmenGlobal, &$totalAchievedGlobal, &$totalApprovedRoGlobal, &$totalTargetRoGlobal) {
            $branchId = $b['branch_id'];

            $branchSalesmen = array_filter($salesmenMap, function ($s) use ($branchId) {
                return $s['branch_id'] === $branchId;
            });

            $salesmenItems = [];
            $branchApprovedRo = 0;
            $branchTargetRo = 0;
            $branchAchievedCount = 0;

            foreach ($branchSalesmen as $s) {
                $code = $s['salesman_code'];
                $compositeKey = strtoupper(trim((string)$branchId)) . '_' . strtoupper(trim((string)$code));
                $monthlyList = $statsLookupBySalesman[$compositeKey] ?? $statsLookupBySalesman[$code] ?? [];

                // Filter realization for the selected month and year based on submitted_at
                $approvedRo = 0;
                $maxWeeks = 0;
                foreach ($monthlyList as $mItem) {
                    if ($mItem['month'] === $globalMonth && $mItem['year'] === $globalYear) {
                        $approvedRo += $mItem['approved_count'];
                    }
                    if ($mItem['max_weeks'] > $maxWeeks) {
                        $maxWeeks = $mItem['max_weeks'];
                    }
                }

                // Check if target was uploaded by EDP for this salesman (exact branch + salesman_code matching)
                $codeRaw = strtoupper(trim((string)$code));
                $tObj = $uploadedTargets[$compositeKey] ?? $uploadedTargets[$codeRaw] ?? null;

                if ($tObj !== null) {
                    $targetRo = (int)$tObj->target_ro;
                    $visitType = strtoupper(trim((string)$tObj->visit_type));
                    $isCustomTarget = true;
                } else {
                    $visitType = null; // Target belum di-upload oleh EDP!
                    $targetRo = 0;     // Target belum di-upload oleh EDP!
                    $isCustomTarget = false;
                }

                $percentage = $targetRo > 0 ? round(($approvedRo / $targetRo) * 100, 1) : 0;
                $isAchieved = $targetRo > 0 && $approvedRo >= $targetRo;

                if ($isAchieved) {
                    $branchAchievedCount++;
                    $totalAchievedGlobal++;
                }

                $branchApprovedRo += $approvedRo;
                $branchTargetRo += $targetRo;
                $totalApprovedRoGlobal += $approvedRo;
                $totalTargetRoGlobal += $targetRo;
                $totalSalesmenGlobal++;

                $salesmenItems[] = [
                    'salesman_code' => $code,
                    'salesman_name' => $s['salesman_name'],
                    'visit_type' => $visitType,
                    'approved_ro' => $approvedRo,
                    'target_ro' => $targetRo,
                    'percentage' => $percentage,
                    'is_achieved' => $isAchieved,
                    'is_custom_target' => $isCustomTarget,
                    'monthly_stats' => $monthlyList,
                ];
            }

            $branchPct = $branchTargetRo > 0 ? round(($branchApprovedRo / $branchTargetRo) * 100, 1) : 0;
            $isBranchAchieved = $branchTargetRo > 0 && $branchApprovedRo >= $branchTargetRo;

            return [
                'branch_id' => $b['branch_id'],
                'branch_name' => $b['branch_name'],
                'region_code' => $b['region_code'],
                'region_name' => $b['region_name'],
                'entity_code_principal' => $b['entity_code_principal'],
                'entity_name_principal' => $b['entity_name_principal'],
                'total_approved_ro' => $branchApprovedRo,
                'total_target_ro' => $branchTargetRo,
                'branch_percentage' => $branchPct,
                'is_branch_achieved' => $isBranchAchieved,
                'achieved_salesmen_count' => $branchAchievedCount,
                'total_salesmen_count' => count($salesmenItems),
                'salesmen' => array_values($salesmenItems),
            ];
        }, $branchesMap);

        // Available Years Query
        $availableYears = DB::table('noo_submissions')
            ->selectRaw("DISTINCT EXTRACT(YEAR FROM COALESCE(submitted_at, created_at)) as yr")
            ->whereNotNull('created_at')
            ->pluck('yr')
            ->map(fn($y) => (int)$y)
            ->filter()
            ->sortDesc()
            ->values()
            ->toArray();

        if (!in_array((int)date('Y'), $availableYears, true)) {
            $availableYears[] = (int)date('Y');
            rsort($availableYears);
        }

        // Filter Options List (Active Only)
        $hasRegionsTable = Schema::hasTable('master_regions') && DB::table('master_regions')->exists();
        if ($hasRegionsTable) {
            $regionsQuery = DB::table('master_regions')->select('region_code', 'region_name')->where('is_active', true);
        } else {
            $regionsQuery = DB::table('master_branches')->select('region_code', 'region_name')->distinct()->where('is_active', 1)->whereNotNull('region_code')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        }
        $entitiesQuery = DB::table('master_branches')->select('entity_code_principal', 'entity_name_principal', 'region_code')->distinct()->where('is_active', 1)->whereNotNull('entity_code_principal')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        $branchesFilterQuery = DB::table('master_branches')
            ->select('branch_id', 'branch_name', 'region_code', 'entity_code_principal')
            ->where('is_active', 1)
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '')
            ->where(function ($q) {
                $q->whereNull('branch_name')
                  ->orWhere('branch_name', 'NOT LIKE', '%(NON ACTIVE)%');
            });

        if ($userRole !== 'SUPERADMIN' && !empty($monitoringRegionList)) {
            $applyRegionFilter = function ($q) use ($monitoringRegionList) {
                $q->where(function ($sub) use ($monitoringRegionList) {
                    foreach ($monitoringRegionList as $r) {
                        $sub->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            };
            $applyRegionFilter($regionsQuery);
            $applyRegionFilter($entitiesQuery);
            $applyRegionFilter($branchesFilterQuery);
        }

        $regions = $regionsQuery->orderBy('region_code')->get();
        $entities = $entitiesQuery->orderBy('entity_code_principal')->get();
        $branchesOptions = $branchesFilterQuery->orderBy('branch_id', 'asc')->get();

        return Inertia::render('Edp/MonitoringRo', [
            'branchesData' => array_values($branchesData),
            'summary' => [
                'total_branches' => count($branchesData),
                'total_salesmen' => $totalSalesmenGlobal,
                'total_achieved' => $totalAchievedGlobal,
                'total_approved_ro' => $totalApprovedRoGlobal,
                'total_target_ro' => $totalTargetRoGlobal,
            ],
            'missingTargetBranches' => array_values($missingTargetBranches),
            'hasTargetUploaded' => $hasAnyTargetUploaded,
            'filters' => [
                'region_code' => $request->input('region_code', ''),
                'principal' => $request->input('principal', ''),
                'branch_id' => $request->input('branch_id', ''),
                'month' => (string)$globalMonth,
                'year' => (string)$globalYear,
            ],
            'filterOptions' => [
                'regions' => $regions,
                'entities' => $entities,
                'branches' => $branchesOptions,
                'years' => array_values($availableYears),
            ],
            'userRole' => $userRole,
        ]);
    }
}
