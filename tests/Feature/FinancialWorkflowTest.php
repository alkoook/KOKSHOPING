<?php

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\Payment;
use App\Models\ProductVariant;
use App\Models\SalesReturn;
use App\Models\SettlementPayment;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Str;
use Tests\Support\PaymentIntegrationTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;
use Tests\Support\ValuedInventoryFixture;

test('a paid sale preserves stock money and blocks unaccounted return and refund paths', function () {
    $user = User::factory()->create();
    $paymentContext = PaymentIntegrationTestContext::configure($user);
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '8.0000', 'price' => '20.0000']);
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '10.0000',
        'valuation_quantity' => '10.0000',
        'valuation_value' => '80.0000',
        'valuation_currency_code' => 'USD',
    ]);
    ValuedInventoryFixture::attach($level);

    $invoice = app(InvoiceCreationService::class)->createSale(
        $customer,
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '20.0000']],
        $user,
    );

    expect($invoice->invoice_number)->toMatch('/^SI-\d{4}-000001$/')
        ->and($invoice->grand_total)->toBe('40.0000')
        ->and($invoice->status)->toBe(DocumentStatus::Draft);

    app(SalesInvoiceService::class)->post($invoice, $user, true);
    $invoice->refresh();

    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->cost_total)->toBe('16.0000')
        ->and($invoice->profit_total)->toBe('24.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('8.0000');

    $paymentKey = (string) Str::uuid();
    $paidAt = now()->startOfSecond()->toDateTimeString();
    $paymentKey = (string) Str::uuid();
    $payment = app(PaymentService::class)->registerInvoicePayment(
        $invoice,
        $paymentContext['usd_cash'],
        '40.0000',
        PaymentMethod::Cash,
        $user,
        $paidAt,
        $paymentKey,
    );
    $duplicate = app(PaymentService::class)->registerInvoicePayment(
        $invoice,
        $paymentContext['usd_cash'],
        '40.0000',
        PaymentMethod::Cash,
        $user,
        $paidAt,
        $paymentKey,
    );

    expect($duplicate->is($payment))->toBeTrue()
        ->and(Payment::query()->count())->toBe(1)
        ->and($invoice->fresh()->paid_total)->toBe('40.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    expect(fn () => app(ReturnService::class)->postSaleReturn(
        $invoice,
        [$invoice->items->first()->id => '1.0000'],
        $user,
        'Customer return',
        (string) Str::uuid(),
    ))->toThrow(DomainException::class);

    expect(InventoryLevel::query()->firstOrFail()->quantity)->toBe('8.0000')
        ->and(SalesReturn::query()->count())->toBe(0)
        ->and($invoice->fresh()->refunded_total)->toBe('0.0000');

    expect(fn () => app(PaymentService::class)->refundSale(
        $invoice,
        '10.0000',
        PaymentMethod::Cash,
        $user,
        now()->toDateTimeString(),
        idempotencyKey: (string) Str::uuid(),
    ))->toThrow(DomainException::class, 'credit-note and cash-refund workflow');

    expect($invoice->fresh()->refunded_total)->toBe('0.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid)
        ->and(Payment::query()->where('direction', 'outgoing')->count())->toBe(0)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::SaleReturn)->count())->toBe(0);
});

test('overpayments and excessive return quantities are rejected atomically', function () {
    $user = User::factory()->create();
    $paymentContext = PaymentIntegrationTestContext::configure($user);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => bcmul((string) $variant->effectiveCost(), '5.0000', 4), 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(
        Customer::factory()->create(),
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '10.0000']],
        $user,
    );
    app(SalesInvoiceService::class)->post($invoice, $user, true);

    expect(fn () => app(PaymentService::class)->registerInvoicePayment($invoice, $paymentContext['usd_cash'], '11.0000', PaymentMethod::Cash, $user, now()->toDateTimeString(), (string) Str::uuid()))
        ->toThrow(DomainException::class, 'exceeds this invoice’s verified outstanding balance')
        ->and(fn () => app(ReturnService::class)->postSaleReturn($invoice, [$invoice->items->first()->id => '2.0000'], $user, 'Invalid', (string) Str::uuid()))
        ->toThrow(DomainException::class);

    expect(Payment::query()->count())->toBe(0)
        ->and(SettlementPayment::query()->count())->toBe(0)
        ->and(SalesReturn::query()->count())->toBe(0)
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('4.0000');
});

test('cancelling an unpaid posted sale reverses stock exactly once', function () {
    $user = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($user);
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => bcmul((string) $variant->effectiveCost(), '5.0000', 4), 'valuation_currency_code' => 'USD']);
    ValuedInventoryFixture::attach($level);
    $invoice = app(InvoiceCreationService::class)->createSale(
        Customer::factory()->create(),
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '10.0000']],
        $user,
    );
    $service = app(SalesInvoiceService::class);
    $service->post($invoice, $user, true);
    $service->cancel($invoice, $user, 'Customer cancelled before payment');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Cancelled)
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('5.0000')
        ->and($variant->stockMovements()->where('type', InventoryMovementType::Sale)->count())->toBe(1)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::SaleReturn)->count())->toBe(1);

    expect(fn () => $service->cancel($invoice, $user, 'Duplicate cancellation'))->toThrow(DomainException::class);
});

test('document discounts are allocated deterministically before profit is frozen', function () {
    $user = User::factory()->create();
    SalesInvoiceAccountingTestContext::configure($user);
    $warehouse = Warehouse::factory()->create();
    $first = ProductVariant::factory()->create(['cost' => '4.0000']);
    $second = ProductVariant::factory()->create(['cost' => '8.0000']);

    foreach ([$first, $second] as $variant) {
        $level = InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000', 'valuation_quantity' => '5.0000', 'valuation_value' => bcmul((string) $variant->effectiveCost(), '5.0000', 4), 'valuation_currency_code' => 'USD']);
        ValuedInventoryFixture::attach($level);
    }

    $invoice = app(InvoiceCreationService::class)->createSale(
        Customer::factory()->create(),
        $warehouse,
        today()->toDateString(),
        'USD',
        [
            ['variant_id' => $first->id, 'quantity' => '1.0000', 'unit_price' => '10.0000'],
            ['variant_id' => $second->id, 'quantity' => '1.0000', 'unit_price' => '20.0000'],
        ],
        $user,
        discountTotal: '3.0000',
    );
    app(SalesInvoiceService::class)->post($invoice, $user, true);
    $invoice->refresh()->load('items');

    expect($invoice->subtotal)->toBe('30.0000')
        ->and($invoice->discount_total)->toBe('3.0000')
        ->and($invoice->grand_total)->toBe('27.0000')
        ->and($invoice->items->pluck('discount_total')->all())->toBe(['1.0000', '2.0000'])
        ->and($invoice->items->sum(fn ($item) => (float) $item->line_total))->toBe(27.0)
        ->and($invoice->cost_total)->toBe('12.0000')
        ->and($invoice->profit_total)->toBe('15.0000');
});
