<?php

use App\Enums\AccountType;
use App\Enums\FundOwnership;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Livewire\Storefront\Checkout;
use App\Models\Account;
use App\Models\Customer;
use App\Models\DeliveryCompany;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\StockMovement;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OrderService;
use App\Services\StorefrontOrderService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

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
        'name' => 'عميل المتجر التجريبي',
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

test('normalized repeat phone numbers reuse the customer while preserving original phone numbers', function () {
    [$variant] = checkoutStock();
    $service = app(StorefrontOrderService::class);

    $first = $service->place(
        [$variant->id => 1],
        checkoutCustomerData('٠٩٤٤ ١٢٣ ٤٥٦'),
        (string) Str::uuid()
    );

    $second = $service->place(
        [$variant->id => 1],
        checkoutCustomerData('944123456'),
        (string) Str::uuid()
    );

    $thirdData = checkoutCustomerData('+963944123456');
    $thirdData['address'] = 'عنوان جديد واضح 45';

    $third = $service->place(
        [$variant->id => 1],
        $thirdData,
        (string) Str::uuid()
    );

    $customer = Customer::query()->firstOrFail();

    expect($first->customer_id)->toBe($second->customer_id)
        ->and($second->customer_id)->toBe($third->customer_id)
        ->and(Customer::query()->count())->toBe(1)
        ->and($first->fresh()->customer_phone)->toBe('٠٩٤٤ ١٢٣ ٤٥٦')
        ->and($second->fresh()->customer_phone)->toBe('944123456')
        ->and($third->fresh()->customer_phone)->toBe('+963944123456')
        ->and($customer->phone)->toBe('+963944123456')
        ->and($customer->phone_normalized)->toBe('+963944123456')
        ->and($customer->addresses()->where('is_default', true)->value('phone'))->toBe('+963944123456')
        ->and($customer->addresses()->where('is_default', true)->value('address_line'))->toBe('عنوان جديد واضح 45');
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

test('confirming a storefront order preserves its reservation until customer delivery', function () {
    [$variant, $level] = checkoutStock('10.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 3], checkoutCustomerData(), (string) Str::uuid());
    $actor = User::factory()->create();

    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    app(OrderService::class)->transition($order, OrderStatus::Confirmed, $actor);

    expect($level->refresh()->quantity)->toBe('10.0000')
        ->and($level->reserved_quantity)->toBe('3.0000')
        ->and(StockMovement::query()->where('type', InventoryMovementType::Sale)->count())->toBe(0);
});

test('cancelling a pending storefront order releases its reservation without changing stock', function () {
    [$variant, $level] = checkoutStock('10.0000');
    $order = app(StorefrontOrderService::class)->place([$variant->id => 3], checkoutCustomerData(), (string) Str::uuid());

    $actor = User::factory()->create();
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor);

    expect($level->refresh()->quantity)->toBe('10.0000')
        ->and($level->reserved_quantity)->toBe('0.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('checkout form validates required guest data without requiring authentication', function () {
    [$variant] = checkoutStock();
    $this->withSession(['storefront.cart' => [$variant->id => 1]]);

    Livewire::test(Checkout::class)
        ->call('submit')
        ->assertHasErrors(['name', 'phone', 'address', 'shippingMethodId', 'shippingAreaId', 'paymentReference']);

    expect(auth()->check())->toBeFalse()
        ->and(Order::query()->count())->toBe(0);
});

test('COD checkout reserves stock without creating a Sham Cash attempt', function () {
    [$variant, $level] = checkoutStock();
    $actor = User::factory()->create();
    $ledger = Account::query()->create([
        'code' => 'TEST-STORE-CASH', 'name' => 'Test store cashbox',
        'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit,
        'is_active' => true, 'is_control_account' => true, 'allows_posting' => false,
    ]);
    TreasuryAccount::query()->create([
        'name' => 'Test store cashbox', 'type' => TreasuryAccountType::Cashbox,
        'fund_ownership' => FundOwnership::Platform, 'currency_code' => 'USD',
        'ledger_account_id' => $ledger->id, 'is_active' => true, 'created_by' => $actor->id,
    ]);
    $company = DeliveryCompany::query()->create(['name' => 'شركة توصيل تجريبية', 'is_active' => true]);
    $shipping = ShippingMethod::query()->create(['name' => 'توصيل تجريبي', 'is_active' => true, 'delivery_company_id' => $company->id]);
    $area = ShippingArea::query()->create(['shipping_method_id' => $shipping->id, 'name' => 'دمشق', 'price' => '0.0000', 'currency_code' => 'USD', 'is_active' => true]);
    $customerData = checkoutCustomerData();
    $customerData['shipping_method_id'] = $shipping->id;
    $customerData['shipping_area_id'] = $area->id;
    $customerData['payment_method'] = PaymentMethod::CashOnDelivery->value;
    unset($customerData['payment_reference']);

    $order = app(StorefrontOrderService::class)->place([$variant->id => 2], $customerData, (string) Str::uuid());

    expect($order->payment_method)->toBe(PaymentMethod::CashOnDelivery)
        ->and($order->payment_status)->toBe(PaymentStatus::Unpaid)
        ->and($order->paymentAttempts()->count())->toBe(0)
        ->and($level->fresh()->quantity)->toBe('10.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('2.0000');
});

test('disabled Sham Cash is rejected by the order service even when submitted directly', function () {
    [$variant] = checkoutStock();
    Setting::query()->create([
        'key' => 'storefront.payment.sham_cash_enabled',
        'value' => '0',
        'type' => 'string',
        'group' => 'storefront',
        'is_public' => false,
    ]);

    expect(fn () => app(StorefrontOrderService::class)->place([$variant->id => 1], checkoutCustomerData(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'طريقة الدفع المختارة غير مفعلة')
        ->and(Order::query()->count())->toBe(0);
});

test('Sham Cash without a configured destination is rejected before an order is created', function () {
    [$variant] = checkoutStock();
    Setting::query()->where('key', 'storefront.sham_cash_destination')->update(['value' => '']);

    expect(fn () => app(StorefrontOrderService::class)->place([$variant->id => 1], checkoutCustomerData(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'طريقة الدفع المختارة غير مفعلة')
        ->and(Order::query()->count())->toBe(0);
});
test('legacy normalized Syrian phone reuses the existing customer without changing previous orders', function () {
    [$variant] = checkoutStock();
    $service = app(StorefrontOrderService::class);

    $first = $service->place(
        [$variant->id => 1],
        checkoutCustomerData('944123456'),
        (string) Str::uuid()
    );

    $customer = Customer::query()->findOrFail($first->customer_id);

    $customer->update([
        'phone' => '+944123456',
        'phone_normalized' => '+944123456',
    ]);

    $first->update([
        'customer_phone' => '+944123456',
    ]);

    $second = $service->place(
        [$variant->id => 1],
        checkoutCustomerData('0944123456'),
        (string) Str::uuid()
    );

    expect(Customer::query()->count())->toBe(1)
        ->and(Order::query()->count())->toBe(2)
        ->and($second->customer_id)->toBe($customer->id)
        ->and($customer->fresh()->phone)->toBe('0944123456')
        ->and($customer->fresh()->phone_normalized)->toBe('+963944123456')
        ->and($first->fresh()->customer_phone)->toBe('+944123456')
        ->and($second->fresh()->customer_phone)->toBe('0944123456');
});
test('canonical customer takes precedence over a conflicting legacy customer without merging records', function () {
    [$variant] = checkoutStock();

    $legacy = Customer::factory()->create([
        'phone' => '+944123456',
        'phone_normalized' => '+944123456',
    ]);

    $canonical = Customer::factory()->create([
        'phone' => '+963944123456',
        'phone_normalized' => '+963944123456',
    ]);

    $order = app(StorefrontOrderService::class)->place(
        [$variant->id => 1],
        checkoutCustomerData('0944123456'),
        (string) Str::uuid()
    );

    expect(Customer::query()->count())->toBe(2)
        ->and($order->customer_id)->toBe($canonical->id)
        ->and($legacy->fresh()->phone)->toBe('+944123456')
        ->and($legacy->fresh()->phone_normalized)->toBe('+944123456')
        ->and($canonical->fresh()->phone)->toBe('0944123456')
        ->and($canonical->fresh()->phone_normalized)->toBe('+963944123456')
        ->and($order->fresh()->customer_phone)->toBe('0944123456');
});
