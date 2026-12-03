<div class="store-shell store-catalog-page" x-data="{ filtersOpen: false }" x-init="$watch('filtersOpen', value => { if (!value) setTimeout(() => document.querySelector('.store-catalog-toolbar [aria-controls=store-filter-sheet]')?.focus(), 250) })" x-on:keydown.escape.window="if (filtersOpen) { filtersOpen = false; $nextTick(() => $refs.filterTrigger?.focus()) }">
    <nav class="store-breadcrumbs" aria-label="مسار الصفحة">
        <a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><x-storefront.icon name="chevron" />
        @if($category->parent)<a href="{{ route('storefront.categories.show', $category->parent) }}" wire:navigate>{{ $category->parent->name }}</a><x-storefront.icon name="chevron" />@endif
        <strong>{{ $category->name }}</strong>
    </nav>

    <header class="store-catalog-hero">
        <div><p class="store-kicker">قسم المتجر</p><h1>{{ $category->name }}</h1>@if($category->description)<p>{{ $category->description }}</p>@else<p>تصفح المنتجات المتاحة وقارن الخيارات بهدوء.</p>@endif</div>
        <div class="store-catalog-count"><strong>{{ $products->total() }}</strong><span>منتج متاح</span></div>
    </header>

    @if($subcategories->isNotEmpty())
        <nav class="store-chip-row" aria-label="الأقسام الفرعية">@foreach($subcategories as $subcategory)<a href="{{ route('storefront.categories.show', $subcategory) }}" wire:navigate class="store-filter-chip">{{ $subcategory->name }}</a>@endforeach</nav>
    @endif

    <div class="store-catalog-toolbar">
        <button type="button" x-ref="filterTrigger" class="store-btn store-btn-secondary lg:hidden" x-on:click="filtersOpen = true; $nextTick(() => $refs.filterClose?.focus())" aria-controls="store-filter-sheet" x-bind:aria-expanded="filtersOpen"><x-storefront.icon name="filter" /> التصفية @if($activeFilterCount)<span class="store-filter-count">{{ $activeFilterCount }}</span>@endif</button>
        <p><strong>{{ $products->total() }}</strong> نتيجة</p>
        <label class="store-sort"><span>الترتيب</span><select wire:model.live="sort" class="store-select"><option value="newest">الأحدث</option><option value="price_asc">السعر: الأقل</option><option value="price_desc">السعر: الأعلى</option><option value="name">الاسم</option></select></label>
    </div>

    <div class="store-catalog-layout">
        <aside class="hidden lg:block"><div class="store-filter-panel sticky top-36"><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /></div></aside>
        <section aria-live="polite">
            <div class="store-grid-skeleton" wire:loading.class="is-loading" wire:loading.delay wire:target="sort,minPrice,maxPrice,inStock,brands,tags,options" aria-hidden="true"><span></span><span></span><span></span><span></span></div>
            @if($products->isNotEmpty())
                <div class="store-product-grid">@foreach($products as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
                <div class="store-pagination">{{ $products->links() }}</div>
            @else
                <x-empty-state title="لا توجد منتجات مطابقة" description="جرّب إزالة بعض عوامل التصفية أو تصفح قسم آخر."><button type="button" wire:click="clearFilters" class="store-btn store-btn-primary">مسح عوامل التصفية</button></x-empty-state>
            @endif
        </section>
    </div>

    <template x-teleport="body">
    <div x-cloak x-show="filtersOpen" x-bind:aria-hidden="!filtersOpen" x-bind:inert="!filtersOpen" class="store-filter-sheet" role="dialog" aria-modal="true" aria-labelledby="store-filter-title" id="store-filter-sheet">
        <div x-show="filtersOpen" x-transition.opacity.duration.180ms class="store-filter-sheet-backdrop" x-on:click="filtersOpen = false; $nextTick(() => $refs.filterTrigger?.focus())"></div>
        <section x-data="{ start: null, dragY: 0, dragging: false, begin(event) { this.start = { y: event.clientY, x: event.clientX, time: performance.now() } }, move(event) { if (! this.start) return; const dy = event.clientY - this.start.y; const dx = event.clientX - this.start.x; if (Math.abs(dx) > Math.abs(dy) && Math.abs(dx) > 10) { this.start = null; return } if (dy > 0) { this.dragging = true; this.dragY = dy } }, end(event) { if (! this.start) return; const dy = event.clientY - this.start.y; const elapsed = Math.max(performance.now() - this.start.time, 1); const close = dy > 80 || (dy > 0 && dy / elapsed > .45); this.start = null; this.dragging = false; this.dragY = 0; if (close) { filtersOpen = false; $nextTick(() => $refs.filterTrigger?.focus()) } } }" x-show="filtersOpen" x-trap.noscroll="filtersOpen" x-bind:style="dragY ? `--sheet-drag-y: ${dragY}px` : null" x-bind:class="{ 'is-dragging': dragging }" x-transition:enter="transition-transform duration-[280ms] ease-out" x-transition:enter-start="translate-y-full" x-transition:enter-end="translate-y-0" x-transition:leave="transition-transform duration-[220ms] ease-in" x-transition:leave-start="translate-y-0" x-transition:leave-end="translate-y-full" class="store-filter-sheet-panel">
            <div class="store-filter-sheet-handle" aria-hidden="true" x-on:pointerdown="begin($event)" x-on:pointermove.window="move($event)" x-on:pointerup.window="end($event)" x-on:pointercancel.window="end($event)"><span></span></div>
            <header class="store-filter-sheet-head"><div><p class="store-kicker">تصفية النتائج</p><h2 id="store-filter-title">عوامل التصفية</h2></div><button type="button" x-ref="filterClose" class="store-icon-btn" x-on:click="filtersOpen = false; $nextTick(() => $refs.filterTrigger?.focus())" aria-label="إغلاق التصفية"><x-storefront.icon name="close" /></button></header>
            <div class="store-filter-sheet-content"><x-storefront.filters :filter-brands="$filterBrands" :filter-tags="$filterTags" :filter-attributes="$filterAttributes" :active-filter-count="$activeFilterCount" /></div>
            <footer class="store-filter-sheet-actions"><button type="button" class="store-btn store-btn-secondary" wire:click="clearFilters">مسح الكل</button><button type="button" class="store-btn store-btn-primary" x-on:click="filtersOpen = false; $nextTick(() => $refs.filterTrigger?.focus())">عرض النتائج</button></footer>
        </section>
    </div>
    </template>
</div>
