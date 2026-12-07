<?php

namespace App\Models;

use App\Enums\InventoryMovementType;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['warehouse_id', 'product_variant_id', 'type', 'quantity_change', 'quantity_before', 'quantity_after', 'reference_type', 'reference_id', 'idempotency_key', 'created_by', 'notes', 'occurred_at', 'functional_value_change', 'functional_value_before', 'functional_value_after', 'unit_cost_snapshot', 'valuation_currency_code'])]
class StockMovement extends Model
{
    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(function (self $movement): void {
            if ($movement->getRawOriginal('functional_value_change') !== null) {
                throw new DomainException('لا يمكن تعديل لقطة تكلفة حركة مخزون مقوّمة.');
            }

            $allowed = ['functional_value_change', 'functional_value_before', 'functional_value_after', 'unit_cost_snapshot', 'valuation_currency_code'];
            if (array_diff(array_keys($movement->getDirty()), $allowed) !== []) {
                throw new DomainException('حركة المخزون المنشأة غير قابلة للتعديل؛ استخدم حركة عكس موثقة.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف حركة مخزون منشأة؛ استخدم حركة عكس موثقة.'));
    }

    protected function casts(): array
    {
        return [
            'type' => InventoryMovementType::class,
            'quantity_change' => 'decimal:4',
            'quantity_before' => 'decimal:4',
            'quantity_after' => 'decimal:4',
            'functional_value_change' => 'decimal:4',
            'functional_value_before' => 'decimal:4',
            'functional_value_after' => 'decimal:4',
            'unit_cost_snapshot' => 'decimal:12',
            'occurred_at' => 'datetime',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function reference(): MorphTo
    {
        return $this->morphTo();
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
