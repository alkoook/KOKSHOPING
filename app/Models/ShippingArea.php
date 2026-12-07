<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['shipping_method_id', 'name', 'price', 'currency_code', 'is_active'])]
class ShippingArea extends Model
{
    protected function casts(): array
    {
        return ['price' => 'decimal:4', 'is_active' => 'boolean'];
    }

    public function method(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class, 'shipping_method_id');
    }
}
