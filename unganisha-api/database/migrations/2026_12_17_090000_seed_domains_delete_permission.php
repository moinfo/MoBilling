<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Delete Domains" permission — lets a staff member remove an expired
 * domain (and any tracked hosting/email plan) from our own records.
 * Destructive-ish even though it's bookkeeping-only (no registry/server
 * call), so — same convention as expenses.approve — allowlisted for every
 * tenant but granted only to the admin role by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        $perm = Permission::firstOrCreate(
            ['name' => 'domains.delete'],
            ['label' => 'Delete Domains', 'category' => 'crud', 'group_name' => 'Domains'],
        );

        $tenantRows = DB::table('tenants')->pluck('id')
            ->map(fn ($tid) => ['tenant_id' => $tid, 'permission_id' => $perm->id])->all();
        if ($tenantRows) {
            DB::table('tenant_permissions')->insertOrIgnore($tenantRows);
        }

        $adminRoleIds = Role::withoutGlobalScopes()->where('name', 'admin')->pluck('id');
        $roleRows = $adminRoleIds->map(fn ($rid) => ['role_id' => $rid, 'permission_id' => $perm->id])->all();
        if ($roleRows) {
            DB::table('role_permissions')->insertOrIgnore($roleRows);
        }
    }

    public function down(): void
    {
        Permission::where('name', 'domains.delete')->delete();
    }
};
