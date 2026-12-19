@props(['product', 'currency' => 'USD'])

@php
    $image = $product->images->first();
    $secondaryImage = $product->images->skip(1)->first();
    $basePrice = $product->storefrontPrice($currency);
    $quotes = $product->variants->filter(fn ($variant) => $variant->is_active && bccomp($currency === 'SYP'
        ? ($variant->price_syp ?? $product->price_syp ?? '0.0000')
        : ($variant->price ?? $product->price), '0', 4) > 0)
        ->map(function ($variant) use ($product, $currency) {
            $variant->setRelation('product', $product);
            return app(\App\Services\PromotionPricingService::class)->quote($variant, 1, $currency);
        });
    $bestQuote = $quotes->sort(fn ($left, $right) => bccomp($left['effective_unit_price'], $right['effective_unit_price'], 4))->first();
    $price = $bestQuote['effective_unit_price'] ?? $basePrice;
    $comparePrice = ($bestQuote['promotion_id'] ?? null) ? $bestQuote['original_unit_price'] : ($currency === 'USD' ? $product->compare_at_price : null);
    $activeVariants = $product->variants->filter(fn ($variant) => $variant->is_active);
    $quickVariant = $activeVariants->count() === 1 ? $activeVariants->first() : null;
    $canQuickAdd = $quickVariant && bccomp($quickVariant->availableQuantity(), '0', 4) > 0 && bccomp($quickVariant->effectivePrice($currency), '0', 4) > 0;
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
        @if($comparePrice && bccomp($price, '0', 4) > 0 && bccomp((string) $comparePrice, $price, 4) > 0)<span class="store-product-badge">{{ $bestQuote['badge'] ?? 'سعر مخفّض' }}</span>@elseif($bestQuote['upcoming_minimum_quantity'] ?? null)<span class="store-product-badge">عرض من {{ $bestQuote['upcoming_minimum_quantity'] }} قطع</span>@endif
        @unless($product->hasAvailableStock())<span class="store-product-soldout">{{ $product->variants->first()?->storefrontAvailabilityLabel() ?? 'غير متوفر حالياً' }}</span>@endunless
        <span class="store-product-discover" aria-hidden="true"><x-storefront.icon name="arrow" /> اكتشف التفاصيل</span>
    </a>
    <div class="store-product-body">
        <div class="min-w-0">
            <p class="store-product-kicker">{{ $product->brand?->name ?? $product->category->name }}</p>
            <h3 class="store-product-title"><a href="{{ route('storefront.products.show', $product) }}" wire:navigate>{{ $product->name }}</a></h3>
        </div>
        <div class="store-product-foot">
            @if(bccomp($price, '0', 4) > 0)<x-storefront.price :amount="$price" :currency="$currency" :compare-at="$comparePrice" />@else<span class="text-sm">السعر غير متاح حالياً</span>@endif
            <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="store-card-arrow" aria-label="خيارات {{ $product->name }}"><span class="store-card-action-label">عرض المنتج</span><x-storefront.icon name="arrow" /></a>
        </div>
        @if($canQuickAdd)
            <livewire:storefront.quick-add :variant-id="$quickVariant->id" :key="'quick-add-'.$quickVariant->id.'-'.uniqid()" />
        @elseif($activeVariants->count() > 1 && $product->hasAvailableStock() && bccomp($price, '0', 4) > 0)
            <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="store-btn store-btn-secondary mt-2 w-full text-sm">اختر الخيارات</a>
        @else
            <button type="button" class="store-btn store-btn-secondary mt-2 w-full text-sm" disabled>{{ bccomp($price, '0', 4) > 0 ? 'غير متوفر حالياً' : 'السعر غير متاح حالياً' }}</button>
        @endif
    </div>
</article>
