<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['return_number', 'purchase_invoice_id', 'warehouse_id', 'return_date', 'status', 'total', 'request_key', 'reason', 'created_by', 'posted_by', 'posted_at'])]
class PurchaseReturn extends Model
{
    protected function casts(): array
    {
        return ['return_date' => 'date', 'status' => DocumentStatus::class, 'total' => 'decimal:4', 'posted_at' => 'datetime'];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(PurchaseInvoice::class, 'purchase_invoice_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PurchaseReturnItem::class);
    }
}
