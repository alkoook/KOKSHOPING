<?php

use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolePermissionSeeder;

test('a super administrator can render every top-level admin module', function () {
    $this->seed([RolePermissionSeeder::class, ReferenceDataSeeder::class]);
    $user = User::factory()->create(['is_active' => true]);
    $user->assignRole('Super Admin');

    $routes = [
        'admin.dashboard', 'admin.categories.index', 'admin.catalog.master-data', 'admin.products.index',
        'admin.products.create', 'admin.inventory.index', 'admin.customers.index', 'admin.suppliers.index',
        'admin.orders.index', 'admin.sales.index', 'admin.sales.create', 'admin.purchases.index',
        'admin.purchases.create', 'admin.expenses.index', 'admin.reports.index', 'admin.audit.index',
        'admin.users.index', 'admin.settings.index', 'admin.merchants.index', 'admin.merchant-plans.index',
        'admin.merchant-subscriptions.index',
    ];

    foreach ($routes as $route) {
        $this->actingAs($user)->get(route($route))->assertOk();
    }

    $this->actingAs($user)
        ->get(route('admin.products.create'))
        ->assertOk()
        ->assertSee('<header class="admin-topbar">', false)
        ->assertSee('class="admin-shell"', false)
        ->assertSee('admin-liquid-gold', false)
        ->assertSee('class="admin-sidebar-backdrop"', false)
        ->assertSee('admin-topbar-inner', false)
        ->assertSee('id="admin-sidebar"', false)
        ->assertSee('x-trap.noscroll="drawer"', false)
        ->assertSee('aria-controls="admin-sidebar"', false)
        ->assertSee(' / الإدارة');
});

test('storefront markup does not include the administrative shell', function () {
    $this->get(route('storefront.home'))->assertOk()
        ->assertDontSee('class="admin-shell"', false)
        ->assertDontSee('admin-liquid-gold', false);
});
