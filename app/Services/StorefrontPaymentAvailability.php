<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Models\ShippingMethod;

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
            return $this->settings->getManaged('storefront.payment.cod_enabled', '1') === '1';
        }

        return false;
    }

    public function codAvailableForShipping(string $currency, ?int $shippingMethodId = null): bool
    {
        return $this->available(PaymentMethod::CashOnDelivery, $currency)
            && ShippingMethod::query()->where('is_active', true)
                ->when($shippingMethodId !== null, fn ($query) => $query->whereKey($shippingMethodId))
                ->whereHas('deliveryCompany', fn ($query) => $query->where('is_active', true))
                ->whereHas('areas', fn ($query) => $query->where('is_active', true)->where('currency_code', $currency))
                ->exists();
    }
}
