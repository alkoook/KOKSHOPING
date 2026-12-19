<?php

use App\Enums\ProductStatus;
use App\Livewire\Storefront\ProductShow;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\StorefrontCart;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

function cartVariant(string $quantity = '5.0000', array $productOverrides = []): ProductVariant
{
    $product = Product::factory()->create($productOverrides);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '27.2500']);
    $warehouse = Warehouse::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => $quantity,
        'reserved_quantity' => '0.0000',
    ]);

    return $variant;
}

beforeEach(function () {
    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    $this->withSession([]);
});

test('a guest adds a valid variant and the cart persists through navigation', function () {
    $variant = cartVariant();

    Livewire::test(ProductShow::class, ['product' => $variant->product])
        ->set('quantity', 2)
        ->call('addToCart')
        ->assertDispatched('storefront-cart-added')
        ->assertHasNoErrors();

    expect(session('storefront.cart'))->toBe([$variant->id => 2]);
    $this->get(route('storefront.cart'))->assertOk()->assertSee($variant->product->name);
    $this->get(route('storefront.home'))->assertOk();
    expect(session('storefront.cart'))->toBe([$variant->id => 2]);
});

test('storefront offers both Arabic choices after a successful add to cart', function () {
    $this->get(route('storefront.home'))
        ->assertOk()
        ->assertSee('الذهاب إلى السلة')
        ->assertSee('متابعة التسوق');
});

test('the cart validates quantities availability and item removal', function () {
    $variant = cartVariant('3.0000');
    $cart = app(StorefrontCart::class);

    $cart->add($variant->id, 2);
    $cart->update($variant->id, 3);
    expect($cart->raw())->toBe([$variant->id => 3]);

    expect(fn () => $cart->update($variant->id, 4))->toThrow(DomainException::class);
    expect(fn () => $cart->update($variant->id, 0))->toThrow(ValidationException::class);

    $cart->remove($variant->id);
    expect($cart->raw())->toBe([]);
});

test('cart totals always use the current server-side price', function () {
    $variant = cartVariant();
    $cart = app(StorefrontCart::class);
    $cart->add($variant->id, 2);

    $variant->update(['price' => '31.1250']);

    expect($cart->totals()['subtotal'])->toBe('62.2500')
        ->and($cart->items()->first()['unit_price'])->toBe('31.1250');
});

test('unpriced currency variants cannot enter the cart and SYP uses the manual price without converting USD', function () {
    $variant = cartVariant();
    Setting::query()->where('key', 'currency.default')->update(['value' => 'SYP']);
    $cart = app(StorefrontCart::class);

    expect(fn () => $cart->add($variant->id))->toThrow(DomainException::class, 'غير مسعّر');
    $variant->product->update(['price_syp' => '32500.0000']);
    $cart->add($variant->id, 2);

    expect($cart->totals()['subtotal'])->toBe('65000.0000')
        ->and($cart->totals()['currency'])->toBe('SYP');
    $variant->update(['price_syp' => '34000.0000']);
    expect($cart->totals()['subtotal'])->toBe('68000.0000');
});

test('unavailable unpublished and stale variants are rejected or pruned safely', function () {
    $outOfStock = cartVariant('0.0000');
    $draft = cartVariant('5.0000', ['status' => ProductStatus::Draft]);
    $cart = app(StorefrontCart::class);

    expect(fn () => $cart->add($outOfStock->id))->toThrow(DomainException::class);
    expect(fn () => $cart->add($draft->id))->toThrow(DomainException::class);

    $valid = cartVariant();
    $cart->add($valid->id);
    $valid->update(['is_active' => false]);

    expect($cart->items())->toBeEmpty()
        ->and($cart->raw())->toBe([])
        ->and($cart->count())->toBe(0);
});
