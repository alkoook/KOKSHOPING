<?php

namespace App\Livewire\Storefront;

use App\Models\Bundle;
use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\BundleCatalogService;
use App\Services\PromotionPricingService;
use App\Services\StorefrontCart;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Component;

class Home extends Component
{
    public function addBundleToCart(int $bundleId, StorefrontCart $cart): void
    {
        try {
            $cart->addBundle($bundleId, 1);
            $this->dispatch('cart-updated');
            $this->dispatch('storefront-cart-added');
        } catch (DomainException $exception) {
            $this->dispatch('storefront-cart-error', message: UserFacingMessage::fromException($exception));
        }
    }

    public function render(StorefrontSettings $settings, PromotionPricingService $pricing, BundleCatalogService $catalog): View
    {
        $brandNameKey = app()->isLocale('ar') ? 'brand.name.ar' : 'brand.name.en';
        $brandName = $settings->get($brandNameKey, $settings->get('store.name', 'KOKILO'));

        $categories = Category::query()
            ->storefrontVisible()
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

        $homeBundles = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->where('show_on_home', true)
            ->where(fn (Builder $query): Builder => $query->where('price_usd', '>', 0)->orWhere('price_syp', '>', 0))
            ->with(['items.variant.product', 'items.variant.inventoryLevels', 'items.variant.supplierAvailability'])
            ->latest('id')
            ->limit(8)
            ->get();

        return view('livewire.storefront.home', [
            'categories' => $categories,
            'featuredProducts' => $featuredProducts,
            'offerProducts' => $offerProducts,
            'featuredPromotion' => $featuredPromotion,
            'newProducts' => $newProducts,
            'homeBundles' => $homeBundles,
            'bundleCatalog' => $catalog,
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
