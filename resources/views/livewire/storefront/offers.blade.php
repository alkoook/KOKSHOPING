<div class="store-shell py-8 sm:py-12">
    <header class="store-page-hero">
        <p class="store-eyebrow">قيمة أفضل، بوضوح</p>
        <h1 class="text-3xl font-black sm:text-4xl">العروض الحالية</h1>
        <p class="mt-3 max-w-2xl text-sm text-[var(--kok-muted)]">الأسعار السابقة والحالية ظاهرة بوضوح، والمخزون يتحقق عند الإضافة وعند إتمام الطلب.</p>
    </header>
    <div class="store-product-grid mt-8">
        @forelse($products as $product)
            <x-storefront.product-card :product="$product" :currency="$currency" />
        @empty
            <div class="store-content-panel col-span-full text-center">
                <p class="font-black">لا توجد عروض منشورة حالياً</p>
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-btn store-btn-secondary mt-4">العودة إلى المتجر</a>
            </div>
        @endforelse
    </div>
    <div class="mt-8">{{ $products->links() }}</div>
</div>
