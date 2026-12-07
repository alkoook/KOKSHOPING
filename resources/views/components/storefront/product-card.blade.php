@props(['product', 'currency' => 'USD'])

@php
    $image = $product->images->first();
    $secondaryImage = $product->images->skip(1)->first();
    $price = $product->storefrontPrice();
@endphp

<article data-product-id="{{ $product->id }}" data-store-reveal {{ $attributes->class(['store-product-card group']) }}>
    <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="store-product-media" aria-label="عرض تفاصيل {{ $product->name }}">
        @if($image)
            <img src="{{ \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path) }}" alt="{{ $image->alt_text ?: $product->name }}" loading="lazy" decoding="async" class="store-product-image">
            @if($secondaryImage)
                <img src="{{ \Illuminate\Support\Facades\Storage::disk($secondaryImage->disk)->url($secondaryImage->path) }}" alt="" loading="lazy" decoding="async" class="store-product-image store-product-image-secondary" aria-hidden="true">
            @endif
        @else
            <span class="store-product-placeholder store-product-placeholder--{{ ((int) $product->id - 1) % 4 }}" aria-label="{{ $product->category->name }}"><span></span><span></span></span>
        @endif
        @if($product->compare_at_price && bccomp($product->compare_at_price, $price, 4) > 0)<span class="store-product-badge">سعر مخفّض</span>@endif
        @unless($product->hasAvailableStock())<span class="store-product-soldout">{{ $product->variants->first()?->storefrontAvailabilityLabel() ?? 'غير متوفر حالياً' }}</span>@endunless
        <span class="store-product-discover" aria-hidden="true"><x-storefront.icon name="arrow" /> اكتشف التفاصيل</span>
    </a>
    <div class="store-product-body">
        <div class="min-w-0">
            <p class="store-product-kicker">{{ $product->brand?->name ?? $product->category->name }}</p>
            <h3 class="store-product-title"><a href="{{ route('storefront.products.show', $product) }}" wire:navigate>{{ $product->name }}</a></h3>
        </div>
        <div class="store-product-foot">
            <x-storefront.price :amount="$price" :currency="$currency" :compare-at="$product->compare_at_price" />
            <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="store-card-arrow" aria-label="خيارات {{ $product->name }}"><span class="store-card-action-label">عرض المنتج</span><x-storefront.icon name="arrow" /></a>
        </div>
    </div>
</article>
