<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The earlier seed_site_health_permissions migration only granted
 * site_health.* to the 'admin' role — it missed the other two layers
 * (tenant_permissions, subscription_plan_permissions) that
 * User::getPermissionNames() also intersects against, so every tenant on a
 * paid plan silently had the menu/page disappear despite their admin role
 * having it. Confirmed live: our own tenant is on the Enterprise plan,
 * which had none of these three permissions.
 */
return new class extends Migration
{
    private array $permissionNames = ['menu.site_health', 'site_health.read', 'site_health.manage'];

    public function up(): void
    {
        $ids = DB::table('permissions')->whereIn('name', $this->permissionNames)->pluck('id');

        foreach ($ids as $id) {
            foreach (DB::table('tenants')->pluck('id') as $tenantId) {
                DB::table('tenant_permissions')->insertOrIgnore(['tenant_id' => $tenantId, 'permission_id' => $id]);
            }
            foreach (DB::table('subscription_plans')->pluck('id') as $planId) {
                DB::table('subscription_plan_permissions')->insertOrIgnore(['subscription_plan_id' => $planId, 'permission_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', $this->permissionNames)->pluck('id');
        DB::table('tenant_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('subscription_plan_permissions')->whereIn('permission_id', $ids)->delete();
    }
};
