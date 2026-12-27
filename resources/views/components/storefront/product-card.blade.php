@props(['product', 'currency' => 'USD'])

@php
    $galleryImages = $product->images->map(fn ($image) => ['url' => \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path), 'alt' => $image->alt_text ?: $product->name])->values()->all();
    $basePrice = $product->storefrontPrice($currency);
    $quotes = $product->storefrontVariants()->filter(fn ($variant) => bccomp($currency === 'SYP'
        ? ($variant->price_syp ?? $product->price_syp ?? '0.0000')
        : ($variant->price ?? $product->price), '0', 4) > 0)
        ->map(function ($variant) use ($product, $currency) {
            $variant->setRelation('product', $product);
            return app(\App\Services\PromotionPricingService::class)->quote($variant, 1, $currency);
        });
    $bestQuote = $quotes->sort(fn ($left, $right) => bccomp($left['effective_unit_price'], $right['effective_unit_price'], 4))->first();
    $price = $bestQuote['effective_unit_price'] ?? $basePrice;
    $comparePrice = ($bestQuote['promotion_id'] ?? null) ? $bestQuote['original_unit_price'] : ($currency === 'USD' ? $product->compare_at_price : null);
    $activeVariants = $product->storefrontVariants();
    $quickVariant = $activeVariants->count() === 1 ? $activeVariants->first() : null;
    $canQuickAdd = $quickVariant && bccomp($quickVariant->availableQuantity(), '0', 4) > 0 && bccomp($quickVariant->effectivePrice($currency), '0', 4) > 0;
@endphp

<article data-product-id="{{ $product->id }}" data-store-reveal {{ $attributes->class(['store-product-card group']) }}>
    <x-storefront.image-gallery :images="$galleryImages" :name="$product->name" :href="route('storefront.products.show', $product)">
        @if($comparePrice && bccomp($price, '0', 4) > 0 && bccomp((string) $comparePrice, $price, 4) > 0)<span class="store-product-badge">{{ $bestQuote['badge'] ?? 'سعر مخفّض' }}</span>@elseif($bestQuote['upcoming_minimum_quantity'] ?? null)<span class="store-product-badge">عرض من {{ $bestQuote['upcoming_minimum_quantity'] }} قطع</span>@endif
        @unless($product->hasAvailableStock())<span class="store-product-soldout">{{ $product->variants->first()?->storefrontAvailabilityLabel() ?? 'غير متوفر حالياً' }}</span>@endunless
    </x-storefront.image-gallery>
    <div class="store-product-body">
        <div class="min-w-0">
            <h3 class="store-product-title"><a href="{{ route('storefront.products.show', $product) }}" wire:navigate>{{ $product->name }}</a></h3>
        </div>
        <div class="store-product-foot">
            @if(bccomp($price, '0', 4) > 0)<x-storefront.price :amount="$price" :currency="$currency" :compare-at="$comparePrice" />@else<span class="text-sm">السعر غير متاح حالياً</span>@endif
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
