<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Menu entry for the combined cPanel + Linode overview page. Roles: admin only (same as Linode itself). */
return new class extends Migration
{
    private array $perm = [
        'name' => 'menu.infrastructure', 'label' => 'All Infrastructure Menu', 'category' => 'menu', 'group_name' => 'Linode',
    ];

    public function up(): void
    {
        $adminRoleIds = DB::table('roles')->where('name', 'admin')->pluck('id');
        $existing = DB::table('permissions')->where('name', $this->perm['name'])->first();
        if ($existing) {
            DB::table('permissions')->where('name', $this->perm['name'])->update($this->perm);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid();
            DB::table('permissions')->insert(array_merge(['id' => $id], $this->perm));
        }
        foreach ($adminRoleIds as $roleId) {
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $id]);
        }
        foreach (DB::table('tenants')->pluck('id') as $tid) {
            DB::table('tenant_permissions')->insertOrIgnore(['tenant_id' => $tid, 'permission_id' => $id]);
        }
        foreach (DB::table('subscription_plans')->pluck('id') as $pid) {
            DB::table('subscription_plan_permissions')->insertOrIgnore(['subscription_plan_id' => $pid, 'permission_id' => $id]);
        }
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('name', $this->perm['name'])->value('id');
        if ($id) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
            DB::table('tenant_permissions')->where('permission_id', $id)->delete();
            DB::table('subscription_plan_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
