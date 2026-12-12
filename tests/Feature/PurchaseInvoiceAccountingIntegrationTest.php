<?php

use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\OpenItemType;
use App\Enums\SypDenomination;
use App\Livewire\Admin\PurchaseInvoices\Show as PurchaseInvoiceShow;
use App\Models\Account;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\Supplier;
use App\Models\TreasuryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingPostingService;
use App\Services\ExchangeRateService;
use App\Services\InventoryService;
use App\Services\OpenItemService;
use App\Services\PurchaseInvoiceAccountingService;
use App\Services\PurchaseInvoiceService;
use DomainException;
use Livewire\Livewire;
use Ramsey\Uuid\Uuid;
use Spatie\Permission\Models\Permission;
use Tests\Support\PurchaseInvoiceAccountingTestContext;

use function Pest\Laravel\mock;

function purchaseInvoiceFixtureForAccounting(
    User $actor,
    string $quantity = '2.0000',
    string $unitCost = '10.0000',
    string $discount = '0.0000',
    string $currency = 'USD',
    ?SypDenomination $denomination = null,
    string $tax = '0.0000',
    string $shipping = '0.0000',
): PurchaseInvoice {
    $supplier = Supplier::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => null, 'track_inventory' => true]);
    $variant->product->update(['track_inventory' => true, 'fulfillment_mode' => null]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '0.0000',
        'reserved_quantity' => '0.0000',
    ]);

    $grossTotal = bcmul($quantity, $unitCost, 4);
    $lineTotal = bcsub($grossTotal, $discount, 4);
    $grandTotal = bcadd(bcadd($lineTotal, $tax, 4), $shipping, 4);
    $invoice = PurchaseInvoice::factory()->for($supplier)->for($warehouse)->for($actor, 'creator')->create([
        'currency' => $currency,
        'syp_denomination' => $denomination,
        'subtotal' => $grossTotal,
        'discount_total' => $discount,
        'tax_total' => $tax,
        'shipping_total' => $shipping,
        'grand_total' => $grandTotal,
        'paid_total' => '0.0000',
    ]);
    $invoice->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => $quantity,
        'unit_cost' => $unitCost,
        'discount_total' => $discount,
        'tax_total' => '0.0000',
        'line_total' => $lineTotal,
    ]);

    return $invoice;
}

function purchaseAccountingActor(): User
{
    $actor = User::factory()->create();
    PurchaseInvoiceAccountingTestContext::configure($actor);

    return $actor;
}

test('purchase detail keeps readiness relationships and posts after receipt confirmation', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);

    Livewire::actingAs($actor)->test(PurchaseInvoiceShow::class, ['invoice' => $invoice])
        ->assertSee('اعتماد الفاتورة والاستلام')
        ->set('goodsReceivedAndControlTransferred', true)
        ->call('post')
        ->assertHasNoErrors();

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->items()->first()->variant->inventoryLevels()->first()->quantity)->toBe('2.0000');
});

it('posts one balanced purchase journal and supplier payable while receiving stock exactly once', function () {
    $actor = User::factory()->create();
    $accounts = PurchaseInvoiceAccountingTestContext::configure($actor);
    $invoice = purchaseInvoiceFixtureForAccounting($actor, quantity: '2.0000', unitCost: '15.0000', discount: '5.0000');
    $invoice->update(['due_date' => today()->addDays(30)->toDateString()]);
    $service = app(PurchaseInvoiceService::class);

    $posted = $service->post($invoice, $actor, true);
    $replayed = $service->post($invoice, $actor, true);
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'purchase_invoice.recognition')->firstOrFail();
    $payable = OpenItem::query()->where('source_id', $invoice->id)->where('type', OpenItemType::Payable)->firstOrFail();
    $variant = $invoice->items()->firstOrFail()->variant;

    expect($posted->status)->toBe(DocumentStatus::Posted)
        ->and($replayed->is($posted))->toBeTrue()
        ->and(JournalEntry::query()->where('source_id', $invoice->id)->count())->toBe(1)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->count())->toBe(1)
        ->and($payable->party_id)->toBe($invoice->supplier_id)
        ->and($payable->recognition_journal_entry_id)->toBe($entry->id)
        ->and($payable->original_amount)->toBe('25.0000')
        ->and($payable->functional_amount)->toBe('25.0000')
        ->and($payable->due_date->toDateString())->toBe(today()->addDays(30)->toDateString())
        ->and($entry->status)->toBe(JournalEntryStatus::Posted)
        ->and($entry->lines()->where('account_id', $accounts['inventory']->id)->value('debit'))->toBe('25.0000')
        ->and($entry->lines()->where('account_id', $accounts['payables']->id)->value('credit'))->toBe('25.0000')
        ->and(bccomp((string) $entry->lines()->sum('debit'), '25.0000', 4))->toBe(0)
        ->and(bccomp((string) $entry->lines()->sum('credit'), '25.0000', 4))->toBe(0)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::Purchase)->count())->toBe(1)
        ->and($variant->inventoryLevels()->value('quantity'))->toBe('2.0000')
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(0)
        ->and(TreasuryMovement::query()->where('source_id', $invoice->id)->count())->toBe(0);
});

it('requires explicit receipt confirmation and leaves stock and accounting untouched when absent', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    $variant = $invoice->items()->firstOrFail()->variant;

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor))
        ->toThrow(DomainException::class, 'استلام البضاعة');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($variant->stockMovements()->count())->toBe(0)
        ->and($variant->inventoryLevels()->value('quantity'))->toBe('0.0000')
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
});

it('renders accounting readiness and clearly distinguishes a legacy posted invoice', function () {
    $actor = purchaseAccountingActor();
    Permission::findOrCreate('purchases.view', 'web');
    $actor->givePermissionTo('purchases.view');
    $invoice = purchaseInvoiceFixtureForAccounting($actor);

    $this->actingAs($actor)
        ->get(route('admin.purchases.show', $invoice))
        ->assertOk()
        ->assertSee('الاعتراف المحاسبي')
        ->assertSee('اعتماد الفاتورة والاستلام')
        ->assertSee('أؤكد أن البضاعة استُلمت');

    $invoice->update(['status' => DocumentStatus::Posted]);

    $this->actingAs($actor)
        ->get(route('admin.purchases.show', $invoice))
        ->assertOk()
        ->assertSee('فاتورة تاريخية / غير مرتبطة');
});

it('prevents generic posting and open-item APIs from creating a second purchase payable', function () {
    $actor = purchaseAccountingActor();
    $accounts = Account::query()->whereIn('code', ['T-1300', 'T-2100'])->get()->keyBy('code');
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    $entryCount = JournalEntry::query()->count();
    $itemCount = OpenItem::query()->count();

    expect(fn () => app(AccountingPostingService::class)->post(
        $invoice,
        'purchase_invoice.recognition',
        today()->toDateString(),
        'Unauthorized duplicate purchase recognition',
        [],
        $actor,
        (string) Uuid::uuid4(),
        allowControlAccountPosting: true,
    ))->toThrow(DomainException::class, 'approved purchase recognition workflow');

    expect(fn () => app(OpenItemService::class)->recognize(
        OpenItemType::Payable,
        $invoice->supplier,
        'USD',
        '20.0000',
        today()->toDateString(),
        $accounts->get('T-1300'),
        $actor,
        (string) Uuid::uuid4(),
        source: $invoice,
    ))->toThrow(DomainException::class, 'separate payable posting is not allowed');

    expect(JournalEntry::query()->count())->toBe($entryCount)
        ->and(OpenItem::query()->count())->toBe($itemCount);
});

it('preserves old Syrian-pound amounts and the historical accounting-rate snapshot', function () {
    $actor = purchaseAccountingActor();
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Explicit purchase integration fixture', $actor);
    $invoice = purchaseInvoiceFixtureForAccounting($actor, quantity: '1.0000', unitCost: '10000.0000', currency: 'SYP', denomination: SypDenomination::Old);

    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    $payable = OpenItem::query()->where('source_id', $invoice->id)->firstOrFail();
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'purchase_invoice.recognition')->firstOrFail();
    $line = $entry->lines()->where('transaction_currency_code', 'SYP')->where('transaction_credit', '>', 0)->firstOrFail();

    expect($payable->original_amount)->toBe('10000.0000')
        ->and($payable->normalized_amount)->toBe('100.0000')
        ->and($payable->syp_denomination)->toBe(SypDenomination::Old)
        ->and($payable->exchange_rate_id)->toBe($rate->id)
        ->and($payable->exchange_rate_snapshot)->toBe('0.010000000000')
        ->and($line->syp_denomination)->toBe(SypDenomination::Old)
        ->and($line->denomination_ratio)->toBe('100.00000000')
        ->and($line->exchange_rate_snapshot)->toBe('0.010000000000')
        ->and($line->credit)->toBe('1.0000');
});

it('preserves new Syrian-pound denomination without applying the redenomination ratio', function () {
    $actor = purchaseAccountingActor();
    app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Explicit purchase integration fixture', $actor);
    $invoice = purchaseInvoiceFixtureForAccounting($actor, quantity: '1.0000', unitCost: '100.0000', currency: 'SYP', denomination: SypDenomination::New);

    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    $payable = OpenItem::query()->where('source_id', $invoice->id)->firstOrFail();
    $line = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'purchase_invoice.recognition')->firstOrFail()->lines()->where('transaction_credit', '>', 0)->firstOrFail();

    expect($payable->original_amount)->toBe('100.0000')
        ->and($payable->normalized_amount)->toBe('100.0000')
        ->and($payable->syp_denomination)->toBe(SypDenomination::New)
        ->and($line->denomination_ratio)->toBe('1.00000000')
        ->and($line->credit)->toBe('1.0000');
});

it('blocks unclassified purchase tax and shipping before receiving inventory', function (string $tax, string $shipping, string $message) {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor, tax: $tax, shipping: $shipping);
    $variant = $invoice->items()->firstOrFail()->variant;

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, $message);

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($variant->stockMovements()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
})->with([
    'tax policy' => ['2.0000', '0.0000', 'المعالجة القانونية'],
    'shipping policy' => ['0.0000', '2.0000', 'تصنيف مصاريف الشحن'],
]);

it('rejects an invoice with an existing operational payment without duplicate payable recognition', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    Payment::query()->create([
        'payable_type' => $invoice->getMorphClass(),
        'payable_id' => $invoice->id,
        'payment_number' => 'LEGACY-PURCHASE-PAYMENT',
        'direction' => 'outgoing',
        'method' => 'cash',
        'status' => 'completed',
        'currency' => 'USD',
        'amount' => '1.0000',
        'idempotency_key' => (string) Uuid::uuid4(),
        'paid_at' => now(),
        'created_by' => $actor->id,
    ]);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'دفعة أو تسوية');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->items()->firstOrFail()->variant->stockMovements()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
});

it('reverses an eligible purchase atomically and restores its prior operational cost', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor, unitCost: '8.0000');
    $variant = $invoice->items()->firstOrFail()->variant;
    $service = app(PurchaseInvoiceService::class);
    $service->post($invoice, $actor, true);
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'purchase_invoice.recognition')->firstOrFail();

    $service->cancel($invoice, $actor, 'إلغاء موثق للاختبار');
    $reversal = JournalEntry::query()->where('reversal_of_id', $entry->id)->firstOrFail();
    $payable = OpenItem::query()->where('source_id', $invoice->id)->firstOrFail();

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Cancelled)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::PurchaseReturn)->count())->toBe(1)
        ->and($variant->inventoryLevels()->value('quantity'))->toBe('0.0000')
        ->and($variant->fresh()->getRawOriginal('cost'))->toBeNull()
        ->and($reversal->reversal_of_id)->toBe($entry->id)
        ->and($payable->fresh()->status)->toBe('cancelled')
        ->and($payable->fresh()->outstanding_amount)->toBe('0.0000');
});

it('blocks purchase cancellation after a later inventory movement without reversing accounting', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    $service = app(PurchaseInvoiceService::class);
    $service->post($invoice, $actor, true);
    $item = $invoice->items()->firstOrFail();
    app(InventoryService::class)->adjust($item->variant, $invoice->warehouse, '-1.0000', InventoryMovementType::Sale, $invoice, $actor, 'Simulated later consumption');

    expect(fn () => $service->cancel($invoice, $actor, 'إلغاء بعد استهلاك المخزون'))
        ->toThrow(DomainException::class, 'حركة مخزون لاحقة');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and(JournalEntry::query()->whereNotNull('reversal_of_id')->count())->toBe(0)
        ->and($item->variant->inventoryLevels()->value('quantity'))->toBe('1.0000')
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('open');
});

it('does not backfill a legacy posted purchase when posting is retried', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    $invoice->update(['status' => DocumentStatus::Posted]);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'تاريخياً');

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0)
        ->and($invoice->items()->firstOrFail()->variant->stockMovements()->count())->toBe(0);
});

it('blocks missing accounting configuration, mappings, rates, or closed periods before any stock change', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('purchases.create', 'web');
    $actor->givePermissionTo('purchases.create');
    $invoice = purchaseInvoiceFixtureForAccounting($actor);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'العملة الوظيفية');
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->items()->firstOrFail()->variant->stockMovements()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    $period = FinancialPeriod::query()->firstOrFail();
    $period->update(['status' => FinancialPeriodStatus::Closed]);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'الفترة المالية مغلقة');
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->items()->firstOrFail()->variant->stockMovements()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

it('rejects a missing foreign-currency rate before stock and accounting changes', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor, currency: 'SYP', denomination: SypDenomination::New);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'سعر محاسبي');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->items()->firstOrFail()->variant->stockMovements()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
});

it('rejects edits to posted purchase invoice amounts and item cost history', function () {
    $actor = purchaseAccountingActor();
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    app(PurchaseInvoiceService::class)->post($invoice, $actor, true);
    $item = $invoice->items()->firstOrFail();

    expect(fn () => $invoice->fresh()->update(['grand_total' => '99.0000']))
        ->toThrow(LogicException::class, 'amounts and supplier details are immutable');
    expect(fn () => $item->update(['unit_cost' => '99.0000']))
        ->toThrow(DomainException::class, 'immutable after the invoice is posted');

    expect($invoice->fresh()->grand_total)->toBe('20.0000')
        ->and($item->fresh()->unit_cost)->toBe('10.0000')
        ->and(JournalEntry::query()->where('source_id', $invoice->id)->count())->toBe(1);
});

it('rolls stock, costs, journal rows, open items, and invoice state back when accounting fails after receipt processing', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('purchases.create', 'web');
    $actor->givePermissionTo('purchases.create');
    $invoice = purchaseInvoiceFixtureForAccounting($actor);
    $variant = $invoice->items()->firstOrFail()->variant;

    mock(PurchaseInvoiceAccountingService::class)
        ->shouldReceive('assertReadyForPosting')
        ->once()
        ->andReturnNull()
        ->shouldReceive('recognize')
        ->once()
        ->andThrow(new DomainException('forced accounting failure'));

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'forced accounting failure');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->fresh()->presentation_snapshot)->toBeNull()
        ->and($invoice->fresh()->posting_cost_snapshot)->toBeNull()
        ->and($variant->fresh()->getRawOriginal('cost'))->toBeNull()
        ->and($variant->stockMovements()->count())->toBe(0)
        ->and($variant->inventoryLevels()->value('quantity'))->toBe('0.0000')
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
});
