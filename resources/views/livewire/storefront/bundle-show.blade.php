<div class="store-shell store-product-page">
    <nav class="store-breadcrumbs" aria-label="مسار الصفحة"><a href="{{ route('storefront.home') }}" wire:navigate>الرئيسية</a><x-storefront.icon name="chevron" /><a href="{{ route('storefront.bundles') }}" wire:navigate>الباقات</a><x-storefront.icon name="chevron" /><strong>{{ $bundle->name }}</strong></nav>

    <header class="store-product-identity-mobile">
        <div class="store-product-overline">باقة</div>
        <h1>{{ $bundle->name }}</h1>
    </header>

    <div class="store-product-layout">
        <section class="store-gallery">
            <div class="store-gallery-main">
                @if($bundle->image_path)
                    <img class="store-gallery-current" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($bundle->image_path) }}" alt="{{ $bundle->name }}" decoding="async">
                @else
                    <span class="store-image-fallback store-image-fallback-large"><x-storefront.icon name="image" /><span>صورة الباقة</span></span>
                @endif
            </div>
        </section>

        <section class="store-product-info">
            <div class="store-product-heading store-product-heading-desktop">
                <div class="store-product-overline">باقة</div>
                <h1>{{ $bundle->name }}</h1>
                @if($bundle->description)<p>{{ $bundle->description }}</p>@endif
            </div>

            <div class="store-product-price-row">
                @if($isPriced)<x-storefront.price :amount="$bundlePrice" :compare-at="$hasDiscount ? $standaloneTotal : null" :currency="$currency" size="large" />@else<span>السعر غير متاح حالياً</span>@endif
                @if($hasDiscount)<span class="store-product-badge">وفّر {{ number_format((float) bcsub($standaloneTotal, $bundlePrice, 4), 2) }} {{ $currency }}</span>@endif
                <span @class(['store-stock-badge', 'is-available' => $available > 0])><i></i>{{ $available > 0 ? 'متوفر للطلب' : 'نفد المخزون' }}</span>
            </div>

            <section class="store-variant-groups">
                <h2 class="store-kicker">محتويات الباقة</h2>
                <ul class="space-y-2">
                    @foreach($bundle->items as $item)
                        <li class="flex items-center justify-between gap-3 rounded-lg border border-[var(--kok-border)] p-3 text-sm"><span class="flex items-center gap-2">{{ $item->variant->product->name }}<small class="text-[var(--kok-muted)]">{{ $item->variant->options->pluck('label')->join('، ') ?: 'الخيار الأساسي' }}</small></span><span class="font-bold" dir="ltr">× {{ rtrim(rtrim(number_format((float) $item->quantity, 2), '0'), '.') }}</span></li>
                    @endforeach
                </ul>
            </section>

            <div class="store-purchase-area">
                <label class="store-field store-quantity-field"><span>الكمية</span><input type="number" min="1" max="99" wire:model="quantity" class="store-input" inputmode="numeric"></label>
                <button type="button" wire:click="addToCart" wire:loading.attr="disabled" @disabled(! $isPriced || $available <= 0) x-data="{ added: false, timer: null }" x-on:cart-updated.window="added = false; clearTimeout(timer); $nextTick(() => { added = true; timer = setTimeout(() => added = false, 1800) })" x-bind:class="{ 'is-cart-confirmed': added }" class="store-btn store-btn-primary"><span wire:loading.remove wire:target="addToCart" x-show="! added">أضف إلى السلة</span><span wire:loading.remove wire:target="addToCart" x-cloak x-show="added">تمت الإضافة</span><span wire:loading wire:target="addToCart">جارٍ الإضافة…</span><x-storefront.icon name="cart" /></button>
            </div>
            @error('bundle')<p class="store-field-error">{{ $message }}</p>@enderror

            <div class="store-purchase-notes">
                <p><x-storefront.icon name="shield" /><span><strong>سعر مجمّع واحد</strong><small>تُحتسب مكوّنات الباقة من مخزون المتجر الفعلي.</small></span></p>
            </div>
        </section>
    </div>
</div>
