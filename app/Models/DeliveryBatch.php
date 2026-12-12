<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['batch_number', 'courier_id', 'status', 'dispatched_at', 'closed_at', 'created_by', 'notes'])]
class DeliveryBatch extends Model
{
    protected function casts(): array
    {
        return ['dispatched_at' => 'datetime', 'closed_at' => 'datetime'];
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(DeliveryAssignment::class);
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(CourierSettlement::class);
    }

    public function financialAdjustments(): HasMany
    {
        return $this->hasMany(CourierFinancialAdjustment::class);
    }
}
