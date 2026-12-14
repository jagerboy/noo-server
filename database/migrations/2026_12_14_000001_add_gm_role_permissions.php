<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('role_permissions')) {
            return;
        }

        $defaultGmPermissions = [
            'dashboard_view' => true,
            'inbox_view' => false,
            'inbox_approve' => false,
            'inbox_reject' => false,
            'inbox_edit_info' => false,
            'inbox_revise_ktp' => false,
            'inbox_unlock_ktp' => false,
            'inbox_reset' => false,
            'inbox_toggle_ro' => false,
            'inbox_export' => false,
            'monitoring_ro_view' => false,
            'monitoring_ro_upload' => false,
            'progress_view' => true,
            'progress_reset_admin' => false,
            'progress_reset_spv' => false,
            'master_region_view' => true,
            'master_region_edit' => false,
            'master_entity_view' => true,
            'master_entity_edit' => false,
            'master_branch_view' => true,
            'master_branch_edit' => false,
            'master_salesman_view' => true,
            'master_salesman_edit' => false,
            'master_spv_view' => true,
            'master_spv_edit' => false,
            'master_outlet_types_view' => true,
            'master_outlet_types_edit' => false,
            'master_counter_sequence_view' => false,
            'master_counter_sequence_edit' => false,
            'master_bulk_upload' => false,
            'sys_users' => false,
            'sys_role_matrix' => false,
            'sys_logs' => false,
        ];

        $now = now();
        foreach ($defaultGmPermissions as $permKey => $allowed) {
            DB::table('role_permissions')->updateOrInsert(
                [
                    'role' => 'GM',
                    'permission_key' => $permKey,
                ],
                [
                    'is_allowed' => $allowed,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('role_permissions')) {
            DB::table('role_permissions')->where('role', 'GM')->delete();
        }
    }
};

