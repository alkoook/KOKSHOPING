<?php

namespace App\Livewire\Storefront;

use App\Models\Bundle;
use App\Services\BundleCatalogService;
use App\Services\StorefrontCart;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class BundleShow extends Component
{
    public Bundle $bundle;

    public int $quantity = 1;

    public function addToCart(StorefrontCart $cart, StorefrontSettings $settings): void
    {
        try {
            $cart->addBundle($this->bundle->id, $this->quantity);
            $this->dispatch('cart-updated');
            $this->dispatch('storefront-cart-added');
        } catch (DomainException $exception) {
            $this->addError('bundle', UserFacingMessage::fromException($exception));
        }
    }

    public function render(StorefrontSettings $settings, BundleCatalogService $catalog): View
    {
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $bundle = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->with(['items.variant.product.images', 'items.variant.inventoryLevels', 'items.variant.supplierAvailability'])
            ->findOrFail($this->bundle->id);

        $quote = $catalog->quote($bundle, 1, $currency);
        $standaloneTotal = $quote['standalone_total'];
        $bundlePrice = $bundle->price($currency);
        $hasDiscount = bccomp($standaloneTotal, $bundlePrice, 4) > 0;
        $available = $catalog->availableQuantity($bundle);

        return view('livewire.storefront.bundle-show', [
            'bundle' => $bundle,
            'currency' => $currency,
            'bundlePrice' => $bundlePrice,
            'standaloneTotal' => $standaloneTotal,
            'hasDiscount' => $hasDiscount,
            'available' => $available,
            'isPriced' => $catalog->isPriced($bundle, $currency),
        ])->layout('layouts.store', ['title' => $bundle->name]);
    }
}
