<?php

namespace App\Livewire\Storefront;

use App\Services\BundleCatalogService;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Bundles extends Component
{
    use WithPagination;

    public function render(StorefrontSettings $settings, BundleCatalogService $bundles): View
    {
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $rows = $bundles->browsableQuery($currency)->orderByDesc('id')->paginate(16);

        return view('livewire.storefront.bundles', ['bundles' => $rows, 'currency' => $currency])
            ->layout('layouts.store', ['title' => 'الباقات', 'metaDescription' => 'باقات منتجات مختارة بسعر مجمّع مخفض.']);
    }
}
