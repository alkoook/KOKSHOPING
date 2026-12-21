<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\PromotionPricingService;
use App\Services\StorefrontCart;
use App\Services\StorefrontSettings;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Computed;
use Livewire\Component;

class ProductShow extends Component
{
    public Product $product;

    /** @var array<int, int> */
    public array $selectedOptions = [];

    public ?int $selectedVariantId = null;

    public int $quantity = 1;

    public ?int $currentImageId = null;

    public function mount(Product $product): void
    {
        $publicProduct = Product::query()->published()->whereKey($product)->firstOrFail();
        $this->product = $publicProduct;
        $this->loadProduct();
        $variant = $this->product->variants
            ->first(fn (ProductVariant $candidate): bool => bccomp($candidate->availableQuantity(), '0', 4) > 0)
            ?? $this->product->variants->first();

        if ($variant !== null) {
            $this->applyVariant($variant);
        }

        $this->currentImageId = $this->product->images->first()?->id;
    }

    public function selectOption(int $attributeId, int $optionId): void
    {
        $this->selectedOptions[$attributeId] = $optionId;
        $this->resolveSelectedVariant();
    }

    public function chooseImage(int $imageId): void
    {
        abort_unless($this->product->images->contains('id', $imageId), 404);
        $this->currentImageId = $imageId;
    }

    public function addToCart(StorefrontCart $cart): void
    {
        $validated = $this->validate(['quantity' => ['required', 'integer', 'min:1', 'max:99']]);
        $this->loadProduct();
        $variant = $this->product->variants->firstWhere('id', $this->selectedVariantId);

        if ($variant === null) {
            $this->addError('variant', 'يرجى اختيار تركيبة الخيارات المتاحة.');

            return;
        }

        if (bccomp($variant->availableQuantity(), (string) $validated['quantity'], 4) < 0) {
            $this->addError('quantity', 'الكمية المطلوبة غير متاحة حاليًا.');

            return;
        }

        $previousTotal = $cart->totals()['grand_total'];
        try {
            $cart->add($variant->id, $validated['quantity']);
        } catch (DomainException $exception) {
            $this->addError('variant', UserFacingMessage::fromException($exception));

            return;
        }

        $this->dispatch('cart-updated');
        $this->dispatch('storefront-cart-added');
        $this->dispatch(
            'meta-pixel-add-to-cart',
            contentIds: [(string) $variant->id],
            value: bccomp($cart->totals()['grand_total'], $previousTotal, 4) > 0
                ? bcsub($cart->totals()['grand_total'], $previousTotal, 4) : '0.0000',
            currency: app(StorefrontSettings::class)->get('currency.default', 'USD'),
            quantity: $validated['quantity'],
        );
        session()->flash('storefront_success', 'تمت إضافة المنتج إلى السلة.');
    }

    #[Computed]
    public function currentVariant(): ?ProductVariant
    {
        $this->loadProduct();

        return $this->product->variants->firstWhere('id', $this->selectedVariantId);
    }

    public function isOptionAvailable(int $attributeId, int $optionId): bool
    {
        $this->loadProduct();
        $candidateOptions = $this->selectedOptions;
        $candidateOptions[$attributeId] = $optionId;

        return $this->product->variants->contains(function (ProductVariant $variant) use ($candidateOptions): bool {
            $variantOptions = $variant->options->pluck('id', 'attribute_id')->map(fn (mixed $id): int => (int) $id)->all();

            foreach ($candidateOptions as $candidateAttributeId => $candidateOptionId) {
                if (($variantOptions[$candidateAttributeId] ?? null) !== (int) $candidateOptionId) {
                    return false;
                }
            }

            return bccomp($variant->availableQuantity(), '0', 4) > 0;
        });
    }

    public function render(StorefrontSettings $settings): View
    {
        $this->loadProduct();
        $variantAttributes = $this->product->variants
            ->flatMap->options
            ->groupBy('attribute_id')
            ->map(fn ($options) => [
                'attribute' => $options->first()->attribute,
                'options' => $options->unique('id')->sortBy('sort_order')->values(),
            ]);
        $currentImage = $this->product->images->firstWhere('id', $this->currentImageId) ?? $this->product->images->first();
        $currency = $settings->get('currency.default', 'USD') ?: 'USD';
        $offer = $this->currentVariant && bccomp($this->currentVariant->effectivePrice($currency), '0', 4) > 0
            ? app(PromotionPricingService::class)->quote($this->currentVariant, $this->quantity, $currency)
            : null;

        return view('livewire.storefront.product-show', [
            'variantAttributes' => $variantAttributes,
            'currentImage' => $currentImage,
            'currency' => $currency,
            'offer' => $offer,
            'brandDisplayName' => app()->isLocale('ar')
                ? $settings->get('brand.name.ar', $settings->get('brand.name.en', $settings->get('store.name', config('app.name'))))
                : $settings->get('brand.name.en', $settings->get('store.name', config('app.name'))),
        ])
            ->layout('layouts.store', [
                'title' => $this->product->seo_title ?: $this->product->name,
                'metaDescription' => $this->product->seo_description ?: $this->product->short_description,
                'canonicalUrl' => route('storefront.products.show', $this->product),
            ]);
    }

    private function loadProduct(): void
    {
        $this->product->loadMissing([
            'category:id,name,slug',
            'brand:id,name,slug',
            'unit:id,name,symbol',
            'tags:id,name,slug',
            'freeShippingMethods' => fn ($query) => $query->where('is_active', true)->orderBy('name'),
            'images',
            'attributeValues.attribute',
            'attributeValues.option',
            'variants' => fn ($query) => $query->where('is_active', true)->sellable()->with(['options.attribute', 'inventoryLevels', 'supplierAvailability', 'images']),
        ]);
    }

    private function resolveSelectedVariant(): void
    {
        $this->loadProduct();
        $variant = $this->product->variants->first(function (ProductVariant $candidate): bool {
            $optionMap = $candidate->options->pluck('id', 'attribute_id')->map(fn (mixed $id): int => (int) $id)->all();

            return count($optionMap) === count($this->selectedOptions)
                && collect($this->selectedOptions)->every(fn (int $optionId, int $attributeId): bool => ($optionMap[$attributeId] ?? null) === $optionId);
        });

        $this->selectedVariantId = $variant?->id;

        if ($variant?->images->isNotEmpty()) {
            $this->currentImageId = $variant->images->first()->id;
        }
    }

    private function applyVariant(ProductVariant $variant): void
    {
        $this->selectedVariantId = $variant->id;
        $this->selectedOptions = $variant->options->pluck('id', 'attribute_id')->map(fn (mixed $id): int => (int) $id)->all();
    }
}
