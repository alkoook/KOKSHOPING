<div class="store-shell store-cart-page">
    <header class="store-page-heading store-page-heading-row"><div><h1>سلة التسوق</h1><p>راجع اختياراتك قبل إتمام الطلب.</p></div><span>{{ $items->sum('quantity') + $bundleItems->sum('quantity') }} عنصر</span></header>
    @error('cart')<div class="store-alert store-alert-danger" role="alert">{{ $message }}</div>@enderror
    @if(session('cart_warning'))<div class="store-alert" role="status">{{ session('cart_warning') }}</div>@endif

    @if($items->isEmpty() && $bundleItems->isEmpty())
        <section class="store-prompt-state store-cart-empty" aria-labelledby="store-cart-empty-title"><x-storefront.icon name="cart" /><h2 id="store-cart-empty-title">سلتك فارغة</h2><p>ابدأ بتصفح المنتجات واختر ما يناسبك.</p><a href="{{ route('storefront.home') }}" wire:navigate class="store-btn store-btn-primary">تصفح المتجر <x-storefront.icon name="arrow" /></a></section>
    @else
        <div class="store-cart-layout">
            <section class="store-cart-items" aria-label="عناصر السلة">
                <div class="store-cart-columns" aria-hidden="true"><span>المنتج</span><span>الكمية</span><span>الإجمالي</span></div>
                @foreach($items as $item)
                    @php $variant = $item['variant']; @endphp
                    <article class="store-cart-item">
                        <a href="{{ route('storefront.products.show', $variant->product) }}" wire:navigate class="store-cart-media">
                            @if($variant->product->images->first())<img src="{{ \Illuminate\Support\Facades\Storage::disk($variant->product->images->first()->disk)->url($variant->product->images->first()->path) }}" alt="{{ $variant->product->name }}" loading="lazy" decoding="async">@else<span class="store-image-fallback"><x-storefront.icon name="image" /><span class="sr-only">لا توجد صورة</span></span>@endif
                        </a>
                        <div class="store-cart-copy">
                            <p>{{ $variant->product->category->name }}</p>
                            <h2><a href="{{ route('storefront.products.show', $variant->product) }}" wire:navigate>{{ $variant->product->name }}</a></h2>
                            <small>{{ $variant->options->pluck('label')->join('، ') ?: 'الخيار الأساسي' }}</small>
                            @if($item['is_priced'])<x-storefront.price :amount="$item['unit_price']" :currency="$totals['currency']" :compare-at="$item['discount_total'] !== '0.0000' ? $item['original_unit_price'] : null" />@else<small class="store-field-error">السعر غير متاح بهذه العملة. احذف المنتج أو تواصل مع المتجر.</small>@endif
                            @if($item['promotion_title'])<small>{{ $item['promotion_title'] }}</small>@endif
                            <button type="button" wire:click="remove({{ $variant->id }})" class="store-remove-btn">إزالة</button>
                        </div>
                        <div class="store-field store-cart-quantity"><span>الكمية</span><div class="store-cart-stepper"><button type="button" @disabled($item['quantity'] <= 1) wire:click="updateQuantity({{ $variant->id }}, {{ max(1, $item['quantity'] - 1) }})" aria-label="تقليل كمية {{ $variant->product->name }}">−</button><input type="number" min="1" max="99" value="{{ $item['quantity'] }}" wire:change="updateQuantity({{ $variant->id }}, $event.target.value)" class="store-input" aria-label="كمية {{ $variant->product->name }}"><button type="button" @disabled($item['quantity'] >= 99) wire:click="updateQuantity({{ $variant->id }}, {{ min(99, $item['quantity'] + 1) }})" aria-label="زيادة كمية {{ $variant->product->name }}">+</button></div></div>
                        <strong class="store-cart-line-total" dir="ltr">{{ number_format((float) $item['line_total'], 2) }} <small>{{ $totals['currency'] }}</small></strong>
                    </article>
                @endforeach
                @foreach($bundleItems as $item)
                    @php $bundle = $item['bundle']; @endphp
                    <article class="store-cart-item">
                        <a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate class="store-cart-media">
                            @if($bundle->image_path)<img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($bundle->image_path) }}" alt="{{ $bundle->name }}" loading="lazy" decoding="async">@else<span class="store-image-fallback"><x-storefront.icon name="image" /><span class="sr-only">لا توجد صورة</span></span>@endif
                        </a>
                        <div class="store-cart-copy">
                            <p>باقة</p>
                            <h2><a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate>{{ $bundle->name }}</a></h2>
                            <small>{{ $bundle->items_count ?? $bundle->items->count() }} مكوّن</small>
                            @if($item['is_priced'])<x-storefront.price :amount="$item['unit_price']" :currency="$totals['currency']" :compare-at="$item['discount_total'] !== '0.0000' ? $item['original_unit_price'] : null" />@else<small class="store-field-error">السعر غير متاح بهذه العملة.</small>@endif
                            @if($item['discount_total'] !== '0.0000')<small>وفّرت {{ number_format((float) $item['discount_total'], 2) }} {{ $totals['currency'] }}</small>@endif
                            <button type="button" wire:click="removeBundle({{ $bundle->id }})" class="store-remove-btn">إزالة</button>
                        </div>
                        <div class="store-field store-cart-quantity"><span>الكمية</span><div class="store-cart-stepper"><button type="button" @disabled($item['quantity'] <= 1) wire:click="updateBundle({{ $bundle->id }}, {{ max(1, $item['quantity'] - 1) }})" aria-label="تقليل كمية {{ $bundle->name }}">−</button><input type="number" min="1" max="99" value="{{ $item['quantity'] }}" wire:change="updateBundle({{ $bundle->id }}, $event.target.value)" class="store-input" aria-label="كمية {{ $bundle->name }}"><button type="button" @disabled($item['quantity'] >= 99) wire:click="updateBundle({{ $bundle->id }}, {{ min(99, $item['quantity'] + 1) }})" aria-label="زيادة كمية {{ $bundle->name }}">+</button></div></div>
                        <strong class="store-cart-line-total" dir="ltr">{{ number_format((float) $item['line_total'], 2) }} <small>{{ $totals['currency'] }}</small></strong>
                    </article>
                @endforeach
            </section>

            <aside class="store-order-summary sticky top-32">
                <h2>ملخص الطلب</h2>
                <dl class="store-summary-list"><div><dt>المجموع الفرعي</dt><dd dir="ltr">{{ number_format((float) $totals['subtotal'], 2) }} {{ $totals['currency'] }}</dd></div>@if(bccomp($totals['discount_total'], '0', 4) > 0)<div><dt>خصم العروض</dt><dd dir="ltr">−{{ number_format((float) $totals['discount_total'], 2) }} {{ $totals['currency'] }}</dd></div>@endif<div><dt>التوصيل</dt><dd>يحدد لاحقًا</dd></div></dl>
                <div class="store-summary-total"><strong>الإجمالي</strong><x-storefront.price :amount="$totals['grand_total']" :currency="$totals['currency']" size="large" /></div>
                @if($items->contains(fn (array $item): bool => ! $item['is_priced']) || $bundleItems->contains(fn (array $item): bool => ! $item['is_priced']))<p class="store-alert store-alert-danger" role="alert">لا يمكن إتمام الطلب قبل تسعير جميع المنتجات والباقات بعملة المتجر.</p>@else<a href="{{ route('storefront.checkout') }}" wire:navigate class="store-btn store-btn-primary w-full">المتابعة لإتمام الطلب <x-storefront.icon name="arrow" /></a>@endif
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-text-link justify-center">متابعة التسوق</a>
                <p class="store-summary-assurance"><x-storefront.icon name="shield" />يتأكد المتجر من السعر والتوفر قبل إنشاء الطلب.</p>
            </aside>
        </div>
        <div class="store-cart-bottom-bar"><div><span>الإجمالي</span><x-storefront.price :amount="$totals['grand_total']" :currency="$totals['currency']" /></div>@unless($items->contains(fn (array $item): bool => ! $item['is_priced']) || $bundleItems->contains(fn (array $item): bool => ! $item['is_priced']))<a href="{{ route('storefront.checkout') }}" wire:navigate class="store-btn store-btn-primary">إتمام الطلب <x-storefront.icon name="arrow" /></a>@endunless</div>
    @endif
</div>
