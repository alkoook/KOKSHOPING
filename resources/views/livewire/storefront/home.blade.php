<div class="space-y-16 pb-8">
    @if(filled($settings['storefront.hero_headline'] ?? null))
        <section class="store-shell pt-5 sm:pt-8">
            <div class="store-hero relative isolate overflow-hidden rounded-[2rem] px-5 py-12 sm:px-10 sm:py-16 lg:min-h-[30rem] lg:px-16 lg:py-20">
                <div class="relative z-10 max-w-2xl space-y-6">
                    <p class="text-xs font-black tracking-[.2em] text-[var(--kok-accent-strong)]">KOKSHOPING MARKETPLACE</p>
                    <h1 class="text-4xl font-black leading-[1.25] sm:text-5xl lg:text-6xl">{{ $settings['storefront.hero_headline'] }}</h1>
                    @if(filled($settings['storefront.hero_subtitle'] ?? null))<p class="max-w-xl text-base leading-8 text-[var(--kok-muted)] sm:text-lg">{{ $settings['storefront.hero_subtitle'] }}</p>@endif
                    <div class="flex flex-wrap gap-3">
                        @if($categories->isNotEmpty())<a href="{{ route('storefront.categories.show', $categories->first()) }}" wire:navigate class="store-btn store-btn-primary">ابدأ التسوق <span aria-hidden="true">←</span></a>@endif
                        <a href="{{ route('storefront.offers') }}" wire:navigate class="store-btn store-btn-secondary">شاهد العروض</a>
                    </div>
                </div>
                <div class="store-hero-orbit" aria-hidden="true"><span>K</span></div>
            </div>
        </section>
    @endif

    @if($categories->isNotEmpty())
        <section class="store-shell space-y-6">
            <div class="store-section-heading"><div><p>اكتشف السوق</p><h2>تسوق حسب القسم</h2></div></div>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
                @foreach($categories as $category)
                    <a href="{{ route('storefront.categories.show', $category) }}" wire:navigate class="store-category-card group">
                        <span class="grid size-12 place-items-center rounded-2xl bg-[var(--kok-surface-2)] text-xl font-black text-[var(--kok-accent-strong)] transition group-hover:bg-[var(--kok-accent)] group-hover:text-black">{{ mb_substr($category->name, 0, 1) }}</span>
                        <span class="min-w-0"><strong class="block truncate">{{ $category->name }}</strong><small class="text-[var(--kok-muted)]">{{ $category->products_count }} منتج</small></span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($offerProducts->isNotEmpty())
        <section class="store-shell space-y-6">
            <div class="store-section-heading"><div><p>لفترة محدودة</p><h2>عروض تستحق المشاهدة</h2></div><a href="{{ route('storefront.offers') }}" wire:navigate>كل العروض ←</a></div>
            <div class="store-product-grid">@foreach($offerProducts as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
    @endif

    @if($featuredProducts->isNotEmpty())
        <section class="store-shell space-y-6">
            <div class="store-section-heading"><div><p>مختارات المتجر</p><h2>منتجات مميزة</h2></div></div>
            <div class="store-product-grid">@foreach($featuredProducts as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
    @endif

    @if($newProducts->isNotEmpty())
        <section class="store-shell space-y-6">
            <div class="store-section-heading"><div><p>وصل حديثًا</p><h2>أحدث الإضافات</h2></div></div>
            <div class="store-product-grid">@foreach($newProducts as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
    @endif

    @if(filled($settings['storefront.delivery_summary'] ?? null) || filled($settings['storefront.trust_summary'] ?? null))
        <section class="store-shell"><div class="grid gap-4 rounded-[2rem] border bg-[var(--kok-surface)] p-6 shadow-[var(--kok-shadow)] sm:grid-cols-2 lg:p-8">
            @if(filled($settings['storefront.delivery_summary'] ?? null))<article class="flex gap-4"><span class="store-feature-icon">⌁</span><div><h2 class="font-black">توصيل واضح</h2><p class="pt-1 text-sm leading-7 text-[var(--kok-muted)]">{{ $settings['storefront.delivery_summary'] }}</p></div></article>@endif
            @if(filled($settings['storefront.trust_summary'] ?? null))<article class="flex gap-4"><span class="store-feature-icon">✓</span><div><h2 class="font-black">تسوق بثقة</h2><p class="pt-1 text-sm leading-7 text-[var(--kok-muted)]">{{ $settings['storefront.trust_summary'] }}</p></div></article>@endif
        </div></section>
    @endif

    @if($categories->isEmpty() && $featuredProducts->isEmpty() && $newProducts->isEmpty())
        <section class="store-shell py-24"><x-empty-state title="المتجر قيد التجهيز" description="ستظهر الأقسام والمنتجات المنشورة هنا فور إضافتها." /></section>
    @endif
</div>
