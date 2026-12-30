<a href="{{ route('storefront.cart') }}" wire:navigate x-on:cart-updated.window="const node = $el; node.classList.remove('is-updated'); clearTimeout(node._cartPulseTimer); requestAnimationFrame(() => { if (! node.isConnected) return; node.classList.add('is-updated'); node._cartPulseTimer = setTimeout(() => node.classList.remove('is-updated'), 520) })" @class(['store-icon-btn store-cart-trigger relative', 'is-active' => request()->routeIs('storefront.cart', 'storefront.checkout')]) @if(request()->routeIs('storefront.cart', 'storefront.checkout')) aria-current="page" @endif aria-label="سلة التسوق، {{ $count }} عنصر">
    <x-storefront.icon name="cart" />
    <span class="store-cart-label">السلة</span>
    @if($count > 0)
        <span class="store-cart-count">{{ min($count, 99) }}</span>
    @endif
</a>
