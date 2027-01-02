<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\FundOwnership;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PartyStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\ProductStatus;
use App\Enums\SypDenomination;
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\Products\Index;
use App\Models\Account;
use App\Models\Bundle;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\SettlementPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingControlAccountService;
use App\Services\AuditService;
use App\Services\DailyBusinessSummaryService;
use App\Services\InventoryService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PromotionPricingService;
use App\Services\ReportCenterService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontAdvanceRefundService;
use App\Services\StorefrontCart;
use App\Services\StorefrontOrderService;
use App\Services\StorefrontPaymentService;
use App\Services\StorefrontSettings;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

function dotAuditSale(User $actor, string $reserved = '0.0000', string $qty = '1.0000'): array
{
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '100.0000', 'cost' => '10.0000', 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => $reserved, 'valuation_quantity' => '10.0000', 'valuation_value' => '100.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD', [['variant_id' => $variant->id, 'quantity' => $qty, 'unit_price' => '100.0000']], $actor);

    return [$invoice, $level];
}
function dotAuditSham(User $actor, array $context): void
{
    Permission::findOrCreate('orders.update', 'web');
    $actor->givePermissionTo('orders.update');
    foreach ([$context['usd_cash'], $context['syp_cash']] as $wallet) {
        $wallet->update(['type' => TreasuryAccountType::Wallet]);
    }
    app(StorefrontSettings::class)->update(['storefront.sham_cash_destination' => 'SYNTHETIC-ACCOUNT-1',
        'storefront.sham_cash_treasury_account_id_usd' => (string) $context['usd_cash']->id, 'storefront.sham_cash_treasury_account_id_syp' => (string) $context['syp_cash']->id, 'storefront.customer_advances_account_id' => (string) app(AccountingControlAccountService::class)->account(ControlAccountPurpose::CustomerAdvances)->id], app(AuditService::class), $actor);
}
function dotAuditOrder(string $reference): array
{
    $order = Order::factory()->create(['payment_method' => PaymentMethod::ShamCash, 'payment_status' => PaymentStatus::PendingVerification, 'grand_total' => '20.0000', 'currency' => 'USD']);

    return [$order, PaymentAttempt::factory()->for($order)->create(['amount' => '20.0000', 'reference' => $reference, 'currency' => 'USD'])];
}

test('dot audit actual invoice receipt must be visible in sales report', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$invoice] = dotAuditSale($actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '40.0000', PaymentMethod::Cash, $actor, now()->toDateTimeString(), (string) Str::uuid());
    $report = app(ReportCenterService::class)->report('sales', today()->toDateString(), today()->toDateString(), 'USD');
    expect(bccomp((string) $report['rows']->items()[0]->paid_total, '40.0000', 4))->toBe(0);
});
test('dot audit sales cannot consume inventory reserved for existing orders', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    [$invoice,$level] = dotAuditSale($actor, '8.0000', '3.0000');
    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))->toThrow(DomainException::class);
});
test('dot audit refunded advance must not remain available for allocation', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    dotAuditSham($actor, $context);
    [$order,$attempt] = dotAuditOrder('AUDIT-REFUND-1');
    app(StorefrontPaymentService::class)->verify($attempt, $actor);
    app(OrderService::class)->transition($order, OrderStatus::Cancelled, $actor);
    app(StorefrontAdvanceRefundService::class)->confirmExternalRefund($order, $actor, 'AUDIT-EXTERNAL-REFUND', true);
    $settlement = SettlementPayment::query()->firstOrFail();
    expect(in_array($settlement->status, ['posted', 'partially_applied'], true) && bccomp($settlement->unapplied_amount, '0', 4) > 0)->toBeFalse();
});
test('dot audit cannot confirm the same external ShamCash reference twice', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    dotAuditSham($actor, $context);
    [, $first] = dotAuditOrder('AUDIT-SAME-REFERENCE');
    [, $second] = dotAuditOrder('AUDIT-SAME-REFERENCE');
    app(StorefrontPaymentService::class)->verify($first, $actor);
    expect(fn () => app(StorefrontPaymentService::class)->verify($second, $actor))->toThrow(DomainException::class);
});
test('dot audit open receivable control cannot be silently remapped', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    [$invoice] = dotAuditSale($actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $new = Account::query()->create(['code' => 'AUDIT-AR-2', 'name' => 'Audit Control', 'type' => AccountType::Asset, 'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'is_control_account' => true, 'allows_posting' => false]);
    expect(fn () => app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::Receivables, $new, $actor))->toThrow(DomainException::class);
});
test('dot audit bundle cart total matches actual bundle price', function () {
    Setting::query()->firstOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['price' => '100.0000', 'published_at' => now()->subDay(), 'track_inventory' => true]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '100.0000', 'track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => '0.0000']);
    $bundle = Bundle::factory()->create(['price_usd' => '120.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '1']);
    app(StorefrontCart::class)->addBundle($bundle->id, 1);
    expect(app(StorefrontCart::class)->totals()['grand_total'])->toBe('120.0000');
});
test('dot audit expired bundle does not stay invisibly in raw cart', function () {
    Setting::query()->firstOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    $warehouse = Warehouse::factory()->create();
    $product = Product::factory()->create(['price' => '100.0000', 'published_at' => now()->subDay(), 'track_inventory' => true]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '100.0000', 'track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => '0.0000']);
    $bundle = Bundle::factory()->create(['price_usd' => '90.0000']);
    $bundle->items()->create(['product_variant_id' => $variant->id, 'quantity' => '1']);
    $cart = app(StorefrontCart::class);
    $cart->addBundle($bundle->id, 1);
    $bundle->update(['is_active' => false]);
    expect($cart->bundleItems()->count())->toBe(0)->and($cart->rawBundles())->toBe([]);
});

test('dot audit manual treasury deposit cannot post directly to receivables', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $receivable = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::Receivables);
    expect(fn () => app(TreasuryService::class)->deposit($context['usd_cash'], '10.0000', today()->toDateString(), $receivable, $actor, (string) Str::uuid(), description: 'Synthetic control account test'))->toThrow(DomainException::class);
});
test('dot audit treasury creation cannot reuse a receivables control account', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $receivable = app(AccountingControlAccountService::class)->account(ControlAccountPurpose::Receivables);
    expect(fn () => app(TreasuryService::class)->createAccount('Synthetic Conflicting Treasury', TreasuryAccountType::Cashbox, FundOwnership::Platform, 'USD', $receivable, $actor))->toThrow(DomainException::class);
});

test('dot audit payment from linked invoice must synchronize order payment status', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $customer = Customer::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '100.0000', 'cost' => '10.0000', 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '100.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Shipped, 'channel' => 'storefront', 'payment_method' => PaymentMethod::CashOnDelivery, 'payment_status' => PaymentStatus::Unpaid, 'currency' => 'USD', 'subtotal' => '100.0000', 'grand_total' => '100.0000']);
    $order->items()->create(['product_variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '100.0000', 'line_total' => '100.0000']);
    /* Historical unpaid delivery fixture: current deliveries collect atomically. */ $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()]);
    $historicalInvoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($historicalInvoice, $actor, true);
    $invoice = $order->salesInvoice()->firstOrFail();
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '100.0000', PaymentMethod::Cash, $actor, now()->toDateTimeString(), (string) Str::uuid());
    expect($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});
test('dot audit pending reservations prevent product deletion', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('products.delete', 'web');
    Permission::findOrCreate('catalog.view', 'web');
    $actor->givePermissionTo(['products.delete', 'catalog.view']);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => '1.0000']);
    $product = $variant->product;
    Livewire\Livewire::actingAs($actor)->test(Index::class)->call('delete', $product->id);
    expect(Product::query()->whereKey($product->id)->exists())->toBeTrue();
});
test('dot audit bundle with an unpublished component is not publicly purchasable', function () {
    $first = Product::factory()->create(['published_at' => now()->subDay()]);
    $second = Product::factory()->create(['published_at' => now()->subDay(), 'status' => ProductStatus::Draft]);
    $a = ProductVariant::factory()->for($first)->create(['is_active' => true]);
    $b = ProductVariant::factory()->for($second)->create(['is_active' => true]);
    $bundle = Bundle::factory()->create();
    $bundle->items()->createMany([['product_variant_id' => $a->id, 'quantity' => '1'], ['product_variant_id' => $b->id, 'quantity' => '1']]);
    expect(Bundle::query()->whereKey($bundle->id)->publiclyBrowsable()->exists())->toBeFalse();
});
test('dot audit historical cash closing balance handles backdated deposits', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $treasury = app(TreasuryService::class);
    $dateYesterday = today()->subDay()->toDateString();
    $dateToday = today()->toDateString();
    $treasury->deposit($context['usd_cash'], '100.0000', $dateToday, $context['capital'], $actor, (string) Str::uuid(), description: 'Synthetic deposit today');
    $treasury->deposit($context['usd_cash'], '50.0000', $dateYesterday, $context['capital'], $actor, (string) Str::uuid(), description: 'Synthetic backdated deposit');
    $summary = app(DailyBusinessSummaryService::class)->snapshot($dateYesterday);
    $closing = collect($summary['treasury'])->firstWhere('name', $context['usd_cash']->name)['closing'];
    expect(bccomp($closing, '50.0000', 4))->toBe(0);
});

test('dot audit cannot cancel a delivered order invoice without return workflow', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    $warehouse = Warehouse::factory()->create();
    $customer = Customer::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '100.0000', 'cost' => '10.0000', 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '100.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['source_warehouse_id' => $warehouse->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Shipped, 'channel' => 'storefront', 'payment_method' => PaymentMethod::CashOnDelivery, 'payment_status' => PaymentStatus::Unpaid, 'currency' => 'USD', 'subtotal' => '100.0000', 'grand_total' => '100.0000']);
    $order->items()->create(['product_variant_id' => $variant->id, 'product_name' => $variant->product->name, 'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '100.0000', 'line_total' => '100.0000']); /* Historical unpaid delivery fixture: current deliveries collect atomically. */
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()]);
    $historicalInvoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($historicalInvoice, $actor, true);
    expect(fn () => app(SalesInvoiceService::class)->cancel($order->salesInvoice()->firstOrFail(), $actor, 'Synthetic cancellation check'))->toThrow(DomainException::class);
});
test('dot audit guest checkout never reactivates a blocked existing customer', function () {
    $customer = Customer::factory()->create(['name' => 'Original customer', 'phone' => '0944123456', 'phone_normalized' => '+963944123456', 'status' => PartyStatus::Blocked]);
    $warehouse = Warehouse::factory()->create(['code' => 'MAIN']);
    $product = Product::factory()->create(['price' => '100.0000', 'published_at' => now()->subDay(), 'track_inventory' => true]);
    $variant = ProductVariant::factory()->for($product)->create(['price' => '100.0000', 'track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '10.0000', 'reserved_quantity' => '0.0000']);
    Setting::query()->firstOrCreate(['key' => 'currency.default'], ['value' => 'USD', 'type' => 'string', 'group' => 'finance', 'is_public' => true]);
    Setting::query()->firstOrCreate(['key' => 'storefront.sham_cash_destination'], ['value' => 'SYNTHETIC', 'type' => 'string', 'group' => 'storefront', 'is_public' => true]);
    try {
        app(StorefrontOrderService::class)->place([$variant->id => 1], ['name' => 'Another name', 'phone' => '0944123456', 'address' => 'Synthetic street and building', 'payment_method' => 'sham_cash', 'payment_reference' => 'SYNTHETIC-01'], (string) Str::uuid());
    } catch (DomainException $e) {
    }
    expect($customer->fresh()->status)->toBe(PartyStatus::Blocked)->and($customer->fresh()->name)->toBe('Original customer');
});
test('dot audit daily SYP sales totals normalize old and new denominations', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    SalesInvoice::factory()->create(['invoice_date' => today(), 'status' => DocumentStatus::Posted, 'currency' => 'SYP', 'syp_denomination' => SypDenomination::New, 'grand_total' => '1000.0000', 'subtotal' => '1000.0000']);
    SalesInvoice::factory()->create(['invoice_date' => today(), 'status' => DocumentStatus::Posted, 'currency' => 'SYP', 'syp_denomination' => SypDenomination::Old, 'grand_total' => '100000.0000', 'subtotal' => '100000.0000']);
    $summary = app(DailyBusinessSummaryService::class)->snapshot(today()->toDateString());
    expect(bccomp((string) $summary['sales']['SYP']['amount'], '2000.0000', 4))->toBe(0);
});

test('dot audit mixed quantity promotions never count the same unit toward overlapping exact tiers', function () {
    $variants = collect(range(1, 3))->map(fn () => ProductVariant::factory()->create(['price' => '100.0000']));
    $promoA = Promotion::factory()->create(['scope' => 'multi', 'product_id' => null, 'discount_type' => 'mixed_quantity_total', 'currency_code' => 'USD', 'quantity_tiers' => ['2' => '180'], 'overflow_strategy' => 'exact', 'priority' => 10]);
    $promoA->products()->sync([$variants[0]->product_id, $variants[1]->product_id]);
    $promoB = Promotion::factory()->create(['scope' => 'multi', 'product_id' => null, 'discount_type' => 'mixed_quantity_total', 'currency_code' => 'USD', 'quantity_tiers' => ['2' => '150'], 'overflow_strategy' => 'exact', 'priority' => 10]);
    $promoB->products()->sync([$variants[1]->product_id, $variants[2]->product_id]);
    $quotes = app(PromotionPricingService::class)->quoteLines($variants->map(fn ($v) => ['variant' => $v->load('product'), 'quantity' => 1]), 'USD');
    $total = collect($quotes)->reduce(fn ($s, $q) => bcadd($s, $q['line_total'], 4), '0.0000');
    expect($total)->toBe('250.0000');
});
test('dot audit invoice payment method must match treasury type', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$invoice] = dotAuditSale($actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    expect(fn () => app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '10.0000', PaymentMethod::Wallet, $actor, now()->toDateTimeString(), (string) Str::uuid()))->toThrow(DomainException::class);
});
