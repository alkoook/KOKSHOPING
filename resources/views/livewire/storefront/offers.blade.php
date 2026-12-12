<div class="store-shell store-listing-page">
    <header class="store-offers-hero">
        <div><h1>العروض الحالية</h1></div>
        <p>قارن السعر السابق والحالي، واختر ما يناسبك من المنتجات المتاحة.</p>
    </header>
    @if($promotions->isNotEmpty())
        <div class="store-campaign-list" aria-label="العروض المميزة">
            @foreach($promotions as $promotion)
                @php
                    $campaignProduct = $promotion->scope === 'variant' ? $promotion->variant?->product : $promotion->product;
                    $campaignUrl = $campaignProduct ? route('storefront.products.show', $campaignProduct) : ($promotion->category ? route('storefront.categories.show', $promotion->category) : route('storefront.offers'));
                @endphp
                <a href="{{ $campaignUrl }}" wire:navigate class="store-campaign-tile" data-store-reveal aria-label="{{ $promotion->title }}">
                    <img src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($promotion->image_path) }}" alt="" loading="lazy" decoding="async">
                    <div><h2>{{ $promotion->title }}</h2>@if($promotion->description)<p>{{ $promotion->description }}</p>@endif
                        @if($promotion->ends_at)<time datetime="{{ $promotion->ends_at->toIso8601String() }}">حتى {{ $promotion->ends_at->timezone(config('app.business_timezone'))->format('Y/m/d H:i') }}</time>@endif
                    </div>
                </a>
            @endforeach
        </div>
    @endif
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
