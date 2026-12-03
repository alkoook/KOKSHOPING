<div class="store-shell store-search-page">
    <header class="store-page-heading">
        <p class="store-kicker">بحث دقيق وسريع</p>
        <h1>ماذا تبحث عنه؟</h1>
        <p>ابحث باسم المنتج أو التصنيف أو العلامة أو رمز الصنف.</p>
    </header>

    <div class="store-search-large">
        <x-storefront.icon name="search" />
        <label class="sr-only" for="storefront-search">عبارة البحث</label>
        <input id="storefront-search" wire:model.live.debounce.350ms="query" type="search" placeholder="اكتب حرفين على الأقل…" autofocus>
        <span>بحث</span>
    </div>
    <p wire:loading.delay wire:target="query" class="store-search-loading" role="status">جارٍ تحديث النتائج…</p>

    @if(mb_strlen($term) < 2)
        <div class="store-prompt-state"><span>ابدأ بحرفين</span><p>سنبحث في المنتجات والتصنيفات والعلامات والرموز المتاحة.</p></div>
    @else
        <div class="store-results-heading"><div><p class="store-kicker">نتائج البحث</p><h2>“{{ $term }}”</h2></div><span>{{ $products->total() }} نتيجة</span></div>
        <div class="store-grid-skeleton" wire:loading.class="is-loading" wire:loading.delay wire:target="query,page" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
        <div class="store-product-grid">
            @forelse($products as $product)
                <x-storefront.product-card :product="$product" :currency="$currency" />
            @empty
                <div class="store-prompt-state col-span-full"><span>لا توجد نتائج مطابقة</span><p>جرّب عبارة أقصر أو تصفّح الأقسام من القائمة الرئيسية.</p></div>
            @endforelse
        </div>
        <div class="store-pagination">{{ $products->links() }}</div>
    @endif
</div>
