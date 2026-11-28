<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['idempotency_key', 'order_item_id', 'product_variant_id', 'supplier_id', 'quantity', 'original_unit_cost', 'original_currency', 'syp_denomination', 'functional_unit_cost', 'functional_currency', 'exchange_rate_id', 'exchange_rate_snapshot', 'purchased_at', 'supplier_receipt_reference', 'private_receipt_path', 'notes', 'recorded_by'])]
class SupplierProcurement extends Model
{
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:4',
            'original_unit_cost' => 'decimal:4',
            'functional_unit_cost' => 'decimal:4',
            'exchange_rate_snapshot' => 'decimal:12',
            'purchased_at' => 'datetime',
        ];
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
