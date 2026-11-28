<?php

namespace App\Services;

use App\Models\ProductVariant;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class StorefrontCart
{
    private const SESSION_KEY = 'storefront.cart';

    public function __construct(private StorefrontSettings $settings) {}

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
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->first();

        if ($variant === null) {
            throw new DomainException('هذا الخيار غير متاح للشراء.');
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
            ->whereHas('product', fn (Builder $query): Builder => $query->published())
            ->with(['product', 'inventoryLevels', 'supplierAvailability'])
            ->first();

        if ($variant === null || bccomp($variant->availableQuantity(), (string) $quantity, 4) < 0) {
            throw new DomainException('الكمية المطلوبة غير متاحة حاليًا.');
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
    }

    public function count(): int
    {
        return (int) $this->items()->sum('quantity');
    }

    /**
     * @return Collection<int, array{variant: ProductVariant, quantity: int, unit_price: string, line_total: string, available: string}>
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

        return collect($cart)->map(function (int $quantity, int $variantId) use ($variants): ?array {
            $variant = $variants->get($variantId);

            if ($variant === null) {
                return null;
            }

            $unitPrice = $variant->effectivePrice();

            return [
                'variant' => $variant,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'line_total' => bcmul($unitPrice, (string) $quantity, 4),
                'available' => $variant->availableQuantity(),
            ];
        })->filter()->values();
    }

    /** @return array{subtotal: string, grand_total: string, currency: string} */
    public function totals(): array
    {
        $subtotal = $this->items()->reduce(
            fn (string $total, array $item): string => bcadd($total, $item['line_total'], 4),
            '0.0000',
        );

        return [
            'subtotal' => $subtotal,
            'grand_total' => $subtotal,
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
