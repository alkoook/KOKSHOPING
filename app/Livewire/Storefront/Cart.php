<?php

namespace App\Livewire\Storefront;

use App\Services\StorefrontCart;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class Cart extends Component
{
    public function updateQuantity(int $variantId, int $quantity, StorefrontCart $cart): void
    {
        try {
            $cart->update($variantId, $quantity);
            $this->dispatch('cart-updated');
        } catch (DomainException|ValidationException $exception) {
            $message = $exception instanceof ValidationException
                ? collect($exception->errors())->flatten()->first()
                : UserFacingMessage::fromException($exception);
            $this->addError('cart', $message);
        }
    }

    public function remove(int $variantId, StorefrontCart $cart): void
    {
        $cart->remove($variantId);
        $this->dispatch('cart-updated');
    }

    public function updateBundle(int $bundleId, int $quantity, StorefrontCart $cart): void
    {
        try {
            $cart->updateBundle($bundleId, $quantity);
            $this->dispatch('cart-updated');
        } catch (DomainException|ValidationException $exception) {
            $message = $exception instanceof ValidationException
                ? collect($exception->errors())->flatten()->first()
                : UserFacingMessage::fromException($exception);
            $this->addError('cart', $message);
        }
    }

    public function removeBundle(int $bundleId, StorefrontCart $cart): void
    {
        $cart->removeBundle($bundleId);
        $this->dispatch('cart-updated');
    }

    public function render(StorefrontCart $cart): View
    {
        return view('livewire.storefront.cart', [
            'items' => $cart->items(),
            'bundleItems' => $cart->bundleItems(),
            'totals' => $cart->totals(),
        ])->layout('layouts.store', ['title' => 'سلة التسوق']);
    }
}
