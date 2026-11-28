@php
    $heroProduct = $featuredProducts->first(fn ($product) => $product->images->count() > 1)
        ?? $featuredProducts->first()
        ?? $offerProducts->first()
        ?? $newProducts->first();
    $heroImage = $heroProduct?->images->first();
    $marketProducts = $featuredProducts->concat($newProducts)->concat($offerProducts)->unique('id')->values();
    $spotlightOffer = $offerProducts->first();
@endphp

<div class="store-home">
    <section class="store-home-hero">
        <div class="store-shell store-hero-grid">
            <div class="store-hero-copy" data-store-reveal>
                <p class="store-kicker">سوق واحد لاختيارات كل يوم</p>
                <h1>{{ $settings['storefront.hero_headline'] ?? 'كل ما تحتاجه، في تجربة أقرب إليك.' }}</h1>
                @if(filled($settings['storefront.hero_subtitle'] ?? null))
                    <p class="store-hero-lead">{{ $settings['storefront.hero_subtitle'] }}</p>
                @endif
                <div class="store-hero-actions">
                    @if($heroProduct)
                        <a href="{{ route('storefront.products.show', $heroProduct) }}" wire:navigate class="store-btn store-btn-primary">اكتشف اختيار اليوم <x-storefront.icon name="arrow" /></a>
                    @elseif($categories->isNotEmpty())
                        <a href="{{ route('storefront.categories.show', $categories->first()) }}" wire:navigate class="store-btn store-btn-primary">ابدأ التسوق <x-storefront.icon name="arrow" /></a>
                    @endif
                    <a href="{{ route('storefront.offers') }}" wire:navigate class="store-text-link">شاهد العروض <x-storefront.icon name="arrow" /></a>
                </div>
                <div class="store-hero-trust"><span><x-storefront.icon name="truck" /> توصيل منظم</span><span><x-storefront.icon name="shield" /> شراء موثوق</span></div>
            </div>

            <a href="{{ $heroProduct ? route('storefront.products.show', $heroProduct) : route('storefront.offers') }}" wire:navigate class="store-hero-product" data-store-hero-card data-store-reveal>
                @if($heroProduct)
                    <span class="store-hero-product-label">اختيار مميز</span>
                @endif
                <div class="store-hero-media">
                    @if($heroImage)
                        <img src="{{ \Illuminate\Support\Facades\Storage::disk($heroImage->disk)->url($heroImage->path) }}" alt="{{ $heroImage->alt_text ?: $heroProduct->name }}" loading="eager" decoding="async" fetchpriority="high">
                    @else
                        <span class="store-image-fallback store-image-fallback-large"><x-storefront.icon name="image" /><span>الصورة قيد الإضافة</span><small>{{ $heroProduct?->category?->name ?? 'KOKSHOPING' }}</small></span>
                    @endif
                </div>
                @if($heroProduct)
                    <div class="store-hero-product-meta">
                        <div><span>{{ $heroProduct->category->name }}</span><strong>{{ $heroProduct->name }}</strong><small>{{ $heroProduct->hasAvailableStock() ? 'متوفر الآن' : 'تحقق من التوفر' }}</small></div>
                        <x-storefront.price :amount="$heroProduct->storefrontPrice()" :currency="$currency" :compare-at="$heroProduct->compare_at_price" />
                    </div>
                @endif
            </a>
        </div>
    </section>

    @if($categories->isNotEmpty())
        <section class="store-shell store-category-discovery" aria-labelledby="store-categories-title" data-store-reveal>
            <div class="store-compact-heading"><div><p class="store-kicker">اكتشف السوق</p><h2 id="store-categories-title">تسوق حسب القسم</h2></div><span>اختر المساحة الأقرب إلى يومك</span></div>
            <div class="store-category-rail">
                @foreach($categories as $category)
                    @php $visibleProductsCount = (int) $category->products_count + (int) $category->children->sum('products_count'); @endphp
                    <a href="{{ route('storefront.categories.show', $category) }}" wire:navigate class="store-category-card">
                        <span class="store-category-number">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span>
                        <div><strong>{{ $category->name }}</strong><small>{{ $visibleProductsCount }} منتج</small></div>
                        <x-storefront.icon name="arrow" />
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($marketProducts->isNotEmpty())
        <section class="store-shell store-home-section" data-store-reveal>
            <div class="store-section-heading">
                <div><p class="store-kicker">مختارة لك</p><h2>اختيارات تستحق مكانًا في يومك</h2></div>
                <p class="store-section-intro">منتجات من أقسام مختلفة، مع السعر والتوفر بوضوح من أول نظرة.</p>
            </div>
            <div class="store-product-grid">@foreach($marketProducts->take(8) as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
    @endif

    @if($spotlightOffer)
        @php $spotlightImage = $spotlightOffer->images->first(); @endphp
        <section class="store-shell store-editorial-offer" data-store-reveal>
            <div class="store-editorial-offer-copy">
                <p class="store-kicker">سعر مميز لفترة محدودة</p>
                <h2>{{ $spotlightOffer->name }}</h2>
                @if($spotlightOffer->short_description)<p>{{ $spotlightOffer->short_description }}</p>@endif
                <x-storefront.price :amount="$spotlightOffer->storefrontPrice()" :currency="$currency" :compare-at="$spotlightOffer->compare_at_price" size="large" />
                <a href="{{ route('storefront.products.show', $spotlightOffer) }}" wire:navigate class="store-btn store-btn-primary">عرض المنتج <x-storefront.icon name="arrow" /></a>
            </div>
            <a href="{{ route('storefront.products.show', $spotlightOffer) }}" wire:navigate class="store-editorial-offer-media">
                @if($spotlightImage)
                    <img src="{{ \Illuminate\Support\Facades\Storage::disk($spotlightImage->disk)->url($spotlightImage->path) }}" alt="{{ $spotlightImage->alt_text ?: $spotlightOffer->name }}" loading="lazy" decoding="async">
                @else
                    <span class="store-image-fallback"><x-storefront.icon name="image" /><span>الصورة قيد الإضافة</span><small>{{ $spotlightOffer->category->name }}</small></span>
                @endif
            </a>
        </section>
    @endif

    @if(filled($settings['storefront.delivery_summary'] ?? null) || filled($settings['storefront.trust_summary'] ?? null))
        <section class="store-shell store-service-strip" data-store-reveal>
            @if(filled($settings['storefront.delivery_summary'] ?? null))
                <article><x-storefront.icon name="truck" /><div><h2>توصيل واضح</h2><p>{{ $settings['storefront.delivery_summary'] }}</p></div></article>
            @endif
            @if(filled($settings['storefront.trust_summary'] ?? null))
                <article><x-storefront.icon name="shield" /><div><h2>تسوق بثقة</h2><p>{{ $settings['storefront.trust_summary'] }}</p></div></article>
            @endif
        </section>
    @endif

    @if($categories->isEmpty() && $marketProducts->isEmpty())
        <section class="store-shell py-24"><x-empty-state title="المتجر قيد التجهيز" description="ستظهر الأقسام والمنتجات المنشورة هنا فور إضافتها." /></section>
    @endif
</div>
