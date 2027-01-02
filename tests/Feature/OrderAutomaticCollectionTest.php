<?php

use App\Enums\AccountType;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\Orders\Index;
use App\Models\Account;
use App\Models\Customer;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\DeliveryCompanyReceivableService;
use App\Services\ExchangeRateService;
use App\Services\InventoryService;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SalesInvoiceDiscountService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\AutomaticCollectionFixture;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

/** @return array{Order, User, array, InventoryLevel} */
function automaticCollectionOrder(): array
{
    $actor = User::factory()->create();
    $accounts = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'orders.view', 'delivery.confirm'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    foreach (['USD' => $accounts['usd_cash'], 'SYP' => $accounts['syp_cash']] as $currency => $treasury) {
        Setting::query()->create(['key' => 'orders.collection.treasury_'.strtolower($currency), 'value' => (string) $treasury->id, 'type' => 'string', 'group' => 'finance', 'is_public' => false]);
    }
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '6.0000', 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '60.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $order = Order::factory()->create(['customer_id' => Customer::factory(), 'source_warehouse_id' => $warehouse->id,
        'status' => OrderStatus::Shipped, 'channel' => 'admin', 'order_source' => 'facebook', 'payment_method' => PaymentMethod::CashOnDelivery,
        'currency' => 'USD', 'subtotal' => '20.0000', 'grand_total' => '20.0000']);
    OrderItem::query()->create(['order_id' => $order->id, 'product_variant_id' => $variant->id, 'product_name' => $variant->product->name,
        'sku' => $variant->sku, 'quantity' => '1.0000', 'unit_price' => '20.0000', 'line_total' => '20.0000']);

    return [$order, $actor, $accounts, $level];
}

test('delivery posts collects and consumes FIFO once even after a repeated request', function () {
    [$order, $actor, $accounts, $level] = automaticCollectionOrder();
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $invoice = $order->salesInvoice()->firstOrFail();
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($invoice->payment_status)->toBe(PaymentStatus::Paid)->and($invoice->paid_total)->toBe('20.0000')
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('20.0000')
        ->and($level->fresh()->quantity)->toBe('9.0000')->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and($invoice->cost_total)->toBe('6.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000');
    $counts = [SalesInvoice::query()->count(), Payment::query()->count(), JournalEntry::query()->count(), StockMovement::query()->count()];
    app(OrderService::class)->transition($order->fresh(), OrderStatus::Delivered, $actor);
    expect([SalesInvoice::query()->count(), Payment::query()->count(), JournalEntry::query()->count(), StockMovement::query()->count()])->toBe($counts);
    foreach (JournalEntry::query()->with('lines')->get() as $entry) {
        expect($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->debit, 4), '0.0000'))
            ->toBe($entry->lines->reduce(fn (string $sum, $line): string => bcadd($sum, (string) $line->credit, 4), '0.0000'));
    }
});

test('a customer advance is allocated and only the remainder enters treasury', function (string $advance) {
    [$order, $actor, $accounts] = automaticCollectionOrder();
    app(PaymentService::class)->recordAdvance($order->customer, $accounts['usd_cash'], $advance, PaymentMethod::Cash, $actor,
        now()->toDateTimeString(), (string) Str::uuid());
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $invoice = $order->salesInvoice()->firstOrFail();
    expect($invoice->paid_total)->toBe('20.0000')->and($invoice->payment_status)->toBe(PaymentStatus::Paid)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('20.0000')
        ->and($invoice->payments()->count())->toBe($advance === '20.0000' ? 0 : 1);
})->with(['partly prepaid' => '5.0000', 'fully prepaid' => '20.0000']);

test('existing posted paid or partially paid invoice is reused', function (string $paid) {
    [$order, $actor, $accounts] = automaticCollectionOrder();
    $order->update(['status' => OrderStatus::Delivered]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice->fresh(), $accounts['usd_cash'], $paid, PaymentMethod::Cash,
        $actor, now()->toDateTimeString(), (string) Str::uuid());
    $order->update(['status' => OrderStatus::Shipped]);
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    expect(SalesInvoice::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($invoice->fresh()->paid_total)->toBe('20.0000')->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('20.0000');
})->with(['part payment' => '5.0000', 'fully paid' => '20.0000']);

test('missing or wrong treasury rolls back invoice inventory collection and delivery', function (string $problem) {
    [$order, $actor, $accounts, $level] = automaticCollectionOrder();
    $setting = Setting::query()->where('key', 'orders.collection.treasury_usd')->firstOrFail();
    if ($problem === 'missing') {
        $setting->delete();
    } else {
        $setting->update(['value' => (string) $accounts['syp_cash']->id]);
    }
    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor))->toThrow(DomainException::class, 'خزينة التحصيل');
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)->and($level->fresh()->quantity)->toBe('10.0000')
        ->and($level->fresh()->reserved_quantity)->toBe('1.0000')
        ->and(SalesInvoice::query()->where('order_id', $order->id)->count())->toBe(0)
        ->and(Payment::query()->count())->toBe(0)->and(JournalEntry::query()->count())->toBe(0);
})->with(['missing', 'wrong currency']);

test('closed period and missing order permission prevent delivery', function (string $problem) {
    [$order, $actor] = automaticCollectionOrder();
    if ($problem === 'period') {
        FinancialPeriod::query()->update(['status' => FinancialPeriodStatus::Closed]);
    } else {
        $actor->revokePermissionTo('orders.update');
    }
    expect(fn () => app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor))->toThrow(DomainException::class);
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)->and(SalesInvoice::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0);
})->with(['period', 'permission']);

test('company delivery settles the customer without increasing store cash before remittance', function () {
    [$order, $actor, $accounts] = automaticCollectionOrder();
    foreach (['delivery.settle', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة تحصيل الاختبار', 'is_active' => true]);
    $method = ShippingMethod::query()->create(['name' => 'شحن شركة الاختبار', 'is_active' => true, 'delivery_company_id' => $company->id]);
    $order->update(['shipping_method_id' => $method->id]);
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    $collection = DeliveryCompanyCollection::query()->where('order_id', $order->id)->firstOrFail();
    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->salesInvoice()->firstOrFail()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('0.0000')
        ->and($collection->companyOpenItem->outstanding_amount)->toBe('20.0000');
    $key = (string) Str::uuid();
    $service = app(DeliveryCompanyReceivableService::class);
    $settlement = $service->settle($company, $accounts['usd_cash'], '20.0000', null, [$collection->id => '20.0000'], 'ACTUAL-REMIT-TEST', $actor, $key);
    expect($service->settle($company, $accounts['usd_cash'], '20.0000', null, [$collection->id => '20.0000'], 'ACTUAL-REMIT-TEST', $actor, $key)->id)->toBe($settlement->id)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe('20.0000')
        ->and($collection->companyOpenItem->fresh()->outstanding_amount)->toBe('0.0000');
});

test('discounted SYP delivery collects its actual net balance using current SYP automatically', function () {
    [$order, $actor, $accounts] = automaticCollectionOrder();
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.006666666666', ExchangeRateType::Accounting, today()->toDateString(), 'Synthetic current SYP', $actor);
    $order->update(['currency' => 'SYP', 'subtotal' => '2000.0000', 'grand_total' => '2000.0000', 'status' => OrderStatus::Delivered]);
    $order->items()->update(['unit_price' => '2000.0000', 'line_total' => '2000.0000']);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $allowances = Account::query()->create(['code' => 'AUTO-4100', 'name' => 'خصومات الاختبار', 'type' => AccountType::Revenue,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $allowances->id, $actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice->fresh(), $actor, 'fixed', '200.0000', 'خصم اختباري موثق', (string) Str::uuid());
    $order->update(['status' => OrderStatus::Shipped]);
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    expect($invoice->fresh()->paid_total)->toBe('1800.0000')->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($accounts['syp_cash']->fresh()->balance)->toBe('1800.0000')
        ->and($invoice->payments()->count())->toBe(1);
});

test('bulk delivery keeps successful orders when one order is invalid', function (bool $invalid) {
    [$first, $actor, $accounts] = AutomaticCollectionFixture::create();
    $ids = [$first->id];
    for ($index = 1; $index < 10; $index++) {
        [$order] = AutomaticCollectionFixture::create([$actor, $accounts]);
        $ids[] = $order->id;
    }
    if ($invalid) {
        Order::query()->whereKey($ids[9])->update(['source_warehouse_id' => null]);
    }
    $this->actingAs($actor);
    $component = Livewire::test(Index::class)->set('selectedIds', $ids)->set('bulkStatus', 'delivered')->call('changeSelectedStatus');
    if ($invalid) {
        $component->assertHasErrors(['selectedIds'])->assertSet('bulkResult', 'تم تنفيذ الإجراء لـ 9 من أصل 10 طلب.');
    } else {
        $component->assertHasNoErrors()->assertSet('bulkResult', 'تم تنفيذ الإجراء لـ 10 من أصل 10 طلب.');
    }
    expect(Order::query()->whereKey($ids)->where('status', OrderStatus::Delivered)->count())->toBe($invalid ? 9 : 10)
        ->and(SalesInvoice::query()->whereIn('order_id', $ids)->count())->toBe($invalid ? 9 : 10)
        ->and(Payment::query()->count())->toBe($invalid ? 9 : 10)
        ->and($accounts['usd_cash']->fresh()->balance)->toBe($invalid ? '180.0000' : '200.0000');
})->with([false, true]);
