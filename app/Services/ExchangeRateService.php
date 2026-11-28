<?php

namespace App\Services;

use App\Enums\ExchangeRateType;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Throwable;

class ExchangeRateService
{
    public function __construct(
        private CurrencyConversionService $conversion,
        private AuditService $audit,
    ) {}

    public function record(
        string $baseCurrencyCode,
        string $quoteCurrencyCode,
        string $rate,
        ExchangeRateType $type,
        string $effectiveOn,
        string $source,
        User $actor,
        ?string $sourceReference = null,
        ?ExchangeRate $supersedes = null,
        ?string $overrideReason = null,
    ): ExchangeRate {
        if (! $actor->can('accounting.exchange-rates.manage')) {
            throw new DomainException('The user is not authorized to manage exchange rates.');
        }

        $base = $this->activeCurrency($baseCurrencyCode);
        $quote = $this->activeCurrency($quoteCurrencyCode);

        if ($base->is($quote)) {
            throw new DomainException('An exchange rate requires two different currencies.');
        }

        $normalizedRate = $this->conversion->rate($rate);
        $date = $this->parseDate($effectiveOn);
        $source = trim($source);

        if ($source === '' || mb_strlen($source) > 255) {
            throw new DomainException('An exchange rate source of at most 255 characters is required.');
        }

        if ($supersedes !== null) {
            if (! $actor->can('accounting.exchange-rates.override')) {
                throw new DomainException('An exchange-rate override requires explicit authorization.');
            }

            if ($supersedes->base_currency_code !== $base->code || $supersedes->quote_currency_code !== $quote->code || $supersedes->rate_type !== $type) {
                throw new DomainException('An override must preserve the original currency pair and rate type.');
            }

            if (trim((string) $overrideReason) === '') {
                throw new DomainException('An authorized exchange-rate override requires a reason.');
            }
        }

        return DB::transaction(function () use ($base, $quote, $normalizedRate, $type, $date, $source, $sourceReference, $actor, $supersedes, $overrideReason): ExchangeRate {
            $exchangeRate = ExchangeRate::query()->create([
                'base_currency_code' => $base->code,
                'quote_currency_code' => $quote->code,
                'rate' => $normalizedRate,
                'rate_type' => $type,
                'effective_on' => $date->toDateString(),
                'source' => $source,
                'source_reference' => $sourceReference === null ? null : (trim($sourceReference) ?: null),
                'is_override' => $supersedes !== null,
                'supersedes_exchange_rate_id' => $supersedes?->id,
                'override_reason' => $supersedes === null ? null : trim((string) $overrideReason),
                'created_by' => $actor->id,
                'authorized_by' => $supersedes === null ? null : $actor->id,
                'authorized_at' => $supersedes === null ? null : now(),
            ]);
            $this->audit->record(
                $supersedes === null ? 'exchange_rate.recorded' : 'exchange_rate.overridden',
                $exchangeRate,
                $actor,
                newValues: [
                    'base_currency_code' => $base->code,
                    'quote_currency_code' => $quote->code,
                    'rate' => $normalizedRate,
                    'rate_type' => $type->value,
                    'effective_on' => $date->toDateString(),
                    'supersedes_exchange_rate_id' => $supersedes?->id,
                ],
                request: request(),
            );

            return $exchangeRate;
        }, attempts: 3);
    }

    public function effectiveRate(
        string $baseCurrencyCode,
        string $quoteCurrencyCode,
        ExchangeRateType $type,
        string $effectiveOn,
    ): ExchangeRate {
        $date = $this->parseDate($effectiveOn);
        $rate = ExchangeRate::query()
            ->where('base_currency_code', strtoupper(trim($baseCurrencyCode)))
            ->where('quote_currency_code', strtoupper(trim($quoteCurrencyCode)))
            ->where('rate_type', $type->value)
            ->whereDate('effective_on', '<=', $date->toDateString())
            ->orderByDesc('effective_on')
            ->orderByDesc('id')
            ->first();

        if ($rate === null) {
            throw new DomainException('No applicable exchange rate exists for the explicit currency direction and accounting date.');
        }

        return $rate;
    }

    public function recordDerivedCarryingRate(
        string $baseCurrencyCode,
        string $quoteCurrencyCode,
        string $rate,
        string $effectiveOn,
        string $source,
        User $actor,
    ): ExchangeRate {
        if (! $actor->can('accounting.treasury.manage')) {
            throw new DomainException('The user is not authorized to derive treasury carrying rates.');
        }

        $base = $this->activeCurrency($baseCurrencyCode);
        $quote = $this->activeCurrency($quoteCurrencyCode);

        if ($base->is($quote)) {
            throw new DomainException('A derived carrying rate requires two different currencies.');
        }

        $normalizedRate = $this->conversion->rate($rate);
        $date = $this->parseDate($effectiveOn);

        return DB::transaction(function () use ($base, $quote, $normalizedRate, $date, $source, $actor): ExchangeRate {
            $exchangeRate = ExchangeRate::query()->create([
                'base_currency_code' => $base->code,
                'quote_currency_code' => $quote->code,
                'rate' => $normalizedRate,
                'rate_type' => ExchangeRateType::Derived,
                'effective_on' => $date->toDateString(),
                'source' => trim($source),
                'created_by' => $actor->id,
            ]);
            $this->audit->record(
                'exchange_rate.carrying_rate_derived',
                $exchangeRate,
                $actor,
                newValues: [
                    'base_currency_code' => $base->code,
                    'quote_currency_code' => $quote->code,
                    'rate' => $normalizedRate,
                    'effective_on' => $date->toDateString(),
                ],
                request: request(),
            );

            return $exchangeRate;
        }, attempts: 3);
    }

    private function activeCurrency(string $currencyCode): Currency
    {
        $currency = Currency::query()->whereKey(strtoupper(trim($currencyCode)))->where('is_active', true)->first();

        if ($currency === null) {
            throw new DomainException('Exchange rates require active configured currencies.');
        }

        return $currency;
    }

    private function parseDate(string $date): CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        } catch (Throwable) {
            throw new DomainException('Exchange-rate dates must use the Y-m-d format.');
        }

        if ($parsed === false || $parsed->toDateString() !== $date) {
            throw new DomainException('Exchange-rate dates must use the Y-m-d format.');
        }

        return $parsed;
    }
}
