<?php

use App\Enums\AccountType;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\TreasuryAccountType;
use App\Models\Account;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CodCollectionService;
use App\Services\InventoryService;
use App\Services\OrderService;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;

test('valid order transitions are persisted with history', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user, 'creator')->create();

    $transitioned = app(OrderService::class)->transition(
        $order,
        OrderStatus::Confirmed,
        $user,
        'Inventory confirmed',
    );

    expect($transitioned->status)->toBe(OrderStatus::Confirmed)
        ->and($transitioned->confirmed_at)->not->toBeNull()
        ->and($transitioned->statusHistory()->count())->toBe(1);

    $this->assertDatabaseHas('order_status_histories', [
        'order_id' => $order->id,
        'from_status' => OrderStatus::Pending->value,
        'to_status' => OrderStatus::Confirmed->value,
        'changed_by' => $user->id,
    ]);
});

test('invalid order transitions are rejected without changing state', function () {
    $user = User::factory()->create();
    $order = Order::factory()->for($user, 'creator')->create([
        'status' => OrderStatus::Confirmed,
    ]);

    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Delivered, $user))
        ->toThrow(DomainException::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)
        ->and($order->statusHistory()->count())->toBe(0);
});

test('delivering an owned-stock order posts one invoice, one inventory issue, revenue and historical COGS', function () {
    $actor = User::factory()->create();
    $accounts = SalesInvoiceAccountingTestContext::configure($actor);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => '10.0000']);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
        'valuation_quantity' => '5.0000',
        'valuation_value' => '30.0000',
        'valuation_currency_code' => 'USD',
    ]);
    app(InventoryService::class)->reserve($variant, $warehouse, '2.0000');
    $order = Order::factory()->create([
        'customer_id' => $customer->id,
        'source_warehouse_id' => $warehouse->id,
        'status' => OrderStatus::Shipped,
        'channel' => 'storefront',
        'currency' => 'USD',
        'subtotal' => '20.0000',
        'grand_total' => '20.0000',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '2.0000',
        'unit_price' => '10.0000',
        'line_total' => '20.0000',
    ]);

    $delivered = app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $invoice = SalesInvoice::query()->where('order_id', $order->id)->firstOrFail();

    expect($delivered->status)->toBe(OrderStatus::Delivered)
        ->and($invoice->status->value)->toBe('posted')
        ->and($level->fresh()->quantity)->toBe('3.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and($level->fresh()->valuation_value)->toBe('18.0000')
        ->and(StockMovement::query()->where('product_variant_id', $variant->id)->count())->toBe(1)
        ->and($invoice->items()->firstOrFail()->line_cost)->toBe('12.0000')
        ->and($invoice->order_id)->toBe($order->id);

    $this->assertDatabaseHas('journal_entry_lines', ['account_id' => $accounts['cogs']->id, 'debit' => '12.0000']);
    $this->assertDatabaseHas('journal_entry_lines', ['account_id' => $accounts['inventory']->id, 'credit' => '12.0000']);
    $this->assertDatabaseHas('journal_entry_lines', ['account_id' => $accounts['revenue']->id, 'credit' => '20.0000']);
});

test('cancelling an undelivered order releases its reservation without reducing stock', function () {
    $actor = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
    ]);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'status' => OrderStatus::Confirmed]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '1.0000',
        'unit_price' => '10.0000',
        'line_total' => '10.0000',
    ]);

    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor);

    expect($level->fresh()->quantity)->toBe('3.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('failed delivery keeps inventory reserved until an authorized physical receipt and inspection', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
    ]);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'status' => OrderStatus::Shipped]);
    OrderItem::query()->create([
        'order_id' => $order->id,
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '1.0000',
        'unit_price' => '10.0000',
        'line_total' => '10.0000',
    ]);

    app(OrderService::class)->transition($order, OrderStatus::FailedDelivery, $actor);

    expect($level->fresh()->quantity)->toBe('3.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('1.0000');

    app(OrderService::class)->confirmFailedShipmentReceipt($order, $actor, 'sellable', 'تم استلام القطعة وفحصها وهي صالحة للبيع');

    expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and($level->fresh()->quantity)->toBe('3.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('failed delivery cannot release reserved stock without an authorized sellable inspection', function () {
    $actor = User::factory()->create();
    $order = Order::factory()->create(['status' => OrderStatus::FailedDelivery]);

    expect(fn () => app(OrderService::class)->confirmFailedShipmentReceipt($order, $actor, 'sellable', 'تم الاستلام والفحص'))
        ->toThrow(DomainException::class);

    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');

    expect(fn () => app(OrderService::class)->confirmFailedShipmentReceipt($order, $actor, 'damaged', 'تم استلام الصنف بحالة تلف واضحة'))
        ->toThrow(DomainException::class)
        ->and($order->fresh()->status)->toBe(OrderStatus::FailedDelivery);
});

test('COD collection remains in courier custody until an actual treasury transfer', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    $courierLedger = Account::query()->create([
        'code' => 'T-COURIER', 'name' => 'Courier-held funds',
        'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit,
        'is_active' => true, 'is_control_account' => true, 'allows_posting' => false,
    ]);
    $courier = app(TreasuryService::class)->createAccount('Courier test custody', TreasuryAccountType::Courier, FundOwnership::Platform, 'USD', $courierLedger, $actor);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => '20.0000']);
    $variant->product->update(['track_inventory' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000',
        'valuation_value' => '18.0000', 'valuation_currency_code' => 'USD',
    ]);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create([
        'customer_id' => $customer->id, 'source_warehouse_id' => $warehouse->id,
        'status' => OrderStatus::Shipped, 'payment_method' => PaymentMethod::CashOnDelivery,
        'channel' => 'storefront',
        'payment_status' => PaymentStatus::Unpaid, 'currency' => 'USD',
        'subtotal' => '20.0000', 'grand_total' => '20.0000',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name, 'sku' => $variant->sku,
        'quantity' => '1.0000', 'unit_price' => '20.0000', 'line_total' => '20.0000',
    ]);

    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $collection = app(CodCollectionService::class)->collect($order, $courier, $actor, 'COD-RECEIPT-1');
    $retry = app(CodCollectionService::class)->collect($order, $courier, $actor, 'COD-RECEIPT-1');

    expect($retry->is($collection))->toBeTrue()
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($courier->fresh()->balance)->toBe('20.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000');

    app(TreasuryService::class)->transfer($courier, $context['usd_cash'], '20.0000', today()->toDateString(), $actor, (string) Str::uuid(), 'تسوية قبض المندوب بعد الاستلام الفعلي');

    expect($courier->fresh()->balance)->toBe('0.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('20.0000')
        ->and(app(TreasuryService::class)->reconcile($courier)['ledger_matches_functional_balance'])->toBeTrue();
});
