<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * domains.delete and domains.verify were seeded into role_permissions and
 * tenant_permissions but never into subscription_plan_permissions — the
 * third layer of the permission system. A tenant on an active paid plan
 * (e.g. Moinfotech's own Enterprise plan) has its role permissions
 * intersected with the plan's own permission ceiling
 * (User::planPermissionCeiling()), so a permission missing from every
 * plan silently never shows for ANY paid tenant regardless of role.
 * Confirmed live: Mohamed Amiry (admin, Enterprise plan) had both in his
 * role's 326 permissions but neither in the final 324 after the plan
 * ceiling intersected them out.
 */
return new class extends Migration
{
    public function up(): void
    {
        $permIds = Permission::whereIn('name', ['domains.delete', 'domains.verify'])->pluck('id');
        $planIds = DB::table('subscription_plans')->pluck('id');

        $rows = [];
        foreach ($planIds as $planId) {
            foreach ($permIds as $permId) {
                $rows[] = ['subscription_plan_id' => $planId, 'permission_id' => $permId];
            }
        }
        if ($rows) {
            DB::table('subscription_plan_permissions')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        $permIds = Permission::whereIn('name', ['domains.delete', 'domains.verify'])->pluck('id');
        DB::table('subscription_plan_permissions')->whereIn('permission_id', $permIds)->delete();
    }
};
