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
                            @if(bccomp($heroProduct->storefrontPrice($currency), '0', 4) > 0)<x-storefront.price :amount="$heroProduct->storefrontPrice($currency)" :currency="$currency" :compare-at="$currency === 'USD' ? $heroProduct->compare_at_price : null" />@endif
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
                    <a href="{{ route('storefront.categories.show', $category) }}" wire:navigate class="store-category-chip" data-store-reveal><strong>{{ $category->name }}</strong><x-storefront.icon name="arrow" /></a>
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

    @if($featuredPromotion)
        @php
            $promotionProduct = $featuredPromotion->scope === 'variant' ? $featuredPromotion->variant?->product : $featuredPromotion->product;
            $promotionUrl = $promotionProduct ? route('storefront.products.show', $promotionProduct) : ($featuredPromotion->category ? route('storefront.categories.show', $featuredPromotion->category) : route('storefront.offers'));
        @endphp
        <section class="store-shell store-offer-feature store-campaign-feature" data-store-reveal aria-labelledby="store-campaign-title">
            <div class="store-offer-feature-copy"><span class="store-offer-feature-mark store-four-star" aria-hidden="true"></span><h2 id="store-campaign-title">{{ $featuredPromotion->title }}</h2>@if($featuredPromotion->description)<p>{{ $featuredPromotion->description }}</p>@endif
                @if($featuredPromotion->ends_at)<time datetime="{{ $featuredPromotion->ends_at->toIso8601String() }}" class="store-campaign-countdown" x-data="{ remaining: '', timer: null, update() { const minutes = Math.max(0, Math.ceil((Date.parse(@js($featuredPromotion->ends_at->toIso8601String())) - Date.now()) / 60000)); this.remaining = minutes > 0 ? `ينتهي خلال ${Math.floor(minutes / 1440)} يوم و${Math.floor((minutes % 1440) / 60)} ساعة` : 'انتهى العرض' }, init() { this.update(); this.timer = setInterval(() => this.update(), 60000) }, destroy() { clearInterval(this.timer) } }" x-text="remaining">ينتهي {{ $featuredPromotion->ends_at->timezone(config('app.business_timezone'))->format('Y/m/d H:i') }}</time>@endif
                <a href="{{ $promotionUrl }}" wire:navigate class="store-btn store-btn-secondary">اكتشف العرض <x-storefront.icon name="arrow" /></a>
            </div>
            <a href="{{ $promotionUrl }}" wire:navigate class="store-offer-feature-media" aria-label="{{ $featuredPromotion->title }}">@if($featuredPromotion->image_path)<img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($featuredPromotion->image_path) }}" alt="{{ $featuredPromotion->title }}" loading="lazy" decoding="async">@elseif($promotionProduct?->images?->first())<img src="{{ \Illuminate\Support\Facades\Storage::disk($promotionProduct->images->first()->disk)->url($promotionProduct->images->first()->path) }}" alt="{{ $promotionProduct->name }}" loading="lazy" decoding="async">@endif</a>
        </section>
    @elseif($offerSpotlight)
        <section class="store-shell store-offer-feature" data-store-reveal aria-labelledby="store-offer-feature-title">
            <div class="store-offer-feature-copy"><span class="store-offer-feature-mark store-four-star" aria-hidden="true"></span><h2 id="store-offer-feature-title">عرض يستحق نظرة أقرب</h2><p>{{ $offerSpotlight->name }}</p>@if(bccomp($offerSpotlight->storefrontPrice($currency), '0', 4) > 0)<x-storefront.price :amount="$offerSpotlight->storefrontPrice($currency)" :currency="$currency" :compare-at="$currency === 'USD' ? $offerSpotlight->compare_at_price : null" />@endif<a href="{{ route('storefront.products.show', $offerSpotlight) }}" wire:navigate class="store-btn store-btn-secondary">شاهد المنتج <x-storefront.icon name="arrow" /></a></div>
            <a href="{{ route('storefront.products.show', $offerSpotlight) }}" wire:navigate class="store-offer-feature-media" aria-label="تفاصيل {{ $offerSpotlight->name }}">
                @if($offerSpotlight->images->first())<img src="{{ \Illuminate\Support\Facades\Storage::disk($offerSpotlight->images->first()->disk)->url($offerSpotlight->images->first()->path) }}" alt="{{ $offerSpotlight->images->first()->alt_text ?: $offerSpotlight->name }}" loading="lazy" decoding="async">@else<span class="store-image-fallback"><x-storefront.icon name="image" /></span>@endif
            </a>
        </section>
    @endif

    @if($homeBundles->isNotEmpty())
        <section class="store-shell store-home-section store-bundles-section" data-store-reveal aria-labelledby="store-bundles-title">
            <div class="store-section-heading">
                <div><h2 id="store-bundles-title">باقات موفّرة</h2><p>مجموعات منتجات مختارة بسعر مجمّع واحد — وفّر أكثر عند الشراء معاً.</p></div>
                <a href="{{ route('storefront.bundles') }}" wire:navigate class="store-section-link">عرض جميع الباقات <x-storefront.icon name="arrow" /></a>
            </div>
            <div class="store-bundle-grid">
                @foreach($homeBundles as $bundle)
                    @php
                        $bundleImage = $bundle->image_path;
                        $bundlePrice = $bundle->price($currency);
                        $bundleQuote = $bundleCatalog->quote($bundle, 1, $currency);
                        $bundleStandalone = $bundleQuote['standalone_total'];
                        $bundleSavings = $bundleQuote['discount_total'];
                        $bundleAvailable = $bundleCatalog->availableQuantity($bundle);
                        $bundleHasDiscount = bccomp($bundleSavings, '0', 4) > 0;
                    @endphp
                    <article class="store-bundle-card" data-store-reveal>
                        <a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate class="store-bundle-media" aria-label="عرض تفاصيل {{ $bundle->name }}">
                            @if($bundleImage)
                                <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($bundleImage) }}" alt="{{ $bundle->name }}" loading="lazy" decoding="async">
                            @else
                                <span class="store-product-placeholder store-product-placeholder--{{ ((int) $bundle->id - 1) % 4 }}" aria-label="{{ $bundle->name }}"><span></span><span></span></span>
                            @endif
                            @if($bundleHasDiscount)<span class="store-product-badge">وفّر {{ number_format((float) $bundleSavings, 2) }} {{ $currency }}</span>@endif
                        </a>
                        <div class="store-bundle-body">
                            <h3 class="store-bundle-title"><a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate>{{ $bundle->name }}</a></h3>
                            <p class="store-bundle-components">{{ $bundle->items->map(fn ($item) => $item->variant->product->name)->unique()->join('، ') }}</p>
                            <div class="store-bundle-price">
                                @if(bccomp($bundlePrice, '0', 4) > 0)
                                    <x-storefront.price :amount="$bundlePrice" :currency="$currency" :compare-at="$bundleHasDiscount ? $bundleStandalone : null" />
                                @else
                                    <span class="text-sm">السعر غير متاح حالياً</span>
                                @endif
                                <span @class(['store-bundle-availability', 'is-available' => $bundleAvailable > 0])>{{ $bundleAvailable > 0 ? 'متوفر للطلب' : 'نفد المخزون' }}</span>
                            </div>
                            <button type="button" wire:click="addBundleToCart({{ $bundle->id }})" wire:loading.attr="disabled" @disabled($bundleAvailable <= 0 || bccomp($bundlePrice, '0', 4) <= 0) class="store-btn store-btn-primary store-bundle-add">
                                <x-storefront.icon name="cart" /> أضف الباقة إلى السلة
                            </button>
                        </div>
                    </article>
                @endforeach
            </div>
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
