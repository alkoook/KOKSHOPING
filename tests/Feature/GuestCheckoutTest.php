<?php

use App\Enums\InventoryMovementType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Livewire\Storefront\Checkout;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use App\Services\StorefrontOrderService;
use Illuminate\Support\Str;
use Livewire\Livewire;

function checkoutStock(string $quantity = '10.0000'): array
{
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    $product = Product::factory()->create(['name' => 'Authoritative Product', 'price' => '90.0000']);
    $variant = ProductVariant::factory()->for($product)->create(['sku' => 'CHECKOUT-SKU', 'price' => '12.3456']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => $quantity,
        'reserved_quantity' => '0.0000',
    ]);

    Setting::query()->create(['key' => 'currency.default', 'value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->create(['key' => 'storefront.sham_cash_destination', 'value' => 'TEST-ACCOUNT', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);

    return [$variant, $level];
}

function checkoutCustomerData(string $phone = '0944 123 456'): array
{
    return [
        'name' => 'عميل المتجر',
        'phone' => $phone,
        'alternative_phone' => null,
        'region' => 'دمشق',
        'city' => 'دمشق',
        'area' => 'المزة',
        'address' => 'شارع تجريبي، بناء 12',
        'landmark' => 'قرب الساحة',
        'notes' => 'اتصل قبل الوصول',
        'payment_reference' => 'SC-TEST-1001',
    ];
}

test('guest checkout creates the native order items pending payment and reservation transactionally', function () {
    [$variant, $level] = checkoutStock();
    $key = (string) Str::uuid();

    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], checkoutCustomerData(), $key);

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($order->payment_status)->toBe(PaymentStatus::PendingVerification)
        ->and($order->channel)->toBe('storefront')
        ->and($order->grand_total)->toBe('24.6912')
        ->and($order->tracking_token)->not->toBeNull()
        ->and($order->items)->toHaveCount(1)
        ->and($order->items->first()->product_variant_id)->toBe($variant->id)
        ->and($order->items->first()->unit_price)->toBe('12.3456')
        ->and($order->paymentAttempts)->toHaveCount(1);

    expect($level->refresh()->reserved_quantity)->toBe('2.0000')
        ->and($level->quantity)->toBe('10.0000');
    $this->assertDatabaseHas('order_status_histories', ['order_id' => $order->id, 'to_status' => OrderStatus::Pending->value]);
});

test('repeating the same checkout key returns one order and one payment attempt', function () {
    [$variant] = checkoutStock();
    $key = (string) Str::uuid();
    $service = app(StorefrontOrderService::class);

    $first = $service->place([$variant->id => 1], checkoutCustomerData(), $key);
    $second = $service->place([$variant->id => 1], checkoutCustomerData(), $key);

    expect($second->is($first))->toBeTrue()
        ->and(Order::query()->count())->toBe(1)
        ->and(PaymentAttempt::query()->count())->toBe(1);
});

test('normalized repeat phone numbers reuse the customer and update the current default address', function () {
    [$variant] = checkoutStock();
    $service = app(StorefrontOrderService::class);

    $first = $service->place([$variant->id => 1], checkoutCustomerData('٠٩٤٤ ١٢٣ ٤٥٦'), (string) Str::uuid());
    $secondData = checkoutCustomerData('+963944123456');
    $secondData['address'] = 'عنوان جديد واضح 45';
    $second = $service->place([$variant->id => 1], $secondData, (string) Str::uuid());

    expect($first->customer_id)->toBe($second->customer_id)
        ->and(Customer::query()->count())->toBe(1)
        ->and(Customer::query()->first()->phone_normalized)->toBe('+963944123456')
        ->and(Customer::query()->first()->addresses()->where('is_default', true)->value('address_line'))->toBe('عنوان جديد واضح 45');
});

test('checkout cannot oversell and a failed transaction leaves inventory and orders unchanged', function () {
    [$variant, $level] = checkoutStock('1.0000');

    expect(fn () => app(StorefrontOrderService::class)->place([$variant->id => 2], checkoutCustomerData(), (string) Str::uuid()))
        ->toThrow(DomainException::class);

    expect(Order::query()->count())->toBe(0)
        ->and(PaymentAttempt::query()->count())->toBe(0)
        ->and($level->refresh()->quantity)->toBe('1.0000')
        ->and($level->reserved_quantity)->toBe('0.0000');
});

test('confirming a storefront order commits the reservation once to the stock ledger', function () {
    [$variant, $level] = checkoutStock('10.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 3], checkoutCustomerData(), (string) Str::uuid());
    $actor = User::factory()->create();

    app(OrderService::class)->transition($order, OrderStatus::Confirmed, $actor);

    expect($level->refresh()->quantity)->toBe('7.0000')
        ->and($level->reserved_quantity)->toBe('0.0000')
        ->and(StockMovement::query()->where('type', InventoryMovementType::Sale)->count())->toBe(1);
});

test('cancelling a pending storefront order releases its reservation without changing stock', function () {
    [$variant, $level] = checkoutStock('10.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 3], checkoutCustomerData(), (string) Str::uuid());

    app(OrderService::class)->transition($order, OrderStatus::Cancelled, User::factory()->create());

    expect($level->refresh()->quantity)->toBe('10.0000')
        ->and($level->reserved_quantity)->toBe('0.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('checkout form validates required guest data without requiring authentication', function () {
    [$variant] = checkoutStock();
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    Livewire::test(Checkout::class)
        ->call('submit')
        ->assertHasErrors(['name', 'phone', 'region', 'city', 'area', 'address', 'paymentReference']);

    expect(auth()->check())->toBeFalse()
        ->and(Order::query()->count())->toBe(0);
});
