<?php

namespace App\Services;

use App\Models\Bundle;
use App\Models\ProductVariant;
use DomainException;
use Illuminate\Database\Eloquent\Builder;

class BundleCatalogService
{
    public function __construct(private CurrencyConversionService $conversion) {}

    /**
     * Quote a bundle at a given quantity in a currency, allocating the combined selling
     * price and its discount proportionally across component lines using deterministic
     * fixed-precision arithmetic (the last line absorbs any rounding remainder).
     *
     * @return array{unit_price:string,line_total:string,standalone_total:string,discount_total:string,quantity:int,lines:list<array{variant:ProductVariant,quantity:string,original_unit_price:string,effective_unit_price:string,discount_total:string,line_total:string}>}
     */
    public function quote(Bundle $bundle, int $quantity, string $currency): array
    {
        $bundle->loadMissing('items.variant.product');
        foreach ($bundle->items as $item) {
            if ($item->variant === null || ! $item->variant->is_active || $item->variant->deleted_at !== null
                || ! ProductVariant::query()->whereKey($item->variant->id)->whereHas('product', fn (Builder $query) => $query->published()->whereNull('deleted_at'))->exists()) {
                throw new DomainException('أحد مكونات الباقة غير متاح للبيع حالياً.');
            }
        }
        $currency = strtoupper($currency);
        $standaloneTotal = '0.0000';
        $components = [];

        foreach ($bundle->items as $item) {
            $variant = $item->variant;
            $componentQuantity = bcmul((string) $item->quantity, (string) $quantity, 4);
            $standaloneUnit = $variant->effectivePrice($currency);
            $standaloneLine = bcmul($standaloneUnit, $componentQuantity, 4);
            $standaloneTotal = bcadd($standaloneTotal, $standaloneLine, 4);
            $components[] = [
                'variant' => $variant,
                'quantity' => $componentQuantity,
                'standalone_unit_price' => $standaloneUnit,
                'standalone_line_total' => $standaloneLine,
            ];
        }

        $unitPrice = $bundle->price($currency);
        $lineTotal = bcmul($unitPrice, (string) $quantity, 4);
        $lines = $this->allocate($components, $lineTotal, $standaloneTotal);
        $pricingSubtotal = collect($lines)->reduce(fn (string $sum, array $line): string => bcadd($sum, bcmul($line['original_unit_price'], $line['quantity'], 4), 4), '0.0000');
        $discountTotal = bcsub($pricingSubtotal, $lineTotal, 4);

        return [
            'unit_price' => $unitPrice,
            'line_total' => $lineTotal,
            'standalone_total' => $standaloneTotal,
            'pricing_subtotal' => $pricingSubtotal,
            'discount_total' => $discountTotal,
            'quantity' => $quantity,
            'lines' => $lines,
        ];
    }

    /**
     * Maximum purchasable bundle quantity given component inventory, as an integer floor.
     */
    public function availableQuantity(Bundle $bundle): int
    {
        $bundle->loadMissing(['items.variant.product', 'items.variant.inventoryLevels', 'items.variant.supplierAvailability']);
        $max = null;

        foreach ($bundle->items as $item) {
            $componentQuantity = (string) $item->quantity;

            if (bccomp($componentQuantity, '0', 4) <= 0) {
                continue;
            }

            $available = $item->variant->availableQuantity();
            $units = (int) bcdiv($available, $componentQuantity, 0);
            $max = $max === null ? $units : min($max, $units);
        }

        return $max ?? 0;
    }

    public function isPriced(Bundle $bundle, string $currency): bool
    {
        return bccomp($bundle->price($currency), '0', 4) > 0;
    }

    /**
     * @param  list<array{variant:ProductVariant,quantity:string,standalone_unit_price:string,standalone_line_total:string}>  $components
     * @return list<array{variant:ProductVariant,quantity:string,original_unit_price:string,effective_unit_price:string,discount_total:string,line_total:string}>
     */
    private function allocate(array $components, string $total, string $standaloneTotal): array
    {
        $count = count($components);
        $allocated = '0.0000';
        $lines = [];

        foreach (array_values($components) as $index => $component) {
            if ($index === $count - 1) {
                $lineTotal = bcsub($total, $allocated, 4);
            } elseif (bccomp($standaloneTotal, '0', 4) > 0) {
                $lineTotal = $this->conversion->proportion($component['standalone_line_total'], $standaloneTotal, $total);
            } else {
                $lineTotal = '0.0000';
            }

            $allocated = bcadd($allocated, $lineTotal, 4);
            $quantity = $component['quantity'];
            $originalUnit = $component['standalone_unit_price'];
            if (bccomp($lineTotal, bcmul($originalUnit, $quantity, 4), 4) > 0) {
                $originalUnit = bcdiv($lineTotal, $quantity, 4);
                if (bccomp(bcmul($originalUnit, $quantity, 4), $lineTotal, 4) < 0) {
                    $originalUnit = bcadd($originalUnit, '0.0001', 4);
                }
            }
            $lines[] = [
                'variant' => $component['variant'],
                'quantity' => $quantity,
                'original_unit_price' => $originalUnit,
                'effective_unit_price' => bccomp($quantity, '0', 4) > 0 ? bcdiv($lineTotal, $quantity, 4) : '0.0000',
                'discount_total' => bcsub(bcmul($originalUnit, $quantity, 4), $lineTotal, 4),
                'line_total' => $lineTotal,
            ];
        }

        return $lines;
    }

    public function browsableQuery(string $currency): Builder
    {
        return Bundle::query()->available(now()->toDateTimeString())->publiclyBrowsable()
            ->where(function (Builder $query): void {
                $query->where('price_usd', '>', 0)->orWhere('price_syp', '>', 0);
            })
            ->with(['items.variant.product', 'items.variant.inventoryLevels', 'items.variant.supplierAvailability']);
    }

    public function assertPurchasable(Bundle $bundle, string $currency, int $quantity): void
    {
        if (! Bundle::query()->whereKey($bundle->id)->available(now()->toDateTimeString())->publiclyBrowsable()->exists()) {
            throw new DomainException('هذه الباقة غير متاحة حالياً.');
        }

        if (! $this->isPriced($bundle, $currency)) {
            throw new DomainException('هذه الباقة غير مسعّرة بعملة المتجر الحالية.');
        }

        if ($quantity < 1 || $quantity > 99) {
            throw new DomainException('يجب أن تكون كمية الباقة بين 1 و99.');
        }

        if ($this->availableQuantity($bundle) < $quantity) {
            throw new DomainException('الكمية المطلوبة من الباقة غير متاحة حالياً.');
        }
    }
}
