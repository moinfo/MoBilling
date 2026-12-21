<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private array $permissions = [
        ['name' => 'menu.site_health',   'label' => 'Site Health Menu',               'category' => 'menu', 'group_name' => 'Site Health'],
        ['name' => 'site_health.read',   'label' => 'View Site Health & Reviews',     'category' => 'crud', 'group_name' => 'Site Health'],
        ['name' => 'site_health.manage', 'label' => 'Act on Site Health & Reviews',   'category' => 'crud', 'group_name' => 'Site Health'],
    ];

    public function up(): void
    {
        foreach ($this->permissions as $data) {
            Permission::firstOrCreate(['name' => $data['name']], $data);
        }

        $ids = Permission::whereIn('name', array_column($this->permissions, 'name'))->pluck('id');
        foreach (Role::withoutGlobalScopes()->where('name', 'admin')->get() as $admin) {
            foreach ($ids as $permId) {
                DB::table('role_permissions')->insertOrIgnore([
                    'role_id'       => $admin->id,
                    'permission_id' => $permId,
                ]);
            }
        }
    }

    public function down(): void
    {
        Permission::whereIn('name', array_column($this->permissions, 'name'))->delete();
    }
};
