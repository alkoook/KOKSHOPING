<?php

use App\Enums\AccountType;
use App\Enums\ControlAccountPurpose;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\NormalBalance;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Livewire\Admin\SalesInvoices\Show;
use App\Models\Account;
use App\Models\AuditLog;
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
use App\Services\FinancialPeriodService;
use App\Services\InventoryLayerService;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceDiscountService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Str;
use Livewire\Livewire;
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
function makePostedDiscountInvoice(User $actor, string $price = '3000.0000', ?string $payment = null): array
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

    $invoice = app(InvoiceCreationService::class)->createSale(Customer::factory()->create(), $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => $price]], $actor);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    if ($payment !== null) {
        app(PaymentService::class)->registerInvoicePayment($invoice, $context['usd_cash'], $payment, PaymentMethod::Cash, $actor, now()->startOfSecond()->toDateTimeString(), (string) Str::uuid());
    }

    return [$invoice, $context, $warehouse, $variant];
}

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
        ->and(SalesInvoiceDiscount::query()->count())->toBe(0);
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

    expect($return->total)->toBe('1500.0000')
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
