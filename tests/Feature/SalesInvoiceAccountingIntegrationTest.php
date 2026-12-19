<?php

use App\Enums\DocumentStatus;
use App\Enums\ExchangeRateType;
use App\Enums\FinancialAccountPurpose;
use App\Enums\FinancialPeriodStatus;
use App\Enums\InventoryMovementType;
use App\Enums\JournalEntryStatus;
use App\Enums\SypDenomination;
use App\Models\AccountingConfiguration;
use App\Models\Customer;
use App\Models\FinancialPeriod;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AccountingAccountMappingService;
use App\Services\AccountingConfigurationService;
use App\Services\ExchangeRateService;
use App\Services\InventoryLayerService;
use App\Services\SalesInvoiceAccountingService;
use App\Services\SalesInvoiceService;
use DomainException;
use Ramsey\Uuid\Uuid;
use Spatie\Permission\Models\Permission;
use Tests\Support\SalesInvoiceAccountingTestContext;

function accountingInvoice(User $actor, string $currency = 'USD', ?SypDenomination $denomination = null, array $totals = []): SalesInvoice
{
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '4.0000']);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '10.0000',
        'valuation_quantity' => '10.0000',
        'valuation_value' => '40.0000',
        'valuation_currency_code' => 'USD',
    ]);
    $receipt = StockMovement::query()->create([
        'warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Purchase, 'quantity_change' => '10.0000',
        'quantity_before' => '0.0000', 'quantity_after' => '10.0000', 'occurred_at' => now(),
    ]);
    app(InventoryLayerService::class)->receive($receipt, '40.0000', 'USD');
    $invoice = SalesInvoice::factory()->for($customer)->for($warehouse)->for($actor, 'creator')->create(array_merge([
        'currency' => $currency,
        'syp_denomination' => $denomination,
        'subtotal' => '20.0000',
        'discount_total' => '0.0000',
        'tax_total' => '0.0000',
        'shipping_total' => '0.0000',
        'grand_total' => '20.0000',
    ], $totals));
    $invoice->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '2.0000',
        'unit_price' => '10.0000',
        'discount_total' => '0.0000',
        'line_total' => '20.0000',
    ]);

    return $invoice;
}

function invoiceAccountingActor(): User
{
    $actor = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($actor);

    return $actor;
}

test('administrative sales posting recognizes a single balanced journal and receivable atomically with one stock deduction', function () {
    $actor = User::factory()->create();
    $accounts = SalesInvoiceAccountingTestContext::configure($actor);
    $invoice = accountingInvoice($actor);
    $invoice->update(['invoice_date' => today()->subDay()->toDateString()]);
    $service = app(SalesInvoiceService::class);

    $posted = $service->post($invoice, $actor, true);
    $replay = $service->post($invoice, $actor, true);
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();
    $item = OpenItem::query()->where('source_id', $invoice->id)->firstOrFail();

    expect($posted->status)->toBe(DocumentStatus::Posted)
        ->and($replay->is($posted))->toBeTrue()
        ->and(JournalEntry::query()->where('source_id', $invoice->id)->count())->toBe(1)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->count())->toBe(1)
        ->and($item->recognition_journal_entry_id)->toBe($entry->id)
        ->and($item->original_amount)->toBe('20.0000')
        ->and($entry->entry_date->toDateString())->toBe(today()->toDateString())
        ->and(bccomp((string) $entry->lines()->sum('debit'), '28.0000', 4))->toBe(0)
        ->and(bccomp((string) $entry->lines()->sum('credit'), '28.0000', 4))->toBe(0)
        ->and($entry->lines()->where('account_id', $accounts['receivables']->id)->count())->toBe(1)
        ->and($entry->lines()->where('account_id', $accounts['revenue']->id)->value('credit'))->toBe('20.0000')
        ->and($entry->lines()->count())->toBe(4)
        ->and($entry->lines()->where('account_id', $accounts['cogs']->id)->value('debit'))->toBe('8.0000')
        ->and($entry->lines()->where('account_id', $accounts['inventory']->id)->value('credit'))->toBe('8.0000')
        ->and($invoice->items()->first()->variant->stockMovements()->where('type', 'sale')->count())->toBe(1);

    expect(app(SalesInvoiceAccountingService::class)->overview($posted, $actor)['cost_posting_status'])->toBe('posted');
});

test('posting requires explicit transferred-control confirmation and a customer', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor);

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor))
        ->toThrow(DomainException::class, 'تسليم البضاعة');

    $invoiceWithoutCustomer = accountingInvoice($actor);
    $invoiceWithoutCustomer->update(['customer_id' => null]);
    expect(fn () => app(SalesInvoiceService::class)->post($invoiceWithoutCustomer, $actor, true))
        ->toThrow(DomainException::class, 'دون ربط الفاتورة بعميل');
});

test('legacy posted invoices are not backfilled when a caller retries administrative posting', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor);
    $invoice->update(['status' => DocumentStatus::Posted]);
    $variant = $invoice->items()->first()->variant;

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'فاتورة مرحّلة تاريخياً');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0)
        ->and($variant->stockMovements()->where('type', 'sale')->count())->toBe(0);
});

test('missing configuration and closed period prevent accounting and inventory changes', function () {
    $actor = User::factory()->create();
    Permission::findOrCreate('sales.create', 'web');
    $actor->givePermissionTo('sales.create');
    $invoice = accountingInvoice($actor);
    $level = InventoryLevel::query()->firstOrFail();

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'العملة الوظيفية');
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($level->fresh()->quantity)->toBe('10.0000')
        ->and(JournalEntry::query()->count())->toBe(0);

    $actor = invoiceAccountingActor();
    $period = FinancialPeriod::query()->firstOrFail();
    $period->update(['status' => FinancialPeriodStatus::Closed]);
    $invoice = accountingInvoice($actor);
    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class);
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('inactive accounting and missing historical FX rates block SYP invoice posting', function () {
    $actor = invoiceAccountingActor();
    AccountingConfiguration::query()->firstOrFail()->update(['activated_at' => null]);
    $invoice = accountingInvoice($actor, 'SYP', SypDenomination::New, [
        'subtotal' => '100.0000',
        'grand_total' => '100.0000',
    ]);
    $invoice->items()->first()->update(['unit_price' => '50.0000', 'line_total' => '100.0000']);

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'غير مفعلة صراحة');

    $configuration = app(AccountingConfigurationService::class);
    $configuration->activate($actor);
    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'سعر محاسبي');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->items()->first()->variant->stockMovements()->where('type', 'sale')->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('existing operational payments or tax decisions block integration without inventory mutation', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor);
    Payment::query()->create([
        'payable_type' => $invoice->getMorphClass(),
        'payable_id' => $invoice->id,
        'payment_number' => 'PAY-LEGACY-1',
        'direction' => 'incoming',
        'method' => 'cash',
        'status' => 'completed',
        'currency' => 'USD',
        'amount' => '1.0000',
        'idempotency_key' => (string) Uuid::uuid4(),
        'paid_at' => now(),
        'created_by' => $actor->id,
    ]);

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'دفعات أو مبالغ مستردة');

    $invoice = accountingInvoice($actor, totals: [
        'tax_total' => '2.0000',
        'grand_total' => '22.0000',
    ]);
    $invoice->items()->first()->update(['tax_total' => '2.0000']);
    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'المعالجة القانونية');
    expect(JournalEntry::query()->count())->toBe(0);
});

test('shipping revenue requires its account mapping and successful posting includes it', function () {
    $actor = User::factory()->create();
    $accounts = SalesInvoiceAccountingTestContext::configure($actor);
    $invoice = accountingInvoice($actor, totals: [
        'subtotal' => '20.0000',
        'shipping_total' => '3.0000',
        'grand_total' => '23.0000',
    ]);
    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'إيراد الشحن');

    $mappings = app(AccountingAccountMappingService::class);
    $mappings->configure(FinancialAccountPurpose::ShippingRevenue->value, $accounts['shipping']->id, $actor);
    $invoice = accountingInvoice($actor, totals: [
        'subtotal' => '20.0000',
        'shipping_total' => '3.0000',
        'grand_total' => '23.0000',
    ]);
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();

    expect($entry->status)->toBe(JournalEntryStatus::Posted)
        ->and($entry->lines()->where('account_id', $accounts['shipping']->id)->value('credit'))->toBe('3.0000');
});

test('old SYP denomination normalizes to new SYP before functional currency conversion and is retained in journal and receivable', function () {
    $actor = invoiceAccountingActor();
    Permission::findOrCreate('accounting.exchange-rates.manage', 'web');
    $actor->givePermissionTo('accounting.exchange-rates.manage');
    $rate = app(ExchangeRateService::class)->record('SYP', 'USD', '0.010000000000', ExchangeRateType::Accounting, today()->toDateString(), 'Explicit integration test fixture', $actor);
    $invoice = accountingInvoice($actor, 'SYP', SypDenomination::Old, [
        'subtotal' => '10000.0000',
        'grand_total' => '10000.0000',
    ]);
    $invoice->items()->first()->update(['unit_price' => '5000.0000', 'line_total' => '10000.0000']);

    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    $entry = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();
    $receivable = OpenItem::query()->where('source_id', $invoice->id)->firstOrFail();
    $line = $entry->lines()->where('transaction_currency_code', 'SYP')->firstOrFail();

    expect($receivable->original_amount)->toBe('10000.0000')
        ->and($receivable->normalized_amount)->toBe('100.0000')
        ->and($receivable->syp_denomination)->toBe(SypDenomination::Old)
        ->and($receivable->exchange_rate_id)->toBe($rate->id)
        ->and($line->denomination_ratio)->toBe('100.00000000')
        ->and($line->exchange_rate_snapshot)->toBe('0.010000000000');
});

test('cancellation creates one immutable journal reversal and returns stock atomically; financial activity blocks cancellation', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor);
    $service = app(SalesInvoiceService::class);
    $service->post($invoice, $actor, true);
    $original = JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->firstOrFail();
    $variant = $invoice->items()->first()->variant;

    $service->cancel($invoice, $actor, 'إلغاء موثق للاختبار');
    $reversal = JournalEntry::query()->where('reversal_of_id', $original->id)->firstOrFail();

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Cancelled)
        ->and($variant->stockMovements()->where('type', 'sale_return')->count())->toBe(1)
        ->and(bccomp((string) $reversal->lines()->sum('debit'), '28.0000', 4))->toBe(0)
        ->and(bccomp((string) $reversal->lines()->sum('credit'), '28.0000', 4))->toBe(0)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('cancelled');

    expect(fn () => $service->cancel($invoice, $actor, 'إلغاء مكرر'))->toThrow(DomainException::class);

    $second = accountingInvoice($actor);
    $service->post($second, $actor, true);
    $second->forceFill(['paid_total' => '1.0000'])->saveQuietly();
    expect(fn () => $service->cancel($second, $actor, 'محاولة بعد دفع'))
        ->toThrow(DomainException::class, 'payment');
});

test('a closed cancellation period rolls back the accounting reversal and operational invoice cancellation', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor);
    $service = app(SalesInvoiceService::class);
    $service->post($invoice, $actor, true);
    $period = FinancialPeriod::query()->firstOrFail();
    $period->update(['status' => FinancialPeriodStatus::Closed]);
    $variant = $invoice->items()->first()->variant;
    $movementCount = $variant->stockMovements()->count();

    expect(fn () => $service->cancel($invoice, $actor, 'محاولة إلغاء بفترة مغلقة'))
        ->toThrow(DomainException::class, 'closed');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and(JournalEntry::query()->whereNotNull('reversal_of_id')->count())->toBe(0)
        ->and($variant->stockMovements()->count())->toBe($movementCount)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('status'))->toBe('open');
});

test('failed accounting posting rolls back stock invoice snapshot and all accounting rows', function () {
    $actor = invoiceAccountingActor();
    $invoice = accountingInvoice($actor, totals: ['grand_total' => '21.0000']);
    $variant = $invoice->items()->first()->variant;

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))
        ->toThrow(DomainException::class, 'إجماليات الفاتورة');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->fresh()->presentation_snapshot)->toBeNull()
        ->and($variant->stockMovements()->where('type', 'sale')->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(OpenItem::query()->count())->toBe(0);
});
