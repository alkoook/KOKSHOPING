<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['discount_number', 'sales_invoice_id', 'discount_type', 'value', 'amount', 'status', 'journal_entry_id', 'request_payload_hash', 'request_key', 'reason', 'created_by', 'posted_by', 'posted_at'])]
class SalesInvoiceDiscount extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $discount): void {
            if ($discount->getRawOriginal('status') === DocumentStatus::Posted->value
                && array_diff(array_keys($discount->getDirty()), ['updated_at']) !== []) {
                throw new DomainException('الخصم المرحّل غير قابل للتعديل؛ سجّله في سجل التدقيق كما هو.');
            }
        });
        static::deleting(fn () => throw new DomainException('لا يمكن حذف خصم عميل مرحّل.'));
    }

    protected function casts(): array
    {
        return [
            'status' => DocumentStatus::class,
            'value' => 'decimal:4',
            'amount' => 'decimal:4',
            'posted_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }
}
