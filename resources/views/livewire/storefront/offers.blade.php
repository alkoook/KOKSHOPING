<div class="store-shell store-listing-page">
    <header class="store-offers-hero">
        <div><h1>العروض الحالية</h1></div>
        <p>خصومات فردية وعروض كميات مختلطة وباقات بسعر مجمّع — بشروط وأسعار حقيقية من محرك العروض.</p>
    </header>

    @if($promotions->isNotEmpty())
        <div class="store-promotion-grid" aria-label="العروض المميزة">
            @foreach($promotions as $promotion)
                @if($promotion->discount_type === 'mixed_quantity_total')
                    @php
                        $eligibleProducts = $promotion->products->merge($promotion->variants->pluck('product'))->filter()->unique('id');
                        $baseUnitPrice = $eligibleProducts->map(fn ($p) => $p->storefrontPrice($currency))->filter(fn ($v) => bccomp((string) $v, '0', 4) > 0)->min();
                        $tiers = collect($promotion->quantity_tiers ?? [])->sortKeys();
                    @endphp
                    <article class="store-promotion-card store-promotion-mixed" data-store-reveal>
                        <div class="store-promotion-head">
                            <span class="store-promotion-type">عرض كميات مختلطة</span>
                            <h2>{{ $promotion->title }}</h2>
                            @if($promotion->description)<p>{{ $promotion->description }}</p>@endif
                        </div>
                        <ul class="store-promotion-tiers">
                            @if($baseUnitPrice)
                                <li><span>قطعة واحدة</span><strong dir="ltr">{{ number_format((float) $baseUnitPrice, 2) }} {{ $currency }}</strong></li>
                            @endif
                            @foreach($tiers as $qty => $price)
                                <li><span>أي {{ $qty }} قطع</span><strong dir="ltr">{{ number_format((float) $price, 2) }} {{ $currency }}</strong></li>
                            @endforeach
                        </ul>
                        @if($eligibleProducts->isNotEmpty())
                            <p class="store-promotion-products">يشمل: {{ $eligibleProducts->pluck('name')->take(4)->join('، ') }}</p>
                        @endif
                        <a href="{{ route('storefront.offers') }}#offers-products" class="store-btn store-btn-primary">تسوّق عروض الكميات <x-storefront.icon name="arrow" /></a>
                    </article>
                @else
                    @php
                        $targetProduct = $promotion->scope === 'variant' ? $promotion->variant?->product : $promotion->product;
                        $targetUrl = $targetProduct
                            ? route('storefront.products.show', $targetProduct)
                            : ($promotion->category ? route('storefront.categories.show', $promotion->category) : route('storefront.offers'));
                        $original = $targetProduct?->storefrontPrice($currency);
                        $value = (string) $promotion->value;
                        $discountLabel = match ($promotion->discount_type) {
                            'percentage' => 'خصم '.rtrim(rtrim(number_format((float) $value, 2), '0'), '.').'%',
                            'fixed_amount' => 'خصم '.number_format((float) $value, 2).' '.$currency,
                            'fixed_price', 'quantity_price' => 'بسعر '.number_format((float) $value, 2).' '.$currency,
                            default => 'عرض خاص',
                        };
                        $effective = match ($promotion->discount_type) {
                            'percentage' => $original ? bcsub((string) $original, bcdiv(bcmul((string) $original, $value, 8), '100', 4), 4) : null,
                            'fixed_amount' => $original ? bcsub((string) $original, $value, 4) : null,
                            'fixed_price', 'quantity_price' => bccomp($value, '0', 4) > 0 ? $value : null,
                            default => null,
                        };
                        $hasNow = $original !== null && $effective !== null && bccomp($effective, (string) $original, 4) < 0;
                    @endphp
                    <article class="store-promotion-card store-promotion-individual" data-store-reveal>
                        <div class="store-promotion-head">
                            <span class="store-promotion-type">{{ $promotion->scope === 'category' ? 'خصم على قسم' : 'خصم فردي' }}</span>
                            <h2>{{ $promotion->title }}</h2>
                            @if($promotion->description)<p>{{ $promotion->description }}</p>@endif
                        </div>
                        <div class="store-promotion-condition">
                            <strong>{{ $discountLabel }}</strong>
                            @if($hasNow)
                                <span class="store-promotion-wasnow"><del dir="ltr">{{ number_format((float) $original, 2) }} {{ $currency }}</del><strong dir="ltr">{{ number_format((float) $effective, 2) }} {{ $currency }}</strong></span>
                            @endif
                        </div>
                        @if($targetProduct)<p class="store-promotion-products">المنتج: {{ $targetProduct->name }}</p>@endif
                        <a href="{{ $targetUrl }}" wire:navigate class="store-btn store-btn-secondary">شاهد العرض <x-storefront.icon name="arrow" /></a>
                    </article>
                @endif
            @endforeach
        </div>
    @endif

    <div id="offers-products" class="store-offers-products-heading"><h2>منتجات مشمولة بالعروض</h2></div>
    <div class="store-product-grid">
        @forelse($products as $product)
            <x-storefront.product-card :product="$product" :currency="$currency" />
        @empty
            <div class="store-prompt-state col-span-full">
                <span>لا توجد عروض منشورة حالياً</span>
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-btn store-btn-secondary mt-4">العودة إلى المتجر</a>
            </div>
        @endforelse
    </div>
    <div class="store-pagination">{{ $products->links() }}</div>
</div>
