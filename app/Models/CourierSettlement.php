<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['courier_id', 'delivery_batch_id', 'source_treasury_account_id', 'destination_treasury_account_id', 'treasury_movement_id', 'currency_code', 'syp_denomination', 'amount', 'normalized_amount', 'idempotency_key', 'approved_by', 'reference', 'notes'])]
class CourierSettlement extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'decimal:4', 'normalized_amount' => 'decimal:4'];
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(DeliveryBatch::class, 'delivery_batch_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(TreasuryMovement::class, 'treasury_movement_id');
    }

    public function sourceTreasury(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class, 'source_treasury_account_id');
    }

    public function destinationTreasury(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class, 'destination_treasury_account_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
