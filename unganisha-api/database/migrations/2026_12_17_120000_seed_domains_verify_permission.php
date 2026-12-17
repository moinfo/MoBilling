<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Verify Domains" permission — lets a staff member mark a domain (and its
 * hosting) as manually reviewed/confirmed correct, so an audit pass isn't
 * repeated from scratch every time. Same convention as domains.delete:
 * allowlisted for every tenant, granted only to the admin role by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        $perm = Permission::firstOrCreate(
            ['name' => 'domains.verify'],
            ['label' => 'Verify Domains', 'category' => 'crud', 'group_name' => 'Domains'],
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
        Permission::where('name', 'domains.verify')->delete();
    }
};
