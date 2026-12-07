@php
    $heroProduct = $offerProducts->first(fn ($product) => $product->images->isNotEmpty())
        ?? $featuredProducts->first(fn ($product) => $product->images->isNotEmpty())
        ?? $offerProducts->first()
        ?? $featuredProducts->first();
    $heroImage = $heroProduct?->images->first();
    $marketProducts = $featuredProducts->concat($newProducts)->concat($offerProducts)->unique('id')->values();
    $editorialProducts = $featuredProducts->isNotEmpty() ? $featuredProducts->take(4) : $marketProducts->take(4);
    $freshProducts = $newProducts->reject(fn ($product) => $editorialProducts->contains('id', $product->id))->take(4);
    $offerSpotlight = $offerProducts->first(fn ($product) => $product->images->isNotEmpty()) ?? $offerProducts->first();
    $heroHeadline = filled($settings['storefront.hero_headline'] ?? null)
        ? $settings['storefront.hero_headline']
        : 'اختيارات تجد مكانها في [[يومك]]';
    $heroHeadlineParts = preg_split('/\[\[(.*?)\]\]/u', $heroHeadline, 2, PREG_SPLIT_DELIM_CAPTURE);
    $heroSupportingText = filled($settings['storefront.hero_subtitle'] ?? null)
        ? $settings['storefront.hero_subtitle']
        : 'اكتشف المنتجات المتاحة، وتعرّف إلى تفاصيلها قبل أن تختار.';
@endphp

<div class="store-home">
    <section class="store-home-hero">
        <div class="store-celestial-field" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i></div>
        <div class="store-shell store-hero-grid">
            <div class="store-hero-copy">
                <span class="store-hero-signature" aria-hidden="true">A Little Magic</span>
                <h1>
                    @if(count($heroHeadlineParts) > 1)
                        {{ $heroHeadlineParts[0] }}<span class="store-hero-highlight">{{ $heroHeadlineParts[1] }}</span>{{ $heroHeadlineParts[2] ?? '' }}
                    @else
                        {{ $heroHeadline }}
                    @endif
                </h1>
                <p class="store-hero-lead">{{ $heroSupportingText }}</p>
                <div class="store-hero-actions">
                    @if($categories->isNotEmpty())
                        <a href="{{ route('storefront.categories.show', $categories->first()) }}" wire:navigate class="store-btn store-btn-primary">تسوّق الآن <x-storefront.icon name="arrow" /></a>
                    @elseif($heroProduct)
                        <a href="{{ route('storefront.products.show', $heroProduct) }}" wire:navigate class="store-btn store-btn-primary">تسوّق الآن <x-storefront.icon name="arrow" /></a>
                    @else
                        <a href="{{ route('storefront.offers') }}" wire:navigate class="store-btn store-btn-primary">تسوّق الآن <x-storefront.icon name="arrow" /></a>
                    @endif
                    @if($offerProducts->isNotEmpty())
                        <a href="{{ route('storefront.offers') }}" wire:navigate class="store-btn store-btn-secondary">عروض اليوم</a>
                    @endif
                </div>
                @if($categories->isNotEmpty())
                    <a href="#store-categories" class="store-hero-explore">استكشف الأقسام <x-storefront.icon name="arrow" /></a>
                @endif
            </div>

            <div class="store-hero-visual">
                @if($heroProduct)
                    <a href="{{ route('storefront.products.show', $heroProduct) }}" wire:navigate class="store-hero-product" data-store-hero-card>
                        <div class="store-hero-media">
                            @if($heroImage)
                                <img src="{{ \Illuminate\Support\Facades\Storage::disk($heroImage->disk)->url($heroImage->path) }}" alt="{{ $heroImage->alt_text ?: $heroProduct->name }}" loading="eager" decoding="async" fetchpriority="high">
                            @else
                                <span class="store-image-fallback store-image-fallback-large"><x-storefront.icon name="image" /><span>{{ $heroProduct->category->name }}</span></span>
                            @endif
                        </div>
                        <div class="store-hero-product-meta">
                            <div><span>{{ $offerProducts->contains('id', $heroProduct->id) ? 'عرض اليوم' : 'اختيار مميز' }}</span><strong>{{ $heroProduct->name }}</strong></div>
                            <x-storefront.price :amount="$heroProduct->storefrontPrice()" :currency="$currency" :compare-at="$heroProduct->compare_at_price" />
                        </div>
                    </a>
                @endif
            </div>
        </div>
        <div class="store-hero-edge" aria-hidden="true"><span>KOKILO</span><span class="store-four-star"></span><span>A Little Magic</span></div>
    </section>

    @if($categories->isNotEmpty())
        <section id="store-categories" class="store-shell store-category-discovery" data-store-reveal>
            <div class="store-section-heading"><h2>ابحث عن عالمك</h2><p>أقسام المتجر، كل واحد منها بداية لاكتشاف جديد.</p></div>
            <nav class="store-category-chips" aria-label="تسوق حسب القسم">
                @foreach($categories->take(6) as $category)
                    <a href="{{ route('storefront.categories.show', $category) }}" wire:navigate class="store-category-chip" data-store-reveal><span aria-hidden="true">{{ str_pad((string) $loop->iteration, 2, '0', STR_PAD_LEFT) }}</span><strong>{{ $category->name }}</strong><x-storefront.icon name="arrow" /></a>
                @endforeach
            </nav>
        </section>
    @endif

    @if($marketProducts->isNotEmpty())
        <section class="store-shell store-home-section store-curated-section" data-store-reveal>
            <div class="store-section-heading">
                <div><h2>اختيارات تستحق الاكتشاف</h2><p>تصفّح التفاصيل واختر ما يلائم يومك.</p></div>
                @if($offerProducts->isNotEmpty())
                    <a href="{{ route('storefront.offers') }}" wire:navigate class="store-section-link">كل العروض <x-storefront.icon name="arrow" /></a>
                @endif
            </div>
            <div class="store-product-grid">@foreach($editorialProducts as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
    @endif

    @if($offerSpotlight)
        <section class="store-shell store-offer-feature" data-store-reveal aria-labelledby="store-offer-feature-title">
            <div class="store-offer-feature-copy"><span class="store-offer-feature-mark store-four-star" aria-hidden="true"></span><h2 id="store-offer-feature-title">عرض يستحق نظرة أقرب</h2><p>{{ $offerSpotlight->name }}</p><x-storefront.price :amount="$offerSpotlight->storefrontPrice()" :currency="$currency" :compare-at="$offerSpotlight->compare_at_price" /><a href="{{ route('storefront.products.show', $offerSpotlight) }}" wire:navigate class="store-btn store-btn-secondary">شاهد المنتج <x-storefront.icon name="arrow" /></a></div>
            <a href="{{ route('storefront.products.show', $offerSpotlight) }}" wire:navigate class="store-offer-feature-media" aria-label="تفاصيل {{ $offerSpotlight->name }}">
                @if($offerSpotlight->images->first())<img src="{{ \Illuminate\Support\Facades\Storage::disk($offerSpotlight->images->first()->disk)->url($offerSpotlight->images->first()->path) }}" alt="{{ $offerSpotlight->images->first()->alt_text ?: $offerSpotlight->name }}" loading="lazy" decoding="async">@else<span class="store-image-fallback"><x-storefront.icon name="image" /></span>@endif
            </a>
        </section>
    @endif

    @if($freshProducts->isNotEmpty())
        <section class="store-shell store-home-section store-fresh-section" data-store-reveal><div class="store-section-heading"><div><h2>وصلت حديثاً</h2><p>منتجات جديدة يمكنك اكتشافها الآن.</p></div></div><div class="store-product-grid">@foreach($freshProducts as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div></section>
    @endif

    <section class="store-shell store-trust-strip" aria-label="معلومات التسوق">
        @if(filled($settings['storefront.trust_summary'] ?? null))
            <p><span class="store-trust-dot store-trust-dot--payment"></span>{{ $settings['storefront.trust_summary'] }}</p>
        @elseif(filled($settings['storefront.sham_cash_destination'] ?? null))
            <p><span class="store-trust-dot store-trust-dot--payment"></span>دفع عبر شام كاش</p>
        @endif
        @if(filled($settings['storefront.delivery_summary'] ?? null))
            <p><span class="store-trust-dot store-trust-dot--delivery"></span>{{ $settings['storefront.delivery_summary'] }}</p>
        @endif
        <a href="{{ route('storefront.tracking') }}" wire:navigate><span class="store-trust-dot store-trust-dot--tracking"></span>تتبّع الطلب</a>
        @if(filled($settings['store.whatsapp'] ?? null))
            <a href="https://wa.me/{{ preg_replace('/\D+/', '', (string) $settings['store.whatsapp']) }}" target="_blank" rel="noopener noreferrer"><span class="store-trust-dot store-trust-dot--whatsapp"></span>دعم عبر واتساب</a>
        @endif
    </section>

    @if($categories->isEmpty() && $marketProducts->isEmpty())
        <section class="store-shell store-prompt-state store-home-empty"><h2>المتجر قيد التجهيز</h2><p>ستظهر الأقسام والمنتجات المنشورة هنا فور إضافتها.</p></section>
    @endif
</div>
