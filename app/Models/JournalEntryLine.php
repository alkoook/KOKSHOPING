<?php

namespace App\Models;

use App\Enums\JournalEntryStatus;
use App\Enums\SypDenomination;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['journal_entry_id', 'account_id', 'transaction_currency_code', 'debit', 'credit', 'transaction_debit', 'transaction_credit', 'normalized_transaction_debit', 'normalized_transaction_credit', 'syp_denomination', 'denomination_ratio', 'exchange_rate_id', 'exchange_rate_snapshot', 'exchange_rate_base_currency_code', 'exchange_rate_quote_currency_code', 'exchange_rate_type', 'exchange_rate_effective_on', 'exchange_rate_source', 'description'])]
class JournalEntryLine extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $line): void {
            $entry = JournalEntry::query()->findOrFail($line->journal_entry_id);

            if ($entry->status === JournalEntryStatus::Posted) {
                throw new DomainException('Lines cannot be added to a posted journal entry.');
            }
        });

        static::updating(function (self $line): void {
            $line->guardPostedEntry();
        });

        static::deleting(function (self $line): void {
            $line->guardPostedEntry();
        });
    }

    protected function casts(): array
    {
        return [
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
            'transaction_debit' => 'decimal:4',
            'transaction_credit' => 'decimal:4',
            'normalized_transaction_debit' => 'decimal:4',
            'normalized_transaction_credit' => 'decimal:4',
            'syp_denomination' => SypDenomination::class,
            'denomination_ratio' => 'decimal:8',
            'exchange_rate_snapshot' => 'decimal:12',
            'exchange_rate_effective_on' => 'date',
        ];
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function transactionCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'transaction_currency_code', 'code');
    }

    public function exchangeRate(): BelongsTo
    {
        return $this->belongsTo(ExchangeRate::class);
    }

    private function guardPostedEntry(): void
    {
        if ($this->entry()->where('status', JournalEntryStatus::Posted->value)->exists()) {
            throw new DomainException('Posted journal entry lines are immutable.');
        }
    }
}
