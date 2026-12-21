<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ShippingArea;
use App\Models\ShippingMethod;
use DomainException;

class ShippingQuoteService
{
    public function __construct(private StorefrontSettings $settings) {}

    /** @param array<int, int> $cart
     * @return array{method_id: int, area_id: int, method_name: string, area_name: string, fee: string}
     */
    public function quote(array $cart, int $methodId, int $areaId, ?string $transactionCurrency = null): array
    {
        $method = ShippingMethod::query()->whereKey($methodId)->where('is_active', true)->first();
        $currency = $transactionCurrency ?? ($this->settings->get('currency.default', 'USD') ?: 'USD');
        $area = ShippingArea::query()->whereKey($areaId)->where('shipping_method_id', $methodId)
            ->where('currency_code', $currency)->where('is_active', true)->first();

        if ($method === null || $area === null) {
            throw new DomainException('طريقة الشحن أو منطقة التوصيل غير متاحة. اختر خياراً آخر.');
        }

        if ($cart === [] || collect($cart)->contains(fn (int $quantity): bool => $quantity < 1 || $quantity > 99)) {
            throw new DomainException('السلة غير صالحة لحساب الشحن.');
        }

        $quantity = array_sum($cart);
        $thresholdReached = $method->free_quantity_threshold !== null && $quantity >= $method->free_quantity_threshold;
        $productIds = Product::query()->whereHas('variants', fn ($query) => $query->whereIn('id', array_keys($cart)))->pluck('id');
        $eligibleProductIds = $method->freeShippingProducts()->pluck('products.id');
        $allProductsEligible = $productIds->isNotEmpty() && $productIds->count() <= $eligibleProductIds->count()
            && $productIds->diff($eligibleProductIds)->isEmpty();

        return [
            'method_id' => $method->id,
            'area_id' => $area->id,
            'method_name' => $method->name,
            'area_name' => $area->name,
            'fee' => $thresholdReached || $allProductsEligible ? '0.0000' : $area->price,
        ];
    }
}
