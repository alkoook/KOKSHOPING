<div class="store-shell store-product-page" data-meta-pixel-view-content data-meta-content-id="{{ $product->id }}" data-meta-content-name="{{ $product->name }}" data-meta-content-value="{{ $this->currentVariant?->effectivePrice($currency) ?? $product->storefrontPrice($currency) }}" data-meta-content-currency="{{ $currency }}">
    <nav class="store-breadcrumbs" aria-label="مسار الصفحة"><a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><x-storefront.icon name="chevron" /><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a><x-storefront.icon name="chevron" /><strong>{{ $product->name }}</strong></nav>

    <header class="store-product-identity-mobile">
        <div class="store-product-overline"><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a>@if($product->brand)<span>·</span><span>{{ $product->brand->name }}</span>@endif</div>
        <h1>{{ $product->name }}</h1>
        @if($product->short_description)<p>{{ $product->short_description }}</p>@endif
    </header>

    <div class="store-product-layout">
        @php
            $galleryImages = $product->images->map(fn ($image) => ['url' => \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path), 'alt' => $image->alt_text ?: $product->name])->values()->all();
            $startImage = max(0, (int) $product->images->search(fn ($image) => $image->id === $currentImage?->id));
        @endphp
        <section class="store-gallery" wire:key="product-gallery-{{ $currentImage?->id ?? 'first' }}">
            <x-storefront.image-gallery :images="$galleryImages" :name="$product->name" :initial="$startImage" :detail="true" />
        </section>

        <section class="store-product-info">
            <div class="store-product-heading store-product-heading-desktop">
                <div class="store-product-overline"><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a>@if($product->brand)<span>·</span><span>{{ $product->brand->name }}</span>@endif</div>
                <h1>{{ $product->name }}</h1>
                @if($product->short_description)<p>{{ $product->short_description }}</p>@endif
            </div>

            <div class="store-product-price-row">
                @if($offer)<x-storefront.price :amount="$offer['effective_unit_price']" :compare-at="($offer['promotion_id'] ?? null) ? $offer['original_unit_price'] : ($currency === 'USD' ? $product->compare_at_price : null)" :currency="$currency" size="large" />@else<span>السعر غير متاح حالياً</span>@endif
                @if($offer['promotion_id'] ?? null)<span class="store-product-badge">{{ $offer['badge'] ?: 'عرض خاص' }}</span>@endif
                @if($offer['upcoming_minimum_quantity'] ?? null)<span class="store-product-badge">سعر العرض يبدأ من {{ $offer['upcoming_minimum_quantity'] }} قطع</span>@endif
                <span @class(['store-stock-badge', 'is-available' => $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0])><i></i>{{ $this->currentVariant?->storefrontAvailabilityLabel() ?? 'اختر متغيراً للمتابعة' }}</span>
            </div>

            <div class="store-variant-groups">
                @foreach($variantAttributes as $attributeGroup)
                    <fieldset><legend>{{ $attributeGroup['attribute']->name }}</legend><div class="store-option-row">@foreach($attributeGroup['options'] as $option)@php $available = $this->isOptionAvailable($attributeGroup['attribute']->id, $option->id); $selected = ($selectedOptions[$attributeGroup['attribute']->id] ?? null) === $option->id; @endphp<button type="button" wire:click="selectOption({{ $attributeGroup['attribute']->id }}, {{ $option->id }})" @disabled(! $available) @class(['store-option', 'is-selected' => $selected]) aria-pressed="{{ $selected ? 'true' : 'false' }}">{{ $option->label }}</button>@endforeach</div></fieldset>
                @endforeach
                @error('variant')<p class="store-field-error">{{ $message }}</p>@enderror
            </div>

            <div class="store-purchase-area">
                <label class="store-field store-quantity-field"><span>الكمية</span><input type="number" min="1" max="99" wire:model="quantity" class="store-input" inputmode="numeric"></label>
                <button type="button" wire:click="addToCart" wire:loading.attr="disabled" @disabled(! $this->currentVariant || bccomp($this->currentVariant->availableQuantity(), '0', 4) <= 0) x-data="{ added: false, timer: null }" x-on:cart-updated.window="added = false; clearTimeout(timer); $nextTick(() => { added = true; timer = setTimeout(() => added = false, 1800) })" x-bind:class="{ 'is-cart-confirmed': added }" class="store-btn store-btn-primary"><span wire:loading.remove wire:target="addToCart" x-show="! added">أضف إلى السلة</span><span wire:loading.remove wire:target="addToCart" x-cloak x-show="added">تمت الإضافة</span><span wire:loading wire:target="addToCart">جارٍ الإضافة…</span><x-storefront.icon name="cart" /></button>
            </div>
            @error('quantity')<p class="store-field-error">{{ $message }}</p>@enderror

            <div class="store-purchase-notes">
                <p><x-storefront.icon name="package" /><span><strong>متابعة الطلب</strong><small>يمكنك متابعة حالة طلبك بعد إتمام الشراء.</small></span></p>
                @if($product->freeShippingMethods->isNotEmpty())<p><x-storefront.icon name="package" /><span><strong>منتج مؤهل للشحن المجاني</strong><small>عبر {{ $product->freeShippingMethods->pluck('name')->join('، ') }} إذا كانت جميع منتجات السلة مؤهلة، أو تحقق حدّ القطع.</small></span></p>@endif
            </div>

            <dl class="store-product-meta"><div><dt>رمز الصنف</dt><dd dir="ltr">{{ $this->currentVariant?->sku ?? $product->sku_base }}</dd></div>@if($product->unit)<div><dt>وحدة البيع</dt><dd>{{ $product->unit->name }}</dd></div>@endif</dl>
        </section>
    </div>

    <div x-data="{ visible: false, observer: null, init() { const target = this.$root.closest('.store-product-page')?.querySelector('.store-purchase-area'); if (! target || ! ('IntersectionObserver' in window)) return; this.observer = new IntersectionObserver(([entry]) => { this.visible = ! entry.isIntersecting && entry.boundingClientRect.top < 0 }, { threshold: 0 }); this.observer.observe(target) }, destroy() { this.observer?.disconnect() } }" x-cloak x-show="visible" x-transition:enter="transition-[opacity,transform] duration-200 ease-out" x-transition:enter-start="translate-y-3 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="transition-[opacity,transform] duration-150 ease-in" x-transition:leave-start="translate-y-0 opacity-100" x-transition:leave-end="translate-y-3 opacity-0" class="store-sticky-purchase">
        <div class="store-sticky-purchase-price">@if($offer)<x-storefront.price :amount="$offer['effective_unit_price']" :currency="$currency" size="large" />@else<span>السعر غير متاح حالياً</span>@endif<small>{{ $this->currentVariant?->storefrontAvailabilityLabel() ?? 'اختر متغيراً للمتابعة' }}</small></div>
        <label class="store-field store-sticky-quantity"><span class="sr-only">الكمية</span><input type="number" min="1" max="99" wire:model="quantity" class="store-input" inputmode="numeric" aria-label="الكمية"></label>
        <button type="button" wire:click="addToCart" wire:loading.attr="disabled" @disabled(! $this->currentVariant || bccomp($this->currentVariant->availableQuantity(), '0', 4) <= 0) class="store-btn store-btn-primary"><x-storefront.icon name="cart" /><span>أضف</span></button>
    </div>

    @if($product->description || $product->attributeValues->isNotEmpty())
        <div class="store-product-details">
            @if($product->description)<section><p class="store-kicker">عن المنتج</p><h2>التفاصيل</h2><div class="store-prose whitespace-pre-line">{{ $product->description }}</div></section>@endif
            @if($product->attributeValues->isNotEmpty())<section><p class="store-kicker">بيانات واضحة</p><h2>المواصفات</h2><dl class="store-spec-list">@foreach($product->attributeValues as $value)<div><dt>{{ $value->attribute->name }}</dt><dd>{{ $value->displayValue() }}</dd></div>@endforeach</dl></section>@endif
        </div>
    @endif

    @php
        $schema = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $product->seo_description ?: $product->short_description, 'sku' => $this->currentVariant?->sku ?? $product->sku_base, 'offers' => ['@type' => 'Offer', 'priceCurrency' => $currency, 'price' => $offer['effective_unit_price'] ?? $this->currentVariant?->effectivePrice($currency) ?? $product->storefrontPrice($currency), 'availability' => $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'url' => route('storefront.products.show', $product)]];
    @endphp
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</div>
