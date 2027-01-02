<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Livewire\Admin\Delivery\Companies as CompanyScreen;
use App\Models\Account;
use App\Models\AccountingAccountMapping;
use App\Models\AccountingControlAccount;
use App\Models\Courier;
use App\Models\Customer;
use App\Models\DeliveryAssignment;
use App\Models\DeliveryBatch;
use App\Models\DeliveryCompany;
use App\Models\DeliveryCompanyCollection;
use App\Models\DeliveryCompanySettlement;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingReportService;
use App\Services\CodCollectionService;
use App\Services\DeliveryCompanyReceivableService;
use App\Services\DeliveryOperationsService;
use App\Services\ExchangeRateService;
use App\Services\FinancialPeriodService;
use App\Services\InventoryLayerService;
use App\Services\InventoryService;
use App\Services\InvoiceCreationService;
use App\Services\MonetaryRevaluationService;
use App\Services\SalesInvoiceService;
use App\Services\StorefrontPaymentAvailability;
use App\Services\StorefrontSettings;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

function companyCodOrder(User $actor, DeliveryCompany $company, string $currency = 'USD', string $price = '20.0000'): Order
{
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => $price]);
    $variant->product->update(['track_inventory' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000',
        'valuation_value' => '18.0000', 'valuation_currency_code' => 'USD',
    ]);
    companyCodOpeningLayer($variant, $warehouse);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $method = ShippingMethod::query()->create(['name' => 'شركة الشحن '.$company->id, 'is_active' => true, 'delivery_company_id' => $company->id]);
    $order = Order::factory()->create([
        'customer_id' => $customer->id, 'source_warehouse_id' => $warehouse->id,
        'shipping_method_id' => $method->id, 'status' => OrderStatus::Shipped,
        'channel' => 'storefront', 'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Unpaid, 'currency' => $currency,
        'subtotal' => $price, 'grand_total' => $price,
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name, 'sku' => $variant->sku,
        'quantity' => '1.0000', 'unit_price' => $price, 'line_total' => $price,
    ]);
    $order->update(['status' => OrderStatus::Delivered, 'fulfilled_at' => now()]);
    $invoice = app(InvoiceCreationService::class)->createFromDeliveredOrder($order, $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);

    return $order->fresh();
}

function companyCodOpeningLayer(ProductVariant $variant, Warehouse $warehouse): void
{
    $receipt = StockMovement::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase, 'quantity_change' => '3.0000',
        'quantity_before' => '0.0000', 'quantity_after' => '3.0000', 'occurred_at' => now(),
    ]);
    app(InventoryLayerService::class)->receive($receipt, '18.0000', 'USD');
}

test('company COD collection moves customer receivable without cash and settlement allocates two orders once', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.settle', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة اختبار التوصيل', 'is_active' => true]);
    $firstOrder = companyCodOrder($actor, $company);
    $secondOrder = companyCodOrder($actor, $company);
    $service = app(DeliveryCompanyReceivableService::class);

    $collectionKey = (string) Str::uuid();
    $first = $service->collect($firstOrder, '20.0000', null, $actor, $collectionKey);
    expect($service->collect($firstOrder, '20.0000', null, $actor, $collectionKey)->is($first))->toBeTrue();
    $second = $service->collect($secondOrder, '20.0000', null, $actor, (string) Str::uuid());
    expect(app(AccountingReportService::class)->currentAging()['receivable:USD']['total'])->toBe('40.0000');

    expect($context['usd_cash']->fresh()->balance)->toBe('0.0000')
        ->and($firstOrder->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(DeliveryCompanyCollection::query()->count())->toBe(2)
        ->and(bcadd('0', (string) OpenItem::query()->where('party_type', $company->getMorphClass())->where('party_id', $company->id)->sum('outstanding_amount'), 4))->toBe('40.0000');
    $this->assertDatabaseHas('journal_entry_lines', [
        'account_id' => AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::DeliveryCompanyReceivables->value)->value('account_id'),
        'debit' => '20.0000',
    ]);
    $key = (string) Str::uuid();
    $settlement = $service->settle($company, $context['usd_cash'], '30.0000', null,
        [$first->id => '20.0000', $second->id => '10.0000'], 'RECEIPT-001', $actor, $key);
    $retry = $service->settle($company, $context['usd_cash'], '30.0000', null,
        [$first->id => '20.0000', $second->id => '10.0000'], 'RECEIPT-001', $actor, $key);
    expect(app(AccountingReportService::class)->currentAging()['receivable:USD']['total'])->toBe('10.0000');

    expect($retry->is($settlement))->toBeTrue()
        ->and($settlement->allocations()->count())->toBe(2)
        ->and($first->companyOpenItem->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($second->companyOpenItem->fresh()->outstanding_amount)->toBe('10.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('30.0000')
        ->and(DeliveryCompanySettlement::query()->count())->toBe(1)
        ->and(SalesInvoice::query()->whereIn('order_id', [$firstOrder->id, $secondOrder->id])->count())->toBe(2);
    expect(fn () => $service->settle($company, $context['usd_cash'], '30.0000', null,
        [$first->id => '10.0000', $second->id => '20.0000'], 'RECEIPT-001', $actor, $key))->toThrow(DomainException::class);
});

test('company settlement rejects over-allocation without touching treasury or open items', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.settle', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة أخرى', 'is_active' => true]);
    $order = companyCodOrder($actor, $company);
    $collection = app(DeliveryCompanyReceivableService::class)->collect($order, '20.0000', null, $actor, (string) Str::uuid());

    expect(fn () => app(DeliveryCompanyReceivableService::class)->settle($company, $context['usd_cash'], '21.0000', null,
        [$collection->id => '21.0000'], 'RECEIPT-002', $actor, (string) Str::uuid()))->toThrow(DomainException::class);

    expect($context['usd_cash']->fresh()->balance)->toBe('0.0000')
        ->and($collection->companyOpenItem->fresh()->outstanding_amount)->toBe('20.0000')
        ->and(DeliveryCompanySettlement::query()->count())->toBe(0);
});

test('SYP company receivable retains its historical USD value and settlement recognizes realized FX', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.settle', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة ليرة', 'is_active' => true]);
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting,
        '2026-12-10', 'سعر موثق عند البيع', $actor);
    $order = companyCodOrder($actor, $company, 'SYP', '2000.0000');
    $collection = app(DeliveryCompanyReceivableService::class)->collect($order, '2000.0000', SypDenomination::New, $actor, (string) Str::uuid());

    expect($collection->functional_amount)->toBe('20.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('0.0000');

    $this->travelTo(CarbonImmutable::parse('2026-12-11 12:00:00'));
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.020000000000', ExchangeRateType::Accounting,
        '2026-12-11', 'سعر موثق عند التسوية', $actor);
    $settlement = app(DeliveryCompanyReceivableService::class)->settle($company, $context['syp_cash'], '2000.0000',
        SypDenomination::New, [$collection->id => '2000.0000'], 'RECEIPT-SYP', $actor, (string) Str::uuid());

    expect($settlement->functional_amount)->toBe('40.0000')
        ->and($settlement->historical_functional_amount)->toBe('20.0000')
        ->and($settlement->fx_journal_entry_id)->not->toBeNull()
        ->and($collection->companyOpenItem->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('2000.0000');
    $this->assertDatabaseHas('journal_entry_lines', [
        'account_id' => AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::RealizedFxGain->value)->value('account_id'),
        'credit' => '20.0000',
    ]);
    $this->travelBack();
});

test('approved delivery fee is one posted expense and offsets company receivable without fictitious cash', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.settle', 'accounting.control-accounts.post', 'expenses.manage'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة الأجر', 'is_active' => true]);
    $order = companyCodOrder($actor, $company);
    $collection = app(DeliveryCompanyReceivableService::class)->collect($order, '20.0000', null, $actor, (string) Str::uuid());
    $expenseAccount = Account::query()->create([
        'code' => 'DC-FEE', 'name' => 'أجور التوصيل', 'type' => AccountType::Expense,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true,
        'allows_posting' => true, 'is_control_account' => false,
    ]);
    $category = ExpenseCategory::factory()->create(['ledger_account_id' => $expenseAccount->id]);
    $key = (string) Str::uuid();

    $settlement = app(DeliveryCompanyReceivableService::class)->settle($company, $context['usd_cash'], '15.0000', null,
        [$collection->id => '20.0000'], 'FEE-RECEIPT-001', $actor, $key, $category, '5.0000');
    $retry = app(DeliveryCompanyReceivableService::class)->settle($company, $context['usd_cash'], '15.0000', null,
        [$collection->id => '20.0000'], 'FEE-RECEIPT-001', $actor, $key, $category, '5.0000');

    expect($retry->is($settlement))->toBeTrue()
        ->and($settlement->feeExpense->status->value)->toBe('posted')
        ->and($settlement->feeExpense->amount)->toBe('5.0000')
        ->and(Expense::query()->count())->toBe(1)
        ->and($context['usd_cash']->fresh()->balance)->toBe('15.0000')
        ->and($collection->companyOpenItem->fresh()->outstanding_amount)->toBe('0.0000');
    $this->assertDatabaseHas('journal_entry_lines', ['account_id' => $expenseAccount->id, 'debit' => '5.0000']);
    expect(app(AccountingReportService::class)->currentAging()['receivable:USD'] ?? null)->toBeNull();
});

test('confirming courier COD report creates one company receivable without courier treasury', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.report', 'delivery.settle', 'delivery.dispatch', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة التقرير', 'is_active' => true]);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => '20.0000']);
    $variant->product->update(['track_inventory' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000',
        'valuation_value' => '18.0000', 'valuation_currency_code' => 'USD',
    ]);
    companyCodOpeningLayer($variant, $warehouse);
    app(InventoryService::class)->reserve($variant, $warehouse, '1.0000');
    $method = ShippingMethod::query()->create(['name' => 'طريقة شركة التقرير', 'delivery_company_id' => $company->id, 'is_active' => true]);
    $order = Order::factory()->create([
        'customer_id' => $customer->id, 'source_warehouse_id' => $warehouse->id,
        'shipping_method_id' => $method->id, 'status' => OrderStatus::Shipped,
        'channel' => 'storefront', 'payment_method' => PaymentMethod::CashOnDelivery,
        'payment_status' => PaymentStatus::Unpaid, 'currency' => 'USD',
        'subtotal' => '20.0000', 'grand_total' => '20.0000',
    ]);
    OrderItem::query()->create([
        'order_id' => $order->id, 'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name, 'sku' => $variant->sku,
        'quantity' => '1.0000', 'unit_price' => '20.0000', 'line_total' => '20.0000',
    ]);
    $courier = Courier::query()->create(['name' => 'مندوب لوجستي', 'phone' => '0933000000']);
    $batch = DeliveryBatch::query()->create(['batch_number' => 'DLV-COMPANY-TEST', 'courier_id' => $courier->id, 'status' => 'dispatched', 'created_by' => $actor->id]);
    $assignment = DeliveryAssignment::query()->create([
        'order_id' => $order->id, 'active_order_id' => $order->id, 'courier_id' => $courier->id,
        'delivery_batch_id' => $batch->id, 'status' => 'dispatched',
    ]);

    $operations = app(DeliveryOperationsService::class);
    $operations->report($assignment, $actor, 'delivered', '20.0000', null, 'تم تسليم الطلب واستلام المبلغ');
    $method->update(['delivery_company_id' => null]);
    expect(fn () => $operations->confirmReport($assignment, $actor))->toThrow(DomainException::class, 'حدد عهدة');
    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)
        ->and(DeliveryCompanyCollection::query()->count())->toBe(0)
        ->and(SalesInvoice::query()->where('order_id', $order->id)->count())->toBe(0);
    $method->update(['delivery_company_id' => $company->id]);
    $operations->confirmReport($assignment, $actor);

    expect($order->fresh()->status)->toBe(OrderStatus::Delivered)
        ->and($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(DeliveryCompanyCollection::query()->where('order_id', $order->id)->count())->toBe(1)
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000')
        ->and($courier->treasuryAccounts()->count())->toBe(0)
        ->and(SalesInvoice::query()->where('order_id', $order->id)->count())->toBe(1);
    expect(fn () => $operations->confirmReport($assignment, $actor))->toThrow(DomainException::class);
    expect(DeliveryCompanyCollection::query()->where('order_id', $order->id)->count())->toBe(1);
});

test('company balance screen restricts access and links a shipping method without changing existing links', function () {
    $this->seed(RolePermissionSeeder::class);
    $viewer = User::factory()->create();
    $admin = User::factory()->create();
    $admin->assignRole('Admin');
    $method = ShippingMethod::query()->create(['name' => 'شركة خارجية', 'is_active' => true]);

    $this->actingAs($viewer)->get(route('admin.delivery.companies'))->assertForbidden();
    $this->actingAs($admin);
    Livewire::test(CompanyScreen::class)
        ->set('companyName', 'الشركة الأولى')
        ->set('shippingMethodId', (string) $method->id)
        ->call('saveCompany')->assertHasNoErrors();

    $this->get(route('admin.delivery.companies'))->assertSee('ذمم شركات التوصيل')->assertSee('الشركة الأولى');
    expect($method->fresh()->deliveryCompany->name)->toBe('الشركة الأولى');
});

test('a remaining customer balance can still be collected into the store after a partial company collection', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'accounting.control-accounts.post'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $company = DeliveryCompany::query()->create(['name' => 'شركة التحصيل الجزئي', 'is_active' => true]);
    $order = companyCodOrder($actor, $company);
    $collection = app(DeliveryCompanyReceivableService::class)->collect($order, '8.0000', null, $actor, (string) Str::uuid());

    app(CodCollectionService::class)->collectForStore($order, $context['usd_cash'], '12.0000', $actor, (string) Str::uuid());

    expect($order->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($order->salesInvoice->fresh()->paid_total)->toBe('20.0000')
        ->and($collection->companyOpenItem->fresh()->outstanding_amount)->toBe('8.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('12.0000');
});

test('COD shipping availability requires an active linked delivery company and currency area', function () {
    $settings = Mockery::mock(StorefrontSettings::class);
    $settings->shouldReceive('getManaged')->with('storefront.payment.cod_enabled', '1')->andReturn('1');
    $availability = new StorefrontPaymentAvailability($settings);
    $method = ShippingMethod::query()->create(['name' => 'شحن اختبار', 'is_active' => true]);
    ShippingArea::query()->create(['shipping_method_id' => $method->id, 'name' => 'منطقة اختبار', 'price' => '1.0000', 'currency_code' => 'USD', 'is_active' => true]);
    expect($availability->codAvailableForShipping('USD', $method->id))->toBeFalse();
    $company = DeliveryCompany::query()->create(['name' => 'شركة اختبار الإتاحة', 'is_active' => true]);
    $method->update(['delivery_company_id' => $company->id]);
    expect($availability->codAvailableForShipping('USD', $method->id))->toBeTrue()
        ->and($availability->codAvailableForShipping('SYP', $method->id))->toBeFalse();
    $company->update(['is_active' => false]);
    expect($availability->codAvailableForShipping('USD', $method->id))->toBeFalse();
});

test('period revaluation posts delivery company exposure to its own control account', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    foreach (['orders.update', 'delivery.confirm', 'delivery.settle', 'accounting.control-accounts.post', 'accounting.accounts.manage', 'accounting.periods.manage', 'accounting.periods.override'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00'));
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting,
        '2026-12-10', 'سعر عند البيع', $actor);
    $company = DeliveryCompany::query()->create(['name' => 'شركة إعادة التقييم', 'is_active' => true]);
    $order = companyCodOrder($actor, $company, 'SYP', '2000.0000');
    $collection = app(DeliveryCompanyReceivableService::class)->collect($order, '2000.0000', SypDenomination::New, $actor, (string) Str::uuid());
    foreach ([FinancialAccountPurpose::UnrealizedFxGain, FinancialAccountPurpose::UnrealizedFxLoss] as $purpose) {
        if (! AccountingAccountMapping::query()->where('purpose', $purpose->value)->exists()) {
            $account = Account::query()->create([
                'code' => 'DC-'.$purpose->name, 'name' => $purpose->label(), 'type' => $purpose->accountType(),
                'normal_balance' => $purpose->normalBalance(), 'is_active' => true,
                'allows_posting' => true, 'is_control_account' => false,
            ]);
            app(AccountingAccountMappingService::class)->configure($purpose->value, $account->id, $actor);
        }
    }
    $period = FinancialPeriod::query()->whereDate('starts_on', '<=', '2026-12-10')
        ->whereDate('ends_on', '>=', '2026-12-11')->firstOrFail();
    $this->travelTo(CarbonImmutable::parse($period->ends_on->toDateString().' 12:00:00'));
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.020000000000', ExchangeRateType::Accounting,
        $period->ends_on->toDateString(), 'سعر نهاية الفترة', $actor);
    app(FinancialPeriodService::class)->changeStatus($period, FinancialPeriodStatus::SoftClosed, $actor);
    $entry = app(MonetaryRevaluationService::class)->revalue($period, $actor);
    $companyAccountId = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::DeliveryCompanyReceivables->value)->value('account_id');
    $customerAccountId = AccountingControlAccount::query()->where('purpose', ControlAccountPurpose::Receivables->value)->value('account_id');
    expect($entry)->not->toBeNull()
        ->and($collection->companyOpenItem->fresh()->outstanding_functional_amount)->toBe('40.0000')
        ->and($entry->lines()->where('account_id', $customerAccountId)->exists())->toBeFalse();
    $this->assertDatabaseHas('journal_entry_lines', ['journal_entry_id' => $entry->id, 'account_id' => $companyAccountId, 'debit' => '20.0000']);
    $this->travelBack();
});
