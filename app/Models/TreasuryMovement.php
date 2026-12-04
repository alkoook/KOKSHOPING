<?php

namespace App\Models;

use App\Enums\SypDenomination;
use App\Enums\TreasuryMovementType;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['treasury_account_id', 'type', 'direction', 'original_amount', 'normalized_amount', 'functional_amount', 'balance_after', 'functional_balance_after', 'syp_denomination', 'exchange_rate_id', 'exchange_rate_snapshot', 'journal_entry_id', 'source_type', 'source_id', 'transfer_group', 'idempotency_key', 'occurred_on', 'created_by', 'description', 'status'])]
class TreasuryMovement extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $movement): void {
            if ($movement->getRawOriginal('status') !== 'draft') {
                throw new DomainException('Posted treasury movements are immutable.');
            }
        });
        static::deleting(fn () => throw new DomainException('Treasury movements cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'type' => TreasuryMovementType::class,
            'original_amount' => 'decimal:4',
            'normalized_amount' => 'decimal:4',
            'functional_amount' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'functional_balance_after' => 'decimal:4',
            'syp_denomination' => SypDenomination::class,
            'exchange_rate_snapshot' => 'decimal:12',
            'occurred_on' => 'date',
        ];
    }

    public function treasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
