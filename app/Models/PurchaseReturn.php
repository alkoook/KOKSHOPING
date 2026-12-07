<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['return_number', 'purchase_invoice_id', 'warehouse_id', 'return_date', 'status', 'total', 'reimbursement_due', 'reimbursed_total', 'journal_entry_id', 'request_key', 'request_payload_hash', 'reason', 'created_by', 'posted_by', 'posted_at'])]
class PurchaseReturn extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $return): void {
            if ($return->getRawOriginal('status') === DocumentStatus::Posted->value
                && array_diff(array_keys($return->getDirty()), ['reimbursed_total', 'updated_at']) !== []) {
                throw new DomainException('الإشعار المدين المرحل غير قابل للتعديل؛ سجّل تحصيل المورد منفصلاً.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف مرتجع شراء معتمد.'));
    }

    protected function casts(): array
    {
        return ['return_date' => 'date', 'status' => DocumentStatus::class, 'total' => 'decimal:4', 'reimbursement_due' => 'decimal:4', 'reimbursed_total' => 'decimal:4', 'posted_at' => 'datetime'];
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
