<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Enums\NooStatusEnum;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Controller Monitoring Progress Submisi NOO & Reset Inputan (Admin / SPV).
 * Mengizinkan Superadmin & Admin Principal melacak status perjalanan toko
 * dan membatalkan/mereset data yang sudah disubmit oleh Admin Distributor atau SPV Area.
 */
class EdpProgressController extends Controller
{
    private function logAction(string $action, string $module, string $description): void
    {
        $user = Auth::user();
        DB::table('activity_logs')->insert([
            'username' => $user->username ?? $user->name ?? $user->email,
            'user_role' => $user->role ?? 'UNKNOWN',
            'action' => $action,
            'module' => $module,
            'description' => $description,
            'ip_address' => request()->ip(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function getFilterOptions(?\App\Models\User $user = null): array
    {
        $user = $user ?? Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';
        $regionCode = $user->region_code ?? null;

        $hasRegionsTable = Schema::hasTable('master_regions') && DB::table('master_regions')->exists();
        if ($hasRegionsTable) {
            $regionsQuery = DB::table('master_regions')
                ->select('region_code', 'region_name')
                ->where('is_active', true);
        } else {
            $regionsQuery = DB::table('master_branches')
                ->select('region_code', 'region_name')
                ->distinct()
                ->whereNotNull('region_code')
                ->whereNotNull('branch_id')
                ->where('branch_id', '!=', '');
        }

        $entitiesQuery = DB::table('master_branches')
            ->select('entity_code_principal', 'entity_name_principal', 'region_code')
            ->distinct()
            ->whereNotNull('entity_code_principal')
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '');

        $branchesQuery = DB::table('master_branches')
            ->select('region_code', 'entity_code_principal', 'branch_id', 'branch_name')
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '');

        $cleanRegionCode = preg_replace('/^ADMIN\./i', '', $regionCode ?? '');
        $regionList = array_filter(array_map('trim', explode(',', $cleanRegionCode)));

        if (!empty($regionList)) {
            if ($userRole === 'EDP_REGION') {
                $regionsQuery->whereIn('region_code', $regionList);
                $entitiesQuery->whereIn('region_code', $regionList);
                $branchesQuery->whereIn('region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true)) {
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
                $regionsQuery->whereIn('region_code', $regionList);
                $entitiesQuery->whereIn('region_code', $regionList);
                $branchesQuery->whereIn('region_code', $regionList);
            }
        }

        if ($userRole === 'ASM') {
            if (!empty($user->entity_code_principal)) {
                $entitiesQuery->where('entity_code_principal', $user->entity_code_principal);
                $branchesQuery->where('entity_code_principal', $user->entity_code_principal);
                if (!empty($regionList)) {
                    $regionsQuery->whereIn('region_code', $regionList);
                }
            } elseif (!empty($regionList)) {
                $regionsQuery->whereIn('region_code', $regionList);
                $entitiesQuery->whereIn('region_code', $regionList);
                $branchesQuery->whereIn('region_code', $regionList);
            }
        }

        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($user->entity_code_principal)) {
            $entitiesQuery->where('entity_code_principal', 'LIKE', "{$user->entity_code_principal}%");
            $branchesQuery->where('entity_code_principal', 'LIKE', "{$user->entity_code_principal}%");
        }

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

        return [
            'regions' => $regionsQuery->orderBy('region_code')->get(),
            'entities' => $entitiesQuery->orderBy('entity_code_principal')->get(),
            'branches' => $branchesQuery->orderBy('branch_id', 'asc')->get(),
            'years' => $availableYears,
        ];
    }

    /**
     * Menampilkan dashboard lacak progress submisi toko NOO+.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';

        $baseQuery = DB::table('noo_submissions');

        $cleanRegionCode = preg_replace('/^ADMIN\./i', '', $user->region_code ?? '');
        $regionList = array_filter(array_map('trim', explode(',', $cleanRegionCode)));

        // Filter Scope berdasarkan Role Sesuai Spesifikasi Security
        if ($userRole !== 'SUPERADMIN') {
            if ($userRole === 'EDP_REGION' && !empty($regionList)) {
                $baseQuery->whereIn('region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true) && !empty($regionList)) {
                $baseQuery->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                if (!empty($user->region_code)) {
                    $baseQuery->where('region_code', $user->region_code);
                }
            } elseif ($userRole === 'ASM') {
                if (!empty($user->entity_code_principal)) {
                    $matchingBranches = DB::table('master_branches')
                        ->where('entity_code_principal', $user->entity_code_principal)
                        ->orWhere('principal_code', $user->entity_code_principal)
                        ->pluck('branch_id')
                        ->filter()
                        ->toArray();

                    $baseQuery->where(function ($q) use ($user, $matchingBranches) {
                        $q->where('principal', 'ILIKE', "%{$user->entity_code_principal}%")
                          ->orWhere('principal_code', $user->entity_code_principal);
                        if (!empty($matchingBranches)) {
                            $q->orWhereIn('branch_id', $matchingBranches);
                        }
                    });
                } elseif (!empty($user->region_code)) {
                    $baseQuery->where('region_code', $user->region_code);
                }
            }
        }

        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($user->entity_code_principal)) {
            $matchingBranches = DB::table('master_branches')
                ->where('entity_code_principal', 'LIKE', "{$user->entity_code_principal}%")
                ->orWhere('principal_code', 'LIKE', "{$user->entity_code_principal}%")
                ->pluck('branch_id')
                ->filter()
                ->toArray();

            $baseQuery->where(function ($q) use ($user, $matchingBranches) {
                $q->where('principal', 'ILIKE', "%{$user->entity_code_principal}%")
                  ->orWhere('principal_code', 'ILIKE', "%{$user->entity_code_principal}%");
                if (!empty($matchingBranches)) {
                    $q->orWhereIn('branch_id', $matchingBranches);
                }
            });
        }

        // Filter Dimensi Interaktif (Region, Entity, Branch, Search) untuk Metriks & Submisi
        $filterQuery = clone $baseQuery;

        if ($request->filled('region_code')) {
            $filterQuery->where('region_code', $request->input('region_code'));
        }

        $entityParam = $request->input('entity') ?? $request->input('entity_code_principal');
        if (!empty($entityParam)) {
            $matchingBranches = DB::table('master_branches')
                ->where('entity_code_principal', $entityParam)
                ->orWhere('principal_code', $entityParam)
                ->pluck('branch_id')
                ->filter()
                ->toArray();

            $filterQuery->where(function ($q) use ($entityParam, $matchingBranches) {
                $q->where('principal', 'ILIKE', "%{$entityParam}%")
                  ->orWhere('principal_code', 'ILIKE', "%{$entityParam}%");
                if (!empty($matchingBranches)) {
                    $q->orWhereIn('branch_id', $matchingBranches);
                }
            });
        }

        if ($request->filled('branch_id')) {
            $filterQuery->where('branch_id', $request->input('branch_id'));
        }

        // Filter Tahun & Bulan Pengajuan (Berdasarkan submitted_at / created_at SE Submission)
        $globalYear = $request->input('year');
        $globalMonth = $request->input('month');

        if ($request->filled('year')) {
            $filterQuery->whereYear(DB::raw("COALESCE(submitted_at, created_at)"), $globalYear);
        }
        if ($request->filled('months')) {
            $rawMonths = explode(',', (string) $request->input('months'));
            $monthsArray = array_values(array_filter(array_map('intval', $rawMonths)));
            if (!empty($monthsArray)) {
                $filterQuery->whereRaw("EXTRACT(MONTH FROM COALESCE(submitted_at, created_at)) IN (" . implode(',', $monthsArray) . ")");
            }
        } elseif ($request->filled('month')) {
            $filterQuery->whereMonth(DB::raw("COALESCE(submitted_at, created_at)"), (int)$globalMonth);
        }

        if ($request->filled('search')) {
            $s = trim((string)$request->input('search'));
            $filterQuery->where(function ($q) use ($s) {
                $q->where('nama_noo', 'ILIKE', "%{$s}%")
                  ->orWhere('salesman_name', 'ILIKE', "%{$s}%")
                  ->orWhere('custcode_distributor', 'ILIKE', "%{$s}%")
                  ->orWhere('code_noo_principal', 'ILIKE', "%{$s}%")
                  ->orWhere('branch_id', 'ILIKE', "%{$s}%");
            });
        }

        // Hitung Metriks Interaktif Secara Cepat Sesuai Filter Terpilih
        $metricCounts = (clone $filterQuery)->selectRaw("
            COUNT(*) as total,
            COUNT(CASE WHEN status = 'SE_SUBMITTED' THEN 1 END) as stuck_admin,
            COUNT(CASE WHEN status = 'PUSHED_TO_SPV' THEN 1 END) as stuck_spv,
            COUNT(CASE WHEN status IN ('APPROVED_SPV', 'PUSHED_TO_EDP') THEN 1 END) as pending_edp,
            COUNT(CASE WHEN status = 'APPROVED_EDP' THEN 1 END) as completed,
            COUNT(CASE WHEN status IN ('ADMIN_REJECTED', 'SPV_REJECTED', 'REJECTED_SPV', 'EDP_REJECTED', 'REJECTED_EDP') THEN 1 END) as rejected
        ")->first();

        $metrics = [
            'total' => (int)($metricCounts->total ?? 0),
            'stuckAdmin' => (int)($metricCounts->stuck_admin ?? 0),
            'stuckSpv' => (int)($metricCounts->stuck_spv ?? 0),
            'pendingEdp' => (int)($metricCounts->pending_edp ?? 0),
            'completed' => (int)($metricCounts->completed ?? 0),
            'rejected' => (int)($metricCounts->rejected ?? 0),
        ];

        // Filter Tahapan Workflow untuk Tabel NOO
        $query = clone $filterQuery;

        if ($request->filled('stage')) {
            $stage = $request->input('stage');
            if ($stage === 'stuck_admin') {
                $query->where('status', 'SE_SUBMITTED');
            } elseif ($stage === 'stuck_spv') {
                $query->where('status', 'PUSHED_TO_SPV');
            } elseif ($stage === 'pending_edp') {
                $query->whereIn('status', ['APPROVED_SPV', 'PUSHED_TO_EDP']);
            } elseif ($stage === 'completed') {
                $query->where('status', 'APPROVED_EDP');
            } elseif ($stage === 'rejected') {
                $query->whereIn('status', [
                    'ADMIN_REJECTED',
                    'SPV_REJECTED',
                    'REJECTED_SPV',
                    'EDP_REJECTED',
                    'REJECTED_EDP',
                ]);
            }
        }

        $perPage = (int) $request->input('per_page', 10);
        if ($perPage <= 0) {
            $perPage = 100000;
        }

        $sortKey = (string) $request->input('sort_key', 'created_at');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $allowedSortKeys = [
            'nama_noo' => 'nama_noo',
            'created_at' => 'created_at',
            'submitted_at' => 'submitted_at',
            'branch_id' => 'branch_id',
            'branch_name' => 'branch_name',
            'status' => 'status',
            'stage_code' => 'status',
            'salesman_name' => 'salesman_name',
        ];

        $column = $allowedSortKeys[$sortKey] ?? 'created_at';

        if (in_array($column, ['nama_noo', 'salesman_name', 'branch_name'])) {
            $query->orderByRaw("LOWER({$column}) {$sortDir}");
        } elseif ($column === 'created_at' || $column === 'submitted_at') {
            $query->orderByRaw("COALESCE(submitted_at, created_at, updated_at) {$sortDir}");
        } else {
            $query->orderBy($column, $sortDir);
        }

        $submissions = $query->paginate($perPage)->withQueryString();

        $formatPhoto = function ($path) {
            if (empty($path)) return null;
            $cleanPath = ltrim(str_replace(['storage/', 'media-photo/'], '', $path), '/');
            return url('/storage/' . $cleanPath);
        };

        $submissions->getCollection()->transform(function ($item) use ($formatPhoto) {
            $item->photo_depan_url = $formatPhoto($item->photo_depan_path ?? null);
            $item->photo_dalam_url = $formatPhoto($item->photo_dalam_path ?? null);
            $item->photo_ktp_url = $formatPhoto($item->photo_ktp_path ?? null);

            // Kategori Tahapan Progress Workflow
            if ($item->status === 'SE_SUBMITTED') {
                $item->stage_label = 'Admin belum memproses NOO dengan mengisikan kode customer versi distributor';
                $item->stage_code = 'STUCK_ADMIN';
            } elseif ($item->status === 'PUSHED_TO_SPV') {
                $item->stage_label = 'SPV belum memproses NOO dengan mengisikan JKS';
                $item->stage_code = 'STUCK_SPV';
            } elseif (in_array($item->status, ['APPROVED_SPV', 'PUSHED_TO_EDP'])) {
                $item->stage_label = 'Pending Verifikasi EDP';
                $item->stage_code = 'PENDING_EDP';
            } elseif ($item->status === 'APPROVED_EDP') {
                $item->stage_label = 'Toko Disetujui EDP Principal';
                $item->stage_code = 'COMPLETED';
            } else {
                $item->stage_label = 'Submisi Ditolak';
                $item->stage_code = 'REJECTED';
            }

            return $item;
        });

        $activeFilters = array_filter(
            $request->only(['search', 'region_code', 'entity', 'entity_code_principal', 'branch_id', 'stage', 'month', 'months', 'year', 'sort_key', 'sort_dir', 'per_page']),
            fn($val) => $val !== null && $val !== ''
        );
        $activeFilters['sort_key'] = $sortKey;
        $activeFilters['sort_dir'] = $sortDir;
        if (!empty($entityParam)) {
            $activeFilters['entity'] = $entityParam;
        }
        if ($request->has('per_page')) {
            $rawPerPage = (int) $request->input('per_page');
            $activeFilters['per_page'] = ($rawPerPage <= 0 || $rawPerPage >= 1000) ? -1 : $rawPerPage;
        }

        return Inertia::render('Edp/ProgressTracking', [
            'submissions' => $submissions,
            'metrics' => $metrics,
            'userRole' => $userRole,
            'canReset' => in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) || $user->hasPermission('progress_reset_admin', false) || $user->hasPermission('progress_reset_spv', false),
            'filters' => $activeFilters,
            'filterOptions' => $this->getFilterOptions($user),
        ]);
    }

    private function redirectWithTrackingFilters(Request $request, string $flashType, string $flashMessage): RedirectResponse
    {
        $filterKeys = [
            'search',
            'region_code',
            'entity',
            'branch_id',
            'stage',
            'months',
            'month',
            'year',
            'sort_key',
            'sort_dir',
            'per_page',
            'page',
        ];

        $params = array_filter(
            $request->only($filterKeys),
            fn($val) => $val !== null && $val !== ''
        );

        if (empty($params)) {
            $referer = $request->headers->get('referer');
            if ($referer) {
                $queryString = parse_url($referer, PHP_URL_QUERY);
                if ($queryString) {
                    parse_str($queryString, $refererParams);
                    $params = array_filter(
                        array_intersect_key($refererParams, array_flip($filterKeys)),
                        fn($val) => $val !== null && $val !== ''
                    );
                }
            }
        }

        return redirect()->route('edp.progress_tracking', $params)->with($flashType, $flashMessage);
    }

    /**
     * Resets / Cancels inputan Admin Distributor (Reverts status to SE_SUBMITTED).
     * Melakukan CASCADING RESET: Mereset inputan Admin Distributor DAN inputan SPV Area (Rute JKS)
     * agar urutan alur tetap konsisten (Reset Admin -> Admin isi CustCode -> SPV isi JKS -> EDP Verifikasi).
     * Khusus role SUPERADMIN dan ADMIN_PRINCIPAL.
     */
    public function resetAdminInput(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';

        if (!in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) && !$user->hasPermission('progress_reset_admin', false)) {
            return $this->redirectWithTrackingFilters($request, 'error', 'Akses Ditolak. Anda tidak memiliki hak akses untuk mereset inputan Admin Distributor.');
        }

        $request->validate([
            'request_id' => 'required|uuid',
            'reason' => 'nullable|string',
        ]);

        try {
            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithTrackingFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            if ($submission->status === 'APPROVED_EDP') {
                return $this->redirectWithTrackingFilters($request, 'error', 'Toko sudah di-approve oleh EDP Principal. Lakukan Reset Approval EDP terlebih dahulu sebelum mereset inputan Admin/SPV.');
            }

            $actorName = $user->name ?? $user->username ?? $user->email;
            $resetReason = trim((string)$request->input('reason'));
            if (empty($resetReason)) {
                $resetReason = "Reset Input Admin & SPV oleh {$actorName}";
            }

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                // Reset Admin fields
                'custcode_distributor' => null,
                'approved_by_admin' => null,
                'pushed_to_spv_at' => null,
                // Cascading Reset SPV fields
                'norute' => null,
                'h1' => null, 'h2' => null, 'h3' => null, 'h4' => null, 'h5' => null, 'h6' => null, 'h7' => null,
                'm1' => null, 'm2' => null, 'm3' => null, 'm4' => null,
                'approval_spv_area' => null,
                'approved_by_spv' => null,
                'spv_submit_at' => null,
                'pushed_to_edp_at' => null,
                'reset_reason' => $resetReason,
                // Reset status to initial SE_SUBMITTED
                'status' => 'SE_SUBMITTED',
                'updated_at' => now(),
            ]);

            $this->logAction('RESET_ADMIN_INPUT', 'PROGRESS_TRACKING', "Mereset inputan Admin Distributor & SPV untuk toko: {$submission->nama_noo} ({$requestId})");

            return $this->redirectWithTrackingFilters($request, 'success', "Inputan Admin Distributor & SPV Area untuk toko \"{$submission->nama_noo}\" berhasil di-cancel / di-reset ke status SE_SUBMITTED.");
        } catch (Throwable $e) {
            return $this->redirectWithTrackingFilters($request, 'error', "Gagal mereset inputan Admin Distributor: {$e->getMessage()}");
        }
    }

    /**
     * Resets / Cancels inputan SPV Area (Reverts status to PUSHED_TO_SPV).
     * Khusus role SUPERADMIN dan ADMIN_PRINCIPAL.
     */
    public function resetSpvInput(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $userRole = $user->role ?? 'EDP_REGION';

        if (!in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) && !$user->hasPermission('progress_reset_spv', false)) {
            return $this->redirectWithTrackingFilters($request, 'error', 'Akses Ditolak. Anda tidak memiliki hak akses untuk mereset inputan SPV Area.');
        }

        $request->validate([
            'request_id' => 'required|uuid',
            'reason' => 'nullable|string',
        ]);

        try {
            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithTrackingFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            if ($submission->status === 'APPROVED_EDP') {
                return $this->redirectWithTrackingFilters($request, 'error', 'Toko sudah di-approve oleh EDP Principal. Lakukan Reset Approval EDP terlebih dahulu sebelum mereset inputan SPV.');
            }

            $actorName = $user->name ?? $user->username ?? $user->email;
            $resetReason = trim((string)$request->input('reason'));
            if (empty($resetReason)) {
                $resetReason = "Reset Input SPV oleh {$actorName}";
            }

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'norute' => null,
                'h1' => null, 'h2' => null, 'h3' => null, 'h4' => null, 'h5' => null, 'h6' => null, 'h7' => null,
                'm1' => null, 'm2' => null, 'm3' => null, 'm4' => null,
                'approval_spv_area' => null,
                'approved_by_spv' => null,
                'spv_submit_at' => null,
                'pushed_to_edp_at' => null,
                'reset_reason' => $resetReason,
                'status' => 'PUSHED_TO_SPV',
                'updated_at' => now(),
            ]);

            $this->logAction('RESET_SPV_INPUT', 'PROGRESS_TRACKING', "Mereset rute JKS & inputan SPV Area untuk toko: {$submission->nama_noo} ({$requestId})");

            return $this->redirectWithTrackingFilters($request, 'success', "Inputan SPV Area (Rute JKS) untuk toko \"{$submission->nama_noo}\" berhasil di-cancel / di-reset ke status PUSHED_TO_SPV.");
        } catch (Throwable $e) {
            return $this->redirectWithTrackingFilters($request, 'error', "Gagal mereset inputan SPV Area: {$e->getMessage()}");
        }
    }
}

