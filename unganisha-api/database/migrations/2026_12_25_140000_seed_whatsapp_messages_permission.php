<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Permission::firstOrCreate(['name' => 'whatsapp_contacts.messages'], [
            'name'       => 'whatsapp_contacts.messages',
            'label'      => 'View WhatsApp Messages',
            'category'   => 'crud',
            'group_name' => 'WhatsApp',
        ]);

        $permId = Permission::where('name', 'whatsapp_contacts.messages')->value('id');

        // Grant to every tenant's admin role.
        foreach (Role::where('name', 'admin')->get() as $admin) {
            DB::table('role_permissions')->insertOrIgnore([
                'role_id'       => $admin->id,
                'permission_id' => $permId,
            ]);
        }

        // Keep the same subscription-plan ceiling as whatsapp_contacts.read,
        // so paying tenants that already see Contacts also see Messages.
        $readPermId = Permission::where('name', 'whatsapp_contacts.read')->value('id');
        if ($readPermId) {
            $planIds = DB::table('subscription_plan_permissions')->where('permission_id', $readPermId)->pluck('subscription_plan_id');
            foreach ($planIds as $planId) {
                DB::table('subscription_plan_permissions')->insertOrIgnore([
                    'subscription_plan_id' => $planId,
                    'permission_id'        => $permId,
                ]);
            }
        }
    }

    public function down(): void
    {
        Permission::where('name', 'whatsapp_contacts.messages')->delete();
    }
};
