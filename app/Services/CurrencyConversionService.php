<?php

namespace App\Services;

use App\Enums\SypDenomination;
use DomainException;

class CurrencyConversionService
{
    public const SYP_OLD_TO_NEW_RATIO = '100.00000000';

    public function amount(string $amount): string
    {
        return $this->normalizeNonNegative($amount, (int) config('accounting.amount_scale', 4), 'Monetary amounts');
    }

    public function rate(string $rate): string
    {
        $normalized = $this->normalizeNonNegative($rate, (int) config('accounting.exchange_rate_scale', 12), 'Exchange rates');

        if (bccomp($normalized, '0', (int) config('accounting.exchange_rate_scale', 12)) <= 0) {
            throw new DomainException('Exchange rates must be greater than zero.');
        }

        return $normalized;
    }

    public function convert(string $amount, string $rate): string
    {
        $amountScale = (int) config('accounting.amount_scale', 4);
        $rateScale = (int) config('accounting.exchange_rate_scale', 12);
        $product = bcmul($this->amount($amount), $this->rate($rate), $amountScale + $rateScale);

        return $this->round($product, $amountScale);
    }

    public function normalizeSyp(string $amount, SypDenomination $denomination): string
    {
        $normalized = $this->amount($amount);

        if ($denomination === SypDenomination::New) {
            return $normalized;
        }

        $amountScale = (int) config('accounting.amount_scale', 4);
        $converted = bcdiv($normalized, self::SYP_OLD_TO_NEW_RATIO, $amountScale + 2);

        return $this->round($converted, $amountScale);
    }

    public function proportion(string $part, string $whole, string $total): string
    {
        $part = $this->amount($part);
        $whole = $this->amount($whole);
        $total = $this->amount($total);

        if (bccomp($whole, '0', 4) <= 0) {
            throw new DomainException('A monetary proportion requires a positive whole amount.');
        }

        $scale = (int) config('accounting.amount_scale', 4);
        $value = bcdiv(bcmul($part, $total, $scale + 8), $whole, $scale + 8);

        return $this->round($value, $scale);
    }

    public function impliedRate(string $functionalAmount, string $transactionAmount): string
    {
        $functionalAmount = $this->amount($functionalAmount);
        $transactionAmount = $this->amount($transactionAmount);

        if (bccomp($transactionAmount, '0', 4) <= 0) {
            throw new DomainException('An implied exchange rate requires a positive transaction amount.');
        }

        return bcdiv($functionalAmount, $transactionAmount, (int) config('accounting.exchange_rate_scale', 12));
    }

    private function normalizeNonNegative(string $value, int $scale, string $label): string
    {
        $pattern = '/^\d{1,16}(?:\.\d{1,'.$scale.'})?$/';

        if (preg_match($pattern, $value) !== 1) {
            throw new DomainException("{$label} must be non-negative decimals with at most {$scale} decimal places.");
        }

        return bcadd($value, '0', $scale);
    }

    private function round(string $value, int $scale): string
    {
        $increment = '0.'.str_repeat('0', $scale).'5';

        return bcadd(bcadd($value, $increment, $scale + 1), '0', $scale);
    }
}
