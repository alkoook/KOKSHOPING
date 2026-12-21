<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['order_id', 'product_variant_id', 'promotion_id', 'bundle_id', 'bundle_quantity', 'product_name', 'sku', 'quantity', 'unit_price', 'original_unit_price', 'effective_unit_price', 'automatic_discount_total', 'manual_discount_total', 'discount_total', 'tax_total', 'line_total', 'attributes_snapshot'])]
class OrderItem extends Model
{
    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'unit_price' => 'decimal:4', 'original_unit_price' => 'decimal:4', 'effective_unit_price' => 'decimal:4', 'automatic_discount_total' => 'decimal:4', 'manual_discount_total' => 'decimal:4', 'discount_total' => 'decimal:4', 'tax_total' => 'decimal:4', 'line_total' => 'decimal:4', 'bundle_quantity' => 'decimal:4', 'attributes_snapshot' => 'array'];
    }

    public function fulfillmentLabel(): string
    {
        $options = collect($this->attributes_snapshot ?? [])
            ->pluck('value')
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => trim($value))
            ->unique()
            ->implode('، ');

        $label = $this->product_name.($options !== '' ? ' — '.$options : '');

        return $label.($this->sku ? ' ['.$this->sku.']' : '');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(Bundle::class);
    }

    public function supplierReservation(): HasOne
    {
        return $this->hasOne(SupplierQuantityReservation::class);
    }

    public function supplierProcurements(): HasMany
    {
        return $this->hasMany(SupplierProcurement::class);
    }
}
