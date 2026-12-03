@php
    $heroProduct = $offerProducts->first(fn ($product) => $product->images->isNotEmpty())
        ?? $featuredProducts->first(fn ($product) => $product->images->isNotEmpty())
        ?? $offerProducts->first()
        ?? $featuredProducts->first();
    $heroImage = $heroProduct?->images->first();
    $marketProducts = $featuredProducts->concat($newProducts)->concat($offerProducts)->unique('id')->values();
    $heroHeadline = filled($settings['storefront.hero_headline'] ?? null)
        ? $settings['storefront.hero_headline']
        : 'تسوقك الأذكى، كل يوم [[بنكهة جديدة]]';
    $heroHeadlineParts = preg_split('/\[\[(.*?)\]\]/u', $heroHeadline, 2, PREG_SPLIT_DELIM_CAPTURE);
    $heroSupportingText = filled($settings['storefront.hero_subtitle'] ?? null)
        ? $settings['storefront.hero_subtitle']
        : 'منتجات مختارة وتجربة تسوق واضحة من مكان واحد.';
@endphp

<div class="store-home">
    <section class="store-home-hero">
        <div class="store-shell store-hero-grid">
            <div class="store-hero-copy">
                <p class="store-kicker">{{ $brandDisplayName ?? config('app.name') }}</p>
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
            </div>

            <div class="store-hero-visual">
                <div class="store-hero-tile" aria-hidden="true"></div>
                <div class="store-hero-square" aria-hidden="true"></div>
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
    </section>

    @if($categories->isNotEmpty())
        <nav id="store-categories" class="store-shell store-category-chips" aria-label="تسوق حسب القسم">
            @foreach($categories->take(6) as $category)
                <a href="{{ route('storefront.categories.show', $category) }}" wire:navigate class="store-category-chip"><span aria-hidden="true"></span>{{ $category->name }}</a>
            @endforeach
        </nav>
    @endif

    @if($marketProducts->isNotEmpty())
        <section class="store-shell store-home-section">
            <div class="store-section-heading">
                <div><p class="store-kicker">مختارة لك</p><h2>اختيارات تستحق مكانًا في يومك</h2></div>
                @if($offerProducts->isNotEmpty())
                    <a href="{{ route('storefront.offers') }}" wire:navigate class="store-section-link">عرض العروض <span aria-hidden="true">←</span></a>
                @endif
            </div>
            <div class="store-product-grid">@foreach($marketProducts->take(8) as $product)<x-storefront.product-card :product="$product" :currency="$currency" />@endforeach</div>
        </section>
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
        <section class="store-shell py-24"><x-empty-state title="المتجر قيد التجهيز" description="ستظهر الأقسام والمنتجات المنشورة هنا فور إضافتها." /></section>
    @endif
</div>
