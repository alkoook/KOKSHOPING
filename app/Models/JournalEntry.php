<?php

namespace App\Models;

use App\Enums\JournalEntryStatus;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['entry_number', 'financial_period_id', 'entry_date', 'functional_currency_code', 'status', 'posting_type', 'source_type', 'source_id', 'idempotency_key', 'reversal_of_id', 'description', 'posted_by', 'posted_at'])]
class JournalEntry extends Model
{
    protected static function booted(): void
    {
        static::creating(function (self $entry): void {
            if ($entry->status === JournalEntryStatus::Posted) {
                throw new DomainException('Journal entries must be created as drafts and validated before posting.');
            }
        });

        static::updating(function (self $entry): void {
            if ($entry->getRawOriginal('status') === JournalEntryStatus::Posted->value) {
                throw new DomainException('Posted journal entries are immutable. Create a reversal entry instead.');
            }

            if ($entry->isDirty('status') && $entry->status === JournalEntryStatus::Posted) {
                $entry->validatePostingState();
            }
        });

        static::deleting(function (self $entry): void {
            if ($entry->status === JournalEntryStatus::Posted) {
                throw new DomainException('Posted journal entries cannot be deleted. Create a reversal entry instead.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'entry_date' => 'date',
            'status' => JournalEntryStatus::class,
            'posted_at' => 'datetime',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(FinancialPeriod::class, 'financial_period_id');
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function lines(): HasMany
    {
        return $this->hasMany(JournalEntryLine::class);
    }

    public function postedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    public function functionalCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'functional_currency_code', 'code');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    private function validatePostingState(): void
    {
        if ($this->functional_currency_code === null || $this->posted_at === null) {
            throw new DomainException('A posted journal entry requires a functional currency and posting timestamp.');
        }

        $lines = $this->lines()->get(['debit', 'credit']);

        if ($lines->count() < 2) {
            throw new DomainException('A posted journal entry requires at least two lines.');
        }

        $totalDebit = '0.0000';
        $totalCredit = '0.0000';

        foreach ($lines as $line) {
            if ((bccomp($line->debit, '0', 4) > 0) === (bccomp($line->credit, '0', 4) > 0)) {
                throw new DomainException('Each posted journal line must contain either a debit or a credit amount.');
            }

            $totalDebit = bcadd($totalDebit, $line->debit, 4);
            $totalCredit = bcadd($totalCredit, $line->credit, 4);
        }

        if (bccomp($totalDebit, $totalCredit, 4) !== 0) {
            throw new DomainException('Posted journal entry debits and credits must balance exactly.');
        }
    }
}
