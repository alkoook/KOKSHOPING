<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['singleton_key', 'functional_currency_code', 'activated_at', 'activated_by'])]
class AccountingConfiguration extends Model
{
    protected static function booted(): void
    {
        static::updating(function (self $configuration): void {
            if ($configuration->isDirty('functional_currency_code') && ($configuration->getRawOriginal('activated_at') !== null || JournalEntry::query()->whereNotNull('posted_at')->exists())) {
                throw new DomainException('The functional currency cannot change after accounting postings exist.');
            }
        });
    }

    protected function casts(): array
    {
        return ['activated_at' => 'datetime'];
    }

    public function functionalCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'functional_currency_code', 'code');
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
    }
}
