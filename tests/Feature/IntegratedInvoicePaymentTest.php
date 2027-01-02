<?php

use App\Enums\ControlAccountPurpose;
use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use App\Enums\TreasuryMovementType;
use App\Livewire\Admin\Customers\Debts as CustomerDebts;
use App\Livewire\Admin\SalesInvoices\Show;
use App\Livewire\Admin\Suppliers\Debts as SupplierDebts;
use App\Models\BackgroundTask;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingConfigurationService;
use App\Services\AccountingControlAccountService;
use App\Services\AccountingPostingService;
use App\Services\AuditService;
use App\Services\CurrencyConversionService;
use App\Services\DocumentNumberService;
use App\Services\ExchangeRateService;
use App\Services\FinancialExportWriter;
use App\Services\InvoiceCreationService;
use App\Services\MerchantDebtService;
use App\Services\PaymentAllocationService;
use App\Services\PaymentService;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use App\Services\TreasuryService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;
use Tests\Support\ValuedInventoryFixture;

function integratedPaymentSale(User $actor, ?Customer $customer = null, string $amount = '100.0000', string $currency = 'USD', ?SypDenomination $denomination = null): SalesInvoice
{
    $customer ??= Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '10.0000', 'price' => $amount]);
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => '50.0000', 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(
        $customer,
        $warehouse,
        today()->toDateString(),
        $currency,
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => $amount]],
        $actor,
        sypDenomination: $denomination === SypDenomination::Old ? SypDenomination::New : $denomination,
    );
    if ($denomination === SypDenomination::Old) {
        $invoice->update(['syp_denomination' => SypDenomination::Old]);
    }

    return app(SalesInvoiceService::class)->post($invoice, $actor, true);
}

function integratedPaymentPurchase(User $actor, string $amount = '100.0000', string $currency = 'USD'): PurchaseInvoice
{
    $supplier = Supplier::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null]);
    $variant->product->update(['track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '0.0000']);
    $invoice = app(InvoiceCreationService::class)->createPurchase(
        $supplier,
        $warehouse,
        today()->toDateString(),
        $currency,
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_cost' => $amount]],
        $actor,
    );

    return app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
}

function paymentRate(string $base, string $quote, string $value, User $actor): ExchangeRate
{
    return app(ExchangeRateService::class)->record($base, $quote, $value, ExchangeRateType::Accounting, today()->toDateString(), 'Explicit payment test rate', $actor);
}

it('shows merchant customer debt from posted open items and actual receipts', function () {
    $actor = User::factory()->create(['is_active' => true]);
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('customers.manage', 'web');
    $actor->givePermissionTo('customers.manage');
    $customer = Customer::factory()->create(['name' => 'المكتبة المركزية']);
    $invoice = integratedPaymentSale($actor, $customer, '200.0000');

    $initial = app(MerchantDebtService::class)->parties(true)->first();
    expect($initial->name)->toBe('المكتبة المركزية')
        ->and(bccomp((string) $initial->invoiced, '200.0000', 4))->toBe(0)
        ->and(bccomp((string) $initial->remaining, '200.0000', 4))->toBe(0)
        ->and(bccomp((string) $initial->paid, '0.0000', 4))->toBe(0);

    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '50.0000', PaymentMethod::Cash, $actor, now()->toDateTimeString(), (string) Str::uuid());
    $updated = app(MerchantDebtService::class)->parties(true)->first();
    expect(bccomp((string) $updated->paid, '50.0000', 4))->toBe(0)
        ->and(bccomp((string) $updated->remaining, '150.0000', 4))->toBe(0);

    Storage::fake('local');
    Bus::fake();
    Livewire::actingAs($actor)->test(CustomerDebts::class)
        ->assertSee('المكتبة المركزية')->assertSee('150.00')
        ->set('search', 'المكتبة المركزية')->call('requestExport', 'xlsx')->assertHasNoErrors();
    $task = BackgroundTask::query()->where('kind', 'merchant_customer_debts')->firstOrFail();
    $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
    $sheet = IOFactory::load(Storage::disk('local')->path($path))->getActiveSheet();
    expect($sheet->getCell('A3')->getValue())->toBe('المكتبة المركزية')
        ->and(bccomp((string) $sheet->getCell('E3')->getValue(), '150.0000', 4))->toBe(0);
});

it('shows supplier payables separately by currency with a direct invoice payment link', function () {
    $actor = User::factory()->create(['is_active' => true]);
    PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('suppliers.manage', 'web');
    $actor->givePermissionTo('suppliers.manage');
    $invoice = integratedPaymentPurchase($actor, '75.0000');
    $debt = app(MerchantDebtService::class)->parties(false)->first();

    expect($debt->party_id)->toBe($invoice->supplier_id)
        ->and(bccomp((string) $debt->remaining, '75.0000', 4))->toBe(0);
    Livewire::actingAs($actor)->test(SupplierDebts::class)
        ->assertSee($invoice->supplier->name)
        ->assertSee($invoice->invoice_number)
        ->assertSee('دفع');
});

it('records full and partial customer receipts once and reconciles invoice, settlement, treasury and ledger', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $invoice = integratedPaymentSale($actor);
    $service = app(PaymentService::class);
    $firstKey = (string) Str::uuid();
    $firstDate = today()->setTime(10, 0)->toDateTimeString();

    $partial = $service->registerInvoicePayment($invoice, $context['usd_cash'], '40.0000', PaymentMethod::Cash, $actor, $firstDate, $firstKey, reference: 'RCPT-1');
    $retry = $service->registerInvoicePayment($invoice, $context['usd_cash'], '40.0000', PaymentMethod::Cash, $actor, $firstDate, $firstKey, reference: 'RCPT-1');

    expect($retry->is($partial))->toBeTrue()
        ->and($invoice->fresh()->paid_total)->toBe('40.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::PartiallyPaid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('60.0000')
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(1)
        ->and(SettlementPayment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1)
        ->and($partial->settlement_payment_id)->toBe($partial->settlementPayment->id);

    expect(fn () => $service->registerInvoicePayment($invoice, $context['usd_cash'], '39.0000', PaymentMethod::Cash, $actor, $firstDate, $firstKey, reference: 'RCPT-1'))
        ->toThrow(DomainException::class, 'idempotency key was reused');

    $service->registerInvoicePayment($invoice, $context['usd_cash'], '60.0000', PaymentMethod::Cash, $actor, today()->setTime(11, 0)->toDateTimeString(), (string) Str::uuid());
    $paymentEntry = JournalEntry::query()->where('source_type', $partial->settlementPayment->getMorphClass())->firstOrFail();
    $allocationEntry = $partial->settlementPayment->allocations()->firstOrFail()->journalEntry;

    expect($invoice->fresh()->paid_total)->toBe('100.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(2)
        ->and(SettlementPayment::query()->count())->toBe(2)
        ->and(PaymentAllocation::query()->count())->toBe(2)
        ->and($context['usd_cash']->refresh()->balance)->toBe('100.0000')
        ->and($paymentEntry->lines()->where('account_id', $invoice->customer->id)->exists())->toBeFalse()
        ->and($allocationEntry->lines()->where('account_id', SalesInvoiceAccountingTestContext::configure($actor)['revenue']->id)->exists())->toBeFalse()
        ->and(app(TreasuryService::class)->reconcile($context['usd_cash'])['ledger_matches_functional_balance'])->toBeTrue();
});

it('settles supplier payables in installments and prevents treasury overdrafts', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $invoice = integratedPaymentPurchase($actor, '80.0000');
    app(TreasuryService::class)->deposit($context['usd_cash'], '100.0000', today()->toDateString(), $context['capital'], $actor, (string) Str::uuid());
    $service = app(PaymentService::class);

    $service->registerInvoicePayment($invoice, $context['usd_cash'], '30.0000', PaymentMethod::Cash, $actor, today()->setTime(10, 0)->toDateTimeString(), (string) Str::uuid());
    $service->registerInvoicePayment($invoice, $context['usd_cash'], '50.0000', PaymentMethod::Cash, $actor, today()->setTime(11, 0)->toDateTimeString(), (string) Str::uuid());

    expect($invoice->fresh()->paid_total)->toBe('80.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('settled')
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(2)
        ->and(SettlementPayment::query()->where('direction', 'disbursement')->count())->toBe(2)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentDisbursement)->count())->toBe(2)
        ->and($context['usd_cash']->refresh()->balance)->toBe('20.0000')
        ->and(app(TreasuryService::class)->reconcile($context['usd_cash'])['ledger_matches_functional_balance'])->toBeTrue();

    expect(fn () => $service->registerInvoicePayment($invoice, $context['usd_cash'], '1.0000', PaymentMethod::Cash, $actor, today()->setTime(12, 0)->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'exceeds this invoice’s verified outstanding balance');
});

it('settles a USD receivable from SYP with explicit accounting rates and preserves realized FX', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $invoice = integratedPaymentSale($actor, amount: '50.0000');
    $rate = paymentRate('SYP', 'USD', '0.010000000000', $actor);

    $payment = app(PaymentService::class)->registerInvoicePayment(
        $invoice,
        $context['syp_cash'],
        '3000.0000',
        PaymentMethod::Cash,
        $actor,
        today()->setTime(10, 0)->toDateTimeString(),
        (string) Str::uuid(),
        SypDenomination::New,
    );
    $allocation = $payment->settlementPayment->allocations()->firstOrFail();

    expect($payment->currency)->toBe('SYP')
        ->and($payment->amount)->toBe('3000.0000')
        ->and($payment->settlementPayment->exchange_rate_id)->toBe($rate->id)
        ->and($payment->settlementPayment->exchange_rate_snapshot)->toBe('0.010000000000')
        ->and($allocation->payment_amount)->toBe('3000.0000')
        ->and($allocation->document_amount)->toBe('30.0000')
        ->and($allocation->settlement_exchange_rate_snapshot)->toBe('0.010000000000')
        ->and($invoice->fresh()->paid_total)->toBe('30.0000')
        ->and($context['syp_cash']->refresh()->balance)->toBe('3000.0000')
        ->and(app(TreasuryService::class)->reconcile($context['syp_cash'])['ledger_matches_functional_balance'])->toBeTrue();
});

it('preserves an old-SYP payment denomination while allocating normalized amounts', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $invoice = integratedPaymentSale($actor, amount: '1.0000');
    $rate = paymentRate('SYP', 'USD', '0.010000000000', $actor);

    expect(fn () => app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '10000.0000', PaymentMethod::Cash, $actor, now()->toDateTimeString(), (string) Str::uuid(), SypDenomination::Old))->toThrow(DomainException::class);
    $key = (string) Str::uuid();
    $settlement = app(PaymentAllocationService::class)->recordPayment(SettlementDirection::Receipt, $invoice->customer, $context['syp_cash'], '10000.0000', today()->toDateString(), $actor, $key, $rate, SypDenomination::Old, 'Synthetic historical receipt');
    $payment = Payment::query()->create(['payable_type' => $invoice->customer->getMorphClass(), 'payable_id' => $invoice->customer_id,
        'payment_number' => app(DocumentNumberService::class)->next('payment', 'PAY'), 'direction' => 'incoming', 'method' => PaymentMethod::Cash, 'status' => PaymentStatus::Completed,
        'currency' => 'SYP', 'amount' => '10000.0000', 'idempotency_key' => $key, 'settlement_payment_id' => $settlement->id, 'paid_at' => now(), 'created_by' => $actor->id]);
    $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    app(PaymentService::class)->allocateAdvance($settlement, [['open_item' => $item, 'payment_amount' => '100.0000', 'document_amount' => '1.0000', 'idempotency_key' => (string) Str::uuid(), 'settlement_rate' => $rate]], today()->toDateString(), $actor);
    $allocation = $payment->settlementPayment->allocations()->firstOrFail();

    expect($payment->amount)->toBe('10000.0000')
        ->and($payment->settlementPayment->original_amount)->toBe('10000.0000')
        ->and($payment->settlementPayment->normalized_amount)->toBe('100.0000')
        ->and($payment->settlementPayment->syp_denomination)->toBe(SypDenomination::Old)
        ->and($payment->settlementPayment->exchange_rate_id)->toBe($rate->id)
        ->and($allocation->payment_amount)->toBe('100.0000')
        ->and($invoice->fresh()->paid_total)->toBe('1.0000');
});

it('records a realized FX loss when a SYP receivable is collected at a lower functional carrying amount', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    paymentRate('SYP', 'USD', '0.010000000000', $actor);
    $invoice = integratedPaymentSale($actor, amount: '100.0000', currency: 'SYP', denomination: SypDenomination::New);
    paymentRate('SYP', 'USD', '0.009000000000', $actor);

    $payment = app(PaymentService::class)->registerInvoicePayment(
        $invoice,
        $context['syp_cash'],
        '100.0000',
        PaymentMethod::Cash,
        $actor,
        today()->setTime(10, 0)->toDateTimeString(),
        (string) Str::uuid(),
        SypDenomination::New,
    );
    $allocation = $payment->settlementPayment->allocations()->firstOrFail();

    expect($payment->settlementPayment->exchange_rate_snapshot)->toBe('0.009000000000')
        ->and($allocation->realized_fx_loss)->toBe('0.1000')
        ->and($allocation->realized_fx_gain)->toBe('0.0000')
        ->and($allocation->journalEntry->lines()->where('account_id', app(AccountingControlAccountService::class)->account(ControlAccountPurpose::RealizedFxLoss)->id)->value('debit'))->toBe('0.1000');
});

it('records customer and supplier advances as operational payments linked to unapplied settlements', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $customer = Customer::factory()->create();
    $supplier = Supplier::factory()->create();
    $service = app(PaymentService::class);

    $receipt = $service->recordAdvance($customer, $context['usd_cash'], '25.0000', PaymentMethod::Cash, $actor, today()->setTime(10, 0)->toDateTimeString(), (string) Str::uuid());
    $disbursement = $service->recordAdvance($supplier, $context['usd_cash'], '15.0000', PaymentMethod::Cash, $actor, today()->setTime(11, 0)->toDateTimeString(), (string) Str::uuid());

    expect($receipt->settlementPayment->unapplied_amount)->toBe('25.0000')
        ->and($receipt->settlementPayment->status)->toBe('posted')
        ->and($receipt->payable->is($customer))->toBeTrue()
        ->and($disbursement->settlementPayment->unapplied_amount)->toBe('15.0000')
        ->and($disbursement->payable->is($supplier))->toBeTrue()
        ->and(Payment::query()->count())->toBe(2)
        ->and(SettlementPayment::query()->count())->toBe(2)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentDisbursement)->count())->toBe(1);
});

it('allocates one customer advance across multiple recognized invoices exactly once', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $customer = Customer::factory()->create();
    $firstInvoice = integratedPaymentSale($actor, $customer, '20.0000');
    $secondInvoice = integratedPaymentSale($actor, $customer, '20.0000');
    $date = today()->toDateString();
    $key = (string) Str::uuid();
    $service = app(PaymentService::class);
    $advance = $service->recordAdvance($customer, $context['usd_cash'], '25.0000', PaymentMethod::Cash, $actor, $date, $key);
    $retry = $service->recordAdvance($customer, $context['usd_cash'], '25.0000', PaymentMethod::Cash, $actor, $date, $key);

    expect($retry->is($advance))->toBeTrue();

    $allocations = $service->allocateAdvance($advance->settlementPayment, [
        ['open_item' => OpenItem::query()->where('source_id', $firstInvoice->id)->firstOrFail(), 'payment_amount' => '15.0000', 'document_amount' => '15.0000', 'idempotency_key' => (string) Str::uuid()],
        ['open_item' => OpenItem::query()->where('source_id', $secondInvoice->id)->firstOrFail(), 'payment_amount' => '10.0000', 'document_amount' => '10.0000', 'idempotency_key' => (string) Str::uuid()],
    ], $date, $actor);

    expect($allocations)->toHaveCount(2)
        ->and($firstInvoice->fresh()->paid_total)->toBe('15.0000')
        ->and($secondInvoice->fresh()->paid_total)->toBe('10.0000')
        ->and(OpenItem::query()->where('source_id', $firstInvoice->id)->value('outstanding_amount'))->toBe('5.0000')
        ->and(OpenItem::query()->where('source_id', $secondInvoice->id)->value('outstanding_amount'))->toBe('10.0000')
        ->and($advance->settlementPayment->fresh()->unapplied_amount)->toBe('0.0000')
        ->and(Payment::query()->count())->toBe(1)
        ->and(SettlementPayment::query()->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(2);
});

it('blocks legacy invoices, inactive treasury accounts, and real refunds without partial financial writes', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $legacy = SalesInvoice::factory()->for(Customer::factory()->create())->create(['status' => DocumentStatus::Posted, 'grand_total' => '30.0000']);
    $invoice = integratedPaymentSale($actor);
    $context['usd_cash']->update(['is_active' => false]);
    $service = app(PaymentService::class);

    expect(fn () => $service->registerInvoicePayment($legacy, $context['usd_cash'], '10.0000', PaymentMethod::Cash, $actor, today()->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'no verified accounting receivable/payable')
        ->and(fn () => $service->registerInvoicePayment($invoice, $context['usd_cash'], '10.0000', PaymentMethod::Cash, $actor, today()->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'active platform treasury account')
        ->and(fn () => $service->refundSale($invoice, '10.0000', PaymentMethod::Cash, $actor, today()->toDateTimeString(), idempotencyKey: (string) Str::uuid()))
        ->toThrow(DomainException::class, 'credit-note and cash-refund workflow');

    expect(Payment::query()->count())->toBe(0)
        ->and(SettlementPayment::query()->count())->toBe(0)
        ->and(TreasuryMovement::query()->whereIn('type', [TreasuryMovementType::PaymentReceipt, TreasuryMovementType::PaymentDisbursement])->count())->toBe(0)
        ->and($invoice->fresh()->paid_total)->toBe('0.0000');
});

it('rolls back settlement, treasury, journals, allocation and invoice projection if allocation posting fails', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    $invoice = integratedPaymentSale($actor);
    $dependencies = [
        app(AccountingPostingService::class),
        app(AccountingConfigurationService::class),
        app(AccountingControlAccountService::class),
        app(CurrencyConversionService::class),
        app(ExchangeRateService::class),
        app(DocumentNumberService::class),
        app(AuditService::class),
    ];
    $allocationService = Mockery::mock(PaymentAllocationService::class, $dependencies)->makePartial();
    $allocationService->shouldReceive('allocate')->once()->andThrow(new DomainException('forced allocation failure'));
    $this->app->instance(PaymentAllocationService::class, $allocationService);
    $movementCount = TreasuryMovement::query()->count();
    $entryCount = JournalEntry::query()->count();

    expect(fn () => app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '25.0000', PaymentMethod::Cash, $actor, today()->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'forced allocation failure');

    expect($invoice->fresh()->paid_total)->toBe('0.0000')
        ->and(Payment::query()->count())->toBe(0)
        ->and(SettlementPayment::query()->count())->toBe(0)
        ->and(PaymentAllocation::query()->count())->toBe(0)
        ->and(TreasuryMovement::query()->count())->toBe($movementCount)
        ->and(JournalEntry::query()->count())->toBe($entryCount)
        ->and($context['usd_cash']->refresh()->balance)->toBe('0.0000');
});

it('routes the invoice payment form through the integrated settlement workflow', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.view', 'web');
    $actor->givePermissionTo('sales.view');
    $invoice = integratedPaymentSale($actor);

    Livewire::actingAs($actor)
        ->test(Show::class, ['invoice' => $invoice])
        ->set('paymentAmount', '20.0000')
        ->set('treasuryAccountId', (string) $context['usd_cash']->id)
        ->set('paymentDate', today()->setTime(10, 0)->format('Y-m-d\\TH:i'))
        ->set('paymentKey', (string) Str::uuid())
        ->call('recordPayment')
        ->assertHasNoErrors();

    expect($invoice->fresh()->paid_total)->toBe('20.0000')
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(1)
        ->and(SettlementPayment::query()->count())->toBe(1)
        ->and(TreasuryMovement::query()->where('type', TreasuryMovementType::PaymentReceipt)->count())->toBe(1);
});
