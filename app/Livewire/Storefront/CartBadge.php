<?php

namespace App\Livewire\Storefront;

use App\Services\StorefrontCart;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\On;
use Livewire\Component;

class CartBadge extends Component
{
    #[On('cart-updated')]
    public function refreshCount(): void {}

    public function render(StorefrontCart $cart): View
    {
        return view('livewire.storefront.cart-badge', ['count' => $cart->count()]);
    }
}
