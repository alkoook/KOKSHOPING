<?php

namespace App\Models;

use App\Enums\ExchangeRateType;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['base_currency_code', 'quote_currency_code', 'rate', 'rate_type', 'effective_on', 'source', 'source_reference', 'is_override', 'supersedes_exchange_rate_id', 'override_reason', 'created_by', 'authorized_by', 'authorized_at'])]
class ExchangeRate extends Model
{
    protected static function booted(): void
    {
        static::updating(fn () => throw new DomainException('Exchange rates are immutable. Record a new rate or authorized override instead.'));
        static::deleting(fn () => throw new DomainException('Exchange rates cannot be deleted because they are historical accounting evidence.'));
    }

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:12',
            'rate_type' => ExchangeRateType::class,
            'effective_on' => 'date',
            'is_override' => 'boolean',
            'authorized_at' => 'datetime',
        ];
    }

    public function baseCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'base_currency_code', 'code');
    }

    public function quoteCurrency(): BelongsTo
    {
        return $this->belongsTo(Currency::class, 'quote_currency_code', 'code');
    }

    public function supersededRate(): BelongsTo
    {
        return $this->belongsTo(self::class, 'supersedes_exchange_rate_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by');
    }
}
