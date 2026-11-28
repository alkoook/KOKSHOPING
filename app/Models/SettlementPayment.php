<?php

namespace App\Models;

use App\Enums\FundOwnership;
use App\Enums\SettlementDirection;
use App\Enums\SypDenomination;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['payment_number', 'direction', 'party_type', 'party_id', 'treasury_account_id', 'fund_ownership', 'currency_code', 'original_amount', 'normalized_amount', 'functional_amount', 'unapplied_amount', 'unapplied_functional_amount', 'syp_denomination', 'exchange_rate_id', 'exchange_rate_snapshot', 'journal_entry_id', 'idempotency_key', 'paid_on', 'status', 'created_by', 'description'])]
class SettlementPayment extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            if ($payment->getRawOriginal('status') === 'draft') {
                return;
            }

            $allowed = ['unapplied_amount', 'unapplied_functional_amount', 'status', 'updated_at'];

            if (array_diff(array_keys($payment->getDirty()), $allowed) !== []) {
                throw new DomainException('Posted settlement payment history is immutable.');
            }
        });
        static::deleting(fn () => throw new DomainException('Posted settlement payments cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'direction' => SettlementDirection::class,
            'fund_ownership' => FundOwnership::class,
            'original_amount' => 'decimal:4',
            'normalized_amount' => 'decimal:4',
            'functional_amount' => 'decimal:4',
            'unapplied_amount' => 'decimal:4',
            'unapplied_functional_amount' => 'decimal:4',
            'syp_denomination' => SypDenomination::class,
            'exchange_rate_snapshot' => 'decimal:12',
            'paid_on' => 'date',
        ];
    }

    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    public function treasuryAccount(): BelongsTo
    {
        return $this->belongsTo(TreasuryAccount::class);
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function operationalPayment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }
}
