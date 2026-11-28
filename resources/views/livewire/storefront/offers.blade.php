<div class="store-shell store-listing-page">
    <header class="store-offers-hero" data-store-reveal>
        <div><p class="store-kicker">قيمة أفضل، بوضوح</p><h1>العروض الحالية</h1></div>
        <p>الأسعار السابقة والحالية ظاهرة بوضوح، والمخزون يتحقق عند الإضافة وعند إتمام الطلب.</p>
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
