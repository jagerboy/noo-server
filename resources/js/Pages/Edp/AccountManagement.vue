<script setup lang="js">
/**
 * Halaman Manajemen Akun & User Role Manager Portal NOO+ (Superadmin Only)
 */
import { ref, computed, watch } from 'vue';
import { Head, useForm, router } from '@inertiajs/vue3';
import EdpLayout from '@/Layouts/EdpLayout.vue';
import Pagination from '@/Components/Pagination.vue';

const props = defineProps({
  accounts: Object,
  regions: Array,
  principalAreas: Array,
  entities: Array,
  filters: Object,
  dbPermissions: Array,
});

const search = ref(props.filters?.search || '');

watch(
  () => props.filters,
  (newFilters) => {
    if (newFilters) {
      search.value = newFilters.search || '';
    }
  },
  { deep: true }
);

function handleSearch(overrides = {}) {
  const params = {
    search: search.value || undefined,
  };
  const perPageVal = props.filters?.per_page !== undefined
    ? props.filters.per_page
    : (props.accounts?.per_page >= 100000 ? -1 : props.accounts?.per_page);
  if (perPageVal !== undefined && perPageVal !== null && perPageVal !== '') {
    params.per_page = perPageVal;
  }
  Object.assign(params, overrides);
  if (!overrides.page) {
    params.page = 1;
  }

  router.get(
    route('edp.account_management'),
    params,
    { preserveState: true, replace: true }
  );
}

const activeTab = ref('all_users'); // 'all_users' | 'role_manager'
const isAddModalOpen = ref(false);
const editingAccount = ref(null);

const addForm = useForm({
  username: '',
  password: 'password123',
  nama: '',
  role: 'EDP_REGION',
  region_code: '',
  entity_code_principal: '',
});

const editForm = useForm({
  nama: '',
  password: '',
  role: 'EDP_REGION',
  region_code: '',
  entity_code_principal: '',
  is_active: true,
});

// Single-select Principal Area & Multiple Select Single Regions
const selectedSingleRegionsAdd = ref([]);
const selectedSingleRegions = ref([]);
const selectedPrincipalAreaAdd = ref('');
const selectedPrincipalAreaEdit = ref('');
const isGlobalSelectedAdd = ref(false);
const isGlobalSelectedEdit = ref(false);

const regionErrorAdd = ref('');
const regionErrorEdit = ref('');

// Mapping Sub-Region untuk auto select saat Principal Area di-klik
const principalAreaSubRegionsMap = {
  'ASWSUM': ['ASWSUM1', 'ASWSUM2', 'ASWSUM3'],
  'ASWJWA': ['ASWJWA1', 'ASWJWA2'],
  'ASWPUL': ['ASWPUL1'],
  'INAJWA': ['INAJWA1', 'INAJWA2'],
  'INAPUL': ['INAPUL1'],
  'INASUM': ['INASUM1', 'INASUM2'],
};

// Handler saat Principal Area dipilih (Hanya 1 Pilihan)
function selectPrincipalArea(paCode, mode = 'edit') {
  const subRegions = principalAreaSubRegionsMap[paCode] || [];
  if (mode === 'add') {
    isGlobalSelectedAdd.value = false;
    selectedPrincipalAreaAdd.value = paCode;
    selectedSingleRegionsAdd.value = [...subRegions];
    syncRegionCodeForm('add');
  } else {
    isGlobalSelectedEdit.value = false;
    selectedPrincipalAreaEdit.value = paCode;
    selectedSingleRegions.value = [...subRegions];
    syncRegionCodeForm('edit');
  }
}

// Handler saat Checkbox "Semua Region (Global)" diklik
function toggleGlobalRegions(mode = 'edit') {
  if (mode === 'add') {
    isGlobalSelectedAdd.value = !isGlobalSelectedAdd.value;
    if (isGlobalSelectedAdd.value) {
      selectedPrincipalAreaAdd.value = '';
      selectedSingleRegionsAdd.value = [];
      addForm.region_code = '';
    }
  } else {
    isGlobalSelectedEdit.value = !isGlobalSelectedEdit.value;
    if (isGlobalSelectedEdit.value) {
      selectedPrincipalAreaEdit.value = '';
      selectedSingleRegions.value = [];
      editForm.region_code = '';
    }
  }
}

function onSingleRegionToggle(mode = 'edit') {
  if (mode === 'add') {
    isGlobalSelectedAdd.value = false;
  } else {
    isGlobalSelectedEdit.value = false;
  }
  syncRegionCodeForm(mode);
}

function syncRegionCodeForm(mode = 'edit') {
  if (mode === 'add') {
    if (isGlobalSelectedAdd.value) {
      addForm.region_code = '';
    } else if (selectedPrincipalAreaAdd.value) {
      addForm.region_code = selectedPrincipalAreaAdd.value;
    } else {
      addForm.region_code = selectedSingleRegionsAdd.value.join(',');
    }
    regionErrorAdd.value = '';
  } else {
    if (isGlobalSelectedEdit.value) {
      editForm.region_code = '';
    } else if (selectedPrincipalAreaEdit.value) {
      editForm.region_code = selectedPrincipalAreaEdit.value;
    } else {
      editForm.region_code = selectedSingleRegions.value.join(',');
    }
    regionErrorEdit.value = '';
  }
}

function clearRegionSelection(mode = 'edit') {
  if (mode === 'add') {
    isGlobalSelectedAdd.value = false;
    selectedPrincipalAreaAdd.value = '';
    selectedSingleRegionsAdd.value = [];
    addForm.region_code = '';
    addForm.entity_code_principal = '';
    regionErrorAdd.value = '';
  } else {
    isGlobalSelectedEdit.value = false;
    selectedPrincipalAreaEdit.value = '';
    selectedSingleRegions.value = [];
    editForm.region_code = '';
    editForm.entity_code_principal = '';
    regionErrorEdit.value = '';
  }
}

// Computed disabled state untuk button simpan jika region scope belum terisi
const isAddRegionEmpty = computed(() => {
  if (addForm.role === 'SUPERADMIN') return false;
  if (addForm.role === 'ASM') return !addForm.entity_code_principal;
  if (addForm.role === 'RSM') return !addForm.region_code;
  return !isGlobalSelectedAdd.value && !selectedPrincipalAreaAdd.value && selectedSingleRegionsAdd.value.length === 0;
});

const isEditRegionEmpty = computed(() => {
  if (editForm.role === 'SUPERADMIN') return false;
  if (editForm.role === 'ASM') return !editForm.entity_code_principal;
  if (editForm.role === 'RSM') return !editForm.region_code;
  return !isGlobalSelectedEdit.value && !selectedPrincipalAreaEdit.value && selectedSingleRegions.value.length === 0;
});

// STATE MATRIKS HAK AKSES (Lengkap Sesuai Seluruh Menu Portal NOO+)
const defaultMatrixData = [
  {
    category: '🏠 HOME & DASHBOARD',
    categoryClass: 'bg-slate-100 font-bold text-slate-900',
    items: [
      { id: 'dashboard_view', name: 'Home (Executive Dashboard & Summary Statistik)', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
    ]
  },
  {
    category: '📬 NOO VERIFICATION',
    categoryClass: 'bg-emerald-50/60 font-bold text-emerald-900',
    items: [
      { id: 'inbox_view', name: 'Inbox Submisi NOO (Tabel & Preview Detail Toko)', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_approve', name: 'Approval Submisi NOO (Generate Kode Principal)', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_reject', name: 'Tolak / Reject Submisi Toko (dengan Alasan)', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_edit_info', name: 'Ubah Nama Outlet & Alamat Toko di Modal Detail', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_revise_ktp', name: 'Revisi Foto KTP (1x dengan Watermark Standar)', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_unlock_ktp', name: 'Buka Kunci (Unlock) Revisi KTP Toko', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_reset', name: 'Reset / Pembatalan Approval EDP & Status Reject', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_toggle_ro', name: 'Ubah Status Registered Outlet (RO) Toko', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'inbox_export', name: 'Export Data Approved & Rejected (.xlsx Excel)', edp: true, admin: true, asm: false, rsm: false, gm: false, super: true },
    ]
  },
  {
    category: '📊 MONITORING RO (FINALISASI)',
    categoryClass: 'bg-amber-50/70 font-bold text-amber-950',
    items: [
      { id: 'monitoring_ro_view', name: 'Menu Monitoring RO (Target vs Realisasi RO Salesman)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'monitoring_ro_upload', name: 'Upload & Download Format Target RO Salesman (.xlsx)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
    ]
  },
  {
    category: '📈 PROGRESS TRACKING NOO',
    categoryClass: 'bg-blue-50/60 font-bold text-blue-900',
    items: [
      { id: 'progress_view', name: 'Workflow Status Progress Submisi Toko', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'progress_reset_admin', name: 'Reset Inputan Admin Distributor (Kembali ke Draft SE)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'progress_reset_spv', name: 'Reset Keputusan SPV (Kembali ke Pushed to SPV)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
    ]
  },
  {
    category: '🏢 NOO MASTER DATA',
    categoryClass: 'bg-purple-50/60 font-bold text-purple-900',
    items: [
      { id: 'master_region_view', name: 'Master Region (Lihat / View Only)', edp: false, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_region_edit', name: 'Master Region (Kelola / Tambah / Edit / Hapus)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_entity_view', name: 'Master Entity (Lihat / View Only)', edp: false, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_entity_edit', name: 'Master Entity (Kelola / Tambah / Edit / Hapus)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_branch_view', name: 'Master Branch (Lihat / View Only)', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_branch_edit', name: 'Master Branch (Kelola / Tambah / Edit / Hapus)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_salesman_view', name: 'Master Salesman (Lihat / View Only)', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_salesman_edit', name: 'Master Salesman (Kelola / Tambah / Edit / Hapus)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_spv_view', name: 'Master SPV (Lihat / View Only)', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_spv_edit', name: 'Master SPV (Kelola / Tambah / Edit / Hapus)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_outlet_types_view', name: 'Master Outlet Types (Lihat / View Only)', edp: true, admin: true, asm: true, rsm: true, gm: true, super: true },
      { id: 'master_outlet_types_edit', name: 'Master Outlet Types (Kelola / Tambah / Edit / Hapus)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_counter_sequence_view', name: 'Counter Sequence (Lihat / View Only)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_counter_sequence_edit', name: 'Counter Sequence (Setting & Update Nomor Urut)', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
      { id: 'master_bulk_upload', name: 'Bulk Upload / Import Massal Master Data (CSV)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
    ]
  },
  {
    category: '⚙️ MANAJEMEN AKUN & AUDIT LOGS',
    categoryClass: 'bg-gray-100 font-bold text-gray-900',
    items: [
      { id: 'sys_users', name: 'Kelola Akun Pengguna Portal (User Management & Password)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'sys_role_matrix', name: 'Atur Matriks Hak Akses Peran Pengguna (Role Manager)', edp: false, admin: false, asm: false, rsm: false, gm: false, super: true },
      { id: 'sys_logs', name: 'Audit Log & Riwayat Aktivitas Seluruh Pengguna Sistem', edp: false, admin: true, asm: false, rsm: false, gm: false, super: true },
    ]
  }
];

function buildMatrixFromDb(dbList) {
  const clone = JSON.parse(JSON.stringify(defaultMatrixData));
  if (!dbList || dbList.length === 0) return clone;

  const roleKeyMap = {
    'EDP_REGION': 'edp',
    'ADMIN_PRINCIPAL': 'admin',
    'ASM': 'asm',
    'RSM': 'rsm',
    'GM': 'gm',
    'SUPERADMIN': 'super',
  };

  const lookup = {};
  for (const row of dbList) {
    const k = `${row.role}:${row.permission_key}`;
    lookup[k] = Boolean(row.is_allowed);
  }

  for (const cat of clone) {
    for (const item of cat.items) {
      for (const [fullRole, shortRole] of Object.entries(roleKeyMap)) {
        const key = `${fullRole}:${item.id}`;
        if (key in lookup) {
          item[shortRole] = lookup[key];
        }
      }
    }
  }
  return clone;
}

const permissionMatrix = ref(buildMatrixFromDb(props.dbPermissions));
const isEditingMatrix = ref(false);
const isSavingMatrix = ref(false);
const matrixSuccessBanner = ref('');
let matrixBackup = null;

watch(
  () => props.dbPermissions,
  (newVal) => {
    if (newVal && newVal.length > 0 && !isEditingMatrix.value) {
      permissionMatrix.value = buildMatrixFromDb(newVal);
    }
  },
  { deep: true }
);

function startEditMatrix() {
  matrixBackup = JSON.parse(JSON.stringify(permissionMatrix.value));
  isEditingMatrix.value = true;
  matrixSuccessBanner.value = '';
}

function cancelEditMatrix() {
  if (matrixBackup) {
    permissionMatrix.value = JSON.parse(JSON.stringify(matrixBackup));
  }
  isEditingMatrix.value = false;
}

function saveMatrix() {
  isSavingMatrix.value = true;
  router.post(
    route('edp.account_management.update_matrix'),
    { matrix: permissionMatrix.value },
    {
      preserveScroll: true,
      onSuccess: () => {
        isEditingMatrix.value = false;
        isSavingMatrix.value = false;
        matrixSuccessBanner.value = 'Matriks Hak Akses Peran Pengguna berhasil disimpan ke database!';
        localStorage.setItem('noo_permission_matrix_v3', JSON.stringify(permissionMatrix.value));
      },
      onError: (err) => {
        isSavingMatrix.value = false;
        alert('Gagal menyimpan matriks: ' + (err.error || 'Terjadi kesalahan sistem.'));
      },
    }
  );
}

function submitAddAccount() {
  if (
    addForm.role !== 'SUPERADMIN' &&
    addForm.role !== 'ASM' &&
    addForm.role !== 'RSM' &&
    selectedSingleRegionsAdd.value.length === 0 &&
    addForm.region_code !== ''
  ) {
    regionErrorAdd.value = 'Wilayah Operasional (Region Scope) wajib dipilih minimal 1 region.';
    return;
  }
  addForm.post(route('edp.account_management.store'), {
    onSuccess: () => {
      isAddModalOpen.value = false;
      addForm.reset();
      clearRegionSelection('add');
    },
  });
}

function openEditModal(acc) {
  editingAccount.value = acc;
  editForm.nama = acc.name || acc.nama || '';
  editForm.password = '';
  editForm.role = acc.role || 'EDP_REGION';
  editForm.region_code = acc.region_code || '';
  editForm.entity_code_principal = acc.entity_code_principal || '';
  editForm.is_active = Boolean(acc.is_active);

  // Auto populate selected single regions checkboxes & PA single select
  if (!acc.region_code) {
    isGlobalSelectedEdit.value = true;
    selectedPrincipalAreaEdit.value = '';
    selectedSingleRegions.value = [];
  } else {
    isGlobalSelectedEdit.value = false;
    const codes = acc.region_code.split(',').map(s => s.trim());
    selectedSingleRegions.value = codes;
    // Check if region_code is a PA code directly or matches subregions
    if (principalAreaSubRegionsMap[acc.region_code]) {
      selectedPrincipalAreaEdit.value = acc.region_code;
    } else {
      const matchedPA = Object.keys(principalAreaSubRegionsMap).find(pa => {
        const sub = principalAreaSubRegionsMap[pa];
        return sub.length === codes.length && sub.every(s => codes.includes(s));
      });
      selectedPrincipalAreaEdit.value = matchedPA || '';
    }
  }
}

function submitEditAccount() {
  if (!editingAccount.value) return;
  if (editForm.role !== 'SUPERADMIN' && editForm.role !== 'ASM' && editForm.role !== 'RSM' && selectedSingleRegions.value.length === 0 && editForm.region_code !== '') {
    regionErrorEdit.value = 'Wilayah Operasional (Region Scope) wajib dipilih minimal 1 region.';
    return;
  }
  editForm.put(route('edp.account_management.update', editingAccount.value.id), {
    onSuccess: () => {
      editingAccount.value = null;
      clearRegionSelection('edit');
    },
  });
}

function deleteAccount(acc) {
  if (confirm(`Yakin ingin menghapus akun ${acc.username}?`)) {
    router.delete(route('edp.account_management.destroy', acc.id));
  }
}

function formatRole(role) {
  if (!role) return '-';
  const roleMap = {
    'SUPERADMIN': 'Superadmin',
    'ADMIN_PRINCIPAL': 'Admin Principal',
    'EDP_REGION': 'EDP Region',
    'ASM': 'ASM (Area Sales Manager)',
    'RSM': 'RSM (Regional Sales Manager)',
    'GM': 'GM (General Manager)',
    'SPV_AREA': 'SPV Area',
    'ADMIN_DISTRIBUTOR': 'Admin Distributor',
  };
  return roleMap[role] || role.replace(/_/g, ' ');
}
</script>

<template>
  <EdpLayout>
    <Head title="Manajemen Akun & Role Manager - Portal Principal NOO+" />

    <div class="space-y-6">
      <!-- Header Page -->
      <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 bg-white p-3.5 sm:p-4 md:p-5 rounded-xl border border-[#E5E7EB] shadow-xs">
        <div>
          <h1 class="text-lg sm:text-xl md:text-[22px] font-bold text-[#111827] tracking-tight flex items-center gap-2">
            <span>Manajemen Akun & User Role Manager</span>
          </h1>
          <p class="text-[12.5px] md:text-[14px] leading-[1.5] text-[#6B7280] mt-0.5">
            Pengelolaan Akun Pengguna Portal Principal NOO+, Password, Peran Akses (Superadmin, Admin Principal, Operator Region) & Region Scope.
          </p>
        </div>

        <button
          @click="isAddModalOpen = true"
          class="px-3 py-1.5 text-[11.5px] font-semibold text-white bg-blue-600 hover:bg-blue-700 rounded-lg shadow-xs transition flex items-center gap-1.5 cursor-pointer shrink-0"
        >
          <span>+ Tambah Akun Baru</span>
        </button>
      </div>

      <!-- Navigation Tabs (Sesuai Referensi User Role Manager - ASW & INAFOODS Dual Brand) -->
      <div class="flex items-center gap-2 border-b border-gray-200 bg-white px-3 sm:px-4 pt-2 rounded-t-xl">
        <button
          @click="activeTab = 'all_users'"
          :class="[
            'px-3 sm:px-4 py-2 text-[12px] font-bold transition border-b-2 flex items-center gap-1.5 cursor-pointer',
            activeTab === 'all_users'
              ? 'border-[#542B85] text-[#542B85] bg-purple-50/70 rounded-t-lg'
              : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
          ]"
        >
          <span>Daftar Pengguna</span>
          <span class="px-1.5 py-0.5 text-[10px] rounded-full bg-purple-100 text-[#542B85] font-bold border border-purple-200">
            {{ accounts.total || accounts.data?.length || 0 }}
          </span>
        </button>

        <button
          @click="activeTab = 'role_manager'"
          :class="[
            'px-3 sm:px-4 py-2 text-[12px] font-bold transition border-b-2 flex items-center gap-1.5 cursor-pointer',
            activeTab === 'role_manager'
              ? 'border-[#D9232A] text-[#D9232A] bg-rose-50/70 rounded-t-lg'
              : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300'
          ]"
        >
          <span>Matriks Hak Akses (User Role Manager)</span>
        </button>
      </div>

      <!-- TAB 1: ALL USERS TABLE -->
      <div v-if="activeTab === 'all_users'" class="space-y-3 sm:space-y-4">
        <!-- Search Bar -->
        <div class="bg-white p-3 sm:p-3.5 rounded-xl border border-[#E5E7EB] flex items-center gap-2.5">
          <input
            type="text"
            v-model="search"
            @keyup.enter="handleSearch"
            placeholder="Cari Username, Nama Pengguna, Role, Region..."
            class="w-full max-w-md px-2.5 py-1.5 text-[12px] bg-white border border-[#D1D5DB] rounded-lg focus:ring-2 focus:ring-[#10B981]"
          />
          <button @click="handleSearch" class="px-3 py-1.5 text-[11.5px] font-semibold text-white bg-[#374151] rounded-lg hover:bg-gray-800 cursor-pointer">Cari</button>
        </div>

        <!-- Table Accounts -->
        <div class="bg-white rounded-xl border border-[#E5E7EB] shadow-xs overflow-hidden">
          <div class="overflow-x-auto">
            <table class="w-full text-left">
              <thead class="bg-[#F9FAFB] border-b border-[#E5E7EB] font-semibold text-[#475569] text-[11.5px] uppercase">
                <tr>
                  <th class="px-3 py-3">Username</th>
                  <th class="px-3 py-3">Nama Lengkap</th>
                  <th class="px-3 py-3">Peran Akses (Role)</th>
                  <th class="px-3 py-3">Region Scope / Area</th>
                  <th class="px-3 py-3">Status</th>
                  <th class="px-3 py-3 text-right">Aksi</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-[#E5E7EB] text-[12.5px] leading-[17px]">
                <tr v-for="acc in accounts.data" :key="acc.id" class="hover:bg-emerald-50/20 transition">
                  <td class="px-3 py-2.5 font-mono font-bold text-[#111827] text-[12px]">{{ acc.username || acc.region_code }}</td>
                  <td class="px-3 py-2.5 text-[#374151] font-bold text-[13px]">{{ acc.name || acc.nama || '-' }}</td>
                  <td class="px-3 py-2.5">
                    <span 
                      :class="[
                        'px-2 py-0.5 text-[10.5px] font-semibold rounded-full uppercase tracking-wider',
                        acc.role === 'SUPERADMIN' ? 'bg-purple-100 text-purple-800 border border-purple-300' :
                        acc.role === 'ADMIN_PRINCIPAL' ? 'bg-blue-100 text-blue-800 border border-blue-300' :
                        acc.role === 'GM' ? 'bg-rose-100 text-rose-800 border border-rose-300' :
                        acc.role === 'RSM' ? 'bg-indigo-100 text-indigo-800 border border-indigo-300' :
                        acc.role === 'ASM' ? 'bg-teal-100 text-teal-800 border border-teal-300' :
                        acc.role === 'SPV_AREA' ? 'bg-amber-100 text-amber-900 border border-amber-300' :
                        acc.role === 'ADMIN_DISTRIBUTOR' ? 'bg-emerald-100 text-emerald-900 border border-emerald-300' :
                        'bg-emerald-100 text-emerald-800 border border-emerald-300'
                      ]"
                    >
                      {{ formatRole(acc.role || 'EDP_REGION') }}
                    </span>
                  </td>
                  <td class="px-3 py-2.5 font-bold text-[#059669] text-[12px]">
                    <span v-if="acc.role === 'ASM' && acc.entity_code_principal" class="text-teal-700">
                      Entity: {{ acc.entity_code_principal }} <span v-if="acc.region_code" class="text-gray-400 font-normal">({{ acc.region_code }})</span>
                    </span>
                    <span v-else>
                      {{ acc.region_code || 'ALL REGIONS (GLOBAL)' }}
                    </span>
                  </td>
                  <td class="px-3 py-2.5">
                    <span v-if="acc.is_active" class="px-2 py-0.5 text-[10.5px] font-semibold text-emerald-700 bg-emerald-100 rounded-full border border-emerald-300">AKTIF</span>
                    <span v-else class="px-2 py-0.5 text-[10.5px] font-semibold text-red-700 bg-red-100 rounded-full border border-red-300">NON-AKTIF</span>
                  </td>
                  <td class="px-3 py-2.5 text-right space-x-2">
                    <button @click="openEditModal(acc)" class="px-2.5 py-1 text-[11px] font-semibold text-blue-600 hover:text-blue-800 bg-blue-50 rounded-lg border border-blue-200 cursor-pointer">Edit</button>
                    <button @click="deleteAccount(acc)" class="px-2.5 py-1 text-[11px] font-semibold text-red-600 hover:text-red-800 bg-red-50 rounded-lg border border-red-200 cursor-pointer">Hapus</button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <Pagination
            v-if="accounts?.links"
            :links="accounts.links"
            :from="accounts.from"
            :to="accounts.to"
            :total="accounts.total"
            :current-per-page="filters?.per_page !== undefined ? filters.per_page : accounts.per_page"
            @change-per-page="(val) => handleSearch({ per_page: val, page: 1 })"
          />
        </div>
      </div>

      <!-- TAB 2: USER ROLE MANAGER MATRIX TABLE (REFERENSI GAMBAR 2) -->
      <div v-if="activeTab === 'role_manager'" class="bg-white rounded-xl border border-[#E5E7EB] shadow-xs overflow-hidden">
        <!-- Header Card dengan Tombol Edit / Simpan Matriks -->
        <div class="p-4 bg-gray-50 border-b border-gray-200 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <div>
            <h3 class="text-sm font-bold text-gray-900 flex items-center gap-2">
              <span>Matriks Hak Akses Peran Pengguna (Permissions Matrix)</span>
            </h3>
            <p class="text-xs text-gray-500 mt-0.5">Penetapan dan otorisasi menu portal untuk masing-masing peran (Role Manager)</p>
          </div>

          <div class="flex items-center gap-2 shrink-0">
            <div class="text-xs font-semibold px-3 py-1.5 bg-emerald-100 text-emerald-800 rounded-lg border border-emerald-300 flex items-center gap-1.5">
              <span>Superadmin Control</span>
            </div>

            <!-- Tombol Edit / Simpan / Batal -->
            <button
              v-if="!isEditingMatrix"
              @click="startEditMatrix"
              class="px-3.5 py-1.5 text-xs font-bold text-white bg-blue-600 hover:bg-blue-700 rounded-lg shadow-xs transition flex items-center gap-1.5 cursor-pointer"
            >
              <span>✏️ Edit Matriks</span>
            </button>
            <template v-else>
              <button
                @click="cancelEditMatrix"
                class="px-3.5 py-1.5 text-xs font-bold text-gray-700 bg-gray-200 hover:bg-gray-300 rounded-lg transition cursor-pointer"
              >
                Batal
              </button>
              <button
                @click="saveMatrix"
                class="px-4 py-1.5 text-xs font-bold text-white bg-[#059669] hover:bg-[#047857] rounded-lg shadow-xs transition flex items-center gap-1.5 cursor-pointer"
              >
                <span>💾 Simpan Matriks</span>
              </button>
            </template>
          </div>
        </div>

        <!-- Banner Notifikasi Sukses Simpan Matriks -->
        <div v-if="matrixSuccessBanner" class="p-3 bg.emerald-100 border-b border-emerald-300 text-emerald-800 text-xs font-bold flex items-center justify-between px-5">
          <div class="flex items-center gap-2">
            <span>✔</span>
            <span>{{ matrixSuccessBanner }}</span>
          </div>
          <button @click="matrixSuccessBanner = ''" class="font-bold hover:text-emerald-950 text-sm cursor-pointer">✕</button>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs border-collapse">
            <thead class="bg-gray-100 border-b border-gray-200 text-gray-700 font-bold uppercase">
              <tr>
                <th class="px-5 py-3 w-2/5">Menu & Fitur Portal</th>
                <th class="px-3 py-3 text-center">Operator Verifikator<br/><span class="text-[10px] text-emerald-700 font-normal">(EDP Region)</span></th>
                <th class="px-3 py-3 text-center">Admin Principal<br/><span class="text-[10px] text-blue-700 font-normal">(Master Data)</span></th>
                <th class="px-3 py-3 text-center">ASM<br/><span class="text-[10px] text-teal-700 font-normal">(Area Manager)</span></th>
                <th class="px-3 py-3 text-center">RSM<br/><span class="text-[10px] text-indigo-700 font-normal">(Regional Manager)</span></th>
                <th class="px-3 py-3 text-center">GM<br/><span class="text-[10px] text-rose-700 font-normal">(General Manager)</span></th>
                <th class="px-3 py-3 text-center">Superadmin<br/><span class="text-[10px] text-purple-700 font-normal">(Full Access)</span></th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
              <template v-for="cat in permissionMatrix" :key="cat.category">
                <tr :class="[cat.categoryClass, 'font-bold']">
                  <td colspan="7" class="px-5 py-2 uppercase tracking-wider text-[11px]">{{ cat.category }}</td>
                </tr>
                <tr v-for="item in cat.items" :key="item.id" class="hover:bg-gray-50/80 transition">
                  <td class="px-5 py-2.5 pl-8 text-gray-800 font-medium">{{ item.name }}</td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.edp"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-emerald-600 rounded focus:ring-emerald-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.admin"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-blue-600 rounded focus:ring-blue-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.asm"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-teal-600 rounded focus:ring-teal-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.rsm"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-indigo-600 rounded focus:ring-indigo-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.gm"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-rose-600 rounded focus:ring-rose-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                  <td class="text-center py-2.5">
                    <input
                      type="checkbox"
                      v-model="item.super"
                      :disabled="!isEditingMatrix"
                      class="w-4 h-4 text-purple-600 rounded focus:ring-purple-500 disabled:opacity-70 disabled:cursor-not-allowed cursor-pointer"
                    />
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </div>

      <!-- MODAL BUAT AKUN BARU -->
      <Teleport to="body">
        <div v-if="isAddModalOpen" class="fixed inset-0 min-h-screen min-w-full w-full h-full z-[99999] bg-black/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
          <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl relative my-auto overflow-hidden border border-gray-200">
            <!-- Header Modal -->
            <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between bg-white shrink-0">
              <h3 class="text-base font-bold text-[#111827] flex items-center gap-2">
                <span>➕ Buat Akun Pengguna Baru</span>
              </h3>
              <button @click="isAddModalOpen = false" class="w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 text-gray-400 hover:text-gray-700 hover:bg-gray-200 font-bold transition cursor-pointer">✕</button>
            </div>

            <!-- Body Modal -->
            <form @submit.prevent="submitAddAccount" class="flex-1 overflow-y-auto p-6 space-y-4 bg-white">
              <!-- Field Textfields -->
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">USERNAME</label>
                <input type="text" v-model="addForm.username" placeholder="Contoh: edp.aswsum1" class="w-full px-3.5 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-emerald-500" required />
              </div>

              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">NAMA LENGKAP PENGGUNA</label>
                <input type="text" v-model="addForm.nama" placeholder="Contoh: Budi Santoso" class="w-full px-3.5 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-emerald-500" required />
              </div>

              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">PASSWORD</label>
                <input type="password" v-model="addForm.password" class="w-full px-3.5 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-emerald-500" required />
              </div>

              <!-- PERAN AKSES (ROLE) RADIO BUTTONS -->
              <div class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-gray-700 mb-2">PERAN AKSES (ROLE)</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 border border-gray-200 p-3 rounded-xl bg-gray-50/60">
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="EDP_REGION" class="w-4 h-4 text-emerald-600 focus:ring-emerald-500" />
                    <span>Operator (EDP Region)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="ADMIN_PRINCIPAL" class="w-4 h-4 text-blue-600 focus:ring-blue-500" />
                    <span>Admin Principal</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="ASM" class="w-4 h-4 text-teal-600 focus:ring-teal-500" />
                    <span>ASM (Area Sales Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="RSM" class="w-4 h-4 text-indigo-600 focus:ring-indigo-500" />
                    <span>RSM (Regional Sales Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="GM" class="w-4 h-4 text-rose-600 focus:ring-rose-500" />
                    <span>GM (General Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="addForm.role" value="SUPERADMIN" class="w-4 h-4 text-purple-600 focus:ring-purple-500" />
                    <span>Superadmin (Full Access)</span>
                  </label>
                </div>
              </div>

              <!-- WILAYAH SCOPE KHUSUS ASM: 1 ENTITY -->
              <div v-if="addForm.role === 'ASM'" class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-teal-800 mb-1.5">
                  CAKUPAN ENTITY ASM (1 ENTITY) <span class="text-rose-500">*</span>
                </label>
                <div class="p-3 bg-teal-50/60 border border-teal-200 rounded-xl space-y-2">
                  <p class="text-[11px] text-teal-700">Pilih 1 Entity binaan untuk ASM. Semua cabang distributor di bawah entity ini otomatis terlingkup.</p>
                  <select 
                    v-model="addForm.entity_code_principal" 
                    class="w-full px-3.5 py-2 text-xs bg-white border border-teal-300 rounded-xl focus:ring-2 focus:ring-teal-500 font-medium"
                    required
                  >
                    <option value="" disabled>-- Pilih Entity Principal ASM --</option>
                    <option v-for="ent in entities" :key="ent.entity_code_principal" :value="ent.entity_code_principal">
                      {{ ent.entity_code_principal }} - {{ ent.entity_name_principal }} ({{ ent.region_code }})
                    </option>
                  </select>
                </div>
              </div>

              <!-- WILAYAH SCOPE KHUSUS RSM: 1 REGION -->
              <div v-else-if="addForm.role === 'RSM'" class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-indigo-800 mb-1.5">
                  CAKUPAN REGION RSM (1 REGION) <span class="text-rose-500">*</span>
                </label>
                <div class="p-3 bg-indigo-50/60 border border-indigo-200 rounded-xl space-y-2">
                  <p class="text-[11px] text-indigo-700">Pilih 1 Region operasional untuk RSM. Semua entity dan cabang distributor di region ini otomatis terlingkup.</p>
                  <select 
                    v-model="addForm.region_code" 
                    class="w-full px-3.5 py-2 text-xs bg-white border border-indigo-300 rounded-xl focus:ring-2 focus:ring-indigo-500 font-medium"
                    required
                  >
                    <option value="" disabled>-- Pilih Region RSM --</option>
                    <option v-for="r in regions" :key="r.region_code || r" :value="r.region_code || r">
                      {{ r.region_code ? `${r.region_code} - ${r.region_name}` : r }}
                    </option>
                  </select>
                </div>
              </div>

              <!-- REGION SCOPE STANDAR (EDP REGION / ADMIN PRINCIPAL) -->
              <div v-else-if="addForm.role !== 'SUPERADMIN'" class="pt-2">
                <div class="flex items-center justify-between mb-1.5">
                  <label class="block text-xs font-bold uppercase tracking-wider text-gray-700">REGION SCOPE / WILAYAH OPERASIONAL <span class="text-rose-500">*</span></label>
                  <button type="button" v-if="isGlobalSelectedAdd || selectedPrincipalAreaAdd || selectedSingleRegionsAdd.length > 0" @click="clearRegionSelection('add')" class="text-[11px] font-bold text-rose-600 hover:text-rose-800 underline cursor-pointer">Unselect / Reset Pilihan</button>
                </div>
                <div class="max-h-60 overflow-y-auto space-y-3 p-3.5 border border-gray-200 rounded-xl bg-gray-50/70">
                  
                  <!-- SECTION 1: GLOBAL / ALL REGIONS -->
                  <div class="p-2.5 bg-white rounded-lg border border-gray-200 shadow-2xs">
                    <div class="text-[10px] font-black text-gray-500 uppercase tracking-wider mb-1">SECTION 1: GLOBAL</div>
                    <label class="flex items-center gap-2.5 text-xs font-bold text-gray-900 cursor-pointer">
                      <input 
                        type="checkbox" 
                        :checked="isGlobalSelectedAdd" 
                        @change="toggleGlobalRegions('add')" 
                        class="w-4 h-4 text-purple-600 focus:ring-purple-500 rounded-xs" 
                      />
                      <span>Semua Region (Global Scope / Superadmin)</span>
                    </label>
                  </div>

                  <!-- SECTION 2: PRINCIPAL AREA (SINGLE SELECT RADIO) -->
                  <div v-if="principalAreas && principalAreas.length > 0" class="p-2.5 bg-white rounded-lg border border-blue-100 shadow-2xs">
                    <div class="text-[10px] font-black text-blue-800 uppercase tracking-wider mb-1.5">SECTION 2: PRINCIPAL AREA (HANYA BISA PILIH 1 AREA)</div>
                    <div class="space-y-1.5">
                      <label v-for="pa in principalAreas" :key="pa.region_code" class="flex items-center gap-2.5 text-xs text-gray-800 font-bold cursor-pointer hover:bg-blue-50/50 p-1 rounded-md transition">
                        <input 
                          type="radio" 
                          name="pa_add_option"
                          :value="pa.region_code"
                          :checked="selectedPrincipalAreaAdd === pa.region_code" 
                          @change="selectPrincipalArea(pa.region_code, 'add')" 
                          class="w-4 h-4 text-blue-600 focus:ring-blue-500" 
                        />
                        <span>Principal Area {{ pa.region_name }}</span>
                      </label>
                    </div>
                  </div>

                  <!-- SECTION 3: SPESIFIK SINGLE REGION (MULTIPLE SELECT) -->
                  <div class="p-2.5 bg-white rounded-lg border border-emerald-100 shadow-2xs">
                    <div class="text-[10px] font-black text-emerald-800 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                      <span>SECTION 3: SPESIFIK SINGLE REGION (BISA PILIH LEBIH DARI SATU)</span>
                      <span v-if="selectedSingleRegionsAdd.length > 0" class="text-[10px] text-emerald-700 font-extrabold bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200">({{ selectedSingleRegionsAdd.length }} Terpilih)</span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                      <label v-for="r in regions" :key="r.region_code || r" class="flex items-center gap-2 text-xs text-gray-800 font-semibold cursor-pointer hover:bg-emerald-50/50 p-1 rounded-md transition">
                        <input 
                          type="checkbox" 
                          :value="r.region_code || r" 
                          v-model="selectedSingleRegionsAdd"
                          @change="onSingleRegionToggle('add')"
                          class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 rounded-xs" 
                        />
                        <span class="truncate">{{ r.region_code ? `${r.region_code} - ${r.region_name}` : r }}</span>
                      </label>
                    </div>
                  </div>

                </div>
                <p v-if="regionErrorAdd" class="text-[11px] font-bold text-rose-600 mt-1">{{ regionErrorAdd }}</p>
              </div>

              <!-- Footer Buttons -->
              <div class="flex justify-end gap-2 pt-3 border-t border-gray-200">
                <button type="button" @click="isAddModalOpen = false" class="px-4 py-2 text-xs font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-xl transition cursor-pointer">Batal</button>
                <button 
                  type="submit" 
                  :disabled="addForm.processing || isAddRegionEmpty" 
                  class="px-5 py-2 text-xs font-bold text-white bg-[#059669] hover:bg-[#047857] disabled:bg-gray-300 disabled:cursor-not-allowed rounded-xl shadow-xs transition cursor-pointer"
                >
                  Simpan Akun
                </button>
              </div>
            </form>
          </div>
        </div>
      </Teleport>

      <!-- MODAL EDIT AKUN -->
      <Teleport to="body">
        <div v-if="editingAccount" class="fixed inset-0 min-h-screen min-w-full w-full h-full z-[99999] bg-black/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
          <div class="bg-white rounded-2xl max-w-lg w-full max-h-[90vh] flex flex-col shadow-2xl relative my-auto overflow-hidden border border-gray-200">
            <!-- Header Modal -->
            <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between bg-white shrink-0">
              <h3 class="text-base font-bold text-[#111827] flex items-center gap-2">
                <span>Edit Akun <span class="font-mono text-emerald-700">{{ editingAccount.username }}</span></span>
              </h3>
              <button @click="editingAccount = null" class="w-8 h-8 flex items-center justify-center rounded-full bg-gray-100 text-gray-400 hover:text-gray-700 hover:bg-gray-200 font-bold transition cursor-pointer">✕</button>
            </div>

            <!-- Body Modal -->
            <form @submit.prevent="submitEditAccount" class="flex-1 overflow-y-auto p-6 space-y-4 bg-white">
              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">NAMA LENGKAP PENGGUNA</label>
                <input type="text" v-model="editForm.nama" class="w-full px-3.5 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-emerald-500" required />
              </div>

              <div>
                <label class="block text-xs font-bold text-gray-700 uppercase tracking-wider mb-1">PASSWORD BARU (Kosongkan jika tidak diubah)</label>
                <input type="password" v-model="editForm.password" placeholder="Password Baru..." class="w-full px-3.5 py-2 text-xs border border-gray-300 rounded-xl focus:ring-2 focus:ring-emerald-500" />
              </div>

              <!-- PERAN AKSES (ROLE) RADIO BUTTONS -->
              <div class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-gray-700 mb-2">PERAN AKSES (ROLE)</label>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 border border-gray-200 p-3 rounded-xl bg-gray-50/60">
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="EDP_REGION" class="w-4 h-4 text-emerald-600 focus:ring-emerald-500" />
                    <span>Operator (EDP Region)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="ADMIN_PRINCIPAL" class="w-4 h-4 text-blue-600 focus:ring-blue-500" />
                    <span>Admin Principal</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="ASM" class="w-4 h-4 text-teal-600 focus:ring-teal-500" />
                    <span>ASM (Area Sales Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="RSM" class="w-4 h-4 text-indigo-600 focus:ring-indigo-500" />
                    <span>RSM (Regional Sales Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="GM" class="w-4 h-4 text-rose-600 focus:ring-rose-500" />
                    <span>GM (General Manager)</span>
                  </label>
                  <label class="flex items-center gap-2.5 text-xs text-gray-800 font-semibold cursor-pointer">
                    <input type="radio" v-model="editForm.role" value="SUPERADMIN" class="w-4 h-4 text-purple-600 focus:ring-purple-500" />
                    <span>Superadmin (Full Access)</span>
                  </label>
                </div>
              </div>

              <!-- WILAYAH SCOPE KHUSUS ASM: 1 ENTITY -->
              <div v-if="editForm.role === 'ASM'" class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-teal-800 mb-1.5">
                  CAKUPAN ENTITY ASM (1 ENTITY) <span class="text-rose-500">*</span>
                </label>
                <div class="p-3 bg-teal-50/60 border border-teal-200 rounded-xl space-y-2">
                  <p class="text-[11px] text-teal-700">Pilih 1 Entity binaan untuk ASM. Semua cabang distributor di bawah entity ini otomatis terlingkup.</p>
                  <select 
                    v-model="editForm.entity_code_principal" 
                    class="w-full px-3.5 py-2 text-xs bg-white border border-teal-300 rounded-xl focus:ring-2 focus:ring-teal-500 font-medium"
                    required
                  >
                    <option value="" disabled>-- Pilih Entity Principal ASM --</option>
                    <option v-for="ent in entities" :key="ent.entity_code_principal" :value="ent.entity_code_principal">
                      {{ ent.entity_code_principal }} - {{ ent.entity_name_principal }} ({{ ent.region_code }})
                    </option>
                  </select>
                </div>
              </div>

              <!-- WILAYAH SCOPE KHUSUS RSM: 1 REGION -->
              <div v-else-if="editForm.role === 'RSM'" class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-indigo-800 mb-1.5">
                  CAKUPAN REGION RSM (1 REGION) <span class="text-rose-500">*</span>
                </label>
                <div class="p-3 bg-indigo-50/60 border border-indigo-200 rounded-xl space-y-2">
                  <p class="text-[11px] text-indigo-700">Pilih 1 Region operasional untuk RSM. Semua entity dan cabang distributor di region ini otomatis terlingkup.</p>
                  <select 
                    v-model="editForm.region_code" 
                    class="w-full px-3.5 py-2 text-xs bg-white border border-indigo-300 rounded-xl focus:ring-2 focus:ring-indigo-500 font-medium"
                    required
                  >
                    <option value="" disabled>-- Pilih Region RSM --</option>
                    <option v-for="r in regions" :key="r.region_code || r" :value="r.region_code || r">
                      {{ r.region_code ? `${r.region_code} - ${r.region_name}` : r }}
                    </option>
                  </select>
                </div>
              </div>

              <!-- REGION SCOPE STANDAR (EDP REGION / ADMIN PRINCIPAL) -->
              <div v-else-if="editForm.role !== 'SUPERADMIN'" class="pt-2">
                <div class="flex items-center justify-between mb-1.5">
                  <label class="block text-xs font-bold uppercase tracking-wider text-gray-700">REGION SCOPE / WILAYAH OPERASIONAL <span class="text-rose-500">*</span></label>
                  <button type="button" v-if="isGlobalSelectedEdit || selectedPrincipalAreaEdit || selectedSingleRegions.length > 0" @click="clearRegionSelection('edit')" class="text-[11px] font-bold text-rose-600 hover:text-rose-800 underline cursor-pointer">Unselect / Reset Pilihan</button>
                </div>
                <div class="max-h-60 overflow-y-auto space-y-3 p-3.5 border border-gray-200 rounded-xl bg-gray-50/70">
                  
                  <!-- SECTION 1: GLOBAL / ALL REGIONS -->
                  <div class="p-2.5 bg-white rounded-lg border border-gray-200 shadow-2xs">
                    <div class="text-[10px] font-black text-gray-500 uppercase tracking-wider mb-1">SECTION 1: GLOBAL</div>
                    <label class="flex items-center gap-2.5 text-xs font-bold text-gray-900 cursor-pointer">
                      <input 
                        type="checkbox" 
                        :checked="isGlobalSelectedEdit" 
                        @change="toggleGlobalRegions('edit')" 
                        class="w-4 h-4 text-purple-600 focus:ring-purple-500 rounded-xs" 
                      />
                      <span>Semua Region (Global Scope / Superadmin)</span>
                    </label>
                  </div>

                  <!-- SECTION 2: PRINCIPAL AREA (SINGLE SELECT RADIO) -->
                  <div v-if="principalAreas && principalAreas.length > 0" class="p-2.5 bg-white rounded-lg border border-blue-100 shadow-2xs">
                    <div class="text-[10px] font-black text-blue-800 uppercase tracking-wider mb-1.5">SECTION 2: PRINCIPAL AREA (HANYA BISA PILIH 1 AREA)</div>
                    <div class="space-y-1.5">
                      <label v-for="pa in principalAreas" :key="pa.region_code" class="flex items-center gap-2.5 text-xs text-gray-800 font-bold cursor-pointer hover:bg-blue-50/50 p-1 rounded-md transition">
                        <input 
                          type="radio" 
                          name="pa_edit_option"
                          :value="pa.region_code"
                          :checked="selectedPrincipalAreaEdit === pa.region_code" 
                          @change="selectPrincipalArea(pa.region_code, 'edit')" 
                          class="w-4 h-4 text-blue-600 focus:ring-blue-500" 
                        />
                        <span>Principal Area {{ pa.region_name }}</span>
                      </label>
                    </div>
                  </div>

                  <!-- SECTION 3: SPESIFIK SINGLE REGION (MULTIPLE SELECT) -->
                  <div class="p-2.5 bg-white rounded-lg border border-emerald-100 shadow-2xs">
                    <div class="text-[10px] font-black text-emerald-800 uppercase tracking-wider mb-1.5 flex items-center justify-between">
                      <span>SECTION 3: SPESIFIK SINGLE REGION (BISA PILIH LEBIH DARI SATU)</span>
                      <span v-if="selectedSingleRegions.length > 0" class="text-[10px] text-emerald-700 font-extrabold bg-emerald-50 px-2 py-0.5 rounded-full border border-emerald-200">({{ selectedSingleRegions.length }} Terpilih)</span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-1.5">
                      <label v-for="r in regions" :key="r.region_code || r" class="flex items-center gap-2 text-xs text-gray-800 font-semibold cursor-pointer hover:bg-emerald-50/50 p-1 rounded-md transition">
                        <input 
                          type="checkbox" 
                          :value="r.region_code || r" 
                          v-model="selectedSingleRegions"
                          @change="onSingleRegionToggle('edit')"
                          class="w-4 h-4 text-emerald-600 focus:ring-emerald-500 rounded-xs" 
                        />
                        <span class="truncate">{{ r.region_code ? `${r.region_code} - ${r.region_name}` : r }}</span>
                      </label>
                    </div>
                  </div>

                </div>
                <p v-if="regionErrorEdit" class="text-[11px] font-bold text-rose-600 mt-1">{{ regionErrorEdit }}</p>
              </div>

              <!-- STATUS AKUN RADIO BUTTONS -->
              <div class="pt-2">
                <label class="block text-xs font-bold uppercase tracking-wider text-gray-700 mb-2">STATUS AKUN</label>
                <div class="flex items-center gap-6 border border-gray-200 p-3 rounded-xl bg-gray-50/60">
                  <label class="flex items-center gap-2 text-xs font-bold text-emerald-800 cursor-pointer">
                    <input type="radio" v-model="editForm.is_active" :value="true" class="w-4 h-4 text-emerald-600 focus:ring-emerald-500" />
                    <span>AKTIF</span>
                  </label>
                  <label class="flex items-center gap-2 text-xs font-bold text-rose-800 cursor-pointer">
                    <input type="radio" v-model="editForm.is_active" :value="false" class="w-4 h-4 text-rose-600 focus:ring-rose-500" />
                    <span>NON-AKTIF</span>
                  </label>
                </div>
              </div>

              <!-- Footer Buttons -->
              <div class="flex justify-end gap-2 pt-3 border-t border-gray-200">
                <button type="button" @click="editingAccount = null" class="px-4 py-2 text-xs font-bold text-gray-600 bg-gray-100 hover:bg-gray-200 rounded-xl transition cursor-pointer">Batal</button>
                <button 
                  type="submit" 
                  :disabled="editForm.processing || isEditRegionEmpty" 
                  class="px-5 py-2 text-xs font-bold text-white bg-[#059669] hover:bg-[#047857] disabled:bg-gray-300 disabled:cursor-not-allowed rounded-xl shadow-xs transition cursor-pointer"
                >
                  Update Akun
                </button>
              </div>
            </form>
          </div>
        </div>
      </Teleport>

    </div>
  </EdpLayout>
</template>
