<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        foreach (['delivery.couriers.manage', 'delivery.dispatch', 'delivery.confirm', 'delivery.report', 'delivery.settle', 'delivery.view'] as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (['Admin', 'Super Admin'] as $name) {
            $role = Role::findOrCreate($name, 'web');
            $role->givePermissionTo(['delivery.couriers.manage', 'delivery.dispatch', 'delivery.confirm', 'delivery.report', 'delivery.settle', 'delivery.view']);
        }
        Role::findOrCreate('Courier', 'web')->givePermissionTo(['delivery.view', 'delivery.report']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
