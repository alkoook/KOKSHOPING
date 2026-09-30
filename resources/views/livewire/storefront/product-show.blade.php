<div class="store-shell space-y-12 py-7">
    <nav class="flex flex-wrap items-center gap-2 text-xs text-[var(--kok-muted)]" aria-label="مسار الصفحة"><a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><span>/</span><a href="{{ route('storefront.categories.show', $product->category) }}" wire:navigate>{{ $product->category->name }}</a><span>/</span><strong class="text-[var(--kok-text)]">{{ $product->name }}</strong></nav>

    <div class="grid gap-8 lg:grid-cols-[minmax(0,1.05fr)_minmax(22rem,.95fr)] lg:gap-14">
        <section class="grid gap-3 sm:grid-cols-[5.5rem_minmax(0,1fr)]">
            <div class="order-2 flex gap-2 overflow-x-auto sm:order-1 sm:flex-col" aria-label="صور المنتج">
                @forelse($product->images as $image)<button type="button" wire:click="chooseImage({{ $image->id }})" @class(['aspect-square w-20 shrink-0 overflow-hidden rounded-xl border-2 bg-[var(--kok-surface-2)]', 'border-[var(--kok-accent)]' => $currentImage?->id === $image->id, 'border-transparent' => $currentImage?->id !== $image->id])><img src="{{ \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path) }}" alt="{{ $image->alt_text ?: $product->name }}" class="size-full object-cover"></button>@empty @endforelse
            </div>
            <div class="order-1 aspect-square overflow-hidden rounded-[2rem] border bg-[var(--kok-surface-2)] sm:order-2">
                @if($currentImage)<img src="{{ \Illuminate\Support\Facades\Storage::disk($currentImage->disk)->url($currentImage->path) }}" alt="{{ $currentImage->alt_text ?: $product->name }}" class="size-full object-contain">@else<span class="store-image-fallback"><span>K</span><small>لا توجد صورة بعد</small></span>@endif
            </div>
        </section>

        <section class="space-y-7 lg:py-4">
            <div class="space-y-3"><div class="flex flex-wrap items-center gap-2 text-xs font-bold text-[var(--kok-accent-strong)]"><span>{{ $product->category->name }}</span>@if($product->brand)<span>•</span><span>{{ $product->brand->name }}</span>@endif</div><h1 class="text-3xl font-black leading-tight sm:text-4xl">{{ $product->name }}</h1>@if($product->short_description)<p class="text-sm leading-7 text-[var(--kok-muted)]">{{ $product->short_description }}</p>@endif</div>

            <div class="flex flex-wrap items-center justify-between gap-4 border-y py-5"><x-storefront.price :amount="$this->currentVariant?->effectivePrice() ?? $product->price" :compare-at="$product->compare_at_price" :currency="$currency" size="large" /><span @class(['store-stock-badge', 'is-available' => $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0])>{{ $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0 ? 'متوفر للطلب' : 'غير متوفر حاليًا' }}</span></div>

            @foreach($variantAttributes as $attributeGroup)
                <fieldset class="space-y-3"><legend class="text-sm font-black">{{ $attributeGroup['attribute']->name }}</legend><div class="flex flex-wrap gap-2">@foreach($attributeGroup['options'] as $option)@php($available = $this->isOptionAvailable($attributeGroup['attribute']->id, $option->id))<button type="button" wire:click="selectOption({{ $attributeGroup['attribute']->id }}, {{ $option->id }})" @disabled(! $available) @class(['store-option', 'is-selected' => ($selectedOptions[$attributeGroup['attribute']->id] ?? null) === $option->id])>{{ $option->label }}</button>@endforeach</div></fieldset>
            @endforeach
            @error('variant')<p class="text-sm font-bold text-red-600">{{ $message }}</p>@enderror

            <div class="grid gap-3 sm:grid-cols-[8rem_1fr]"><label class="store-field"><span>الكمية</span><input type="number" min="1" max="99" wire:model="quantity" class="store-input" inputmode="numeric"></label><button type="button" wire:click="addToCart" wire:loading.attr="disabled" @disabled(! $this->currentVariant || bccomp($this->currentVariant->availableQuantity(), '0', 4) <= 0) class="store-btn store-btn-primary self-end"><span wire:loading.remove wire:target="addToCart">أضف إلى السلة</span><span wire:loading wire:target="addToCart">جارٍ الإضافة…</span></button></div>
            @error('quantity')<p class="text-sm font-bold text-red-600">{{ $message }}</p>@enderror
            <div class="grid gap-2 rounded-2xl bg-[var(--kok-surface-2)] p-4 text-xs text-[var(--kok-muted)]"><p>SKU: <span dir="ltr" class="font-bold text-[var(--kok-text)]">{{ $this->currentVariant?->sku ?? $product->sku_base }}</span></p>@if($product->unit)<p>وحدة البيع: <strong class="text-[var(--kok-text)]">{{ $product->unit->name }}</strong></p>@endif</div>
        </section>
    </div>

    @if($product->description || $product->attributeValues->isNotEmpty())
        <div class="grid gap-8 lg:grid-cols-2">
            @if($product->description)<section class="store-content-panel"><p class="store-eyebrow">عن المنتج</p><h2>التفاصيل</h2><div class="whitespace-pre-line pt-5 text-sm leading-8 text-[var(--kok-muted)]">{{ $product->description }}</div></section>@endif
            @if($product->attributeValues->isNotEmpty())<section class="store-content-panel"><p class="store-eyebrow">مواصفات دقيقة</p><h2>المواصفات</h2><dl class="divide-y pt-5">@foreach($product->attributeValues as $value)<div class="grid grid-cols-[minmax(7rem,.6fr)_1fr] gap-4 py-3 text-sm"><dt class="font-bold text-[var(--kok-muted)]">{{ $value->attribute->name }}</dt><dd class="font-extrabold">{{ $value->displayValue() }}</dd></div>@endforeach</dl></section>@endif
        </div>
    @endif

    @php
        $schema = ['@context' => 'https://schema.org', '@type' => 'Product', 'name' => $product->name, 'description' => $product->seo_description ?: $product->short_description, 'sku' => $this->currentVariant?->sku ?? $product->sku_base, 'offers' => ['@type' => 'Offer', 'priceCurrency' => $currency, 'price' => $this->currentVariant?->effectivePrice() ?? $product->price, 'availability' => $this->currentVariant && bccomp($this->currentVariant->availableQuantity(), '0', 4) > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock', 'url' => route('storefront.products.show', $product)]];
    @endphp
    <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) !!}</script>
</div>
