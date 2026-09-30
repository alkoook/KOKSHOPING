<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Offers extends Component
{
    use WithPagination;

    public function render(StorefrontSettings $settings): View
    {
        $products = Product::query()->published()->withStorefrontCardData()
            ->whereNotNull('compare_at_price')
            ->whereColumn('compare_at_price', '>', 'price')
            ->orderByRaw('(compare_at_price - price) DESC')
            ->orderByDesc('id')
            ->paginate(16);

        return view('livewire.storefront.offers', ['products' => $products, 'currency' => $settings->get('currency.default', 'USD')])
            ->layout('layouts.store', ['title' => 'العروض الحالية', 'metaDescription' => 'منتجات مختارة بأسعار حالية مخفضة.']);
    }
}
