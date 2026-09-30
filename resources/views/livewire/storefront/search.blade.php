<div class="store-shell py-8 sm:py-12">
    <header class="store-page-hero">
        <p class="store-eyebrow">اكتشف ما يناسبك</p>
        <h1 class="text-3xl font-black sm:text-4xl">البحث في المتجر</h1>
        <p class="mt-3 max-w-2xl text-sm text-[var(--kok-muted)]">ابحث باسم المنتج أو التصنيف أو العلامة أو رمز الصنف.</p>
    </header>

    <div class="mt-6">
        <label class="sr-only" for="storefront-search">عبارة البحث</label>
        <input id="storefront-search" wire:model.live.debounce.350ms="query" class="store-input text-base" type="search" placeholder="اكتب حرفين على الأقل…" autofocus>
    </div>

    @if(mb_strlen($term) < 2)
        <div class="store-content-panel mt-8 text-center">
            <p class="font-bold">ابدأ بكتابة حرفين على الأقل.</p>
            <p class="mt-2 text-sm text-[var(--kok-muted)]">سنبحث في المنتجات والتصنيفات والعلامات والرموز المتاحة.</p>
        </div>
    @else
        <div class="mt-8 flex items-end justify-between gap-4">
            <div><p class="store-eyebrow">نتائج البحث</p><h2 class="text-xl font-black">{{ $term }}</h2></div>
            <span class="text-sm text-[var(--kok-muted)]">{{ $products->total() }} نتيجة</span>
        </div>
        <div class="store-product-grid mt-5">
            @forelse($products as $product)
                <x-storefront.product-card :product="$product" :currency="$currency" />
            @empty
                <div class="store-content-panel col-span-full text-center">
                    <p class="font-black">لا توجد نتائج مطابقة</p>
                    <p class="mt-2 text-sm text-[var(--kok-muted)]">جرّب عبارة أقصر أو تصفّح التصنيفات من القائمة الرئيسية.</p>
                </div>
            @endforelse
        </div>
        <div class="mt-8">{{ $products->links() }}</div>
    @endif
</div>
