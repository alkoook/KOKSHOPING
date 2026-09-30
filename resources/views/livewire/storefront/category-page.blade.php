<div class="store-shell space-y-7 py-7" x-data="{ filtersOpen: false }">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-[var(--kok-muted)]" aria-label="مسار الصفحة"><a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><span>/</span>@if($category->parent)<a href="{{ route('storefront.categories.show', $category->parent) }}" wire:navigate>{{ $category->parent->name }}</a><span>/</span>@endif<strong class="text-[var(--kok-text)]">{{ $category->name }}</strong></nav>

    <header class="store-page-hero"><div><p class="text-xs font-black text-[var(--kok-accent-strong)]">قسم المتجر</p><h1>{{ $category->name }}</h1>@if($category->description)<p>{{ $category->description }}</p>@endif</div><span class="hidden text-7xl font-black text-[color-mix(in_srgb,var(--kok-accent)_20%,transparent)] sm:block">{{ mb_substr($category->name, 0, 1) }}</span></header>

    @if($subcategories->isNotEmpty())
        <div class="flex gap-2 overflow-x-auto pb-1">@foreach($subcategories as $subcategory)<a href="{{ route('storefront.categories.show', $subcategory) }}" wire:navigate class="store-filter-chip whitespace-nowrap">{{ $subcategory->name }}</a>@endforeach</div>
    @endif

    <div class="flex items-center justify-between gap-3">
        <button type="button" class="store-btn store-btn-secondary lg:hidden" x-on:click="filtersOpen = true">التصفية @if($activeFilterCount)<span class="rounded-full bg-[var(--kok-accent)] px-2 text-black">{{ $activeFilterCount }}</span>@endif</button>
        <p class="text-sm text-[var(--kok-muted)]">{{ $products->total() }} نتيجة</p>
        <label class="flex items-center gap-2 text-sm"><span class="hidden sm:inline">الترتيب</span><select wire:model.live="sort" class="store-select"><option value="newest">الأحدث</option><option value="price_asc">السعر: الأقل</option><option value="price_desc">السعر: الأعلى</option><option value="name">الاسم</option></select></label>
    </div>

    <div class="grid gap-8 lg:grid-cols-[17rem_minmax(0,1fr)]">
        <aside class="hidden lg:block"><div class="store-filter-panel sticky top-36"><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /></div></aside>
        <section>
            @if($products->isNotEmpty())
                <div class="store-product-grid">@foreach($products as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
                <div class="pt-8">{{ $products->links() }}</div>
            @else
                <x-empty-state title="لا توجد منتجات مطابقة" description="جرّب إزالة بعض عوامل التصفية أو تصفح قسم آخر."><button type="button" wire:click="clearFilters" class="store-btn store-btn-primary">مسح عوامل التصفية</button></x-empty-state>
            @endif
        </section>
    </div>

    <div x-cloak x-show="filtersOpen" class="fixed inset-0 z-50 lg:hidden" role="dialog" aria-modal="true" aria-label="تصفية المنتجات">
        <div x-show="filtersOpen" x-transition.opacity class="absolute inset-0 bg-black/55" x-on:click="filtersOpen = false"></div>
        <aside x-show="filtersOpen" x-transition class="absolute inset-y-0 start-0 w-[min(92vw,23rem)] overflow-y-auto bg-[var(--kok-surface)] p-5"><div class="mb-5 flex items-center justify-between"><strong>تصفية المنتجات</strong><button type="button" class="store-icon-btn" x-on:click="filtersOpen = false">×</button></div><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /><button type="button" class="store-btn store-btn-primary mt-5 w-full" x-on:click="filtersOpen = false">عرض النتائج</button></aside>
    </div>
</div>
