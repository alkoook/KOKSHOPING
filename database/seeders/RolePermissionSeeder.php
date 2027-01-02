<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolePermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Clear Spatie Permission Cache
        |--------------------------------------------------------------------------
        */
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /*
        |--------------------------------------------------------------------------
        | Permissions
        |--------------------------------------------------------------------------
        */
        $permissions = [
            'dashboard.view',

            // Catalog
            'catalog.view',
            'products.create',
            'products.update',
            'products.delete',
            'categories.manage',
            'promotions.manage',
            'brands.manage',
            'attributes.manage',

            // Inventory
            'inventory.view',
            'inventory.adjust',

            // Sales
            'sales.view',
            'sales.create',
            'sales.refund',

            // Purchases
            'purchases.view',
            'purchases.create',
            'purchases.return',

            // Orders
            'orders.view',
            'orders.update',
            'orders.reconcile',
            'delivery.couriers.manage',
            'delivery.dispatch',
            'delivery.confirm',
            'delivery.report',
            'delivery.settle',
            'delivery.view',

            // Parties
            'customers.manage',
            'suppliers.manage',
            'supplier_availability.manage',
            'supplier_procurements.manage',

            // Feedback
            'feedback.manage',

            // Finance
            'expenses.manage',
            'accounting.accounts.manage',
            'accounting.periods.manage',
            'accounting.periods.override',
            'accounting.periods.reopen',
            'accounting.configuration.manage',
            'accounting.exchange-rates.manage',
            'accounting.exchange-rates.override',
            'accounting.control-accounts.post',
            'accounting.treasury.configure',
            'accounting.treasury.manage',
            'accounting.payments.manage',
            'accounting.open-items.create',

            // Reports
            'reports.view',
            'reports.daily-summary.send',
            'reports.daily-summary.regenerate',

            // Administration
            'users.manage',
            'settings.manage',
            'audit.view',
        ];

        /*
        |--------------------------------------------------------------------------
        | Create Permissions
        |--------------------------------------------------------------------------
        */
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        /*
        |--------------------------------------------------------------------------
        | IMPORTANT:
        | Refresh Spatie cache after creating permissions and before assigning
        | them to roles.
        |--------------------------------------------------------------------------
        */
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        /*
        |--------------------------------------------------------------------------
        | Get Web Permissions Only
        |--------------------------------------------------------------------------
        */
        $allPermissions = Permission::query()
            ->where('guard_name', 'web')
            ->pluck('name')
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Super Admin
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Super Admin', 'web')
            ->givePermissionTo($allPermissions);

        /*
        |--------------------------------------------------------------------------
        | Admin
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Admin', 'web')
            ->givePermissionTo($allPermissions);

        /*
        |--------------------------------------------------------------------------
        | Sales
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Sales', 'web')
            ->givePermissionTo([
                'dashboard.view',
                'catalog.view',
                'sales.view',
                'sales.create',
                'orders.view',
                'orders.update',
                'customers.manage',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Inventory
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Inventory', 'web')
            ->givePermissionTo([
                'dashboard.view',
                'catalog.view',
                'products.create',
                'products.update',
                'categories.manage',
                'inventory.view',
                'inventory.adjust',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Purchasing
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Purchasing', 'web')
            ->givePermissionTo([
                'dashboard.view',
                'catalog.view',
                'inventory.view',
                'purchases.view',
                'purchases.create',
                'purchases.return',
                'suppliers.manage',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Accounting
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Accounting', 'web')
            ->givePermissionTo([
                'dashboard.view',
                'sales.view',
                'purchases.view',
                'expenses.manage',
                'accounting.accounts.manage',
                'accounting.periods.manage',
                'accounting.periods.override',
                'accounting.periods.reopen',
                'accounting.configuration.manage',
                'accounting.exchange-rates.manage',
                'accounting.exchange-rates.override',
                'accounting.control-accounts.post',
                'accounting.treasury.configure',
                'accounting.treasury.manage',
                'accounting.payments.manage',
                'accounting.open-items.create',
                'reports.view',
                'reports.daily-summary.send',
                'reports.daily-summary.regenerate',
                'customers.manage',
                'suppliers.manage',
            ]);

        /*
        |--------------------------------------------------------------------------
        | Support
        |--------------------------------------------------------------------------
        */
        Role::findOrCreate('Support', 'web')
            ->givePermissionTo([
                'dashboard.view',
                'catalog.view',
                'orders.view',
                'orders.update',
                'customers.manage',
            ]);

        Role::findOrCreate('Courier', 'web')
            ->givePermissionTo(['delivery.view', 'delivery.report']);

        /*
        |--------------------------------------------------------------------------
        | Final Cache Reset
        |--------------------------------------------------------------------------
        */
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
