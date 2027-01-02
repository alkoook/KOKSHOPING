<?php

namespace App\Services;

use App\Models\Bundle;
use App\Models\ProductVariant;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StorefrontCart
{
    private const SESSION_KEY = 'storefront.cart';

    private const BUNDLE_SESSION_KEY = 'storefront.bundles';

    public function __construct(private StorefrontSettings $settings, private PromotionPricingService $promotions, private BundleCatalogService $bundles) {}

    /** @return array<int, int> */
    public function raw(): array
    {
        return collect(session(self::SESSION_KEY, []))
            ->mapWithKeys(fn (mixed $quantity, mixed $variantId): array => [(int) $variantId => (int) $quantity])
            ->filter(fn (int $quantity): bool => $quantity > 0)
            ->all();
    }

    public function add(int $variantId, int $quantity = 1): void
    {
        $this->assertQuantity($quantity);
        $items = $this->raw();
        $newQuantity = ($items[$variantId] ?? 0) + $quantity;
        $this->assertQuantity($newQuantity);
        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->where('is_active', true)
            ->sellable()
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->first();

        if ($variant === null) {
            throw new DomainException('هذا الخيار غير متاح للشراء.');
        }

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';
        if (bccomp($variant->effectivePrice($currency), '0', 4) <= 0) {
            throw new DomainException('هذا المنتج غير مسعّر بعملة المتجر الحالية؛ لا يمكن إضافته إلى السلة.');
        }

        if (bccomp($variant->availableQuantity(), (string) $newQuantity, 4) < 0) {
            throw new DomainException('الكمية المطلوبة غير متاحة حاليًا.');
        }

        $items[$variantId] = $newQuantity;
        session()->put(self::SESSION_KEY, $items);
    }

    public function update(int $variantId, int $quantity): void
    {
        $this->assertQuantity($quantity);
        $variant = ProductVariant::query()
            ->whereKey($variantId)
            ->where('is_active', true)
            ->sellable()
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->first();

        if ($variant === null || bccomp($variant->availableQuantity(), (string) $quantity, 4) < 0) {
            throw new DomainException('الكمية المطلوبة غير متاحة حاليًا.');
        }

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';
        if (bccomp($variant->effectivePrice($currency), '0', 4) <= 0) {
            throw new DomainException('هذا المنتج غير مسعّر بعملة المتجر الحالية؛ لا يمكن شراؤه.');
        }

        $items = $this->raw();
        $items[$variantId] = $quantity;
        session()->put(self::SESSION_KEY, $items);
    }

    public function remove(int $variantId): void
    {
        $items = $this->raw();
        unset($items[$variantId]);
        session()->put(self::SESSION_KEY, $items);
    }

    public function clear(): void
    {
        session()->forget(self::SESSION_KEY);
        session()->forget(self::BUNDLE_SESSION_KEY);
    }

    /** @return array<int, int> */
    public function rawBundles(): array
    {
        return collect(session(self::BUNDLE_SESSION_KEY, []))
            ->mapWithKeys(fn (mixed $quantity, mixed $bundleId): array => [(int) $bundleId => (int) $quantity])
            ->filter(fn (int $quantity): bool => $quantity > 0)
            ->all();
    }

    public function addBundle(int $bundleId, int $quantity = 1): void
    {
        $this->assertQuantity($quantity);
        $bundle = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()->find($bundleId);

        if ($bundle === null) {
            throw new DomainException('هذه الباقة غير متاحة للشراء.');
        }

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';
        if (bccomp($bundle->price($currency), '0', 4) <= 0) {
            throw new DomainException('هذه الباقة غير مسعّرة بعملة المتجر الحالية.');
        }

        $bundles = $this->rawBundles();
        $newQuantity = ($bundles[$bundleId] ?? 0) + $quantity;
        $this->assertQuantity($newQuantity);

        if ($this->bundles->availableQuantity($bundle) < $newQuantity) {
            throw new DomainException('الكمية المطلوبة من الباقة غير متاحة حالياً.');
        }

        $bundles[$bundleId] = $newQuantity;
        session()->put(self::BUNDLE_SESSION_KEY, $bundles);
    }

    public function updateBundle(int $bundleId, int $quantity): void
    {
        $this->assertQuantity($quantity);
        $bundle = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()->find($bundleId);

        if ($bundle === null || $this->bundles->availableQuantity($bundle) < $quantity) {
            throw new DomainException('الكمية المطلوبة من الباقة غير متاحة حالياً.');
        }

        $bundles = $this->rawBundles();
        $bundles[$bundleId] = $quantity;
        session()->put(self::BUNDLE_SESSION_KEY, $bundles);
    }

    public function removeBundle(int $bundleId): void
    {
        $bundles = $this->rawBundles();
        unset($bundles[$bundleId]);
        session()->put(self::BUNDLE_SESSION_KEY, $bundles);
    }

    /** @return array<int, int> */
    public function expandedRaw(): array
    {
        $expanded = $this->raw();
        foreach ($this->rawBundles() as $bundleId => $quantity) {
            $bundle = Bundle::query()->with('items')->find($bundleId);
            if ($bundle === null) {
                continue;
            }
            foreach ($bundle->items as $item) {
                $expanded[$item->product_variant_id] = (int) round(($expanded[$item->product_variant_id] ?? 0) + $quantity * (float) $item->quantity);
            }
        }

        return $expanded;
    }

    public function count(): int
    {
        return (int) $this->items()->sum('quantity') + (int) collect($this->rawBundles())->sum();
    }

    /**
     * @return Collection<int, array{variant: ProductVariant, quantity: int, unit_price: string, original_unit_price: string, discount_total: string, promotion_id: ?int, promotion_title: ?string, line_total: string, available: string, is_priced: bool}>
     */
    public function items(): Collection
    {
        $cart = $this->raw();

        if ($cart === []) {
            return collect();
        }

        $variants = ProductVariant::query()
            ->whereIn('id', array_keys($cart))
            ->where('is_active', true)
            ->sellable()
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with([
                'product.images',
                'product.category:id,name,slug',
                'options.attribute:id,name',
                'inventoryLevels',
                'supplierAvailability',
            ])
            ->get()
            ->keyBy('id');

        $validCart = collect($cart)->only($variants->keys()->all())->all();

        if ($validCart !== $cart) {
            session()->put(self::SESSION_KEY, $validCart);
            $cart = $validCart;
        }

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';
        $quotes = $this->promotions->quoteLines(collect($cart)->map(fn (int $quantity, int $variantId): array => [
            'variant' => $variants->get($variantId), 'quantity' => $quantity,
        ])->filter(fn (array $line): bool => $line['variant'] !== null)->values(), $currency);

        return collect($cart)->map(function (int $quantity, int $variantId) use ($variants, $currency, $quotes): ?array {
            $variant = $variants->get($variantId);

            if ($variant === null) {
                return null;
            }

            $isPriced = bccomp($variant->effectivePrice($currency), '0', 4) > 0;
            $offer = $quotes[$variantId];

            return [
                'variant' => $variant,
                'quantity' => $quantity,
                'unit_price' => $offer['effective_unit_price'],
                'original_unit_price' => $offer['original_unit_price'],
                'discount_total' => $offer['discount_total'],
                'promotion_id' => $offer['promotion_id'],
                'promotion_title' => $offer['title'],
                'line_total' => $offer['line_total'],
                'available' => $variant->availableQuantity(),
                'is_priced' => $isPriced,
            ];
        })->filter()->values();
    }

    /** @return Collection<int, array{type:string,bundle:Bundle,quantity:int,unit_price:string,original_unit_price:string,discount_total:string,line_total:string,available:int,is_priced:bool}> */
    public function bundleItems(): Collection
    {
        $cart = $this->rawBundles();

        if ($cart === []) {
            return collect();
        }

        $bundles = Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->with(['items.variant.product', 'items.variant.inventoryLevels', 'items.variant.supplierAvailability'])
            ->whereIn('id', array_keys($cart))->get()->keyBy('id');

        $currency = $this->settings->get('currency.default', 'USD') ?: 'USD';

        $validCart = array_intersect_key($cart, $bundles->all());
        if ($validCart !== $cart) {
            session()->put(self::BUNDLE_SESSION_KEY, $validCart);
            session()->flash('cart_warning', 'أزيلت باقة لم تعد متاحة؛ راجع الإجمالي قبل إتمام الطلب.');
        }

        return collect($validCart)->map(function (int $quantity, int $bundleId) use ($bundles, $currency): ?array {
            $bundle = $bundles->get($bundleId);

            if ($bundle === null) {
                return null;
            }

            $quote = $this->bundles->quote($bundle, $quantity, $currency);

            return [
                'type' => 'bundle',
                'bundle' => $bundle,
                'quantity' => $quantity,
                'unit_price' => $quote['unit_price'],
                'original_unit_price' => bccomp((string) $quantity, '0', 4) > 0 ? bcdiv($quote['standalone_total'], (string) $quantity, 4) : $quote['unit_price'],
                'pricing_subtotal' => $quote['pricing_subtotal'],
                'discount_total' => $quote['discount_total'],
                'line_total' => $quote['line_total'],
                'available' => $this->bundles->availableQuantity($bundle),
                'is_priced' => $this->bundles->isPriced($bundle, $currency),
            ];
        })->filter()->values();
    }

    /** @return array{subtotal: string, discount_total: string, grand_total: string, currency: string} */
    public function totals(): array
    {
        $items = $this->items();
        $subtotal = $items->reduce(fn (string $total, array $item): string => bcadd($total, bcmul($item['original_unit_price'], (string) $item['quantity'], 4), 4), '0.0000');
        $discount = $items->reduce(fn (string $total, array $item): string => bcadd($total, $item['discount_total'], 4), '0.0000');

        foreach ($this->bundleItems() as $bundle) {
            $subtotal = bcadd($subtotal, $bundle['pricing_subtotal'], 4);
            $discount = bcadd($discount, $bundle['discount_total'], 4);
        }

        return [
            'subtotal' => $subtotal,
            'discount_total' => $discount,
            'grand_total' => bcsub($subtotal, $discount, 4),
            'currency' => $this->settings->get('currency.default', 'USD') ?: 'USD',
        ];
    }

    private function assertQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > 99) {
            throw ValidationException::withMessages(['quantity' => 'يجب أن تكون الكمية بين 1 و99.']);
        }
    }
}
