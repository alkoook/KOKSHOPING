<?php

use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\InventoryCostLayer;
use App\Models\Warehouse;
use App\Services\InvoiceCreationService;
use App\Services\OrderService;
use App\Services\SalesInvoiceService;
use Tests\Support\AutomaticCollectionFixture;

test('direct sale consumes only free stock and leaves the reserved order fulfillable with exact FIFO cost', function () {
    [$order, $actor, $accounts, $level] = AutomaticCollectionFixture::create();
    $order->items()->update(['quantity' => '8.0000', 'line_total' => '160.0000']);
    $order->update(['subtotal' => '160.0000', 'grand_total' => '160.0000']);
    $level->update(['reserved_quantity' => '8.0000']);
    $invoice = app(InvoiceCreationService::class)->createSale(
        Customer::factory()->create(), $order->warehouse ?? Warehouse::findOrFail($level->warehouse_id), today()->toDateString(), 'USD',
        [['variant_id' => $level->product_variant_id, 'quantity' => '2.0000', 'unit_price' => '20.0000']], $actor,
    );
    app(SalesInvoiceService::class)->post($invoice, $actor, true);
    expect($level->fresh()->quantity)->toBe('8.0000')->and($level->fresh()->reserved_quantity)->toBe('8.0000');
    app(OrderService::class)->transition($order, OrderStatus::Delivered, $actor);
    expect($level->fresh()->quantity)->toBe('0.0000')->and($level->fresh()->reserved_quantity)->toBe('0.0000')
        ->and($level->fresh()->valuation_value)->toBe('0.0000')->and($level->fresh()->valuation_quantity)->toBe('0.0000');
    expect(InventoryCostLayer::query()->where('product_variant_id', $level->product_variant_id)->sum('remaining_quantity'))->toBe('0.0000');
});
