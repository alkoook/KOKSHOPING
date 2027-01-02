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
use App\Enums\TreasuryAccountType;
use App\Livewire\Admin\SalesInvoices\Show;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\BackgroundTask;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceDiscount;
use App\Models\StockMovement;
use App\Models\TreasuryAccount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingControlAccountService;
use App\Services\AccountingReportService;
use App\Services\ExchangeRateService;
use App\Services\FinancialExportWriter;
use App\Services\FinancialPeriodService;
use App\Services\InventoryLayerService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\ReportCenterService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceDiscountService;
use App\Services\SalesInvoiceService;
use App\Services\TreasuryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Spatie\Permission\Models\Permission;
use Tests\Support\PaymentIntegrationTestContext;

function prepareDiscountAccount(User $actor): Account
{
    $returns = Account::query()->create([
        'code' => 'D-4100', 'name' => 'D-4100', 'type' => AccountType::Revenue,
        'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => true, 'is_control_account' => false,
    ]);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::SalesReturnsAndAllowances->value, $returns->id, $actor);

    return $returns;
}

function prepareDiscountRefundControl(User $actor): void
{
    $refund = Account::query()->create([
        'code' => 'D-2200', 'name' => 'D-2200', 'type' => AccountType::Liability,
        'normal_balance' => NormalBalance::Credit, 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true,
    ]);
    app(AccountingControlAccountService::class)->configure(ControlAccountPurpose::CustomerRefundsPayable, $refund, $actor);
}

function prepareDiscountLayer(Warehouse $warehouse, ProductVariant $variant, string $quantity, string $value): void
{
    $receipt = StockMovement::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase,
        'quantity_change' => $quantity, 'quantity_before' => '0.0000',
        'quantity_after' => $quantity, 'occurred_at' => now(),
    ]);
    app(InventoryLayerService::class)->receive($receipt, $value, 'USD');
}

/**
 * @return array{SalesInvoice, array{usd_cash:TreasuryAccount}, Warehouse, ProductVariant}
 */
function makePostedDiscountInvoice(User $actor, string $price = '3000.0000', ?string $payment = null, string $currency = 'USD', ?SypDenomination $denomination = null): array
{
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    prepareDiscountAccount($actor);

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '1500.0000', 'price' => $price]);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '15000.0000', 'valuation_currency_code' => 'USD']);
    prepareDiscountLayer($warehouse, $variant, '10.0000', '15000.0000');

    if ($currency === 'SYP') {
        app(ExchangeRateService::class)->record('SYP', 'USD', '0.006666666666', ExchangeRateType::Accounting, today()->toDateString(), 'Local regression rate', $actor);
    }
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), $currency,
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => $price]], $actor,
        sypDenomination: $currency === 'SYP' ? SypDenomination::New : null);
    if ($currency === 'SYP' && $denomination === SypDenomination::Old) {
        $invoice->update(['syp_denomination' => SypDenomination::Old]);
    }
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    if ($payment !== null) {
        app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], $payment, PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    }

    return [$invoice, $context, $warehouse, $variant];
}

test('receivables aging reflects posted invoice discounts and discounted returns', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'Discount test', (string) Str::uuid());

    expect(app(AccountingReportService::class)->currentAging()['receivable:USD']['total'])->toBe('1800.0000');

    $itemId = $invoice->items()->firstOrFail()->id;
    app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'Return test', (string) Str::uuid(), [$itemId => 'sellable']);
    expect(app(AccountingReportService::class)->currentAging()['receivable:USD']['total'])->toBe('1350.0000');
});

test('receivables aging normalizes discounted old Syrian pound returns', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '200000.0000', currency: 'SYP', denomination: SypDenomination::Old);
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '20000.0000', 'Discount test', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'Return test', (string) Str::uuid(), [$itemId => 'sellable']);

    expect(app(AccountingReportService::class)->currentAging()['receivable:SYP']['total'])->toBe('1350.0000');
});

test('receivables aging rejects a discount with an unrelated journal entry', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'Discount test', (string) Str::uuid());
    $recognitionId = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail()->recognition_journal_entry_id;
    DB::table('sales_invoice_discounts')->where('id', $discount->id)->update(['journal_entry_id' => $recognitionId]);

    expect(fn () => app(AccountingReportService::class)->currentAging())->toThrow(DomainException::class);
});

test('granted discount posts a credit note that settles the remaining receivable without touching the invoice or payments', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    $key = (string) Str::uuid();
    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم حسن نية للعميل', $key);

    expect($discount->amount)->toBe('500.0000')
        ->and($discount->status->value)->toBe('posted')
        ->and($invoice->fresh()->grand_total)->toBe('3000.0000')
        ->and($invoice->fresh()->paid_total)->toBe('2500.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($openItem->outstanding_amount)->toBe('0.0000')
        ->and($openItem->outstanding_functional_amount)->toBe('0.0000')
        ->and($openItem->status)->toBe('settled');

    $entry = JournalEntry::query()->findOrFail($discount->journal_entry_id);
    expect(bcadd('0', (string) $entry->lines()->sum('debit'), 4))->toBe('500.0000')
        ->and(bcadd('0', (string) $entry->lines()->sum('credit'), 4))->toBe('500.0000');

    expect(app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم حسن نية للعميل', $key)->id)->toBe($discount->id)
        ->and(SalesInvoiceDiscount::query()->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'sales_invoice.discount_granted')->count())->toBe(1);
});

test('posted invoice accepts an optional discount note and records an Arabic audit reason', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    Livewire::actingAs($actor)->test(Show::class, ['invoice' => $invoice])
        ->set('discountType', 'fixed')
        ->set('discountValue', '500')
        ->set('discountReason', '')
        ->call('grantDiscount')
        ->assertHasNoErrors();

    expect(SalesInvoiceDiscount::query()->sole()->reason)->toBe('خصم ممنوح للعميل')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and($invoice->fresh()->grand_total)->toBe('3000.0000');
});

test('discount validation uses Arabic field names and rejects zero', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor);

    Livewire::actingAs($actor)->test(Show::class, ['invoice' => $invoice])
        ->set('discountValue', '0')
        ->call('grantDiscount')
        ->assertHasErrors(['discountValue' => 'gt'])
        ->assertSee('قيمة الخصم');

    expect(SalesInvoiceDiscount::query()->count())->toBe(0);
});

test('discount exceeding the remaining receivable is rejected without posting', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    expect(fn () => app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '600.0000', 'خصم غير صالح', (string) Str::uuid()))
        ->toThrow(DomainException::class, 'تتجاوز الذمة')
        ->and(SalesInvoiceDiscount::query()->count())->toBe(0);
});

test('partial payment then a discount leaves the correct partially paid balance', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '1000.0000');

    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم جزئي موثق', (string) Str::uuid());

    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($openItem->outstanding_amount)->toBe('1500.0000')
        ->and($openItem->status)->toBe('partially_settled')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::PartiallyPaid);
});

test('percentage discount computes from the invoice grand total', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'percentage', '10', 'خصم نسبي موثق', (string) Str::uuid());

    expect($discount->amount)->toBe('300.0000');
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($openItem->outstanding_amount)->toBe('200.0000');
});

test('multiple sequential discounts accumulate without exceeding the remaining balance', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '1000.0000');

    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'الخصم الأول الموثق', (string) Str::uuid());
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '300.0000', 'الخصم الثاني الموثق', (string) Str::uuid());

    expect(SalesInvoiceDiscount::query()->count())->toBe(2);
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($openItem->outstanding_amount)->toBe('1200.0000');

    // A third discount that overshoots is rejected.
    expect(fn () => app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '1200.0001', 'خصم متجاوز', (string) Str::uuid()))
        ->toThrow(DomainException::class);
});

test('a subsequent payment after a discount settles the invoice', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم قبل السداد', (string) Str::uuid());

    expect($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000');
});

test('a posted SYP discount is not a cash receipt when the remaining invoice is paid', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000', currency: 'SYP');
    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم محلي للاختبار', (string) Str::uuid());
    $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($invoice->fresh()->paid_total)->toBe('0.0000')->and($item->outstanding_amount)->toBe('1800.0000');

    $payment = app(PaymentService::class)->registerInvoicePayment($invoice, $context['syp_cash'], '1800.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);

    expect($invoice->fresh()->paid_total)->toBe('1800.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($item->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($context['syp_cash']->fresh()->balance)->toBe('1800.0000');
    foreach ([$discount->journalEntry, $payment->settlementPayment->journalEntry, $payment->settlementPayment->allocations()->firstOrFail()->journalEntry] as $entry) {
        expect(bccomp((string) $entry->lines()->sum('debit'), (string) $entry->lines()->sum('credit'), 4))->toBe(0);
    }
});

test('a discounted SYP receivable settles through each supported treasury and denomination', function (string $currency, bool $wallet, SypDenomination $invoiceDenomination, ?SypDenomination $paymentDenomination, string $invoiceAmount, string $discountAmount, string $paymentAmount, string $paidTotal) {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, $invoiceAmount, currency: 'SYP', denomination: $invoiceDenomination);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', $discountAmount, 'خصم للاختبار المالي', (string) Str::uuid());
    $treasury = $context[strtolower($currency).'_cash'];
    if ($wallet) {
        $ledger = Account::query()->create([
            'code' => 'D-WALLET', 'name' => 'Local payment wallet', 'type' => AccountType::Asset,
            'normal_balance' => NormalBalance::Debit, 'is_active' => true, 'allows_posting' => false, 'is_control_account' => true,
        ]);
        $treasury = app(TreasuryService::class)->createAccount('Local wallet', TreasuryAccountType::Wallet, FundOwnership::Platform, $currency, $ledger, $actor);
    }
    if ($currency === 'USD') {
        app(ExchangeRateService::class)->record('USD', 'SYP', '150.000000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Local settlement rate', $actor);
    }
    $service = app(PaymentService::class);
    $key = (string) Str::uuid();
    $date = now()->startOfSecond()->toDateTimeString();
    $method = $wallet ? PaymentMethod::ShamCash : PaymentMethod::Cash;
    $payment = $service->registerInvoicePayment($invoice, $treasury, $paymentAmount, $method, $actor, $date, $key, $paymentDenomination);
    $retry = $service->registerInvoicePayment($invoice, $treasury, $paymentAmount, $method, $actor, $date, $key, $paymentDenomination);

    expect($retry->id)->toBe($payment->id)
        ->and($invoice->fresh()->paid_total)->toBe($paidTotal)
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and($invoice->payments()->count())->toBe(1);
})->with([
    ['SYP', false, SypDenomination::New, SypDenomination::New, '2000.0000', '200.0000', '1800.0000', '1800.0000'],
    ['SYP', true, SypDenomination::New, SypDenomination::New, '2000.0000', '200.0000', '1800.0000', '1800.0000'],
    ['USD', false, SypDenomination::New, null, '2000.0000', '200.0000', '12.0000', '1800.0000'],
    ['USD', true, SypDenomination::New, null, '2000.0000', '200.0000', '12.0000', '1800.0000'],
    ['SYP', false, SypDenomination::Old, SypDenomination::New, '200000.0000', '20000.0000', '1800.0000', '180000.0000'],
]);

test('allocating an advance after a discount counts only the allocated cash as received', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000');
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار المالي', (string) Str::uuid());
    $service = app(PaymentService::class);
    $advance = $service->recordAdvance($invoice->customer, $context['usd_cash'], '1800.0000', PaymentMethod::Cash, $actor, today()->toDateString(), (string) Str::uuid());
    $item = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    $service->allocateAdvance($advance->settlementPayment, [[
        'open_item' => $item, 'payment_amount' => '1800.0000', 'document_amount' => '1800.0000', 'idempotency_key' => (string) Str::uuid(),
    ]], today()->toDateString(), $actor);

    expect($invoice->fresh()->paid_total)->toBe('1800.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($item->fresh()->outstanding_amount)->toBe('0.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('1800.0000');
});

test('a discounted invoice permits partial receipts and rejects overpayment in Arabic without financial writes', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000', currency: 'SYP');
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار المالي', (string) Str::uuid());
    $service = app(PaymentService::class);
    $service->registerInvoicePayment($invoice, $context['syp_cash'], '500.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);

    Livewire::actingAs($actor)->test(Show::class, ['invoice' => $invoice->fresh()])
        ->set('treasuryAccountId', (string) $context['syp_cash']->id)
        ->set('paymentAmount', '1300.0001')
        ->set('paymentDenomination', 'new')
        ->set('paymentMethod', 'cash')
        ->call('recordPayment')
        ->assertHasErrors(['paymentAmount'])
        ->assertSee('المبلغ أكبر من الرصيد المتبقي على الفاتورة');

    expect($invoice->fresh()->paid_total)->toBe('500.0000')
        ->and($invoice->payments()->count())->toBe(1)
        ->and($context['syp_cash']->fresh()->balance)->toBe('500.0000');
    $service->registerInvoicePayment($invoice, $context['syp_cash'], '1300.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid(), SypDenomination::New);
    expect($invoice->fresh()->paid_total)->toBe('1800.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid);
});

test('a discount without its own valid journal blocks payment without creating a receipt', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000');
    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار المالي', (string) Str::uuid());
    $recognition = JournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    DB::table('sales_invoice_discounts')->where('id', $discount->id)->update(['journal_entry_id' => $recognition->id]);

    expect(fn () => app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '1800.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'A posted discount lacks its accounting note.')
        ->and($invoice->fresh()->paid_total)->toBe('0.0000')
        ->and($invoice->payments()->count())->toBe(0)
        ->and($context['usd_cash']->fresh()->balance)->toBe('0.0000');
});

test('a later receipt respects both a posted discount and a posted return', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار المالي', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'مرتجع اختبار محلي', (string) Str::uuid(), [$itemId => 'sellable']);
    expect($return->total)->toBe('450.0000');

    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '1350.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    expect($invoice->fresh()->paid_total)->toBe('1350.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and($openItem->outstanding_amount)->toBe('0.0000')
        ->and($context['usd_cash']->fresh()->balance)->toBe('1350.0000');
});

test('a full return of an unpaid discounted invoice creates no cash refund obligation', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار المالي', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع اختبار محلي', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($invoice->fresh()->paid_total)->toBe('0.0000')
        ->and($return->total)->toBe('1800.0000')
        ->and($return->items->sole()->line_total)->toBe('1800.0000')
        ->and($return->refund_liability)->toBe('0.0000');
});

test('successive returns allocate discounts granted before and between them', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    $discounts = app(SalesInvoiceDiscountService::class);
    $returns = app(ReturnService::class);
    $discounts->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $key = (string) Str::uuid();
    $first = $returns->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'مرتجع أول', $key, [$itemId => 'sellable']);
    $discounts->grantDiscount($invoice, $actor, 'fixed', '100.0000', 'خصم ثان', (string) Str::uuid());
    $second = $returns->postSaleReturn($invoice, [$itemId => '0.7500'], $actor, 'مرتجع ثان', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($first->total)->toBe('450.0000')
        ->and($returns->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'مرتجع أول', $key, [$itemId => 'sellable'])->id)->toBe($first->id)
        ->and($second->total)->toBe('1250.0000')
        ->and($second->refund_liability)->toBe('0.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail()->outstanding_amount)->toBe('0.0000');
    foreach ([$first, $second] as $return) {
        $entry = JournalEntry::query()->findOrFail($return->journal_entry_id);
        expect(bcadd('0', (string) $entry->lines()->sum('debit'), 4))->toBe(bcadd('0', (string) $entry->lines()->sum('credit'), 4));
    }
    $date = today()->toDateString();
    $report = app(ReportCenterService::class)->report('product-profitability', $date, $date, 'USD');
    expect(bcadd('0', (string) $report['rows']->items()[0]->gross_profit, 4))->toBe('0.0000');
});

test('a discounted return refunds no more than the customer has paid', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000', '500.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->total)->toBe('1800.0000')
        ->and($return->refund_liability)->toBe('500.0000')
        ->and($invoice->fresh()->paid_total)->toBe('500.0000');
});

test('a fully paid discounted invoice produces a refund only for the amount received', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '1800.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->total)->toBe('1800.0000')
        ->and($return->refund_liability)->toBe('1800.0000')
        ->and($invoice->fresh()->paid_total)->toBe('1800.0000');
});

test('a discounted return includes an allocated advance as an actual receipt', function () {
    $actor = User::factory()->create();
    [$invoice, $context] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $service = app(PaymentService::class);
    $advance = $service->recordAdvance($invoice->customer, $context['usd_cash'], '500.0000', PaymentMethod::Cash, $actor, today()->toDateString(), (string) Str::uuid());
    $openItem = OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail();
    $service->allocateAdvance($advance->settlementPayment, [[
        'open_item' => $openItem, 'payment_amount' => '500.0000', 'document_amount' => '500.0000', 'idempotency_key' => (string) Str::uuid(),
    ]], today()->toDateString(), $actor);
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->total)->toBe('1800.0000')
        ->and($return->refund_liability)->toBe('500.0000')
        ->and($invoice->fresh()->paid_total)->toBe('500.0000');
});

test('returning a fully discounted item restores stock without creating a refund', function () {
    $actor = User::factory()->create();
    [$invoice, , $warehouse, $variant] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '2000.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);
    $entry = JournalEntry::query()->findOrFail($return->journal_entry_id);

    expect($return->total)->toBe('0.0000')
        ->and($return->refund_liability)->toBe('0.0000')
        ->and((string) InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->value('quantity'))->toBe('10.0000')
        ->and(bcadd('0', (string) $entry->lines()->sum('debit'), 4))->toBe(bcadd('0', (string) $entry->lines()->sum('credit'), 4));
});

test('discounted returns preserve the invoice pound denomination', function (SypDenomination $denomination, string $price, string $discount, string $net) {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, $price, currency: 'SYP', denomination: $denomination);
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', $discount, 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->total)->toBe($net)
        ->and($return->refund_liability)->toBe('0.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail()->outstanding_amount)->toBe('0.0000');
})->with([
    'new SYP' => [SypDenomination::New, '2000.0000', '200.0000', '1800.0000'],
    'old SYP' => [SypDenomination::Old, '200000.0000', '20000.0000', '180000.0000'],
]);

test('a mismatched historical return blocks a new return without creating movements', function () {
    $actor = User::factory()->create();
    [$invoice, , $warehouse, $variant] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'مرتجع سابق', (string) Str::uuid(), [$itemId => 'sellable']);
    DB::table('sales_return_items')->where('sales_return_id', $return->id)->update(['line_total' => '500.0000']);
    $beforeQuantity = (string) InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->value('quantity');
    $beforeJournals = JournalEntry::query()->count();

    expect(fn () => app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.7500'], $actor, 'مرتجع جديد', (string) Str::uuid(), [$itemId => 'sellable']))
        ->toThrow(DomainException::class, 'خصم مرتجع تاريخي غير مطابق')
        ->and($invoice->returns()->count())->toBe(1)
        ->and(JournalEntry::query()->count())->toBe($beforeJournals)
        ->and((string) InventoryLevel::query()->where('warehouse_id', $warehouse->id)->where('product_variant_id', $variant->id)->value('quantity'))->toBe($beforeQuantity);
});

test('a rounding residual is settled by the last partial return', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '199.9999', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $returns = app(ReturnService::class);
    $total = '0.0000';
    foreach (['0.3333', '0.3333', '0.3334'] as $quantity) {
        $return = $returns->postSaleReturn($invoice, [$itemId => $quantity], $actor, 'مرتجع جزئي', (string) Str::uuid(), [$itemId => 'sellable']);
        $total = bcadd($total, (string) $return->total, 4);
        expect($return->refund_liability)->toBe('0.0000');
    }

    expect($total)->toBe('1800.0001')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail()->outstanding_amount)->toBe('0.0000');
});

test('a discounted return leaves shipping as an outstanding receivable', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    prepareDiscountAccount($actor);
    prepareDiscountRefundControl($actor);
    app(AccountingAccountMappingService::class)->configure(FinancialAccountPurpose::ShippingRevenue->value, Account::query()->where('code', 'T-4200')->firstOrFail()->id, $actor);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '100.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '1000.0000', 'valuation_currency_code' => 'USD']);
    prepareDiscountLayer($warehouse, $variant, '10.0000', '1000.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '2000.0000'],
    ], $actor, shippingTotal: '100.0000');
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    $return = app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);

    expect($return->items->sole()->line_total)->toBe('1800.0000')
        ->and($return->items->sole()->tax_total)->toBe('0.0000')
        ->and($return->total)->toBe('1800.0000')
        ->and($return->refund_liability)->toBe('0.0000')
        ->and(OpenItem::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->firstOrFail()->outstanding_amount)->toBe('100.0000');
});

test('an invoice discount is allocated proportionally across different lines', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    prepareDiscountAccount($actor);
    prepareDiscountRefundControl($actor);
    $warehouse = Warehouse::factory()->create();
    $variants = ProductVariant::factory()->count(2)->create(['cost' => '100.0000']);
    foreach ($variants as $variant) {
        InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
            'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '1000.0000', 'valuation_currency_code' => 'USD']);
        prepareDiscountLayer($warehouse, $variant, '10.0000', '1000.0000');
    }
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD', [
        ['variant_id' => $variants[0]->id, 'quantity' => '1.0000', 'unit_price' => '500.0000'],
        ['variant_id' => $variants[1]->id, 'quantity' => '1.0000', 'unit_price' => '1500.0000'],
    ], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $items = $invoice->items()->orderBy('id')->get();
    $returns = app(ReturnService::class);
    $first = $returns->postSaleReturn($invoice, [$items[0]->id => '1.0000'], $actor, 'مرتجع أول', (string) Str::uuid(), [$items[0]->id => 'sellable']);
    $second = $returns->postSaleReturn($invoice, [$items[1]->id => '1.0000'], $actor, 'مرتجع ثان', (string) Str::uuid(), [$items[1]->id => 'sellable']);

    expect($first->items->sole()->line_total)->toBe('450.0000')
        ->and($second->items->sole()->line_total)->toBe('1350.0000')
        ->and($first->refund_liability)->toBe('0.0000')
        ->and($second->refund_liability)->toBe('0.0000');
});

test('a fully returned discounted sale has zero product profitability', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '1.0000'], $actor, 'مرتجع كامل', (string) Str::uuid(), [$itemId => 'sellable']);
    $date = today()->toDateString();
    $report = app(ReportCenterService::class)->report('product-profitability', $date, $date, 'USD');

    expect(bcadd('0', (string) $report['rows']->items()[0]->gross_profit, 4))->toBe('0.0000');
});

test('partial discounted return has the same profit on screen and export source', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    prepareDiscountRefundControl($actor);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    $itemId = $invoice->items()->firstOrFail()->id;
    app(ReturnService::class)->postSaleReturn($invoice, [$itemId => '0.2500'], $actor, 'مرتجع جزئي', (string) Str::uuid(), [$itemId => 'sellable']);
    $date = today()->toDateString();
    $center = app(ReportCenterService::class);
    $report = $center->report('product-profitability', $date, $date, 'USD');
    $export = $center->exportSource('product-profitability', $date, $date, 'USD');
    $exportRows = iterator_to_array($export['rows']);
    Storage::fake('local');
    $task = BackgroundTask::query()->create([
        'user_id' => $actor->id, 'kind' => 'center:product-profitability', 'format' => 'xlsx', 'status' => 'pending',
        'request_hash' => hash('sha256', (string) Str::uuid()),
        'parameters' => ['from' => $date, 'to' => $date, 'currency' => 'USD'], 'progress' => 0,
    ]);
    $path = app(FinancialExportWriter::class)->write($task, fn (int $progress) => null);
    $sheet = IOFactory::load(Storage::disk('local')->path($path))->getActiveSheet();

    expect($report['warning'])->toBeNull()
        ->and(bcadd('0', (string) $report['rows']->items()[0]->gross_profit, 4))->toBe('225.0000')
        ->and(bcadd('0', (string) $exportRows[0]->gross_profit, 4))->toBe('225.0000')
        ->and(bcadd('0', (string) $sheet->getCell('H3')->getValue(), 4))->toBe('225.0000')
        ->and($report['columns'])->toBe($export['columns']);
});

test('product profitability refuses an unallocated historical discount', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '2000.0000');
    $discount = app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '200.0000', 'خصم للاختبار', (string) Str::uuid());
    DB::table('sales_invoice_discount_allocations')->where('sales_invoice_discount_id', $discount->id)->delete();
    $date = today()->toDateString();
    $report = app(ReportCenterService::class)->report('product-profitability', $date, $date, 'USD');

    expect($report['warning'])->toBeString()->toContain('خصومات تاريخية')
        ->and($report['rows']->total())->toBe(0)
        ->and($report['summary'])->toBe([]);
});

test('product profitability refuses to combine revenue and costs in different currencies', function () {
    $actor = User::factory()->create();
    makePostedDiscountInvoice($actor, '2000.0000', currency: 'SYP');
    $date = today()->toDateString();
    $report = app(ReportCenterService::class)->report('product-profitability', $date, $date, 'SYP');

    expect($report['warning'])->toBeString()->toContain('بعملتين مختلفتين')
        ->and($report['rows']->total())->toBe(0)
        ->and($report['summary'])->toBe([]);
});

test('product profitability is unavailable when the cost of goods account mapping is missing', function () {
    $actor = User::factory()->create();
    makePostedDiscountInvoice($actor, '2000.0000');
    DB::table('accounting_account_mappings')->where('purpose', FinancialAccountPurpose::CostOfGoodsSold->value)->delete();
    $date = today()->toDateString();
    $center = app(ReportCenterService::class);
    $report = $center->report('product-profitability', $date, $date, 'USD');

    expect($report['warning'])->toContain('حساب تكلفة البضاعة غير مرتبط')
        ->and($report['rows']->total())->toBe(0)
        ->and(fn () => $center->exportSource('product-profitability', $date, $date, 'USD'))->toThrow(DomainException::class, 'حساب تكلفة البضاعة غير مرتبط');
});

test('the invoice screen distinguishes old pound totals from the normalized receivable', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, '200000.0000', currency: 'SYP', denomination: SypDenomination::Old);
    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '20000.0000', 'خصم للاختبار المالي', (string) Str::uuid());

    Livewire::actingAs($actor)->test(Show::class, ['invoice' => $invoice->fresh()])
        ->assertSee('إجمالي الفاتورة والمدفوع بالليرة القديمة؛ الرصيد المحاسبي المتبقي معروض بالليرة الجديدة.')
        ->assertSee('1,800.0000');
});

test('unauthorized user cannot grant a discount', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    prepareDiscountAccount($actor);
    // No sales.refund permission granted.

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '1500.0000', 'price' => '3000.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '15000.0000', 'valuation_currency_code' => 'USD']);
    prepareDiscountLayer($warehouse, $variant, '10.0000', '15000.0000');
    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '3000.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);

    expect(fn () => app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم غير مصرح', (string) Str::uuid()))
        ->toThrow(DomainException::class, 'صلاحية')
        ->and(SalesInvoiceDiscount::query()->count())->toBe(0);
});

test('discount is rejected within a closed financial period', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');
    Permission::findOrCreate('accounting.periods.manage', 'web');
    $actor->givePermissionTo('accounting.periods.manage');
    $period = FinancialPeriod::query()->firstOrFail();
    app(FinancialPeriodService::class)->changeStatus($period, FinancialPeriodStatus::Closed, $actor);

    expect(fn () => app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم في فترة مغلقة', (string) Str::uuid()))
        ->toThrow(DomainException::class)
        ->and(SalesInvoiceDiscount::query()->count())->toBe(0)
        ->and(DB::table('sales_invoice_discount_allocations')->count())->toBe(0);
});

test('a return after a discount keeps the receivable projection consistent', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    Permission::findOrCreate('sales.refund', 'web');
    $actor->givePermissionTo('sales.refund');
    prepareDiscountAccount($actor);
    prepareDiscountRefundControl($actor);

    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '1500.0000', 'price' => '3000.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'quantity' => '10.0000', 'valuation_quantity' => '10.0000', 'valuation_value' => '15000.0000', 'valuation_currency_code' => 'USD']);
    prepareDiscountLayer($warehouse, $variant, '10.0000', '15000.0000');

    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '1500.0000']], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], '2500.0000', PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());

    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم قبل المرتجع', (string) Str::uuid());

    $return = app(ReturnService::class)->postSaleReturn($invoice, [$invoice->items->first()->id => '1.0000'], $actor, 'فحص العميل وإرجاع البضاعة', (string) Str::uuid(),
        [$invoice->items->first()->id => 'sellable']);

    expect($return->total)->toBe('1250.0000')
        ->and($invoice->fresh()->grand_total)->toBe('3000.0000')
        ->and(SalesInvoiceDiscount::query()->count())->toBe(1);
});

test('discount preserves the original journal entry and FIFO cost layers', function () {
    $actor = User::factory()->create();
    [$invoice] = makePostedDiscountInvoice($actor, payment: '2500.0000');

    $recognitionBefore = JournalEntry::query()->where('source_type', $invoice->getMorphClass())
        ->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();
    $recognitionLinesBefore = $recognitionBefore->lines()->orderBy('id')->get(['account_id', 'debit', 'credit'])->toArray();

    app(SalesInvoiceDiscountService::class)->grantDiscount($invoice, $actor, 'fixed', '500.0000', 'خصم لا يمس الأصل', (string) Str::uuid());

    $recognitionAfter = JournalEntry::query()->where('source_type', $invoice->getMorphClass())
        ->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();
    expect($recognitionAfter->lines()->orderBy('id')->get(['account_id', 'debit', 'credit'])->toArray())->toBe($recognitionLinesBefore);
});
