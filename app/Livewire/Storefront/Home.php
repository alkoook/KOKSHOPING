<?php

namespace App\Livewire\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Component;

class Home extends Component
{
    public function render(StorefrontSettings $settings): View
    {
        $brandNameKey = app()->isLocale('ar') ? 'brand.name.ar' : 'brand.name.en';
        $brandName = $settings->get($brandNameKey, $settings->get('store.name', 'KOKSHOPING'));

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
        $offerProducts = Product::query()->published()->withStorefrontCardData()
            ->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price')
            ->latest('published_at')->limit(8)->get();
        $newProducts = Product::query()->published()->withStorefrontCardData()
            ->latest('published_at')->latest('id')->limit(8)->get();

        return view('livewire.storefront.home', [
            'categories' => $categories,
            'featuredProducts' => $featuredProducts,
            'offerProducts' => $offerProducts,
            'newProducts' => $newProducts,
            'brandDisplayName' => $brandName,
            'currency' => $settings->get('currency.default', 'USD'),
            'settings' => $settings->all(),
        ])
            ->layout('layouts.store', [
                'title' => $settings->get('storefront.seo_title') ?: $brandName,
                'metaDescription' => $settings->get('storefront.seo_description') ?: $settings->get('brand.description', ''),
            ]);
    }
}
