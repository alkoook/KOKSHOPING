<a href="{{ route('storefront.cart') }}" wire:navigate x-data="{ updated: false, timer: null }" x-on:cart-updated.window="updated = false; clearTimeout(timer); $nextTick(() => { updated = true; timer = setTimeout(() => updated = false, 520) })" x-bind:class="{ 'is-updated': updated }" @class(['store-icon-btn store-cart-trigger relative', 'is-active' => request()->routeIs('storefront.cart', 'storefront.checkout')]) @if(request()->routeIs('storefront.cart', 'storefront.checkout')) aria-current="page" @endif aria-label="سلة التسوق، {{ $count }} عنصر">
    <x-storefront.icon name="cart" />
    <span class="store-cart-label">السلة</span>
    @if($count > 0)
        <span class="store-cart-count">{{ min($count, 99) }}</span>
    @endif
</a>
