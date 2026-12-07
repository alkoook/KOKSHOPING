<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'free_quantity_threshold', 'is_active'])]
class ShippingMethod extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'free_quantity_threshold' => 'integer'];
    }

    public function areas(): HasMany
    {
        return $this->hasMany(ShippingArea::class);
    }

    public function freeShippingProducts(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_free_shipping_methods');
    }
}
