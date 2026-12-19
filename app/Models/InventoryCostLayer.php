<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['warehouse_id', 'product_variant_id', 'source_movement_id', 'inventory_opening_id', 'purchase_invoice_item_id', 'parent_layer_id', 'original_quantity', 'remaining_quantity', 'original_functional_value', 'remaining_functional_value', 'original_unit_cost', 'transaction_currency_code', 'functional_currency_code', 'syp_denomination', 'exchange_rate_id', 'exchange_rate_snapshot', 'received_at'])]
class InventoryCostLayer extends Model
{
    protected function casts(): array
    {
        return [
            'original_quantity' => 'decimal:4',
            'remaining_quantity' => 'decimal:4',
            'original_functional_value' => 'decimal:4',
            'remaining_functional_value' => 'decimal:4',
            'original_unit_cost' => 'decimal:4',
            'exchange_rate_snapshot' => 'decimal:12',
            'received_at' => 'datetime',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function purchaseItem(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoiceItem::class, 'purchase_invoice_item_id');
    }

    public function sourceMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'source_movement_id');
    }
}
