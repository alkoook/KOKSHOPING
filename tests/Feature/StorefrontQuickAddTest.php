<?php

use App\Livewire\Storefront\QuickAdd;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Warehouse;
use App\Services\StorefrontCart;
use Livewire\Livewire;

test('a single purchasable variant can be added from its card and invalid stock is rejected', function () {
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '1.0000',
    ]);

    Livewire::test(QuickAdd::class)->call('add', $variant->id)
        ->assertDispatched('cart-updated')
        ->assertDispatched('storefront-cart-added')
        ->assertDispatched('meta-pixel-add-to-cart');
    expect(app(StorefrontCart::class)->raw())->toBe([$variant->id => 1]);

    Livewire::test(QuickAdd::class)->call('add', $variant->id)
        ->assertDispatched('storefront-cart-error')
        ->assertNotDispatched('storefront-cart-added');
    expect(app(StorefrontCart::class)->raw())->toBe([$variant->id => 1]);
});

test('card quantity controls price a multi-unit promotion and add the selected quantity once', function () {
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000']);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
    ]);
    Promotion::factory()->for($variant->product)->create([
        'discount_type' => 'quantity_price',
        'value' => '15.0000',
        'minimum_quantity' => 2,
    ]);

    Livewire::test(QuickAdd::class, ['variantId' => $variant->id])
        ->assertViewHas('total', '20.0000')
        ->assertDontSee('إجمالي المحدد')
        ->call('increment')
        ->assertSet('quantity', 2)
        ->assertSee('30.00 USD')
        ->call('addSelected')
        ->assertDispatched('storefront-cart-added')
        ->assertDispatched('meta-pixel-add-to-cart', quantity: 2, value: '30.0000', currency: 'USD')
        ->assertSet('quantity', 1);

    expect(app(StorefrontCart::class)->raw())->toBe([$variant->id => 2]);
});

test('card quantity controls respect existing cart units and changed stock', function () {
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
    ]);
    app(StorefrontCart::class)->add($variant->id, 1);

    $component = Livewire::test(QuickAdd::class, ['variantId' => $variant->id])
        ->assertSee('الإجمالي في السلة')
        ->call('increment')
        ->assertSet('quantity', 2)
        ->call('increment')
        ->assertSet('quantity', 2);

    $level->update(['quantity' => '2.0000']);
    $component->call('addSelected')
        ->assertDispatched('storefront-cart-error')
        ->assertNotDispatched('storefront-cart-added');

    expect(app(StorefrontCart::class)->raw())->toBe([$variant->id => 1]);
});
