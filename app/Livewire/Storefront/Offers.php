<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Models\Promotion;
use App\Services\PromotionPricingService;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Component;
use Livewire\WithPagination;

class Offers extends Component
{
    use WithPagination;

    public function render(StorefrontSettings $settings, PromotionPricingService $pricing): View
    {
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $products = $pricing->filterProductsWithOffers(Product::query()->published()->withStorefrontCardData(), $currency)
            ->orderByDesc('id')->paginate(16);
        $promotions = Promotion::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->where(fn (Builder $query): Builder => $query->whereNull('currency_code')->orWhere('currency_code', $currency))
            ->whereNotNull('image_path')->with(['product', 'variant.product', 'category'])
            ->orderByDesc('priority')->limit(3)->get();

        return view('livewire.storefront.offers', ['products' => $products, 'promotions' => $promotions, 'currency' => $currency])
            ->layout('layouts.store', ['title' => 'العروض الحالية', 'metaDescription' => 'منتجات مختارة بأسعار حالية مخفضة.']);
    }
}
