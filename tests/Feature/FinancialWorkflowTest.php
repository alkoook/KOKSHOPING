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
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\PaymentService;
use App\Services\ReturnService;
use App\Services\SalesInvoiceService;
use Illuminate\Support\Str;

test('a complete sales workflow preserves stock money and historical values', function () {
    $user = User::factory()->create();
    $customer = Customer::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '8.0000', 'price' => '20.0000']);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '10.0000',
    ]);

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

    app(SalesInvoiceService::class)->post($invoice, $user);
    $invoice->refresh();

    expect($invoice->status)->toBe(DocumentStatus::Posted)
        ->and($invoice->cost_total)->toBe('16.0000')
        ->and($invoice->profit_total)->toBe('24.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('8.0000');

    $paymentKey = (string) Str::uuid();
    $payment = app(PaymentService::class)->register(
        $invoice,
        '40.0000',
        PaymentMethod::Cash,
        $user,
        now()->toDateTimeString(),
        idempotencyKey: $paymentKey,
    );
    $duplicate = app(PaymentService::class)->register(
        $invoice,
        '40.0000',
        PaymentMethod::Cash,
        $user,
        now()->toDateTimeString(),
        idempotencyKey: $paymentKey,
    );

    expect($duplicate->is($payment))->toBeTrue()
        ->and(Payment::query()->count())->toBe(1)
        ->and($invoice->fresh()->paid_total)->toBe('40.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::Paid);

    $return = app(ReturnService::class)->postSaleReturn(
        $invoice,
        [$invoice->items->first()->id => '1.0000'],
        $user,
        'Customer return',
        (string) Str::uuid(),
    );

    expect($return->status)->toBe(DocumentStatus::Posted)
        ->and($return->total)->toBe('20.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('9.0000')
        ->and(SalesReturn::query()->count())->toBe(1)
        ->and($invoice->fresh()->refunded_total)->toBe('0.0000');

    app(PaymentService::class)->refundSale(
        $invoice,
        '10.0000',
        PaymentMethod::Cash,
        $user,
        now()->toDateTimeString(),
        idempotencyKey: (string) Str::uuid(),
    );

    expect($invoice->fresh()->refunded_total)->toBe('10.0000')
        ->and($invoice->fresh()->payment_status)->toBe(PaymentStatus::PartiallyRefunded)
        ->and(Payment::query()->where('direction', 'outgoing')->count())->toBe(1)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::SaleReturn)->count())->toBe(1);
});

test('overpayments and excessive return quantities are rejected atomically', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000']);
    $invoice = app(InvoiceCreationService::class)->createSale(
        null,
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '1.0000', 'unit_price' => '10.0000']],
        $user,
    );
    app(SalesInvoiceService::class)->post($invoice, $user);

    expect(fn () => app(PaymentService::class)->register($invoice, '11.0000', PaymentMethod::Cash, $user, now()->toDateTimeString()))
        ->toThrow(DomainException::class)
        ->and(fn () => app(ReturnService::class)->postSaleReturn($invoice, [$invoice->items->first()->id => '2.0000'], $user, 'Invalid', (string) Str::uuid()))
        ->toThrow(DomainException::class);

    expect(Payment::query()->count())->toBe(0)
        ->and(SalesReturn::query()->count())->toBe(0)
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('4.0000');
});

test('cancelling an unpaid posted sale reverses stock exactly once', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000']);
    $invoice = app(InvoiceCreationService::class)->createSale(
        null,
        $warehouse,
        today()->toDateString(),
        'USD',
        [['variant_id' => $variant->id, 'quantity' => '2.0000', 'unit_price' => '10.0000']],
        $user,
    );
    $service = app(SalesInvoiceService::class);
    $service->post($invoice, $user);
    $service->cancel($invoice, $user, 'Customer cancelled before payment');

    expect($invoice->fresh()->status)->toBe(DocumentStatus::Cancelled)
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('5.0000')
        ->and($variant->stockMovements()->where('type', InventoryMovementType::Sale)->count())->toBe(1)
        ->and($variant->stockMovements()->where('type', InventoryMovementType::SaleReturn)->count())->toBe(1);

    expect(fn () => $service->cancel($invoice, $user, 'Duplicate cancellation'))->toThrow(DomainException::class);
});

test('document discounts are allocated deterministically before profit is frozen', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $first = ProductVariant::factory()->create(['cost' => '4.0000']);
    $second = ProductVariant::factory()->create(['cost' => '8.0000']);

    foreach ([$first, $second] as $variant) {
        InventoryLevel::query()->create(['warehouse_id' => $warehouse->id, 'product_variant_id' => $variant->id, 'quantity' => '5.0000']);
    }

    $invoice = app(InvoiceCreationService::class)->createSale(
        null,
        $warehouse,
        today()->toDateString(),
        'USD',
        [
            ['variant_id' => $first->id, 'quantity' => '1.0000', 'unit_price' => '10.0000'],
            ['variant_id' => $second->id, 'quantity' => '1.0000', 'unit_price' => '20.0000'],
        ],
        $user,
        discountTotal: '3.0000',
        taxTotal: '2.0000',
    );
    app(SalesInvoiceService::class)->post($invoice, $user);
    $invoice->refresh()->load('items');

    expect($invoice->subtotal)->toBe('30.0000')
        ->and($invoice->discount_total)->toBe('3.0000')
        ->and($invoice->grand_total)->toBe('29.0000')
        ->and($invoice->items->pluck('discount_total')->all())->toBe(['1.0000', '2.0000'])
        ->and($invoice->items->sum(fn ($item) => (float) $item->line_total))->toBe(27.0)
        ->and($invoice->cost_total)->toBe('12.0000')
        ->and($invoice->profit_total)->toBe('15.0000');
});
