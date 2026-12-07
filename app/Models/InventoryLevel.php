<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['warehouse_id', 'product_variant_id', 'quantity', 'reserved_quantity', 'reorder_point', 'valuation_quantity', 'valuation_value', 'valuation_currency_code'])]
class InventoryLevel extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'reserved_quantity' => 'decimal:4', 'reorder_point' => 'decimal:4', 'valuation_quantity' => 'decimal:4', 'valuation_value' => 'decimal:4'];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function availableQuantity(): string
    {
        return bcsub($this->quantity, $this->reserved_quantity, 4);
    }
}
