<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['settlement_payment_id', 'open_item_id', 'payment_amount', 'document_amount', 'payment_functional_amount', 'document_functional_amount', 'realized_fx_gain', 'realized_fx_loss', 'settlement_exchange_rate_id', 'settlement_exchange_rate_snapshot', 'journal_entry_id', 'idempotency_key', 'allocated_on', 'created_by', 'status'])]
class PaymentAllocation extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $allocation): void {
            if ($allocation->getRawOriginal('status') !== 'draft') {
                throw new DomainException('Posted payment allocations are immutable.');
            }
        });
        static::deleting(fn () => throw new DomainException('Posted payment allocations cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'payment_amount' => 'decimal:4',
            'document_amount' => 'decimal:4',
            'payment_functional_amount' => 'decimal:4',
            'document_functional_amount' => 'decimal:4',
            'realized_fx_gain' => 'decimal:4',
            'realized_fx_loss' => 'decimal:4',
            'settlement_exchange_rate_snapshot' => 'decimal:12',
            'allocated_on' => 'date',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(SettlementPayment::class, 'settlement_payment_id');
    }

    public function openItem(): BelongsTo
    {
        return $this->belongsTo(OpenItem::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }
}
