<?php

namespace App\Services;

use App\Models\ProductVariant;
use App\Models\Promotion;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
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
            'title' => $best['title'] ?? null,
            'badge' => $best['badge'] ?? null,
            'ends_at' => $best['ends_at'] ?? null,
            'upcoming_minimum_quantity' => $best === null ? ($upcoming['minimum_quantity'] ?? null) : null,
        ];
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
