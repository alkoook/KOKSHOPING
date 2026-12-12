<?php

namespace App\Services;

use App\Enums\FundOwnership;
use App\Enums\PaymentMethod;
use App\Enums\TreasuryAccountType;
use App\Models\TreasuryAccount;

class StorefrontPaymentAvailability
{
    public function __construct(private StorefrontSettings $settings) {}

    public function available(PaymentMethod $method, string $currency): bool
    {
        if ($method === PaymentMethod::ShamCash) {
            return $this->settings->getManaged('storefront.payment.sham_cash_enabled', '1') === '1'
                && filled($this->settings->get('storefront.sham_cash_destination'));
        }

        if ($method === PaymentMethod::CashOnDelivery) {
            return $this->settings->getManaged('storefront.payment.cod_enabled', '1') === '1'
                && TreasuryAccount::query()
                    ->where('type', TreasuryAccountType::Cashbox)
                    ->where('fund_ownership', FundOwnership::Platform)
                    ->where('currency_code', $currency)
                    ->where('is_active', true)
                    ->exists();
        }

        return false;
    }
}
