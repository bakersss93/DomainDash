<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Barracuda permissions. Idempotent; a permission that already exists keeps its role grants.
 *  - Customer-grantable views (granted to the Customer role by default): view, products, alerts, reports, stats, portal link.
 *  - Customer-grantable request buttons (OFF for Customer by default, the owner enables them per role).
 *  - Staff only: barracuda.manage (settings, mapping), barracuda.billing (HaloPSA billing comparison).
 */
return new class extends Migration
{
    public const VIEWS = ['barracuda.view', 'barracuda.products.view', 'barracuda.alerts.view', 'barracuda.reports.view', 'barracuda.stats.view', 'barracuda.portal.link'];
    public const REQUESTS = ['barracuda.request.release', 'barracuda.request.report-suspicious', 'barracuda.request.allowblock', 'barracuda.request.policy'];
    public const STAFF = ['barracuda.manage', 'barracuda.billing'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $all = array_merge(self::VIEWS, self::REQUESTS, self::STAFF);
        $created = [];
        foreach ($all as $name) {
            $perm = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
            if ($perm->wasRecentlyCreated) {
                $created[] = $name;
            }
        }

        // Only permissions created by this migration are granted, so a re-run never undoes an owner's choice.
        $grants = [
            'Customer' => self::VIEWS,
            'Technician' => self::VIEWS,
            'Administrator' => $all,
        ];
        foreach ($grants as $roleName => $names) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            foreach (array_intersect($names, $created) as $name) {
                if ($role && ! $role->hasPermissionTo($name)) {
                    $role->givePermissionTo($name);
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
