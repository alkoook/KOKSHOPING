<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'is_active'])]
class DeliveryCompany extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function shippingMethods(): HasMany
    {
        return $this->hasMany(ShippingMethod::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(DeliveryCompanyCollection::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(DeliveryCompanySettlement::class);
    }
}
