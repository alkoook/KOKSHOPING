<div class="store-shell store-product-page" data-meta-pixel-view-content data-meta-content-id="{{ $product->id }}" data-meta-content-name="{{ $product->name }}" data-meta-content-value="{{ $this->currentVariant?->effectivePrice() ?? $product->price }}" data-meta-content-currency="{{ $currency }}">
    <nav class="store-breadcrumbs" aria-label="مسار الصفحة"><a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><x-storefront.icon name="chevron" /><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a><x-storefront.icon name="chevron" /><strong>{{ $product->name }}</strong></nav>

    <header class="store-product-identity-mobile" data-store-reveal>
        <div class="store-product-overline"><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a>@if($product->brand)<span>·</span><span>{{ $product->brand->name }}</span>@endif</div>
        <h1>{{ $product->name }}</h1>
        @if($product->short_description)<p>{{ $product->short_description }}</p>@endif
    </header>

    <div class="store-product-layout">
        <section class="store-gallery" data-store-reveal>
            <div class="store-gallery-thumbs" aria-label="صور المنتج">
                @forelse($product->images as $image)
                    <button type="button" wire:click="chooseImage({{ $image->id }})" @class(['store-gallery-thumb', 'is-active' => $currentImage?->id === $image->id]) aria-pressed="{{ $currentImage?->id === $image->id ? 'true' : 'false' }}" aria-label="عرض صورة {{ $loop->iteration }}"><img src="{{ \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path) }}" alt="{{ $image->alt_text ?: $product->name }}" loading="lazy" decoding="async"></button>
                @empty
                    <span class="store-gallery-index" aria-hidden="true">01 / 01</span>
                @endforelse
            </div>
            <div class="store-gallery-main">
                @if($currentImage)
                    <img wire:key="product-gallery-image-{{ $currentImage->id }}" class="store-gallery-current" src="{{ \Illuminate\Support\Facades\Storage::disk($currentImage->disk)->url($currentImage->path) }}" alt="{{ $currentImage->alt_text ?: $product->name }}">
                @else
                    <span class="store-image-fallback store-image-fallback-large"><x-storefront.icon name="image" /><span>الصورة قيد الإضافة</span><small>{{ $product->category->name }} / KOKSHOPING</small></span>
                @endif
            </div>
        </section>

        <section class="store-product-info" data-store-reveal>
            <div class="store-product-heading store-product-heading-desktop">
                <div class="store-product-overline"><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a>@if($product->brand)<span>·</span><span>{{ $product->brand->name }}</span>@endif</div>
                <h1>{{ $product->name }}</h1>
                @if($product->short_description)<p>{{ $product->short_description }}</p>@endif
            </div>

            <div class="store-product-price-row">
                <x-storefront.price :amount="$this->currentVariant?->effectivePrice() ?? $product->price" :compare-at="$product->compare_at_price" :currency="$currency" size="large" />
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
                <p><x-storefront.icon name="truck" /><span><strong>توصيل منظم</strong><small>تظهر تفاصيل الطلب وحالته فور إتمام الشراء.</small></span></p>
                <p><x-storefront.icon name="shield" /><span><strong>شراء موثوق</strong><small>نتحقق من السعر والمخزون على الخادم قبل تثبيت الطلب.</small></span></p>
            </div>

            <dl class="store-product-meta"><div><dt>رمز الصنف</dt><dd dir="ltr">{{ $this->currentVariant?->sku ?? $product->sku_base }}</dd></div>@if($product->unit)<div><dt>وحدة البيع</dt><dd>{{ $product->unit->name }}</dd></div>@endif</dl>
        </section>
    </div>

    @if($product->description || $product->attributeValues->isNotEmpty())
        <div class="store-product-details" data-store-reveal>
            @if($product->description)<section><p class="store-kicker">عن المنتج</p><h2>التفاصيل</h2><div class="store-prose whitespace-pre-line">{{ $product->description }}</div></section>@endif
            @if($product->attributeValues->isNotEmpty())<section><p class="store-kicker">بيانات واضحة</p><h2>المواصفات</h2><dl class="store-spec-list">@foreach($product->attributeValues as $value)<div><dt>{{ $value->attribute->name }}</dt><dd>{{ $value->displayValue() }}</dd></div>@endforeach</dl></section>@endif
        </div>
    @endif

    @php
        $schema = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $product->seo_description ?: $product->short_description, 'sku' => $this->currentVariant?->sku ?? $product->sku_base, 'offers' => ['@type' => 'Offer', 'priceCurrency' => $currency, 'price' => $this->currentVariant?->effectivePrice() ?? $product->price, 'availability' => $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'url' => route('storefront.products.show', $product)]];
    @endphp
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</div>
