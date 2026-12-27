<div class="store-shell store-listing-page">
    <header class="store-page-heading"><div><h1>الباقات</h1><p>باقات منتجات مختارة بسعر مجمّع واحد — وفر أكثر عند الشراء معاً.</p></div></header>

    <div class="store-product-grid">
        @forelse($bundles as $bundle)
            @php
                $image = $bundle->image_path;
                $price = $bundle->price($currency);
                $components = $bundle->items->map(fn ($item) => $item->variant->effectivePrice($currency) * (float) $item->quantity);
                $standalone = array_reduce($components->all(), fn ($carry, $value) => bcadd($carry, (string) $value, 4), '0.0000');
                $available = app(\App\Services\BundleCatalogService::class)->availableQuantity($bundle);
            @endphp
            <article data-store-reveal class="store-product-card group">
                <x-storefront.image-gallery :images="$image ? [['url' => \Illuminate\Support\Facades\Storage::disk('public')->url($image), 'alt' => $bundle->name]] : []" :name="$bundle->name" :href="route('storefront.bundles.show', $bundle)">
                    @if(bccomp($standalone, $price, 4) > 0)<span class="store-product-badge">وفّر</span>@endif
                    @if($available <= 0)<span class="store-product-soldout">غير متوفر حالياً</span>@endif
                </x-storefront.image-gallery>
                <div class="store-product-body">
                    <div class="min-w-0">
                        <h3 class="store-product-title"><a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate>{{ $bundle->name }}</a></h3>
                    </div>
                    <div class="store-product-foot">
                        @if(bccomp($price, '0', 4) > 0)<x-storefront.price :amount="$price" :currency="$currency" :compare-at="bccomp($standalone, $price, 4) > 0 ? $standalone : null" />@else<span class="text-sm">السعر غير متاح حالياً</span>@endif
                    </div>
                    <a href="{{ route('storefront.bundles.show', $bundle) }}" wire:navigate class="store-btn store-btn-secondary w-full">عرض الباقة</a>
                </div>
            </article>
        @empty
            <div class="store-prompt-state col-span-full">
                <span>لا توجد باقات منشورة حالياً</span>
                <a href="{{ route('storefront.home') }}" wire:navigate class="store-btn store-btn-secondary mt-4">العودة إلى المتجر</a>
            </div>
        @endforelse
    </div>
    <div class="store-pagination">{{ $bundles->links() }}</div>
</div>
