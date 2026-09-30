<?php

namespace App\Models;

use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['product_id', 'name', 'sku', 'barcode', 'option_signature', 'cost', 'price', 'weight', 'track_inventory', 'is_active'])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['cost' => 'decimal:4', 'price' => 'decimal:4', 'weight' => 'decimal:4', 'track_inventory' => 'boolean', 'is_active' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function options(): BelongsToMany
    {
        return $this->belongsToMany(AttributeOption::class);
    }

    public function inventoryLevels(): HasMany
    {
        return $this->hasMany(InventoryLevel::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }

    public function effectivePrice(): string
    {
        return $this->price ?? $this->product->price;
    }

    public function effectiveCost(): string
    {
        return $this->cost ?? $this->product->cost;
    }

    public function availableQuantity(): string
    {
        if (! $this->track_inventory || ! $this->product->track_inventory) {
            return '999999.0000';
        }

        return $this->inventoryLevels->reduce(
            fn (string $available, InventoryLevel $level): string => bcadd($available, $level->availableQuantity(), 4),
            '0.0000',
        );
    }
}
