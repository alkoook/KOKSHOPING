<?php

use App\Enums\InventoryMovementType;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use Illuminate\Support\Str;

test('an inventory adjustment stores an exact before and after ledger entry', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '2.0000',
    ]);

    $movement = app(InventoryService::class)->adjust(
        $variant,
        $warehouse,
        '3.5000',
        InventoryMovementType::Adjustment,
        actor: $user,
        notes: 'Cycle count',
        idempotencyKey: 'inventory-adjustment-test',
    );

    expect($movement->quantity_before)->toBe('2.0000')
        ->and($movement->quantity_after)->toBe('5.5000')
        ->and($movement->quantity_change)->toBe('3.5000')
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('5.5000')
        ->and(StockMovement::query()->count())->toBe(1);

    $duplicate = app(InventoryService::class)->adjust(
        $variant,
        $warehouse,
        '3.5000',
        InventoryMovementType::Adjustment,
        actor: $user,
        idempotencyKey: 'inventory-adjustment-test',
    );

    expect($duplicate->is($movement))->toBeTrue()
        ->and(InventoryLevel::query()->firstOrFail()->quantity)->toBe('5.5000')
        ->and(StockMovement::query()->count())->toBe(1);

    expect(fn () => app(InventoryService::class)->adjust(
        $variant,
        $warehouse,
        '3.5000',
        InventoryMovementType::Adjustment,
        actor: $user,
        notes: 'Different cycle count',
        idempotencyKey: 'inventory-adjustment-test',
    ))->toThrow(DomainException::class);
});

test('tracked inventory cannot be adjusted below zero', function () {
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '2.0000',
    ]);

    expect(fn () => app(InventoryService::class)->adjust(
        $variant,
        $warehouse,
        '-3.0000',
        InventoryMovementType::Adjustment,
    ))->toThrow(DomainException::class);

    expect(InventoryLevel::query()->firstOrFail()->quantity)->toBe('2.0000')
        ->and(StockMovement::query()->count())->toBe(0);
});

test('warehouse transfers are atomic traceable and idempotent', function () {
    $user = User::factory()->create();
    $source = Warehouse::factory()->create();
    $destination = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create(['track_inventory' => true]);
    InventoryLevel::query()->create(['warehouse_id' => $source->id, 'product_variant_id' => $variant->id, 'quantity' => '7.0000']);
    InventoryLevel::query()->create(['warehouse_id' => $destination->id, 'product_variant_id' => $variant->id, 'quantity' => '1.0000']);
    $key = (string) Str::uuid();

    $movements = app(InventoryService::class)->transfer($variant, $source, $destination, '2.5000', $user, 'Restock branch', $key);
    $duplicate = app(InventoryService::class)->transfer($variant, $source, $destination, '2.5000', $user, 'Restock branch', $key);

    expect($movements['out']->type)->toBe(InventoryMovementType::TransferOut)
        ->and($movements['in']->type)->toBe(InventoryMovementType::TransferIn)
        ->and($duplicate['out']->is($movements['out']))->toBeTrue()
        ->and(InventoryLevel::query()->whereBelongsTo($source)->whereBelongsTo($variant, 'variant')->value('quantity'))->toBe('4.5000')
        ->and(InventoryLevel::query()->whereBelongsTo($destination)->whereBelongsTo($variant, 'variant')->value('quantity'))->toBe('3.5000')
        ->and(StockMovement::query()->count())->toBe(2);
});
