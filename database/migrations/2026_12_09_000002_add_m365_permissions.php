<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Microsoft 365 licensing permissions. Idempotent.
 *  - m365.view: customer-grantable; the Customer role, Technician and Administrator hold it by default.
 *  - m365.billing: staff only (StaffPermissions::STAFF_ONLY); Administrator by default.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $view = Permission::firstOrCreate(['name' => 'm365.view', 'guard_name' => 'web']);
        $billing = Permission::firstOrCreate(['name' => 'm365.billing', 'guard_name' => 'web']);

        $grants = ['Customer' => [$view], 'Technician' => [$view], 'Administrator' => [$view, $billing]];
        foreach ($grants as $roleName => $permissions) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            foreach ($permissions as $permission) {
                if ($role && ! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Left in place: removing the permissions would silently revoke access granted since.
    }
};
