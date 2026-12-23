<?php

use App\Enums\DocumentStatus;
use App\Enums\PaymentMethod;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\JournalEntry;
use App\Models\OpenItem;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\SalesInvoiceService;
use DomainException;
use Illuminate\Support\Str;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\ValuedInventoryFixture;

function directSaleFixture(User $actor): array
{
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['price' => '20.0000', 'cost' => '4.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '5.0000',
        'valuation_quantity' => '5.0000',
        'valuation_value' => '20.0000',
        'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(
        null, $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '20.0000']], $actor,
    );

    return [$invoice, $variant, $warehouse];
}

test('direct sale posts and receives cash atomically without operator-selected customer', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$invoice, $variant] = directSaleFixture($actor);
    $key = (string) Str::uuid();

    $posted = app(SalesInvoiceService::class)->postDirectPaid($invoice, $context['usd_cash'], PaymentMethod::Cash, $actor, true, $key);
    $replay = app(SalesInvoiceService::class)->postDirectPaid($invoice, $context['usd_cash'], PaymentMethod::Cash, $actor, true, $key);

    expect($posted->status)->toBe(DocumentStatus::Posted)
        ->and($posted->customer?->code)->toBe('KOKILO-SYSTEM-WALKIN')
        ->and($posted->paid_total)->toBe('20.0000')
        ->and($replay->id)->toBe($posted->id)
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(1)
        ->and(OpenItem::query()->where('source_id', $invoice->id)->value('outstanding_amount'))->toBe('0.0000')
        ->and(StockMovement::query()->where('product_variant_id', $variant->id)->where('type', 'sale')->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_id', $invoice->id)->where('posting_type', 'sales_invoice.recognition')->count())->toBe(1);

    foreach (JournalEntry::query()->whereHas('lines')->get() as $entry) {
        expect(bccomp((string) $entry->lines()->sum('debit'), (string) $entry->lines()->sum('credit'), 4))->toBe(0);
    }
});

test('failed direct cash receipt cannot leave a posted invoice or phantom customer', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$invoice, $variant] = directSaleFixture($actor);

    expect(fn () => app(SalesInvoiceService::class)->postDirectPaid($invoice, $context['usd_cash'], PaymentMethod::Credit, $actor, true, (string) Str::uuid()))
        ->toThrow(DomainException::class);
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->fresh()->customer_id)->toBeNull()
        ->and(Customer::query()->where('code', 'KOKILO-SYSTEM-WALKIN')->count())->toBe(0)
        ->and(Payment::query()->where('payable_id', $invoice->id)->count())->toBe(0)
        ->and(StockMovement::query()->where('product_variant_id', $variant->id)->where('type', 'sale')->count())->toBe(0);
});

test('payment failure after recognition rolls back FIFO, journal, party and invoice', function () {
    $actor = User::factory()->create();
    $context = PaymentIntegrationTestContext::configure($actor);
    [$invoice, $variant] = directSaleFixture($actor);
    $payment = Mockery::mock(PaymentService::class);
    $payment->shouldReceive('registerInvoicePayment')->once()->andThrow(new DomainException('القبض غير مكتمل.'));
    app()->instance(PaymentService::class, $payment);

    expect(fn () => app(SalesInvoiceService::class)->postDirectPaid($invoice, $context['usd_cash'], PaymentMethod::Cash, $actor, true, (string) Str::uuid()))
        ->toThrow(DomainException::class, 'القبض غير مكتمل.');
    expect($invoice->fresh()->status)->toBe(DocumentStatus::Draft)
        ->and($invoice->fresh()->customer_id)->toBeNull()
        ->and(Customer::query()->where('code', 'KOKILO-SYSTEM-WALKIN')->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_id', $invoice->id)->count())->toBe(0)
        ->and(StockMovement::query()->where('product_variant_id', $variant->id)->where('type', 'sale')->count())->toBe(0);
});

test('old direct draft can be corrected but zero selling prices are rejected', function () {
    $actor = User::factory()->create();
    PaymentIntegrationTestContext::configure($actor);
    [$invoice, $variant, $warehouse] = directSaleFixture($actor);
    $invoice->items()->firstOrFail()->update(['unit_price' => '0.0000', 'line_total' => '0.0000']);
    $invoice->update(['subtotal' => '0.0000', 'grand_total' => '0.0000']);

    expect(fn () => app(SalesInvoiceService::class)->post($invoice, $actor, true))->toThrow(DomainException::class);
    $corrected = app(InvoiceCreationService::class)->updateSaleDraft(
        $invoice, null, $warehouse, today()->toDateString(), 'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '20.0000']],
        $actor, null, '0.0000', '0.0000', '0.0000', null,
    );

    expect($corrected->status)->toBe(DocumentStatus::Draft)
        ->and($corrected->grand_total)->toBe('20.0000')
        ->and($corrected->items()->firstOrFail()->unit_price)->toBe('20.0000');
});

test('variant pricing uses the configured amount for each currency and falls back from legacy zero overrides', function () {
    $variant = ProductVariant::factory()->create([
        'price' => '7.0000',
        'price_syp' => '0.0000',
    ]);
    $variant->product->update(['price' => '9.0000', 'price_syp' => '1000.0000']);

    expect($variant->fresh()->effectivePrice('USD'))->toBe('7.0000')
        ->and($variant->fresh()->effectivePrice('SYP'))->toBe('1000.0000');
});
