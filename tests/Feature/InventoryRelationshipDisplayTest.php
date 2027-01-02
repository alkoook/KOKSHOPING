<?php

use App\Enums\InventoryMovementType;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\Inventory\Index;
use App\Livewire\Admin\Reports\Index as ReportsIndex;
use App\Models\InventoryLevel;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

test('inventory remains visible when its product is archived without offering stock actions', function () {
    $user = User::factory()->create();
    Permission::findOrCreate('inventory.adjust', 'web');
    $user->givePermissionTo('inventory.adjust');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $productName = $variant->product->name;
    $level = InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '3.0000',
    ]);
    /* Historical soft-deleted fixture predates the new deletion guard. */ DB::table('products')->where('id', $variant->product_id)->update(['deleted_at' => now()]);

    Livewire::actingAs($user)->test(Index::class)
        ->assertSee($productName)
        ->assertSee('منتج أو نوع مؤرشف')
        ->assertSee('3.0000')
        ->assertSee('الرصيد محفوظ للمراجعة')
        ->assertDontSee('wire:click="openAdjustment('.$variant->id.', '.$warehouse->id.')"', false);

    expect(InventoryLevel::query()->findOrFail($level->id)->quantity)->toBe('3.0000');
});

test('inventory remains visible when its variant is archived', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '2.0000',
    ]);
    /* Historical soft-deleted fixture predates the new deletion guard. */ DB::table('product_variants')->where('id', $variant->id)->update(['deleted_at' => now()]);

    Livewire::actingAs($user)->test(Index::class)
        ->assertSee($variant->product->name)
        ->assertSee('منتج أو نوع مؤرشف')
        ->assertSee('2.0000');
});

test('dashboard identifies archived products without dropping their low stock balances', function () {
    $user = User::factory()->create();
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    InventoryLevel::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'quantity' => '2.0000',
        'reorder_point' => '3.0000',
    ]);
    $productName = $variant->product->name;
    /* Historical soft-deleted fixture predates the new deletion guard. */ DB::table('products')->where('id', $variant->product_id)->update(['deleted_at' => now()]);

    Livewire::actingAs($user)->test(Dashboard::class)
        ->assertSee($productName)
        ->assertSee('منتج أو نوع مؤرشف');
});

test('movement report retains archived product identity and flags missing historical links', function () {
    $user = User::factory()->create();
    Permission::findOrCreate('reports.view', 'web');
    $user->givePermissionTo('reports.view');
    $warehouse = Warehouse::factory()->create();
    $variant = ProductVariant::factory()->create();
    $productName = $variant->product->name;
    StockMovement::query()->create([
        'warehouse_id' => $warehouse->id,
        'product_variant_id' => $variant->id,
        'type' => InventoryMovementType::Adjustment,
        'quantity_change' => '1.0000',
        'quantity_before' => '0.0000',
        'quantity_after' => '1.0000',
        'occurred_at' => now(),
    ]);
    /* Historical soft-deleted fixture predates the new deletion guard. */ DB::table('product_variants')->where('id', $variant->id)->update(['deleted_at' => now()]);

    Livewire::actingAs($user)->test(ReportsIndex::class)
        ->assertSee($productName)
        ->assertSee('منتج أو نوع مؤرشف');
});
