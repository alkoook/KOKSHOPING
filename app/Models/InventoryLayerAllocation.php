<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['stock_movement_id', 'inventory_cost_layer_id', 'quantity', 'functional_value'])]
class InventoryLayerAllocation extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'functional_value' => 'decimal:4'];
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'stock_movement_id');
    }

    public function layer(): BelongsTo
    {
        return $this->belongsTo(InventoryCostLayer::class, 'inventory_cost_layer_id');
    }
}
