<div class="store-shell store-catalog-page" x-data="{ filtersOpen: false }">
    <nav class="store-breadcrumbs" aria-label="مسار الصفحة">
        <a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><x-storefront.icon name="chevron" />
        @if($category->parent)<a href="{{ route('storefront.categories.show', $category->parent) }}" wire:navigate>{{ $category->parent->name }}</a><x-storefront.icon name="chevron" />@endif
        <strong>{{ $category->name }}</strong>
    </nav>

    <header class="store-catalog-hero" data-store-reveal>
        <div><p class="store-kicker">قسم المتجر</p><h1>{{ $category->name }}</h1>@if($category->description)<p>{{ $category->description }}</p>@else<p>تصفح المنتجات المتاحة وقارن الخيارات بهدوء.</p>@endif</div>
        <div class="store-catalog-count"><strong>{{ $products->total() }}</strong><span>منتج متاح</span></div>
    </header>

    @if($subcategories->isNotEmpty())
        <nav class="store-chip-row" aria-label="الأقسام الفرعية">@foreach($subcategories as $subcategory)<a href="{{ route('storefront.categories.show', $subcategory) }}" wire:navigate class="store-filter-chip">{{ $subcategory->name }}</a>@endforeach</nav>
    @endif

    <div class="store-catalog-toolbar">
        <button type="button" class="store-btn store-btn-secondary lg:hidden" x-on:click="filtersOpen = true"><x-storefront.icon name="filter" /> التصفية @if($activeFilterCount)<span class="store-filter-count">{{ $activeFilterCount }}</span>@endif</button>
        <p><strong>{{ $products->total() }}</strong> نتيجة</p>
        <label class="store-sort"><span>الترتيب</span><select wire:model.live="sort" class="store-select"><option value="newest">الأحدث</option><option value="price_asc">السعر: الأقل</option><option value="price_desc">السعر: الأعلى</option><option value="name">الاسم</option></select></label>
    </div>

    <div class="store-catalog-layout">
        <aside class="hidden lg:block"><div class="store-filter-panel sticky top-36"><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /></div></aside>
        <section aria-live="polite">
            @if($products->isNotEmpty())
                <div class="store-product-grid">@foreach($products as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
                <div class="store-pagination">{{ $products->links() }}</div>
            @else
                <x-empty-state title="لا توجد منتجات مطابقة" description="جرّب إزالة بعض عوامل التصفية أو تصفح قسم آخر."><button type="button" wire:click="clearFilters" class="store-btn store-btn-primary">مسح عوامل التصفية</button></x-empty-state>
            @endif
        </section>
    </div>

    <div x-cloak x-show="filtersOpen" class="store-drawer" role="dialog" aria-modal="true" aria-label="تصفية المنتجات">
        <div x-show="filtersOpen" x-transition.opacity.duration.180ms class="store-drawer-backdrop" x-on:click="filtersOpen = false"></div>
        <aside x-show="filtersOpen" x-trap.noscroll="filtersOpen" x-transition:enter="transition-transform duration-300 ease-out" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0" x-transition:leave="transition-transform duration-200 ease-in" x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full" class="store-filter-drawer"><div class="store-drawer-head"><strong>تصفية المنتجات</strong><button type="button" class="store-icon-btn" x-on:click="filtersOpen = false" aria-label="إغلاق التصفية"><x-storefront.icon name="close" /></button></div><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /><button type="button" class="store-btn store-btn-primary w-full" x-on:click="filtersOpen = false">عرض النتائج</button></aside>
    </div>
</div>
