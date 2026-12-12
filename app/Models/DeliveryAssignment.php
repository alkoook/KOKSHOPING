<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'active_order_id', 'delivery_batch_id', 'courier_id', 'status', 'outcome', 'prepared_at', 'dispatched_at', 'reported_at', 'confirmed_at', 'rescheduled_for', 'reported_amount', 'reported_currency', 'reported_denomination', 'outcome_notes', 'proof_path', 'prepared_by', 'confirmed_by', 'parcel_received_at', 'parcel_condition', 'parcel_inspection_notes', 'parcel_inspected_at', 'parcel_inspected_by'])]
class DeliveryAssignment extends Model
{
    protected function casts(): array
    {
        return [
            'prepared_at' => 'datetime', 'dispatched_at' => 'datetime', 'reported_at' => 'datetime',
            'confirmed_at' => 'datetime', 'rescheduled_for' => 'datetime', 'reported_amount' => 'decimal:4',
            'parcel_received_at' => 'datetime', 'parcel_inspected_at' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(DeliveryBatch::class, 'delivery_batch_id');
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(Courier::class);
    }
}
