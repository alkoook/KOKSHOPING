<?php

namespace App\Services;

use App\Enums\ExchangeRateType;
use App\Enums\SypDenomination;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class DailyExchangeRateService
{
    public function __construct(
        private ExchangeRateService $rates,
        private CurrencyConversionService $conversion,
    ) {}

    /** @return array{usd_to_syp: ExchangeRate, syp_to_usd: ExchangeRate} */
    public function record(
        string $businessDate,
        string $sypPerUsd,
        SypDenomination $denomination,
        string $source,
        User $actor,
        ?string $correctionReason = null,
    ): array {
        $denomination = SypDenomination::forCurrentOperation('SYP', $denomination);
        $normalized = $this->conversion->normalizeSyp($sypPerUsd, $denomination);
        if (bccomp($normalized, '0', 4) <= 0) {
            throw new DomainException('يجب أن يكون سعر الصرف بعد توحيد فئة الليرة أكبر من الصفر.');
        }

        $inverse = bcdiv('1', $normalized, (int) config('accounting.exchange_rate_scale', 12));

        return DB::transaction(function () use ($businessDate, $sypPerUsd, $denomination, $source, $actor, $correctionReason, $normalized, $inverse): array {
            Currency::query()->whereKey('USD')->lockForUpdate()->firstOrFail();
            $direct = $this->onDate('USD', 'SYP', $businessDate);
            $reverse = $this->onDate('SYP', 'USD', $businessDate);

            if (($direct || $reverse) && blank($correctionReason)) {
                throw new DomainException('يوجد سعر لهذا التاريخ؛ أدخل سبب التصحيح المعتمد لإنشاء سجل جديد.');
            }

            $reference = 'SYP_'.strtoupper($denomination->value).':'.$sypPerUsd;
            $usdToSyp = $this->rates->record('USD', 'SYP', $normalized, ExchangeRateType::Accounting, $businessDate, $source, $actor, $reference, $direct, $direct ? $correctionReason : null);
            $sypToUsd = $this->rates->record('SYP', 'USD', $inverse, ExchangeRateType::Accounting, $businessDate, $source, $actor, $reference, $reverse, $reverse ? $correctionReason : null);

            return ['usd_to_syp' => $usdToSyp, 'syp_to_usd' => $sypToUsd];
        }, attempts: 3);
    }

    public function effectiveFor(string $businessDate): ?ExchangeRate
    {
        try {
            return $this->rates->effectiveRate('USD', 'SYP', ExchangeRateType::Accounting, $businessDate);
        } catch (DomainException) {
            return null;
        }
    }

    private function onDate(string $base, string $quote, string $date): ?ExchangeRate
    {
        return ExchangeRate::query()->where('base_currency_code', $base)
            ->where('quote_currency_code', $quote)
            ->where('rate_type', ExchangeRateType::Accounting->value)
            ->whereDate('effective_on', $date)->latest('id')->first();
    }
}
