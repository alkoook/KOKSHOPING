<?php

use App\Enums\DocumentStatus;
use App\Enums\InventoryMovementType;
use App\Models\Customer;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\PurchaseInvoice;
use App\Models\SalesInvoice;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PurchaseInvoiceService;
use App\Services\SalesInvoiceService;
use Tests\Support\PurchaseInvoiceAccountingTestContext;
use Tests\Support\SalesInvoiceAccountingTestContext;

test('posting purchases and sales updates stock and freezes sales cost', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['cost' => '6.0000']);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '0.0000',
    ]);

    $purchase = PurchaseInvoice::factory()
        ->for(Supplier::factory())
        ->for($warehouse)
        ->for($user, 'creator')
        ->create([
            'subtotal' => '40.0000',
            'discount_total' => '0.0000',
            'tax_total' => '0.0000',
            'shipping_total' => '0.0000',
            'grand_total' => '40.0000',
        ]);
    $purchase->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '5.0000',
        'unit_cost' => '8.0000',
        'line_total' => '40.0000',
    ]);

    PurchaseInvoiceAccountingTestContext::configure($user);
    app(PurchaseInvoiceService::class)->post($purchase, $user, true);

    expect($purchase->fresh()->status)->toBe(DocumentStatus::Posted)
        ->and($purchase->fresh()->presentation_snapshot)->toBeArray()
        ->and($variant->fresh()->cost)->toBe('8.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('5.0000');

    $sale = SalesInvoice::factory()
        ->for(Customer::factory())
        ->for($warehouse)
        ->for($user, 'creator')
        ->create(['subtotal' => '40.0000', 'grand_total' => '40.0000']);
    $saleItem = $sale->items()->create([
        'product_variant_id' => $variant->id,
        'product_name' => $variant->product->name,
        'sku' => $variant->sku,
        'quantity' => '2.0000',
        'unit_price' => '20.0000',
        'line_total' => '40.0000',
    ]);

    SalesInvoiceAccountingTestContext::configure($user);
    app(SalesInvoiceService::class)->post($sale, $user, true);
    $sale->refresh();

    expect($sale->status)->toBe(DocumentStatus::Posted)
        ->and($sale->presentation_snapshot)->toBeArray()
        ->and($sale->cost_total)->toBe('16.0000')
        ->and($sale->profit_total)->toBe('24.0000')
        ->and($saleItem->fresh()->unit_cost_snapshot)->toBe('8.0000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('3.0000')
        ->and(StockMovement::query()->where('type', InventoryMovementType::Purchase)->count())->toBe(1)
        ->and(StockMovement::query()->where('type', InventoryMovementType::Sale)->count())->toBe(1);
});

test('a posted invoice cannot be posted twice', function () {
    $user = User::factory()->create();
    $invoice = PurchaseInvoice::factory()->create([
        'status' => DocumentStatus::Posted,
        'created_by' => $user->id,
    ]);

    expect(fn () => app(PurchaseInvoiceService::class)->post($invoice, $user))
        ->toThrow(DomainException::class);
});
