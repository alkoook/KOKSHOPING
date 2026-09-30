@props(['product', 'currency' => 'USD'])

@php
    $image = $product->images->first();
    $price = $product->storefrontPrice();
@endphp

<article {{ $attributes->class(['store-product-card group']) }}>
    <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="relative block aspect-[4/5] overflow-hidden bg-[var(--kok-surface-2)]">
        @if($image)
            <img src="{{ \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path) }}" alt="{{ $image->alt_text ?: $product->name }}" loading="lazy" class="size-full object-cover transition duration-300 group-hover:scale-[1.025]">
        @else
            <span class="store-image-fallback"><span>K</span><small>صورة المنتج</small></span>
        @endif
        @if($product->compare_at_price && bccomp($product->compare_at_price, $price, 4) > 0)
            <span class="absolute start-3 top-3 rounded-full bg-[#17130c] px-2.5 py-1 text-[.68rem] font-black text-[#f3d983]">عرض</span>
        @endif
        <span @class(['absolute end-3 top-3 rounded-full px-2.5 py-1 text-[.65rem] font-black', 'bg-emerald-600 text-white' => $product->hasAvailableStock(), 'bg-zinc-700 text-white' => ! $product->hasAvailableStock()])>{{ $product->hasAvailableStock() ? 'متوفر' : 'غير متوفر' }}</span>
    </a>
    <div class="grid min-h-40 content-between gap-3 p-4">
        <div class="space-y-1.5">
            <p class="text-[.68rem] font-bold text-[var(--kok-accent-strong)]">{{ $product->brand?->name ?? $product->category->name }}</p>
            <h3 class="line-clamp-2 min-h-12 text-sm font-black leading-6"><a href="{{ route('storefront.products.show', $product) }}" wire:navigate>{{ $product->name }}</a></h3>
        </div>
        <div class="flex items-end justify-between gap-3">
            <x-storefront.price :amount="$price" :currency="$currency" :compare-at="$product->compare_at_price" />
            <a href="{{ route('storefront.products.show', $product) }}" wire:navigate class="grid size-10 shrink-0 place-items-center rounded-xl border bg-[var(--kok-surface)] text-lg transition hover:border-[var(--kok-accent)]" aria-label="عرض {{ $product->name }}">←</a>
        </div>
    </div>
</article>
