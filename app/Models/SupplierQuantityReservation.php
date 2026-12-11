<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_item_id', 'product_variant_id', 'supplier_availability_id', 'quantity', 'consumed_quantity', 'status', 'released_at', 'fulfilled_at'])]
class SupplierQuantityReservation extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'consumed_quantity' => 'decimal:4', 'released_at' => 'datetime', 'fulfilled_at' => 'datetime'];
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function availability(): BelongsTo
    {
        return $this->belongsTo(SupplierAvailability::class, 'supplier_availability_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'reserved' => 'محجوز لدى المورد',
            'fulfilled' => 'اشتريت الكمية كاملة',
            'released' => 'أُلغي الحجز',
            default => 'بحاجة إلى مراجعة',
        };
    }
}
