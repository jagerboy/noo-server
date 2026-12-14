<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Enums\NooStatusEnum;
use App\Services\CustomerCodeGeneratorService;
use App\Services\ExcelExportService;
use App\Services\KtpRevisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class EdpPortalController extends Controller
{
    public function __construct(
        protected CustomerCodeGeneratorService $codeGeneratorService,
        protected KtpRevisionService $ktpRevisionService,
        protected ExcelExportService $excelExportService
    ) {}

    private function checkReadOnlyRole(string $permKey = ''): void
    {
        $user = request()->user();
        $role = strtoupper((string) ($user->role ?? ''));
        if ($role === 'SUPERADMIN') {
            return;
        }
        if ($role === 'GM' && $user && !empty($permKey)) {
            if (!$user->hasPermission($permKey, false)) {
                abort(403, 'Akses ditolak: Role GM tidak memiliki izin untuk aksi ini.');
            }
            return;
        }
        if (in_array($role, ['ASM', 'RSM'], true)) {
            abort(403, 'Akses ditolak: Role ' . $role . ' hanya memiliki izin melihat / monitoring (Read-Only) dan tidak diizinkan melakukan modifikasi data.');
        }
    }

    private function logAction(string $action, string $module, string $description): void
    {
        $user = request()->user();
        DB::table('activity_logs')->insert([
            'username' => $user->name ?? $user->email ?? 'SYSTEM',
            'user_role' => $user->role ?? 'UNKNOWN',
            'action' => $action,
            'module' => $module,
            'description' => $description,
            'ip_address' => request()->ip(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $userRole = $user->role ?? 'EDP_REGION';

        $regionCode = $user->region_code ?? null;

        $query = DB::table('noo_submissions')
            ->whereNotNull('pushed_to_edp_at');

        $cleanRegionCode = preg_replace('/^ADMIN\./i', '', $regionCode ?? '');
        $regionList = array_filter(array_map('trim', explode(',', $cleanRegionCode)));

        if ($userRole !== 'SUPERADMIN' && !empty($regionList)) {
            if ($userRole === 'EDP_REGION') {
                $query->whereIn('region_code', $regionList);
            } elseif (in_array($userRole, ['ADMIN_PRINCIPAL', 'GM'], true)) {
                $query->where(function ($q) use ($regionList) {
                    foreach ($regionList as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            } elseif ($userRole === 'RSM') {
                $query->where('region_code', $user->region_code);
            }
        }
        if ($userRole === 'ASM') {
            if (!empty($user->entity_code_principal)) {
                $matchingBranches = DB::table('master_branches')
                    ->where('entity_code_principal', $user->entity_code_principal)
                    ->orWhere('principal_code', $user->entity_code_principal)
                    ->pluck('branch_id')
                    ->filter()
                    ->toArray();

                $query->where(function ($q) use ($user, $matchingBranches) {
                    $q->where('principal', 'ILIKE', "%{$user->entity_code_principal}%")
                      ->orWhere('principal_code', $user->entity_code_principal);
                    if (!empty($matchingBranches)) {
                        $q->orWhereIn('branch_id', $matchingBranches);
                    }
                });
            } elseif (!empty($user->region_code)) {
                $query->where('region_code', $user->region_code);
            }
        }
        if ($userRole === 'ADMIN_PRINCIPAL' && !empty($user->entity_code_principal)) {
            $query->where(function ($q) use ($user) {
                $q->where('principal', 'ILIKE', "%{$user->entity_code_principal}%")
                  ->orWhere('principal_code', $user->entity_code_principal);
            });
        }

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
            $b = $request->input('branch_id');
            $branchObj = DB::table('master_branches')->where('branch_id', $b)->first();
            $branchName = $branchObj ? $branchObj->branch_name : null;

            $query->where(function ($q) use ($b, $branchName) {
                $q->where('branch_id', $b);
                if (!empty($branchName)) {
                    $q->orWhere('branch_name', 'ILIKE', "%{$branchName}%");
                }
            });
        }
        if ($request->filled('status')) {
            $st = $request->input('status');
            if ($st === 'PENDING_EDP' || $st === 'PENDING') {
                $query->whereIn('status', ['APPROVED_SPV', 'PUSHED_TO_EDP']);
            } elseif ($st === 'APPROVED_EDP' || $st === 'APPROVED') {
                $query->whereIn('status', ['APPROVED_EDP', 'EDP_APPROVED', 'INJECTED']);
            } elseif ($st === 'REJECTED_EDP' || $st === 'REJECTED') {
                $query->whereIn('status', ['REJECTED_EDP', 'EDP_REJECTED']);
            } else {
                $query->where('status', $st);
            }
        }
        if ($request->filled('is_ro')) {
            $roVal = $request->input('is_ro');
            if ($roVal === 'active' || $roVal === '1' || $roVal === 'true') {
                $query->where('is_ro', true);
            } elseif ($roVal === 'inactive' || $roVal === '0' || $roVal === 'false') {
                $query->where(function ($q) {
                    $q->where('is_ro', false)->orWhereNull('is_ro');
                });
            }
        }
        if ($request->filled('search')) {
            $s = $request->input('search');
            $query->where(function ($q) use ($s) {
                $q->where('nama_noo', 'ILIKE', "%{$s}%")
                  ->orWhere('custcode_distributor', 'ILIKE', "%{$s}%")
                  ->orWhere('code_noo_principal', 'ILIKE', "%{$s}%")
                  ->orWhere('salesman_code', 'ILIKE', "%{$s}%");
            });
        }

        if ($request->filled('edp_months')) {
            $rawMonths = explode(',', (string) $request->input('edp_months'));
            $monthsArray = array_values(array_filter(array_map('intval', $rawMonths)));
            if (!empty($monthsArray)) {
                $query->whereRaw("EXTRACT(MONTH FROM COALESCE(edp_reviewed_at, updated_at)) IN (" . implode(',', $monthsArray) . ")");
            }
        } elseif ($request->filled('edp_month')) {
            $m = (int) $request->input('edp_month');
            $query->whereRaw("EXTRACT(MONTH FROM COALESCE(edp_reviewed_at, updated_at)) = ?", [$m]);
        }

        if ($request->filled('edp_year')) {
            $y = (int) $request->input('edp_year');
            $query->whereRaw("EXTRACT(YEAR FROM COALESCE(edp_reviewed_at, updated_at)) = ?", [$y]);
        }

        $outletTypes = DB::table('master_outlet_types')->pluck('description', 'code')->toArray();

        $perPage = (int) $request->input('per_page', 10);
        if ($perPage <= 0) {
            $perPage = 100000;
        }

        $sort = (string) $request->input('sort', 'created_at_desc');
        switch ($sort) {
            case 'created_at_asc':
                $query->orderByRaw("COALESCE(spv_submit_at, pushed_to_edp_at, pushed_to_spv_at, submitted_at, created_at) ASC");
                break;
            case 'nama_noo_asc':
                $query->orderByRaw("LOWER(nama_noo) ASC");
                break;
            case 'nama_noo_desc':
                $query->orderByRaw("LOWER(nama_noo) DESC");
                break;
            case 'branch_name_asc':
                $query->orderByRaw("LOWER(branch_name) ASC");
                break;
            case 'branch_name_desc':
                $query->orderByRaw("LOWER(branch_name) DESC");
                break;
            case 'salesman_name_asc':
                $query->orderByRaw("LOWER(salesman_name) ASC");
                break;
            case 'salesman_name_desc':
                $query->orderByRaw("LOWER(salesman_name) DESC");
                break;
            case 'status_asc':
                $query->orderBy('status', 'ASC');
                break;
            case 'status_desc':
                $query->orderBy('status', 'DESC');
                break;
            case 'created_at_desc':
            default:
                $query->orderByRaw("CASE WHEN status IN ('PUSHED_TO_EDP', 'APPROVED_SPV', 'APPROVED_BY_SPV') THEN 0 ELSE 1 END ASC")
                      ->orderByRaw("COALESCE(spv_submit_at, pushed_to_edp_at, pushed_to_spv_at, submitted_at, created_at) DESC");
                break;
        }

        $submissions = $query->paginate($perPage)
            ->withQueryString()
            ->through(function ($item) use ($outletTypes) {
            $formatPhoto = function ($path) {
                if (empty($path)) return null;
                if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
                    return $path;
                }
                $clean = ltrim($path, '/');
                if (str_starts_with($clean, 'public/')) $clean = substr($clean, 7);
                if (str_starts_with($clean, 'storage/')) $clean = substr($clean, 8);
                if (str_starts_with($clean, 'media-photo/')) $clean = substr($clean, 12);
                return asset('storage/' . $clean);
            };

            $item->photo_depan_url = $formatPhoto($item->photo_depan_path ?? null);
            $item->photo_dalam_url = $formatPhoto($item->photo_dalam_path ?? null);
            $updatedTs = strtotime((string)($item->updated_at ?? now()));
            $ktpUrl = $formatPhoto($item->photo_ktp_path ?? null);
            $item->photo_ktp_url = $ktpUrl ? ($ktpUrl . (str_contains($ktpUrl, '?') ? '&' : '?') . 'v=' . $updatedTs) : null;

            $item->is_ktp_revised = ($item->is_ktp_revised ?? false) || str_contains((string)($item->flags ?? ''), 'REVISI_KTP_EDP');
            $item->alamat_noo = \App\Services\NooSubmissionService::sanitizeAddress($item->alamat_noo ?? '');

            if (empty($item->type_outlet_desc) && !empty($item->type_outlet_code)) {
                $item->type_outlet_desc = $outletTypes[$item->type_outlet_code] ?? 'Retail';
            }

            return $item;
        });

        // Edge case: Jika aksi approval mengurangi total data pada halaman terakhir sehingga halaman tsb out of bounds
        if ($submissions->currentPage() > $submissions->lastPage() && $submissions->total() > 0) {
            $params = $request->query();
            $params['page'] = $submissions->lastPage();
            return redirect()->route('edp.inbox', $params);
        }

        $hasRegionsTable = Schema::hasTable('master_regions') && DB::table('master_regions')->exists();
        if ($hasRegionsTable) {
            $regionsQuery = DB::table('master_regions')->select('region_code', 'region_name')->where('is_active', true);
        } else {
            $regionsQuery = DB::table('master_branches')->select('region_code', 'region_name')->distinct()->whereNotNull('region_code')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        }
        $entitiesQuery = DB::table('master_branches')->select('entity_code_principal', 'entity_name_principal', 'region_code')->distinct()->whereNotNull('entity_code_principal')->whereNotNull('branch_id')->where('branch_id', '!=', '');
        $branchesQuery = DB::table('master_branches')
            ->select('branch_id', 'branch_name', 'region_code', 'entity_code_principal')
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '');

        if ($userRole !== 'SUPERADMIN' && !empty($regionList)) {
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
            $uEntity = $user->entity_code_principal;
            $entitiesQuery->where(function ($q) use ($uEntity) {
                $q->where('entity_code_principal', 'ILIKE', "%{$uEntity}%")
                  ->orWhere('entity_name_principal', 'ILIKE', "%{$uEntity}%");
            });
            $branchesQuery->where(function ($q) use ($uEntity) {
                $q->where('entity_code_principal', 'ILIKE', "%{$uEntity}%")
                  ->orWhere('principal_code', $uEntity)
                  ->orWhere('principal_name', 'ILIKE', "%{$uEntity}%");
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
            if ($userRole !== 'SUPERADMIN' && !empty($regionCode)) {
                $fallbackEntities->where('region_code', 'LIKE', "{$regionCode}%");
            }
            $entities = $fallbackEntities->orderBy('entity_code_principal')->get();
        }

        if ($branches->isEmpty()) {
            $fallbackBranches = DB::table('master_branches')
                ->select('branch_id', 'branch_name', 'region_code', 'entity_code_principal')
                ->whereNotNull('branch_id')
                ->where('branch_id', '!=', '');
            if ($userRole !== 'SUPERADMIN' && !empty($regionCode)) {
                $fallbackBranches->where('region_code', 'LIKE', "{$regionCode}%");
            }
            $branches = $fallbackBranches->orderBy('branch_id', 'asc')->get();
        }

        $edpYears = DB::table('noo_submissions')
            ->selectRaw("DISTINCT EXTRACT(YEAR FROM COALESCE(edp_reviewed_at, updated_at)) as yr")
            ->whereNotNull('edp_reviewed_at')
            ->pluck('yr')
            ->map(fn($y) => (int)$y)
            ->filter()
            ->sortDesc()
            ->values()
            ->toArray();
        if (empty($edpYears)) {
            $edpYears = [(int)date('Y')];
        }

        $activeFilters = array_filter(
            $request->only(['search', 'region_code', 'principal', 'branch_id', 'status', 'is_ro', 'edp_month', 'edp_months', 'edp_year', 'sort', 'per_page', 'page']),
            fn($val) => $val !== null && $val !== ''
        );
        $activeFilters['sort'] = $sort;
        if ($request->has('per_page')) {
            $rawPerPage = (int) $request->input('per_page');
            $activeFilters['per_page'] = ($rawPerPage <= 0 || $rawPerPage >= 1000) ? -1 : $rawPerPage;
        }

        return Inertia::render('Edp/Inbox', [
            'submissions' => $submissions,
            'userRegion' => $regionCode,
            'userRole' => $userRole,
            'filters' => $activeFilters,
            'filterOptions' => [
                'regions' => $regions,
                'entities' => $entities,
                'branches' => $branches,
                'edpYears' => $edpYears,
            ],
        ]);
    }

    private function redirectWithFilters(Request $request, string $flashType, string $flashMessage): RedirectResponse
    {
        $referer = $request->headers->get('referer');
        $isFromProgressTracking = $request->input('source') === 'progress_tracking' 
            || ($referer && str_contains($referer, 'progress-tracking'));

        if ($isFromProgressTracking) {
            $trackingKeys = [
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
            $trackingParams = array_filter(
                $request->only($trackingKeys),
                fn($val) => $val !== null && $val !== ''
            );
            if (empty($trackingParams) && $referer) {
                $queryString = parse_url($referer, PHP_URL_QUERY);
                if ($queryString) {
                    parse_str($queryString, $refererParams);
                    $trackingParams = array_filter(
                        array_intersect_key($refererParams, array_flip($trackingKeys)),
                        fn($val) => $val !== null && $val !== ''
                    );
                }
            }
            return redirect()->route('edp.progress_tracking', $trackingParams)->with($flashType, $flashMessage);
        }

        $filterKeys = [
            'region_code',
            'principal',
            'branch_id',
            'status',
            'is_ro',
            'edp_month',
            'edp_months',
            'edp_year',
            'search',
            'sort',
            'per_page',
            'page',
        ];

        // 1. Ambil filter dari request inputs / query parameters
        $params = array_filter(
            $request->only($filterKeys),
            fn($val) => $val !== null && $val !== ''
        );

        // 2. Fallback: jika kosong pada request, coba parse dari header Referer
        if (empty($params)) {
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

        return redirect()->route('edp.inbox', $params)->with($flashType, $flashMessage);
    }


    public function updateStoreName(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_edit_info');
        $request->validate([
            'request_id' => 'required|uuid',
            'nama_noo' => 'required|string|max:200',
        ]);

        try {
            $requestId = $request->input('request_id');
            $newName = trim((string) $request->input('nama_noo'));
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            if (in_array($submission->status, ['APPROVED_EDP', 'REJECTED_EDP'])) {
                return $this->redirectWithFilters($request, 'error', 'Perubahan nama ditolak karena status toko sudah terkunci (' . $submission->status . ').');
            }

            $oldName = $submission->nama_noo;
            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'nama_noo' => $newName,
                'updated_at' => now(),
            ]);

            $this->logAction('UPDATE_STORE_NAME', 'NOO_VERIFICATION', "Mengubah nama toko ID {$requestId} dari '{$oldName}' menjadi '{$newName}'");

            return $this->redirectWithFilters($request, 'success', "Nama toko berhasil diperbarui menjadi '{$newName}'");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal memperbarui nama toko: {$e->getMessage()}");
        }
    }

    public function updateStoreAddress(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_edit_info');
        $request->validate([
            'request_id' => 'required|uuid',
            'alamat_noo' => 'required|string|max:500',
        ]);

        try {
            $requestId = $request->input('request_id');
            $newAddress = \App\Services\NooSubmissionService::sanitizeAddress($request->input('alamat_noo'));
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            if (in_array($submission->status, ['APPROVED_EDP', 'REJECTED_EDP'])) {
                return $this->redirectWithFilters($request, 'error', 'Perubahan alamat ditolak karena status toko sudah terkunci (' . $submission->status . ').');
            }

            $oldAddress = $submission->alamat_noo;
            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'alamat_noo' => $newAddress,
                'updated_at' => now(),
            ]);

            $this->logAction('UPDATE_STORE_ADDRESS', 'NOO_VERIFICATION', "Mengubah alamat toko ID {$requestId} dari '{$oldAddress}' menjadi '{$newAddress}'");

            return $this->redirectWithFilters($request, 'success', "Alamat toko berhasil diperbarui.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal memperbarui alamat toko: {$e->getMessage()}");
        }
    }

    public function approve(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_approve');
        $request->validate([
            'request_id' => 'required|uuid',
            'edp_notes' => 'nullable|string',
            'code_mode' => 'nullable|string|in:PREVIOUS,NEW_SEQUENCE',
        ]);

        try {
            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            $user = $request->user();
            $userName = $user->name ?? $user->username ?? 'EDP Principal';
            $codeMode = $request->input('code_mode');

            $codeNoo = $submission->code_noo_principal;
            if (empty($codeNoo)) {
                if ($codeMode === 'PREVIOUS' && !empty($submission->previous_code_noo_principal)) {
                    // Gunakan kembali kode principal sebelumnya (tanpa increment counter sequence)
                    $codeNoo = trim((string)$submission->previous_code_noo_principal);
                } else {
                    // Selalu buat kode baru dari sequence counter berikutnya (+1 menaik)
                    $codeNoo = $this->codeGeneratorService->generateCode(
                        $submission->principal_code,
                        $submission->branch_id,
                        $submission->area_code
                    );
                }
            }

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'code_noo_principal' => $codeNoo,
                'previous_code_noo_principal' => null,
                'edp_notes' => $request->input('edp_notes'),
                'approved_by_edp' => $userName,
                'edp_decision' => 'APPROVED',
                'status' => NooStatusEnum::APPROVED_EDP->value,
                'is_ro' => true,
                'edp_reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            $this->logAction('APPROVE_EDP', 'NOO_VERIFICATION', "Approved NOO {$submission->nama_noo} dengan Kode Principal: {$codeNoo}");

            return $this->redirectWithFilters($request, 'success', "Toko {$submission->nama_noo} berhasil di-approve EDP dengan Kode Principal: {$codeNoo}");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal approve EDP: {$e->getMessage()}");
        }
    }

    public function toggleRoStatus(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_toggle_ro');
        $request->validate([
            'request_id' => 'required|uuid',
            'is_ro' => 'required|boolean',
        ]);

        try {
            $requestId = $request->input('request_id');
            $isRo = (bool) $request->input('is_ro');

            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();
            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            if (!in_array($submission->status, [NooStatusEnum::APPROVED_EDP->value, 'APPROVED_EDP', 'EDP_APPROVED', 'INJECTED'])) {
                return $this->redirectWithFilters($request, 'error', 'Status Registered Outlet (RO) hanya dapat diubah untuk toko yang sudah di-approve oleh EDP Principal.');
            }

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'is_ro' => $isRo,
                'updated_at' => now(),
            ]);

            $statusText = $isRo ? 'AKTIF (Registered Outlet)' : 'NON-AKTIF';
            $this->logAction('TOGGLE_RO_STATUS', 'NOO_VERIFICATION', "Mengubah status RO toko {$submission->nama_noo} menjadi {$statusText}");

            return $this->redirectWithFilters($request, 'success', "Status RO toko {$submission->nama_noo} berhasil diubah menjadi {$statusText}");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal mengubah status RO: {$e->getMessage()}");
        }
    }

    public function bulkToggleRoStatus(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_toggle_ro');
        $request->validate([
            'request_ids' => 'required|array',
            'request_ids.*' => 'required|uuid',
            'is_ro' => 'required|boolean',
        ]);

        try {
            $requestIds = $request->input('request_ids');
            $isRo = (bool) $request->input('is_ro');

            $count = DB::table('noo_submissions')
                ->whereIn('request_id', $requestIds)
                ->whereIn('status', [NooStatusEnum::APPROVED_EDP->value, 'APPROVED_EDP', 'EDP_APPROVED', 'INJECTED'])
                ->update([
                    'is_ro' => $isRo,
                    'updated_at' => now(),
                ]);

            if ($count === 0) {
                return $this->redirectWithFilters($request, 'error', 'Tidak ada toko berstatus Approved EDP yang dapat diubah status RO-nya.');
            }

            $statusText = $isRo ? 'AKTIF (Registered Outlet)' : 'NON-AKTIF';
            $this->logAction('BULK_TOGGLE_RO_STATUS', 'NOO_VERIFICATION', "Mengubah status RO untuk {$count} toko menjadi {$statusText}");

            return $this->redirectWithFilters($request, 'success', "Berhasil mengubah status RO secara massal untuk {$count} toko menjadi {$statusText}");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal mengubah status RO massal: {$e->getMessage()}");
        }
    }

    public function reject(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_reject');
        $request->validate([
            'request_id' => 'required|uuid',
            'reject_reason' => 'nullable|string',
            'edp_notes' => 'nullable|string',
        ]);

        try {
            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            $user = $request->user();
            $userName = $user->name ?? $user->username ?? 'EDP Principal';
            $reason = trim((string)($request->input('reject_reason') ?? $request->input('edp_notes') ?? 'Ditolak EDP Principal'));

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'edp_decision' => 'REJECTED',
                'reject_reason' => $reason,
                'approved_by_edp' => $userName,
                'status' => NooStatusEnum::REJECTED_EDP->value,
                'edp_reviewed_at' => now(),
                'updated_at' => now(),
            ]);

            $this->logAction('REJECT_EDP', 'NOO_VERIFICATION', "Rejected NOO {$submission->nama_noo}: {$reason}");

            return $this->redirectWithFilters($request, 'success', "Toko {$submission->nama_noo} telah ditolak oleh EDP Principal.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal menolak toko: {$e->getMessage()}");
        }
    }

    public function cancelRejection(Request $request): RedirectResponse
    {
        $request->validate([
            'request_id' => 'required|uuid',
        ]);

        try {
            $user = $request->user();
            $userRole = strtoupper($user->role ?? '');
            if (!in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) && !($user && $user->hasPermission('inbox_reset', false))) {
                return $this->redirectWithFilters($request, 'error', 'Anda tidak memiliki izin untuk membatalkan penolakan.');
            }

            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission || $submission->status !== NooStatusEnum::REJECTED_EDP->value) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak dalam status REJECTED_EDP.');
            }

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'edp_decision' => null,
                'status' => NooStatusEnum::APPROVED_SPV->value,
                'updated_at' => now(),
            ]);

            $this->logAction('CANCEL_REJECT', 'NOO_VERIFICATION', "Membatalkan penolakan NOO {$submission->nama_noo}");

            return $this->redirectWithFilters($request, 'success', "Penolakan toko {$submission->nama_noo} berhasil dibatalkan. Status kembali ke Verifikasi SPV.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal membatalkan penolakan: {$e->getMessage()}");
        }
    }

    public function resetEdpApproval(Request $request): RedirectResponse
    {
        $request->validate([
            'request_id' => 'required|uuid',
            'reason' => 'nullable|string',
        ]);

        try {
            $user = $request->user();
            $userRole = strtoupper($user->role ?? '');
            if (!in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) && !($user && $user->hasPermission('inbox_reset', false))) {
                return $this->redirectWithFilters($request, 'error', 'Anda tidak memiliki izin untuk melakukan Reset Approval EDP.');
            }

            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            $user = $request->user();
            $userName = $user->name ?? $user->username ?? 'SUPERADMIN';
            $oldCode = $submission->code_noo_principal ?? 'TANPA_KODE';
            $resetReason = trim((string)$request->input('reason'));
            if (empty($resetReason)) {
                $resetReason = "Reset Approval EDP oleh {$userName}";
            }

            $previousCode = !empty($submission->code_noo_principal) 
                ? trim((string)$submission->code_noo_principal) 
                : (!empty($submission->previous_code_noo_principal) ? trim((string)$submission->previous_code_noo_principal) : null);

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'status' => NooStatusEnum::APPROVED_SPV->value,
                'edp_decision' => null,
                'previous_code_noo_principal' => $previousCode, // Simpan kode principal toko untuk dipakai kembali saat approve ulang
                'code_noo_principal' => null, // Reset status approval agar toko dapat direvisi
                'edp_reviewed_at' => null,
                'reset_reason' => $resetReason,
                'updated_at' => now(),
            ]);

            $this->logAction('RESET_EDP_APPROVAL', 'NOO_VERIFICATION', "Superadmin {$userName} mereset approval EDP & kode principal ({$oldCode}) toko {$submission->nama_noo}");

            return $this->redirectWithFilters($request, 'success', "Approval EDP & Kode Customer Principal toko {$submission->nama_noo} berhasil di-reset kembali ke status Approved SPV. Kode {$oldCode} akan digunakan kembali saat disetujui ulang.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal reset approval EDP: {$e->getMessage()}");
        }
    }

    public function reviseKtp(Request $request): RedirectResponse
    {
        $this->checkReadOnlyRole('inbox_revise_ktp');
        $request->validate([
            'request_id' => 'required|uuid',
            'photo_ktp' => 'required|image|max:5120',
        ]);

        try {
            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            // Batasi revisi KTP maksimal 1 kali
            $isRevised = ($submission->is_ktp_revised ?? false) || str_contains((string)($submission->flags ?? ''), 'REVISI_KTP_EDP');
            if ($isRevised) {
                return $this->redirectWithFilters($request, 'error', 'Foto KTP untuk toko ini sudah pernah direvisi (maksimal 1 kali).');
            }

            $file = $request->file('photo_ktp');
            $user = $request->user();
            $userName = $user->name ?? $user->username ?? 'EDP';

            $path = $this->ktpRevisionService->processKtpRevision($requestId, $file, $userName);

            $this->logAction('REVISE_KTP', 'NOO_VERIFICATION', "Melakukan Revisi KTP 1x untuk toko {$submission->nama_noo}");

            return $this->redirectWithFilters($request, 'success', "Foto KTP untuk toko {$submission->nama_noo} berhasil diperbarui.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal merevisi KTP: {$e->getMessage()}");
        }
    }

    public function resetKtpRevision(Request $request): RedirectResponse
    {
        $request->validate([
            'request_id' => 'required|uuid',
        ]);

        try {
            $user = $request->user();
            $userRole = strtoupper($user->role ?? '');
            if (!in_array($userRole, ['SUPERADMIN', 'ADMIN_PRINCIPAL']) && !($user && $user->hasPermission('inbox_unlock_ktp', false))) {
                return $this->redirectWithFilters($request, 'error', 'Anda tidak memiliki izin untuk membuka kembali kunci revisi KTP.');
            }

            $requestId = $request->input('request_id');
            $submission = DB::table('noo_submissions')->where('request_id', $requestId)->first();

            if (!$submission) {
                return $this->redirectWithFilters($request, 'error', 'Data toko tidak ditemukan.');
            }

            $nowText = now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s');
            $user = $request->user();
            $userName = $user->name ?? $user->username ?? 'SUPERADMIN';

            // Bersihkan flag REVISI_KTP_EDP dan UNLOCKED_KTP sebelumnya agar tidak menumpuk
            $flagsCleaned = preg_replace('/;?\s*(REVISI_KTP_EDP|UNLOCKED_KTP)[^;]*/i', '', (string) ($submission->flags ?? ''));
            $newFlags = trim(trim($flagsCleaned, '; ') . "; UNLOCKED_KTP_BY_{$userName}_AT_{$nowText}", '; ');

            DB::table('noo_submissions')->where('request_id', $requestId)->update([
                'is_ktp_revised' => false,
                'ktp_unlocked_at' => now(),
                'ktp_unlocked_by' => $userName,
                'flags' => $newFlags,
                'updated_at' => now(),
            ]);

            $this->logAction('RESET_KTP_REVISION', 'NOO_VERIFICATION', "Superadmin {$userName} membuka kunci revisi KTP untuk toko {$submission->nama_noo}");

            return $this->redirectWithFilters($request, 'success', "Akses revisi Foto KTP untuk toko {$submission->nama_noo} telah dibuka kembali.");
        } catch (Throwable $e) {
            return $this->redirectWithFilters($request, 'error', "Gagal membuka kunci revisi KTP: {$e->getMessage()}");
        }
    }

    public function exportExcel(Request $request): StreamedResponse|RedirectResponse
    {
        $type = strtoupper($request->query('type', 'APPROVED'));
        $regionCode = $request->user()->region_code ?? null;
        $userRole = $request->user()->role ?? 'EDP_REGION';

        $query = DB::table('noo_submissions')->whereNotNull('pushed_to_edp_at');

        if ($userRole === 'EDP_REGION' && !empty($regionCode)) {
            $query->where('region_code', $regionCode);
        } elseif ($userRole === 'GM' && !empty($regionCode)) {
            $gmRegions = array_filter(array_map('trim', explode(',', $regionCode)));
            if (!empty($gmRegions)) {
                $query->where(function ($q) use ($gmRegions) {
                    foreach ($gmRegions as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            }
        }

        if ($type === 'APPROVED') {
            $query->where(function ($q) {
                $q->where('edp_decision', 'APPROVED')
                  ->orWhereIn('status', [NooStatusEnum::APPROVED_EDP->value, 'APPROVED', 'INJECTED']);
            });
        } else {
            $query->where('status', NooStatusEnum::REJECTED_EDP->value);
        }

        $submissions = $query->orderBy('created_at', 'desc')->get()->map(fn($item) => (array) $item)->toArray();

        if (empty($submissions)) {
            return back()->with('error', "Tidak ada data NOO {$type} untuk diekspor.");
        }

        $branchName = $submissions[0]['branch_name'] ?? $submissions[0]['branch_id'] ?? 'ALL';
        $excelBinary = $this->excelExportService->generateExcel($submissions, $type, $branchName);

        $filename = "NOO_{$type}_" . date('Ymd_His') . ".xlsx";

        return response()->streamDownload(
            fn() => print($excelBinary),
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    public function getApprovedExportData(Request $request): JsonResponse
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $branchId = $request->query('branch_id');
        $userRegion = $request->user()->region_code ?? null;
        $userRole = $request->user()->role ?? 'EDP_REGION';

        $query = DB::table('noo_submissions')
            ->where(function ($q) {
                $q->where('edp_decision', 'APPROVED')
                  ->orWhereIn('status', [NooStatusEnum::APPROVED_EDP->value, 'APPROVED', 'INJECTED']);
            });

        if ($userRole === 'EDP_REGION' && !empty($userRegion)) {
            $query->where('region_code', $userRegion);
        } elseif ($userRole === 'GM' && !empty($userRegion)) {
            $gmRegions = array_filter(array_map('trim', explode(',', $userRegion)));
            if (!empty($gmRegions)) {
                $query->where(function ($q) use ($gmRegions) {
                    foreach ($gmRegions as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            }
        }

        if (!empty($startDate)) {
            $query->whereRaw("DATE(COALESCE(edp_reviewed_at, updated_at, created_at)) >= ?", [$startDate]);
        }
        if (!empty($endDate)) {
            $query->whereRaw("DATE(COALESCE(edp_reviewed_at, updated_at, created_at)) <= ?", [$endDate]);
        }

        // Available branches ONLY containing branches with >0 approved submissions in this date range
        $branchesQuery = clone $query;
        $availableBranchIds = $branchesQuery
            ->whereNotNull('branch_id')
            ->where('branch_id', '!=', '')
            ->pluck('branch_id')
            ->unique()
            ->filter()
            ->values()
            ->toArray();

        $availableBranches = [];
        if (!empty($availableBranchIds)) {
            $availableBranches = DB::table('master_branches')
                ->whereIn('branch_id', $availableBranchIds)
                ->orderBy('region_code', 'asc')
                ->orderBy('branch_id', 'asc')
                ->get()
                ->map(function ($item) {
                    return [
                        'region_code' => $item->region_code ?? 'ALL',
                        'region_name' => $item->region_name ?? $item->region_code ?? 'REGIONAL',
                        'branch_id' => $item->branch_id,
                        'branch_name' => $item->branch_name ?? $item->branch_id,
                    ];
                });
        }

        if (!empty($branchId) && $branchId !== 'ALL') {
            $query->where(function ($q) use ($branchId) {
                $q->where('branch_id', $branchId)
                  ->orWhere('branch_name', 'ILIKE', "%{$branchId}%");
            });
        }

        $submissions = $query->orderBy('created_at', 'desc')->get()->map(function ($item) {
            return [
                'request_id' => $item->request_id,
                'branch_id' => $item->branch_id,
                'branch_name' => $item->branch_name ?? $item->branch_id,
                'code_noo_principal' => $item->code_noo_principal,
                'custcode_distributor' => $item->custcode_distributor,
                'nama_noo' => $item->nama_noo,
                'edp_decision' => $item->edp_decision ?? 'APPROVED',
                'submitted_at' => $item->submitted_at ?? $item->created_at,
                'edp_reviewed_at' => $item->edp_reviewed_at,
            ];
        });

        return response()->json([
            'branches' => $availableBranches,
            'submissions' => $submissions,
        ]);
    }

    public function exportApprovedSelected(Request $request): StreamedResponse|RedirectResponse
    {
        $requestIds = $request->input('request_ids', []);
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $branchId = $request->input('branch_id');
        $userRegion = $request->user()->region_code ?? null;
        $userRole = $request->user()->role ?? 'EDP_REGION';

        $query = DB::table('noo_submissions')
            ->where(function ($q) {
                $q->where('edp_decision', 'APPROVED')
                  ->orWhereIn('status', [NooStatusEnum::APPROVED_EDP->value, 'APPROVED', 'INJECTED']);
            });

        if ($userRole === 'EDP_REGION' && !empty($userRegion)) {
            $query->where('region_code', $userRegion);
        } elseif ($userRole === 'GM' && !empty($userRegion)) {
            $gmRegions = array_filter(array_map('trim', explode(',', $userRegion)));
            if (!empty($gmRegions)) {
                $query->where(function ($q) use ($gmRegions) {
                    foreach ($gmRegions as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            }
        }

        if (is_array($requestIds) && count($requestIds) > 0) {
            $query->whereIn('request_id', $requestIds);
        } else {
            if (!empty($startDate)) {
                $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date >= ?", [$startDate]);
            }
            if (!empty($endDate)) {
                $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date <= ?", [$endDate]);
            }
            if (!empty($branchId) && $branchId !== 'ALL') {
                $query->where('branch_id', $branchId);
            }
        }

        $submissions = $query->orderBy('created_at', 'desc')->get()->map(fn($item) => (array) $item)->toArray();

        if (empty($submissions)) {
            return back()->with('error', 'Tidak ada data NOO Approved yang dipilih untuk diekspor.');
        }

        $isAllBranches = ($branchId === 'ALL' || empty($branchId));
        $distinctBranchCount = collect($submissions)->pluck('branch_id')->filter()->unique()->count();
        if ($distinctBranchCount > 1 || $branchId === 'ALL') {
            $isAllBranches = true;
        }

        $branchName = $isAllBranches ? '' : ($submissions[0]['branch_name'] ?? $submissions[0]['branch_id'] ?? '');
        $branchSuffix = $isAllBranches ? 'ALL_CABANG' : ($submissions[0]['branch_id'] ?? 'APPROVED');
        $excelBinary = $this->excelExportService->generateExcel($submissions, 'APPROVED', $branchName);

        $filename = "EXPORT_TEMPLATE_NOO_{$branchSuffix}_" . date('Ymd_His') . ".xlsx";

        return response()->streamDownload(
            fn() => print($excelBinary),
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    public function getRejectedExportData(Request $request): JsonResponse
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $branchId = $request->query('branch_id');
        $userRegion = $request->user()->region_code ?? null;
        $userRole = $request->user()->role ?? 'EDP_REGION';

        $query = DB::table('noo_submissions')
            ->where(function ($q) {
                $q->where('edp_decision', 'REJECTED')
                  ->orWhere('status', NooStatusEnum::REJECTED_EDP->value);
            });

        if ($userRole === 'EDP_REGION' && !empty($userRegion)) {
            $query->where('region_code', $userRegion);
        } elseif ($userRole === 'GM' && !empty($userRegion)) {
            $gmRegions = array_filter(array_map('trim', explode(',', $userRegion)));
            if (!empty($gmRegions)) {
                $query->where(function ($q) use ($gmRegions) {
                    foreach ($gmRegions as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            }
        }

        if (!empty($startDate)) {
            $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date >= ?", [$startDate]);
        }
        if (!empty($endDate)) {
            $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date <= ?", [$endDate]);
        }

        $branchesQuery = clone $query;
        $availableBranches = $branchesQuery
            ->select('region_code', 'branch_id', 'branch_name')
            ->whereNotNull('branch_id')
            ->distinct()
            ->orderBy('region_code', 'asc')
            ->orderBy('branch_id', 'asc')
            ->get()
            ->map(function ($item) {
                $regionName = DB::table('master_branches')
                    ->where('region_code', $item->region_code)
                    ->value('region_name');
                return [
                    'region_code' => $item->region_code ?? 'ALL',
                    'region_name' => $regionName ?? $item->region_code ?? 'REGIONAL',
                    'branch_id' => $item->branch_id,
                    'branch_name' => $item->branch_name ?? $item->branch_id,
                ];
            });

        if (!empty($branchId)) {
            $query->where('branch_id', $branchId);
        }

        $submissions = $query->orderBy('created_at', 'desc')->get()->map(function ($item) {
            return [
                'request_id' => $item->request_id,
                'branch_id' => $item->branch_id,
                'branch_name' => $item->branch_name ?? $item->branch_id,
                'code_noo_principal' => $item->code_noo_principal,
                'custcode_distributor' => $item->custcode_distributor,
                'nama_noo' => $item->nama_noo,
                'edp_decision' => $item->edp_decision ?? 'REJECTED',
                'edp_notes' => $item->edp_notes ?? $item->reject_reason ?? '-',
                'submitted_at' => $item->submitted_at ?? $item->created_at,
                'edp_reviewed_at' => $item->edp_reviewed_at,
            ];
        });

        return response()->json([
            'branches' => $availableBranches,
            'submissions' => $submissions,
        ]);
    }

    public function exportRejectedSelected(Request $request): StreamedResponse|RedirectResponse
    {
        $requestIds = $request->input('request_ids', []);
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $branchId = $request->input('branch_id');
        $userRegion = $request->user()->region_code ?? null;
        $userRole = $request->user()->role ?? 'EDP_REGION';

        $query = DB::table('noo_submissions')
            ->where(function ($q) {
                $q->where('edp_decision', 'REJECTED')
                  ->orWhere('status', NooStatusEnum::REJECTED_EDP->value);
            });

        if ($userRole === 'EDP_REGION' && !empty($userRegion)) {
            $query->where('region_code', $userRegion);
        } elseif ($userRole === 'GM' && !empty($userRegion)) {
            $gmRegions = array_filter(array_map('trim', explode(',', $userRegion)));
            if (!empty($gmRegions)) {
                $query->where(function ($q) use ($gmRegions) {
                    foreach ($gmRegions as $r) {
                        $q->orWhere('region_code', 'LIKE', "{$r}%");
                    }
                });
            }
        }

        if (is_array($requestIds) && count($requestIds) > 0) {
            $query->whereIn('request_id', $requestIds);
        } else {
            if (!empty($startDate)) {
                $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date >= ?", [$startDate]);
            }
            if (!empty($endDate)) {
                $query->whereRaw("COALESCE(edp_reviewed_at, updated_at, created_at)::date <= ?", [$endDate]);
            }
            if (!empty($branchId)) {
                $query->where('branch_id', $branchId);
            }
        }

        $submissions = $query->orderBy('created_at', 'desc')->get()->map(fn($item) => (array) $item)->toArray();

        if (empty($submissions)) {
            return back()->with('error', 'Tidak ada data NOO Rejected yang dipilih untuk diekspor.');
        }

        $branchName = $submissions[0]['branch_name'] ?? $submissions[0]['branch_id'] ?? 'ALL';
        $excelBinary = $this->excelExportService->generateRejectedExcel($submissions, $branchName);

        $filename = "EXPORT_REJECTED_NOO_" . ($submissions[0]['branch_id'] ?? 'REJECTED') . "_" . date('Ymd_His') . ".xlsx";

        return response()->streamDownload(
            fn() => print($excelBinary),
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }
}
