<?php

namespace App\Livewire\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\PromotionPricingService;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Component;

class Home extends Component
{
    public function render(StorefrontSettings $settings, PromotionPricingService $pricing): View
    {
        $brandNameKey = app()->isLocale('ar') ? 'brand.name.ar' : 'brand.name.en';
        $brandName = $settings->get($brandNameKey, $settings->get('store.name', 'KOKILO'));

        $categories = Category::query()
            ->publiclyVisible()
            ->whereNull('parent_id')
            ->withCount(['products' => fn (Builder $query): Builder => $query->published()])
            ->with(['children' => fn (HasMany $query): HasMany => $query
                ->publiclyVisible()
                ->withCount(['products' => fn (Builder $productQuery): Builder => $productQuery->published()])])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->limit(10)
            ->get();
        $featuredProducts = Product::query()->published()->withStorefrontCardData()
            ->where('is_featured', true)->latest('published_at')->limit(8)->get();
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $offerProducts = $pricing->filterProductsWithOffers(Product::query()->published()->withStorefrontCardData(), $currency)
            ->latest('published_at')->limit(8)->get();
        $newProducts = Product::query()->published()->withStorefrontCardData()
            ->latest('published_at')->latest('id')->limit(8)->get();
        $featuredPromotion = Promotion::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->where('show_on_home', true)
            ->where(fn (Builder $query): Builder => $query->whereNull('currency_code')->orWhere('currency_code', $currency))
            ->with(['product', 'variant.product', 'category'])
            ->orderByDesc('priority')->orderBy('id')->first();

        return view('livewire.storefront.home', [
            'categories' => $categories,
            'featuredProducts' => $featuredProducts,
            'offerProducts' => $offerProducts,
            'featuredPromotion' => $featuredPromotion,
            'newProducts' => $newProducts,
            'brandDisplayName' => $brandName,
            'currency' => $currency,
            'settings' => $settings->all(),
        ])
            ->layout('layouts.store', [
                'title' => $settings->get('storefront.seo_title') ?: $brandName,
                'metaDescription' => $settings->get('storefront.seo_description') ?: $settings->get('brand.description', ''),
            ]);
    }
}
