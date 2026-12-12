<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'phone', 'whatsapp', 'photo_path', 'kind', 'is_active', 'notes', 'user_id'])]
class Courier extends Model
{
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function areas(): BelongsToMany
    {
        return $this->belongsToMany(ShippingArea::class, 'courier_shipping_areas');
    }

    public function treasuryAccounts(): BelongsToMany
    {
        return $this->belongsToMany(TreasuryAccount::class, 'courier_treasury_accounts')->withPivot('currency_code');
    }

    public function batches(): HasMany
    {
        return $this->hasMany(DeliveryBatch::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DeliveryAssignment::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CourierSettlement::class);
    }
}
