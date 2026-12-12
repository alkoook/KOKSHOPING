<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $names = ['promotions.manage', 'reports.daily-summary.send', 'reports.daily-summary.regenerate'];
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['Super Admin', 'Admin'] as $name) {
            Role::query()->where('name', $name)->where('guard_name', 'web')->first()?->givePermissionTo($names);
        }
        Role::query()->where('name', 'Accounting')->where('guard_name', 'web')->first()
            ?->givePermissionTo(['reports.daily-summary.send', 'reports.daily-summary.regenerate']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Historical permission assignments are intentionally retained on rollback. */
    public function down(): void {}
};
