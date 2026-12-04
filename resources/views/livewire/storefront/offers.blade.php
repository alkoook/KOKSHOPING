<div class="store-shell store-listing-page">
    <header class="store-offers-hero">
        <div><h1>العروض الحالية</h1></div>
        <p>قارن السعر السابق والحالي، واختر ما يناسبك من المنتجات المتاحة.</p>
    </header>
    <div class="store-product-grid">
        @forelse($products as $product)
            <x-storefront.product-card :product="$product" :currency="$currency" />
        @empty
            <div class="store-prompt-state col-span-full">
                <span>لا توجد عروض منشورة حالياً</span>
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-btn store-btn-secondary mt-4">العودة إلى المتجر</a>
            </div>
        @endforelse
    </div>
    <div class="store-pagination">{{ $products->links() }}</div>
</div>
