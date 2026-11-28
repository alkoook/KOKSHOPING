<?php

namespace App\Models;

use App\Enums\OpenItemType;
use App\Enums\SypDenomination;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['item_number', 'type', 'party_type', 'party_id', 'source_type', 'source_id', 'currency_code', 'original_amount', 'normalized_amount', 'functional_amount', 'outstanding_amount', 'outstanding_functional_amount', 'syp_denomination', 'exchange_rate_id', 'exchange_rate_snapshot', 'recognition_journal_entry_id', 'idempotency_key', 'recognized_on', 'due_date', 'status', 'created_by'])]
class OpenItem extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $item): void {
            if ($item->getRawOriginal('status') === 'draft') {
                return;
            }

            $allowed = ['outstanding_amount', 'outstanding_functional_amount', 'status', 'updated_at'];

            if (array_diff(array_keys($item->getDirty()), $allowed) !== []) {
                throw new DomainException('Recognized open-item history is immutable.');
            }
        });
        static::deleting(fn () => throw new DomainException('Recognized open items cannot be deleted.'));
    }

    protected function casts(): array
    {
        return [
            'type' => OpenItemType::class,
            'original_amount' => 'decimal:4',
            'normalized_amount' => 'decimal:4',
            'functional_amount' => 'decimal:4',
            'outstanding_amount' => 'decimal:4',
            'outstanding_functional_amount' => 'decimal:4',
            'syp_denomination' => SypDenomination::class,
            'exchange_rate_snapshot' => 'decimal:12',
            'recognized_on' => 'date',
            'due_date' => 'date',
        ];
    }

    public function party(): MorphTo
    {
        return $this->morphTo();
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function recognitionJournalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'recognition_journal_entry_id');
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }
}
