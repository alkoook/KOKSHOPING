<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\FundOwnership;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SypDenomination;
use App\Livewire\Admin\PurchaseInvoices\Show as PurchaseInvoiceShow;
use App\Livewire\Admin\SalesInvoices\Show as SalesInvoiceShow;
use App\Models\Account;
use App\Models\AccountingConfiguration;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\InventoryInspection;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\PurchaseReturn;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingControlAccountService;
use App\Services\AccountingReportService;
use App\Services\ExchangeRateService;
use App\Services\FinancialPeriodService;
use App\Services\InventoryInspectionService;
use App\Services\InventoryLayerService;
use App\Services\InvoiceCreationService;
use App\Services\MonetaryRevaluationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceService;
use App\Services\TreasuryService;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

function prepareReturnAccounts(User $actor, bool $quarantine = true): array
{
    $context = PaymentIntegrationTestContext::configure($actor);
    foreach (['sales.refund', 'purchases.return'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    $definitions = [
        'returns' => ['R-4100', AccountType::Revenue, NormalBalance::Debit, false],
        'loss' => ['R-5100', AccountType::Expense, NormalBalance::Debit, false],
        'refund' => ['R-2200', AccountType::Liability, NormalBalance::Credit, true],
        'quarantine' => ['R-1310', AccountType::Asset, NormalBalance::Debit, true],
    ];
    $accounts = [];
    foreach ($definitions as $name => [$code, $type, $balance, $control]) {
        $accounts[$name] = Account::query()->create([
            'code' => $code, 'name' => $code, 'type' => $type, 'normal_balance' => $balance,
            'is_active' => true, 'allows_posting' => ! $control, 'is_control_account' => $control,
        ]);
    }
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $accounts['returns']->id, $actor);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::InventoryLossesAndAdjustments->value, $accounts['loss']->id, $actor);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::CustomerRefundsPayable, $accounts['refund'], $actor);
    if ($quarantine) {
        app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::QuarantinedInventory, $accounts['quarantine'], $actor);
    }

    return $context;
}

function prepareReturnLayer(Warehouse $warehouse, ProductVariant $variant, string $quantity, string $value): void
{
    $receipt = StockMovement::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase,
        'quantity_change' => $quantity, 'quantity_before' => '0.0000',
        'quantity_after' => $quantity, 'occurred_at' => now(),
    ]);
    app(InventoryLayerService::class)->receive($receipt, $value, 'USD');
}

test('paid sale creates partial credit notes and only confirmed cash refunds reduce treasury', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor, quarantine: false);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '8.0000', 'price' => '20.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '80.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '10.0000', '80.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '40.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());

    $key = (string) Str::uuid();
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'فحص العميل وإرجاع البضاعة', $key,
        [$invoice->items->first()->id => 'sellable']);

    expect($return->total)->toBe('20.0000')->and($return->refund_liability)->toBe('20.0000')
        ->and($return->items->first()->functional_cost)->toBe('8.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('9.0000')
        ->and(InventoryLevel::query()->firstOrFail()->valuation_value)->toBe('72.0000')
        ->and(app(ReturnService::class)->postSaleReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'فحص العميل وإرجاع البضاعة', $key, [$invoice->items->first()->id => 'sellable'])->id)->toBe($return->id);
    $entry = JournalEntry::query()->findOrFail($return->journal_entry_id);
    expect(bcadd((string) $entry->lines()->sum('debit'), '0', 4))->toBe('28.0000')
        ->and(bcadd((string) $entry->lines()->sum('credit'), '0', 4))->toBe('28.0000');

    expect($context['usd_cash']->fresh()->is_active)->toBeTrue()
        ->and($context['usd_cash']->fund_ownership)->toBe(FundOwnership::Platform)
        ->and($context['usd_cash']->currency_code)->toBe('USD')
        ->and($invoice->currency)->toBe('USD')
        ->and(AccountingConfiguration::query()->where('singleton_key', 1)->value('functional_currency_code'))->toBe('USD');

    Livewire::actingAs($actor)->test(SalesInvoiceShow::class, ['invoice' => $invoice])
        ->assertSee('رد مستحق للعميل')
        ->set('selectedReturnId', (string) $return->id)
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->set('refundAmount', '20.0000')
        ->set('refundReference', 'CASH-RECEIPT-001')
        ->set('refundConfirmed', true)
        ->call('refund')
        ->assertHasNoErrors();
    expect(Payment::query()->where('direction', 'outgoing')->count())->toBe(1)
        ->and($return->fresh()->refund_total)->toBe('20.0000')
        ->and($invoice->fresh()->refunded_total)->toBe('20.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('20.0000');
});

test('foreign-currency customer refund realizes the difference between liability and treasury carrying values', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor, quarantine: false);
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.100000000000', ExchangeRateType::Accounting, today()->toDateString(), 'اختبار سعر الرد', $actor);
    app(TreasuryService::class)->deposit($context['syp_cash'], '200.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $rate, SypDenomination::New);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '8.0000', 'price' => '200.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '2.0000', 'valuation_quantity' => '2.0000', 'valuation_value' => '16.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '2.0000', '16.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'SYP',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '200.0000']], $actor, sypDenomination: SypDenomination::New);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '200.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);
    $itemId = $invoice->items->first()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'رد سلعة مفحوصة للعميل', (string) Str::uuid(), [$itemId => 'sellable']);
    $laterRate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.200000000000', ExchangeRateType::Accounting, today()->toDateString(), 'اختبار سعر لاحق', $actor);
    app(TreasuryService::class)->deposit($context['syp_cash'], '200.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $laterRate, SypDenomination::New);

    $key = (string) Str::uuid();
    $payment = app(ReturnService::class)->refundSaleReturn($return, $context['syp_cash'], '200.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'SYP-REFUND-001', $key, true);
    $movement = TreasuryMovement::query()->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->firstOrFail();
    $lines = $movement->journalEntry->lines()->with('account')->get();

    expect($return->fresh()->refund_total)->toBe('200.0000')
        ->and($context['syp_cash']->fresh()->functional_balance)->toBe('53.3333')
        ->and($lines->sum(fn ($line) => (float) $line->debit))->toBe(26.6667)
        ->and($lines->sum(fn ($line) => (float) $line->credit))->toBe(26.6667)
        ->and($lines->firstWhere('account_id', app(AccountingControlAccountService::class)->account(ControlAccountPurpose::RealizedFxLoss)->id)?->debit)->toBe('6.6667');
    expect(app(ReturnService::class)->refundSaleReturn($return, $context['syp_cash'], '200.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'SYP-REFUND-001', $key, true)->id)->toBe($payment->id);
});

test('purchase debit note uses discounted historical receipt cost and records supplier reimbursement', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $invoice = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_cost' => '10.0000']], $actor, discountTotal: '2.0000');
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    app(TreasuryService::class)->deposit($context['usd_cash'], '18.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '18.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());

    $return = app(ReturnService::class)->postPurchaseReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'إعادة قطعة للمورد بعد الفحص', (string) Str::uuid());

    expect($return->total)->toBe('9.0000')->and($return->reimbursement_due)->toBe('9.0000')
        ->and($return->items->first()->functional_cost)->toBe('9.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('1.0000')
        ->and(InventoryLevel::query()->firstOrFail()->valuation_value)->toBe('9.0000');
    Livewire::actingAs($actor)->test(PurchaseInvoiceShow::class, ['invoice' => $invoice])
        ->assertSee('تحصيل تعويض المورد')
        ->set('reimbursementReturnId', (string) $return->id)
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->set('reimbursementAmount', '9.0000')
        ->set('reimbursementMethod', 'cash')
        ->set('reimbursementReference', 'BANK-CREDIT-001')
        ->set('reimbursementConfirmed', true)
        ->call('receiveReimbursement')
        ->assertHasNoErrors();
    expect(Payment::query()->where('direction', 'incoming')->count())->toBe(1)
        ->and($return->fresh()->reimbursed_total)->toBe('9.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('9.0000');
});

test('purchase invoice shows the accounting payable after an unpaid supplier return', function () {
    $actor = User::factory()->create();
    prepareReturnAccounts($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $invoice = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_cost' => '10.0000']], $actor);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    app(ReturnService::class)->postPurchaseReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'إعادة قطعة للمورد بعد الفحص', (string) Str::uuid());

    Livewire::actingAs($actor)->test(PurchaseInvoiceShow::class, ['invoice' => $invoice->fresh()])
        ->assertSeeHtml('dir="ltr">10.00</p></article></section>');
    expect(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('10.0000');
});

test('payables aging normalizes old Syrian pound purchase returns', function () {
    $actor = User::factory()->create();
    prepareReturnAccounts($actor);
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.006666666666', ExchangeRateType::Accounting, today()->toDateString(), 'Local test rate', $actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $invoice = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'SYP',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_cost' => '100000.0000']], $actor, sypDenomination: SypDenomination::New);
    $invoice->update(['syp_denomination' => SypDenomination::Old]);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    app(ReturnService::class)->postPurchaseReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'Local test return', (string) Str::uuid());

    expect(app(AccountingReportService::class)->currentAging()['payable:SYP']['total'])->toBe('1000.0000');
});

test('foreign-currency supplier reimbursement realizes FX gain without changing historical inventory cost', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor);
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.100000000000', ExchangeRateType::Accounting, today()->toDateString(), 'تكلفة شراء تاريخية', $actor);
    app(TreasuryService::class)->deposit($context['syp_cash'], '200.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $rate, SypDenomination::New);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true]);
    $invoice = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'SYP',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => '200.0000']], $actor, sypDenomination: SypDenomination::New);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '200.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);
    $return = app(ReturnService::class)->postPurchaseReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'إعادة صنف للمورد بعد الاستلام', (string) Str::uuid());
    $newRate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.200000000000', ExchangeRateType::Accounting, today()->toDateString(), 'سعر قبض التعويض', $actor);

    $payment = app(ReturnService::class)->reimbursePurchaseReturn($return, $context['syp_cash'], '200.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'SYP-REIMBURSE-001', (string) Str::uuid(), true);
    $movement = TreasuryMovement::query()->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->firstOrFail();
    $lines = $movement->journalEntry->lines()->get();

    expect($newRate->rate)->toBe('0.200000000000')
        ->and($return->fresh()->reimbursed_total)->toBe('200.0000')
        ->and($movement->functional_amount)->toBe('40.0000')
        ->and($lines->firstWhere('account_id', app(AccountingControlAccountService::class)->account(ControlAccountPurpose::RealizedFxGain)->id)?->credit)->toBe('20.0000')
        ->and(InventoryLevel::query()->firstOrFail()->valuation_value)->toBe('0.0000');
});

test('quarantined and damaged partial returns never become sellable stock and remain balanced', function () {
    $actor = User::factory()->create();
    prepareReturnAccounts($actor);
    Permission::findOrCreate('inventory.adjust', 'web');
    $actor->givePermissionTo('inventory.adjust');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '8.0000', 'price' => '20.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '4.0000', 'valuation_quantity' => '4.0000', 'valuation_value' => '32.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '4.0000', '32.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $itemId = $invoice->items->first()->id;

    $quarantine = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'فحص مرتجع وعزله', (string) Str::uuid(), [$itemId => 'quarantined']);
    $damaged = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع تالف بعد الفحص', (string) Str::uuid(), [$itemId => 'damaged']);

    expect($quarantine->items->first()->disposition)->toBe('quarantined')
        ->and($damaged->items->first()->disposition)->toBe('damaged')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('2.0000')
        ->and(InventoryLevel::query()->firstOrFail()->valuation_value)->toBe('16.0000')
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000');
    foreach ([$quarantine, $damaged] as $return) {
        $entry = JournalEntry::query()->findOrFail($return->journal_entry_id);
        expect((string) $entry->lines()->sum('debit'))->toBe((string) $entry->lines()->sum('credit'));
    }

    $item = $quarantine->items->first();
    Livewire::actingAs($actor)->test(SalesInvoiceShow::class, ['invoice' => $invoice])->assertSee('فحص المخزون المعزول');
    $key = (string) Str::uuid();
    $released = app(InventoryInspectionService::class)->inspect($item, '0.5000', 'release', 'فحص ثانٍ أثبت سلامة نصف الكمية', $actor, $key);
    expect($released->functional_cost)->toBe('4.0000')
        ->and($released->stock_movement_id)->not->toBeNull()
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('2.5000')
        ->and(InventoryLevel::query()->firstOrFail()->valuation_value)->toBe('20.0000')
        ->and(app(InventoryInspectionService::class)->inspect($item, '0.5000', 'release', 'فحص ثانٍ أثبت سلامة نصف الكمية', $actor, $key)->id)->toBe($released->id);
    $actor->revokePermissionTo('inventory.adjust');
    expect(fn () => app(InventoryInspectionService::class)->inspect($item, '0.5000', 'write_off', 'فحص ثانٍ أثبت تلف بقية الكمية', $actor, (string) Str::uuid()))
        ->toThrow(DomainException::class);
    expect(InventoryInspection::query()->count())->toBe(1);
    $actor->givePermissionTo('inventory.adjust');
    Livewire::actingAs($actor)->test(SalesInvoiceShow::class, ['invoice' => $invoice])
        ->set('inspectionItemId', (string) $item->id)
        ->set('inspectionQuantity', '0.5000')
        ->set('inspectionOutcome', 'write_off')
        ->set('inspectionReason', 'فحص ثانٍ أثبت تلف بقية الكمية')
        ->call('inspectReturn')
        ->assertHasNoErrors();
    $writtenOff = InventoryInspection::query()->where('outcome', 'write_off')->firstOrFail();
    expect($writtenOff->functional_cost)->toBe('4.0000')
        ->and($writtenOff->stock_movement_id)->toBeNull()
        ->and(InventoryInspection::query()->count())->toBe(2)
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('2.5000');
    expect(fn () => app(InventoryInspectionService::class)->inspect($item, '0.1000', 'release', 'فحص ثالث بعد تصفية الرصيد', $actor, (string) Str::uuid()))
        ->toThrow(DomainException::class);
});

test('unauthorized and unconfirmed return refunds leave every financial table unchanged', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '5.0000', 'price' => '15.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '2.0000', 'valuation_quantity' => '2.0000', 'valuation_value' => '10.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '2.0000', '10.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '15.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '15.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    $itemId = $invoice->items->first()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع عميل موثق', (string) Str::uuid(), [$itemId => 'sellable']);
    $paymentsBefore = Payment::query()->count();
    $balanceBefore = $context['usd_cash']->fresh()->balance;

    expect(fn () => app(ReturnService::class)->refundSaleReturn($return, $context['usd_cash'], '15.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'CASH-001', (string) Str::uuid(), false))
        ->toThrow(DomainException::class);
    expect(Payment::query()->count())->toBe($paymentsBefore)
        ->and($context['usd_cash']->fresh()->balance)->toBe($balanceBefore)
        ->and($return->fresh()->refund_total)->toBe('0.0000');
    $actor->revokePermissionTo('sales.refund');
    expect(fn () => app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع آخر', (string) Str::uuid(), [$itemId => 'sellable']))
        ->toThrow(DomainException::class);
    expect(SalesReturn::query()->count())->toBe(1);
});

test('cross-currency sale refund settles the original liability and books realized treasury FX', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor, quarantine: false);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '5.0000', 'price' => '20.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '2.0000', 'valuation_quantity' => '2.0000', 'valuation_value' => '10.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '2.0000', '10.0000');
    $rateService = app(ExchangeRateService::class);
    $initialRate = $rateService->record('SYP', 'USD', '0.050000000000', ExchangeRateType::Accounting, today()->toDateString(), 'رصيد خزينة قديم', $actor);
    app(TreasuryService::class)->deposit($context['syp_cash'], '200.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $initialRate, SypDenomination::New);
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '20.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '20.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    $itemId = $invoice->items->first()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل بعد قبض موثق', (string) Str::uuid(), [$itemId => 'sellable']);
    $rateService->record('SYP', 'USD', '0.100000000000', ExchangeRateType::Accounting, today()->toDateString(), 'سعر صرف يوم الرد', $actor);
    $key = (string) Str::uuid();

    expect(fn () => app(ReturnService::class)->refundSaleReturn($return, $context['syp_cash'], '20.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'CROSS-REFUND-1', $key, true))
        ->toThrow(DomainException::class, 'المبلغ الفعلي');
    $payment = app(ReturnService::class)->refundSaleReturn($return, $context['syp_cash'], '20.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'CROSS-REFUND-1', $key, true, '200.0000');
    $movement = TreasuryMovement::query()->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->firstOrFail();
    $entry = $movement->journalEntry;

    expect($payment->currency)->toBe('USD')
        ->and($payment->amount)->toBe('20.0000')
        ->and($movement->normalized_amount)->toBe('200.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('0.0000')
        ->and($return->fresh()->refund_total)->toBe('20.0000')
        ->and($entry->lines()->sum('debit'))->toEqual($entry->lines()->sum('credit'))
        ->and($entry->lines()->where('account_id', app(AccountingControlAccountService::class)->account(ControlAccountPurpose::RealizedFxGain)->id)->value('credit'))->toBe('10.0000')
        ->and(app(ReturnService::class)->refundSaleReturn($return, $context['syp_cash'], '20.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'CROSS-REFUND-1', $key, true, '200.0000')->id)->toBe($payment->id);
});

test('cross-currency supplier reimbursement records document and treasury amounts separately', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor, quarantine: false);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '20.0000', 'price' => '30.0000']);
    app(TreasuryService::class)->deposit($context['usd_cash'], '20.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());
    $invoice = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => '20.0000']], $actor);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '20.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    $return = app(ReturnService::class)->postPurchaseReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'إعادة البضاعة للمورد بعد سدادها', (string) Str::uuid());
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.100000000000', ExchangeRateType::Accounting, today()->toDateString(), 'سعر قبض المورد', $actor);

    $payment = app(ReturnService::class)->reimbursePurchaseReturn($return, $context['syp_cash'], '20.0000', PaymentMethod::Cash, $actor, today()->toDateString(), 'CROSS-SUPPLIER-1', (string) Str::uuid(), true, '200.0000');
    $movement = TreasuryMovement::query()->where('source_type', $payment->getMorphClass())->where('source_id', $payment->id)->firstOrFail();

    expect($payment->currency)->toBe('USD')
        ->and($return->fresh()->reimbursed_total)->toBe('20.0000')
        ->and($movement->normalized_amount)->toBe('200.0000')
        ->and($movement->functional_amount)->toBe('20.0000')
        ->and($movement->journalEntry->lines()->sum('debit'))->toEqual($movement->journalEntry->lines()->sum('credit'));
});

test('foreign treasury is revalued once before audited period closing', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor, quarantine: false);
    foreach (['accounting.periods.manage', 'accounting.periods.override'] as $permission) {
        Permission::findOrCreate($permission, 'web');
        $actor->givePermissionTo($permission);
    }
    foreach ([[FinancialAccountPurpose::UnrealizedFxGain, 'R-4250', AccountType::Revenue, NormalBalance::Credit], [FinancialAccountPurpose::UnrealizedFxLoss, 'R-5250', AccountType::Expense, NormalBalance::Debit]] as [$purpose, $code, $type, $balance]) {
        $account = Account::query()->create(['code' => $code, 'name' => $code, 'type' => $type, 'normal_balance' => $balance, 'is_active' => true, 'allows_posting' => true]);
        app(AccountingAccountMappingService::class)->configure($purpose->value, $account->id, $actor);
    }
    $period = FinancialPeriod::query()->firstOrFail();
    $period->update(['ends_on' => today()->toDateString()]);
    $rates = app(ExchangeRateService::class);
    $initialRate = $rates->record('SYP', 'USD', '0.050000000000', ExchangeRateType::Accounting, today()->toDateString(), 'سعر إيداع نقدي', $actor);
    app(TreasuryService::class)->deposit($context['syp_cash'], '200.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid(), $initialRate, SypDenomination::New);
    $rates->record('SYP', 'USD', '0.100000000000', ExchangeRateType::Accounting, today()->toDateString(), 'سعر إقفال الفترة', $actor);
    $periods = app(FinancialPeriodService::class);
    $periods->changeStatus($period, FinancialPeriodStatus::SoftClosed, $actor, 'مراجعة نهاية الفترة');

    expect(fn () => $periods->changeStatus($period->fresh(), FinancialPeriodStatus::Closed, $actor, 'إغلاق قبل التقييم'))
        ->toThrow(DomainException::class, 'revaluation');
    $entry = app(MonetaryRevaluationService::class)->revalue($period, $actor);

    expect($entry)->not->toBeNull()
        ->and($context['syp_cash']->fresh()->functional_balance)->toBe('20.0000')
        ->and(app(TreasuryService::class)->reconcile($context['syp_cash'])['functional_balance_matches_movements'])->toBeTrue()
        ->and($entry->lines()->sum('debit'))->toEqual($entry->lines()->sum('credit'))
        ->and(app(MonetaryRevaluationService::class)->revalue($period, $actor)?->id)->toBe($entry->id);
    expect($periods->changeStatus($period->fresh(), FinancialPeriodStatus::Closed, $actor, 'إغلاق بعد التقييم')->status)
        ->toBe(FinancialPeriodStatus::Closed);
});

test('Arabic invoice screens post sale and purchase returns with their original inventory costs', function () {
    $actor = User::factory()->create();
    prepareReturnAccounts($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '5.0000', 'price' => '15.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '3.0000', 'valuation_quantity' => '3.0000', 'valuation_value' => '15.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '3.0000', '15.0000');
    $sale = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '15.0000']], $actor);
    app(SalesInvoiceService::class)->post($sale, $actor, true);
    $itemId = $sale->items->first()->id;

    Livewire::actingAs($actor)->test(SalesInvoiceShow::class, ['invoice' => $sale])
        ->assertSee('إنشاء مرتجع وإشعار دائن')
        ->set('returnReason', 'إرجاع قطعة بعد فحصها')
        ->set('returnQuantities', [$itemId => '1.0000'])
        ->set('returnDispositions', [$itemId => 'sellable'])
        ->call('createReturn')
        ->assertHasNoErrors();
    expect(SalesReturn::query()->count())->toBe(1);

    $purchase = app(InvoiceCreationService::class)->createPurchase(Supplier::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => '5.0000']], $actor);
    app(PurchaseInvoiceService::class)->post($purchase, $actor, true);
    $purchaseItemId = $purchase->items->first()->id;
    Livewire::actingAs($actor)->test(PurchaseInvoiceShow::class, ['invoice' => $purchase])
        ->assertSee('إنشاء مرتجع مورد وإشعار مدين')
        ->set('returnReason', 'رد القطعة إلى المورد بعد الفحص')
        ->set('returnQuantities', [$purchaseItemId => '1.0000'])
        ->call('createReturn')
        ->assertHasNoErrors();
    expect(PurchaseReturn::query()->count())->toBe(1);
});

test('remaining receivable can be paid after an unpaid partial credit note', function () {
    $actor = User::factory()->create();
    $context = prepareReturnAccounts($actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000', 'price' => '20.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '4.0000', 'valuation_quantity' => '4.0000', 'valuation_value' => '24.0000', 'valuation_currency_code' => 'USD']);
    prepareReturnLayer($warehouse, $variant, '4.0000', '24.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $itemId = $invoice->items->first()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع جزئي موثق', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->refund_liability)->toBe('0.0000')
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('20.0000');
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '20.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    expect($invoice->fresh()->paid_total)->toBe('20.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000');
});
