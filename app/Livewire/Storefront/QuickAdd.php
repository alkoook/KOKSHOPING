<?php

namespace App\Livewire\Storefront;

use App\Models\ProductVariant;
use App\Services\PromotionPricingService;
use App\Services\StorefrontCart;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class QuickAdd extends Component
{
    public ?int $variantId = null;

    public int $quantity = 1;

    public function mount(?int $variantId = null): void
    {
        $this->variantId = $variantId;
    }

    public function increment(StorefrontCart $cart): void
    {
        if ($this->quantity < $this->maximumQuantity($cart)) {
            $this->quantity++;
        }
    }

    public function decrement(): void
    {
        $this->quantity = max(1, $this->quantity - 1);
    }

    public function addSelected(StorefrontCart $cart, PromotionPricingService $pricing, StorefrontSettings $settings): void
    {
        if ($this->variantId === null) {
            return;
        }

        if ($this->performAdd($this->variantId, $this->quantity, $cart, $pricing, $settings)) {
            $this->quantity = 1;
        }
    }

    public function add(int $variantId, StorefrontCart $cart, PromotionPricingService $pricing, StorefrontSettings $settings): void
    {
        $this->performAdd($variantId, 1, $cart, $pricing, $settings);
    }

    private function performAdd(int $variantId, int $quantity, StorefrontCart $cart, PromotionPricingService $pricing, StorefrontSettings $settings): bool
    {
        $previousQuantity = $cart->raw()[$variantId] ?? 0;

        try {
            $cart->add($variantId, $quantity);
        } catch (DomainException|ValidationException $exception) {
            $message = $exception instanceof ValidationException
                ? ($exception->errors()['quantity'][0] ?? 'الكمية المطلوبة غير صالحة.')
                : UserFacingMessage::fromException($exception);
            $this->dispatch('storefront-cart-error', message: $message);

            return false;
        }

        $variant = ProductVariant::query()->with('product')->findOrFail($variantId);
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $newTotal = $pricing->quote($variant, $previousQuantity + $quantity, $currency)['line_total'];
        $previousTotal = $previousQuantity > 0 ? $pricing->quote($variant, $previousQuantity, $currency)['line_total'] : '0.0000';
        $this->dispatch('cart-updated');
        $this->dispatch('storefront-cart-added');
        $this->dispatch('meta-pixel-add-to-cart',
            contentIds: [(string) $variantId],
            value: bcsub($newTotal, $previousTotal, 4),
            currency: $currency,
            quantity: $quantity,
        );

        return true;
    }

    private function maximumQuantity(StorefrontCart $cart, ?ProductVariant $variant = null): int
    {
        if ($this->variantId === null) {
            return 0;
        }

        $variant ??= ProductVariant::query()->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->find($this->variantId);
        $currency = app(StorefrontSettings::class)->get('currency.default', 'USD') ?: 'USD';
        if ($variant === null || ! $variant->is_active || bccomp($variant->effectivePrice($currency), '0', 4) <= 0) {
            return 0;
        }

        $inCart = $cart->raw()[$this->variantId] ?? 0;

        return max(0, min(99 - $inCart, (int) bcdiv($variant->availableQuantity(), '1', 0) - $inCart));
    }

    public function render(): View
    {
        if ($this->variantId === null) {
            return view('livewire.storefront.quick-add', ['variant' => null]);
        }

        $variant = ProductVariant::query()->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->where('is_active', true)
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->find($this->variantId);
        $cart = app(StorefrontCart::class);
        $inCart = $cart->raw()[$this->variantId] ?? 0;
        $maximum = $variant ? $this->maximumQuantity($cart, $variant) : 0;
        $currency = app(StorefrontSettings::class)->get('currency.default', 'USD') ?: 'USD';
        $total = $variant && $maximum > 0 && bccomp($variant->effectivePrice($currency), '0', 4) > 0
            ? app(PromotionPricingService::class)->quote($variant, $this->quantity + $inCart, $currency)['line_total']
            : null;

        return view('livewire.storefront.quick-add', compact('variant', 'maximum', 'inCart', 'currency', 'total'));
    }
}
