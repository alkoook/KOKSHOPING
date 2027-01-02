<?php

namespace App\Services;

use App\Models\ProductVariant;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PromotionPricingService
{
    public function filterProductsWithOffers(Builder $products, string $currency): Builder
    {
        $active = fn (): Builder => Promotion::query()->available(CarbonImmutable::now()->toDateTimeString())
            ->where(fn (Builder $query): Builder => $query->whereNull('currency_code')->orWhere('currency_code', $currency));

        return $products->where(function (Builder $query) use ($active, $currency): void {
            if ($currency === 'USD') {
                $query->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price');
            }

            $multiPromotionIds = $active()->where('scope', 'multi')->select('promotions.id');

            $query->orWhereIn('id', $active()->where('scope', 'product')->select('product_id'))
                ->orWhereIn('category_id', $active()->where('scope', 'category')->select('category_id'))
                ->orWhereIn('id', DB::table('promotion_products')->whereIn('promotion_id', $multiPromotionIds)->select('product_id'))
                ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->whereIn('id', $active()->where('scope', 'variant')->select('product_variant_id')))
                ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->whereIn('id', DB::table('promotion_variants')->whereIn('promotion_id', $multiPromotionIds)->select('product_variant_id')));
        });
    }

    /**
     * Priority is descending; equal-priority offers choose the largest discount, then the oldest ID.
     * Offers never stack. Fixed amounts and prices apply only to their configured currency.
     *
     * @return array{original_unit_price:string,effective_unit_price:string,discount_total:string,line_total:string,promotion_id:?int,title:?string,badge:?string,ends_at:?string,upcoming_minimum_quantity:?int}
     */
    public function quote(ProductVariant $variant, int $quantity, string $currency, bool $lock = false, ?CarbonImmutable $at = null): array
    {
        $original = (string) $variant->effectivePrice($currency);
        $best = null;
        $upcoming = null;
        $at ??= CarbonImmutable::now();
        $query = Promotion::query()->available($at->toDateTimeString())
            ->where('discount_type', '!=', 'mixed_quantity_total')
            ->where(function (Builder $builder) use ($variant): void {
                $builder->where(fn (Builder $q): Builder => $q->where('scope', 'variant')->where('product_variant_id', $variant->id))
                    ->orWhere(fn (Builder $q): Builder => $q->where('scope', 'product')->where('product_id', $variant->product_id))
                    ->orWhere(fn (Builder $q): Builder => $q->where('scope', 'category')->where('category_id', $variant->product->category_id))
                    ->orWhere(fn (Builder $q): Builder => $q->where('scope', 'multi')
                        ->where(fn (Builder $multi): Builder => $multi
                            ->whereHas('products', fn (Builder $products): Builder => $products->whereKey($variant->product_id))
                            ->orWhereHas('variants', fn (Builder $variants): Builder => $variants->whereKey($variant->id))));
            })->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        foreach ($query->get() as $promotion) {
            if ($promotion->currency_code !== null && $promotion->currency_code !== $currency) {
                continue;
            }
            $effective = $this->effectiveUnitPrice($original, $promotion);
            if ($effective === null || bccomp($effective, $original, 4) >= 0) {
                continue;
            }
            if ($quantity < $promotion->minimum_quantity) {
                if ($upcoming === null || $promotion->priority > $upcoming['priority']) {
                    $upcoming = ['priority' => $promotion->priority, 'minimum_quantity' => $promotion->minimum_quantity];
                }

                continue;
            }
            $discount = bcmul(bcsub($original, $effective, 4), (string) $quantity, 4);
            if ($best === null || $promotion->priority > $best['priority']
                || ($promotion->priority === $best['priority'] && bccomp($discount, $best['discount_total'], 4) > 0)) {
                $best = [
                    'priority' => $promotion->priority,
                    'promotion_id' => $promotion->id,
                    'title' => $promotion->title,
                    'badge' => $promotion->badge,
                    'ends_at' => $promotion->ends_at?->toIso8601String(),
                    'effective_unit_price' => $effective,
                    'discount_total' => $discount,
                ];
            }
        }

        $effective = $best['effective_unit_price'] ?? $original;

        return [
            'original_unit_price' => $original,
            'effective_unit_price' => $effective,
            'discount_total' => $best['discount_total'] ?? '0.0000',
            'line_total' => bcmul($effective, (string) $quantity, 4),
            'promotion_id' => $best['promotion_id'] ?? null,
            'priority' => $best['priority'] ?? -1,
            'title' => $best['title'] ?? null,
            'badge' => $best['badge'] ?? null,
            'ends_at' => $best['ends_at'] ?? null,
            'upcoming_minimum_quantity' => $best === null ? ($upcoming['minimum_quantity'] ?? null) : null,
        ];
    }

    /**
     * Quote all standalone cart lines together. Bundles are intentionally not passed here.
     *
     * @param  Collection<int, array{variant:ProductVariant,quantity:int}>  $lines
     * @return array<int, array<string, mixed>>
     */
    public function quoteLines(Collection $lines, string $currency, bool $lock = false): array
    {
        $quoted = [];
        foreach ($lines as $line) {
            $quoted[$line['variant']->id] = $this->quote($line['variant'], $line['quantity'], $currency, $lock);
        }

        $query = Promotion::query()->available(CarbonImmutable::now()->toDateTimeString())
            ->where('discount_type', 'mixed_quantity_total')->where('currency_code', $currency)
            ->with(['products:id', 'variants:id'])->orderByDesc('priority')->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $candidates = [];
        foreach ($query->get() as $promotion) {
            $eligible = $lines->filter(function (array $line) use ($promotion, $quoted): bool {
                $variant = $line['variant'];
                $current = $quoted[$variant->id];
                if ($current['priority'] > $promotion->priority) {
                    return false;
                }

                return match ($promotion->scope) {
                    'product' => $promotion->product_id === $variant->product_id,
                    'variant' => $promotion->product_variant_id === $variant->id,
                    'category' => $promotion->category_id === $variant->product->category_id,
                    'multi' => $promotion->products->contains('id', $variant->product_id) || $promotion->variants->contains('id', $variant->id),
                    default => false,
                };
            });
            $quantity = (int) $eligible->sum('quantity');
            if ($quantity < 2) {
                continue;
            }
            $gross = $eligible->reduce(fn (string $total, array $line): string => bcadd($total, bcmul((string) $line['variant']->effectivePrice($currency), (string) $line['quantity'], 4), 4), '0.0000');
            $unitPrices = [];
            foreach ($eligible as $line) {
                for ($unit = 0; $unit < $line['quantity']; $unit++) {
                    $unitPrices[] = (string) $line['variant']->effectivePrice($currency);
                }
            }
            $price = $this->mixedTotal($promotion, $unitPrices, $gross);
            if ($price === null || bccomp($price, $gross, 4) >= 0) {
                continue;
            }
            $discount = bcsub($gross, $price, 4);
            $currentDiscount = $eligible->reduce(fn (string $sum, array $line): string => bcadd($sum, $quoted[$line['variant']->id]['discount_total'], 4), '0.0000');
            $currentPriority = $eligible->max(fn (array $line): int => $quoted[$line['variant']->id]['priority']);
            if ($currentPriority === $promotion->priority && bccomp($discount, $currentDiscount, 4) <= 0) {
                continue;
            }
            $candidates[] = compact('promotion', 'eligible', 'discount', 'gross');
        }
        usort($candidates, fn (array $first, array $second): int => ($second['promotion']->priority <=> $first['promotion']->priority)
            ?: bccomp($second['discount'], $first['discount'], 4) ?: ($first['promotion']->id <=> $second['promotion']->id));
        $used = [];
        foreach ($candidates as $candidate) {
            ['promotion' => $promotion, 'eligible' => $eligible, 'discount' => $discount, 'gross' => $gross] = $candidate;
            if ($eligible->contains(fn (array $line): bool => isset($used[$line['variant']->id]))) {
                continue;
            }
            $remaining = $discount;
            $keys = $eligible->keys()->values();
            foreach ($keys as $index => $key) {
                $line = $eligible->get($key);
                $variant = $line['variant'];
                $used[$variant->id] = true;
                $lineGross = bcmul((string) $variant->effectivePrice($currency), (string) $line['quantity'], 4);
                $share = $index === $keys->count() - 1 ? $remaining : bcdiv(bcmul($discount, $lineGross, 8), $gross, 4);
                $remaining = bcsub($remaining, $share, 4);
                $lineTotal = bcsub($lineGross, $share, 4);
                $quoted[$variant->id] = [
                    ...$quoted[$variant->id],
                    'effective_unit_price' => bcdiv($lineTotal, (string) $line['quantity'], 4),
                    'discount_total' => $share,
                    'line_total' => $lineTotal,
                    'promotion_id' => $promotion->id,
                    'priority' => $promotion->priority,
                    'title' => $promotion->title,
                    'badge' => $promotion->badge,
                ];
            }
        }

        return $quoted;
    }

    /** @param list<string> $unitPrices */
    private function mixedTotal(Promotion $promotion, array $unitPrices, string $gross): ?string
    {
        $quantity = count($unitPrices);
        $tiers = collect($promotion->quantity_tiers ?? [])
            ->filter(fn ($price, $size): bool => ctype_digit((string) $size) && (int) $size >= 2 && preg_match('/^\d+(?:\.\d{1,4})?$/', (string) $price) === 1)
            ->mapWithKeys(fn ($price, $size): array => [(int) $size => (string) $price]);
        if ($promotion->overflow_strategy === 'exact') {
            return $tiers->get($quantity);
        }
        if ($promotion->overflow_strategy !== 'repeat') {
            return null;
        }

        usort($unitPrices, fn (string $left, string $right): int => bccomp($right, $left, 4));
        $best = array_fill(0, $quantity + 1, null);
        $best[0] = '0.0000';
        $groupedGross = '0.0000';
        $minimum = $gross;
        for ($count = 1; $count <= $quantity; $count++) {
            $groupedGross = bcadd($groupedGross, $unitPrices[$count - 1], 4);
            foreach ($tiers as $size => $price) {
                if ($size <= $count && $best[$count - $size] !== null) {
                    $candidate = bcadd($best[$count - $size], $price, 4);
                    if ($best[$count] === null || bccomp($candidate, $best[$count], 4) < 0) {
                        $best[$count] = $candidate;
                    }
                }
            }
            if ($best[$count] !== null) {
                $candidate = bcadd($best[$count], bcsub($gross, $groupedGross, 4), 4);
                if (bccomp($candidate, $minimum, 4) < 0) {
                    $minimum = $candidate;
                }
            }
        }

        return $minimum;
    }

    public function manualDiscountAmount(string $type, string $value, string $subtotal): ?string
    {
        if (preg_match('/^\d{1,10}(?:\.\d{1,4})?$/', $value) !== 1) {
            return null;
        }

        $discount = match ($type) {
            'fixed' => $value,
            'percentage' => bccomp($value, '100', 4) <= 0 ? bcdiv(bcmul($subtotal, $value, 8), '100', 4) : null,
            'final_total' => bcsub($subtotal, $value, 4),
            default => null,
        };

        return $discount !== null && bccomp($discount, '0', 4) >= 0 && bccomp($discount, $subtotal, 4) <= 0
            ? $discount : null;
    }

    private function effectiveUnitPrice(string $original, Promotion $promotion): ?string
    {
        $value = (string) $promotion->value;
        if (bccomp($value, '0', 4) < 0) {
            return null;
        }

        return match ($promotion->discount_type) {
            'fixed_price', 'quantity_price' => bccomp($value, $original, 4) <= 0 ? $value : null,
            'fixed_amount' => bccomp($value, $original, 4) <= 0 ? bcsub($original, $value, 4) : null,
            'percentage' => bccomp($value, '100', 4) <= 0
                ? bcsub($original, bcdiv(bcmul($original, $value, 8), '100', 4), 4)
                : null,
            default => null,
        };
    }
}
