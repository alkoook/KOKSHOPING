<?php

use App\Enums\OrderStatus;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\Customers\Index;
use App\Livewire\Admin\Products\Form as ProductForm;
use App\Livewire\Admin\Shipping\Index as ShippingIndex;
use App\Livewire\Storefront\Checkout;
use App\Models\Currency;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingConfigurationService;
use App\Services\CommercialInitializationService;
use App\Services\FinancialPeriodService;
use App\Services\InvoiceCreationService;
use App\Services\ShippingQuoteService;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontTreasurySetupService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

function shippingFixture(): array
{
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    $first = Product::factory()->create(['price' => '20.0000']);
    $second = Product::factory()->create(['price' => '30.0000']);
    $firstVariant = ProductVariant::factory()->for($first)->create(['price' => '20.0000']);
    $secondVariant = ProductVariant::factory()->for($second)->create(['price' => '30.0000']);
    foreach ([$firstVariant, $secondVariant] as $variant) {
        InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '20.0000', 'reserved_quantity' => '0.0000']);
    }
    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.sham_cash_destination', 'value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'دولار أمريكي', 'decimal_places' => 2, 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'توصيل عادي', 'free_quantity_threshold' => 3, 'is_active' => true]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'دمشق', 'price' => '5.0000', 'currency_code' => 'USD', 'is_active' => true]);

    return [$first, $second, $firstVariant, $secondVariant, $method, $area];
}

test('shipping is free only for an all-eligible cart or a reached quantity threshold', function () {
    [$first, , $firstVariant, $secondVariant, $method, $area] = shippingFixture();
    $first->freeShippingMethods()->attach($method);
    $quotes = app(ShippingQuoteService::class);

    expect($quotes->quote([$firstVariant->id => 1], $method->id, $area->id)['fee'])->toBe('0.0000')
        ->and($quotes->quote([$firstVariant->id => 1, $secondVariant->id => 1], $method->id, $area->id)['fee'])->toBe('5.0000')
        ->and($quotes->quote([$firstVariant->id => 2, $secondVariant->id => 1], $method->id, $area->id)['fee'])->toBe('0.0000');
});

test('saving product free-shipping selections persists and applies before the quantity threshold', function () {
    [$product, , $variant, , $method, $area] = shippingFixture();
    $product->update(['is_featured' => false, 'published_at' => now()->subMonth()]);
    $user = User::factory()->create(['is_active' => true]);
    $this->seed(RolePermissionSeeder::class);
    $user->assignRole('Super Admin');

    Livewire::actingAs($user)->test(ProductForm::class, ['product' => $product])
        ->set('freeShippingMethodIds', [(string) $method->id])
        ->call('save')
        ->assertHasNoErrors();

    expect($product->fresh()->freeShippingMethods()->count())->toBe(1)
        ->and(app(ShippingQuoteService::class)->quote([$variant->id => 1], $method->id, $area->id)['fee'])->toBe('0.0000');
});

test('inactive or mismatched shipping areas are rejected', function () {
    [, , $variant, , $method, $area] = shippingFixture();
    $area->update(['is_active' => false]);

    expect(fn () => app(ShippingQuoteService::class)->quote([$variant->id => 1], $method->id, $area->id))
        ->toThrow(DomainException::class);
});

test('shipping prices in a different currency cannot be silently charged', function () {
    [, , $variant, , $method, $area] = shippingFixture();
    $area->update(['currency_code' => 'SYP']);

    expect(fn () => app(ShippingQuoteService::class)->quote([$variant->id => 1], $method->id, $area->id))
        ->toThrow(DomainException::class);
});

test('order snapshots shipping price and includes it in Sham Cash payment amount', function () {
    [, , $variant, , $method, $area] = shippingFixture();
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1111',
    ], (string) Str::uuid());

    expect($order->subtotal)->toBe('20.0000')
        ->and($order->shipping_total)->toBe('5.0000')
        ->and($order->grand_total)->toBe('25.0000')
        ->and($order->paymentAttempts->first()->amount)->toBe('25.0000')
        ->and($order->shipping_method_name)->toBe('توصيل عادي')
        ->and($order->shipping_area)->toBe('دمشق');

    $area->update(['price' => '9.0000']);
    expect($order->refresh()->shipping_total)->toBe('5.0000');
});

test('checkout accepts one-word recipient name and still requires shipping selection', function () {
    [, , $variant] = shippingFixture();
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    Livewire::test(Checkout::class)->set('name', 'أحمد')->set('phone', '0944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')->call('submit')
        ->assertHasNoErrors(['name'])->assertHasErrors(['shippingMethodId', 'shippingAreaId']);
});

test('checkout preserves optional customer delivery notes separately from internal notes', function () {
    [, , $variant, , $method, $area] = shippingFixture();
    $this->seed(RolePermissionSeeder::class);
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('Super Admin');
    app(CommercialInitializationService::class)->initialize($admin);
    app(AccountingConfigurationService::class)->setFunctionalCurrency('USD', $admin);
    app(AccountingConfigurationService::class)->activate($admin);
    app(FinancialPeriodService::class)->create('فترة الاختبار', today()->subDay()->toDateString(), today()->addMonth()->toDateString(), $admin);
    app(StorefrontTreasurySetupService::class)->enable('USD', TreasuryAccountType::Wallet, $admin);
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    Livewire::test(Checkout::class)
        ->set('name', 'أحمد محمد علي')
        ->set('phone', '0944123456')
        ->set('address', 'دمشق شارع النصر بناء 12')
        ->set('shippingMethodId', $method->id)
        ->set('shippingAreaId', $area->id)
        ->set('paymentMethod', 'sham_cash')
        ->set('paymentReference', 'SC-1111')
        ->set('customerNotes', 'الرجاء الاتصال قبل الوصول إلى العنوان')
        ->call('submit')->assertHasNoErrors();

    $this->assertDatabaseHas('orders', ['notes' => 'الرجاء الاتصال قبل الوصول إلى العنوان']);
});

test('direct order placement accepts a one-word recipient name', function () {
    [, , $variant, , $method, $area] = shippingFixture();

    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], [
        'name' => 'أحمد', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1111',
    ], (string) Str::uuid());

    expect($order->customer_name)->toBe('أحمد');
});

test('customer directory accepts a one-word recipient name', function () {
    $user = User::factory()->create();
    Permission::findOrCreate('customers.manage', 'web');
    $user->givePermissionTo('customers.manage');

    Livewire::actingAs($user)->test(Index::class)
        ->call('edit')->set('name', 'أحمد')->set('phone', '0944123456')
        ->call('save')->assertHasNoErrors();

    $this->assertDatabaseHas('customers', ['name' => 'أحمد']);
});

test('shipping settings cannot be changed without permission', function () {
    shippingFixture();
    $user = User::factory()->create();
    Gate::define('settings.manage', fn (User $candidate): bool => false);

    Livewire::actingAs($user)->test(ShippingIndex::class)->call('saveMethod')->assertForbidden();
});

test('authorized admin can save method and area prices and disable an area', function () {
    $user = User::factory()->create();
    Gate::define('settings.manage', fn (User $candidate): bool => $candidate->is($user));

    Livewire::actingAs($user)->test(ShippingIndex::class)
        ->set('methodName', 'توصيل سريع')->set('freeQuantityThreshold', 4)->call('saveMethod')->assertHasNoErrors();
    $method = ShippingMethod::query()->where('name', 'توصيل سريع')->firstOrFail();
    Livewire::actingAs($user)->test(ShippingIndex::class)
        ->set('areaMethodId', $method->id)->set('areaName', 'البرامكة')
        ->set('areaPrice', '7.5000')->set('areaActive', false)->call('saveArea')->assertHasNoErrors();

    $this->assertDatabaseHas('shipping_areas', ['shipping_method_id' => $method->id, 'name' => 'البرامكة', 'price' => '7.5000', 'is_active' => false]);
});

test('invoice conversion retains the order shipping amount', function () {
    [, , $variant, , $method, $area] = shippingFixture();
    $order = app(StorefrontOrderService::class)->place([$variant->id => 1], [
        'name' => 'أحمد محمد علي', 'phone' => '0944123456', 'address' => 'دمشق شارع النصر بناء 12',
        'shipping_method_id' => $method->id, 'shipping_area_id' => $area->id,
        'payment_method' => 'sham_cash', 'payment_reference' => 'SC-1111',
    ], (string) Str::uuid());
    $order->update(['status' => OrderStatus::Delivered]);
    $actor = User::factory()->create();
    Gate::define('sales.create', fn (User $candidate): bool => $candidate->is($actor));

    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);

    expect($invoice->shipping_total)->toBe('5.0000')
        ->and($invoice->grand_total)->toBe('25.0000');
});
