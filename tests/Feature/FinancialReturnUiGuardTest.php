<?php

use App\Livewire\Admin\PurchaseInvoices\Show as PurchaseShow;
use App\Livewire\Admin\SalesInvoices\Show as SaleShow;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseReturn;
use App\Models\SalesInvoice;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('a sale return action cannot create an inventory-only posted return', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    $invoice = SalesInvoice::factory()->create();

    Livewire::actingAs($actor)->test(SaleShow::class, ['invoice' => $invoice])
        ->call('createReturn')
        ->assertHasErrors('returnQuantities');

    expect(SalesReturn::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});

test('a purchase return action cannot create an inventory-only posted return', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('purchases.return', 'web');
    $actor->givePermissionTo('purchases.return');
    $invoice = PurchaseInvoice::factory()->create();

    Livewire::actingAs($actor)->test(PurchaseShow::class, ['invoice' => $invoice])
        ->call('createReturn')
        ->assertHasErrors('returnQuantities');

    expect(PurchaseReturn::query()->count())->toBe(0)
        ->and(StockMovement::query()->count())->toBe(0);
});
