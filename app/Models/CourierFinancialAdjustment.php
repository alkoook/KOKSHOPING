<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['delivery_batch_id', 'courier_id', 'kind', 'status', 'currency_code', 'syp_denomination', 'amount', 'normalized_amount', 'request_key', 'reason', 'review_notes', 'expense_category_id', 'expense_id', 'reported_by', 'reviewed_by', 'reviewed_at'])]
class CourierFinancialAdjustment extends Model
{
    protected function casts(): array
    {
        return ['amount' => 'decimal:4', 'normalized_amount' => 'decimal:4', 'reviewed_at' => 'datetime'];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(DeliveryBatch::class, 'delivery_batch_id');
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
