<?php

namespace Tests\Support;

use App\Enums\InventoryMovementType;
use App\Models\InventoryLevel;
use App\Models\StockMovement;
use App\Services\InventoryLayerService;

class ValuedInventoryFixture
{
    public static function attach(InventoryLevel $level): void
    {
        $quantity = (string) $level->valuation_quantity;
        $value = (string) $level->valuation_value;
        $receipt = StockMovement::query()->create([
            'warehouse_id' => $level->warehouse_id,
            'product_variant_id' => $level->product_variant_id,
            'type' => InventoryMovementType::Purchase,
            'quantity_change' => $quantity,
            'quantity_before' => '0.0000',
            'quantity_after' => $quantity,
            'occurred_at' => now()->subDay(),
            'notes' => 'Isolated test fixture: documented opening FIFO layer.',
        ]);

        app(InventoryLayerService::class)->receive($receipt, $value, $level->valuation_currency_code ?? 'USD');
    }
}
