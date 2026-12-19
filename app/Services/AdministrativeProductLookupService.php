<?php

namespace App\Services;

use App\Models\ProductVariant;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class AdministrativeProductLookupService
{
    /** @return Collection<int, ProductVariant> */
    public function search(string $term, int $limit = 20): Collection
    {
        $term = trim($term);

        return ProductVariant::query()
            ->with(['product:id,name,price,price_syp,cost', 'options.attribute'])
            ->where('is_active', true)
            ->when($term !== '', function (Builder $query) use ($term): void {
                $like = '%'.$term.'%';
                $query->where(function (Builder $matches) use ($like): void {
                    $matches->where('sku', 'like', $like)
                        ->orWhere('barcode', 'like', $like)
                        ->orWhereHas('product', fn (Builder $product): Builder => $product->where('name', 'like', $like))
                        ->orWhereHas('options', fn (Builder $options): Builder => $options
                            ->where('attribute_options.label', 'like', $like)
                            ->orWhereHas('attribute', fn (Builder $attribute): Builder => $attribute->where('name', 'like', $like)))
                        ->orWhereHas('product.attributeValues', fn (Builder $values): Builder => $values
                            ->where('value_string', 'like', $like)
                            ->orWhereHas('attribute', fn (Builder $attribute): Builder => $attribute->where('name', 'like', $like))
                            ->orWhereHas('option', fn (Builder $option): Builder => $option->where('label', 'like', $like)));
                });
            })
            ->orderBy('id')
            ->limit(max(1, min($limit, 100)))
            ->get();
    }

    public function findByScannedCode(string $code): ProductVariant
    {
        $code = trim($code);

        if ($code === '' || mb_strlen($code) > 255) {
            throw new DomainException('Enter a valid barcode or SKU.');
        }

        $variant = ProductVariant::query()
            ->with(['product:id,name,price,price_syp,cost', 'options.attribute'])
            ->where('is_active', true)
            ->where('barcode', $code)
            ->first();

        $variant ??= ProductVariant::query()
            ->with(['product:id,name,price,price_syp,cost', 'options.attribute'])
            ->where('is_active', true)
            ->where('sku', $code)
            ->first();

        if ($variant === null) {
            throw new DomainException('No active product variant matches this barcode or SKU.');
        }

        return $variant;
    }

    public function findExactCode(string $code): ?ProductVariant
    {
        $code = trim($code);

        if ($code === '' || mb_strlen($code) > 255) {
            return null;
        }

        return ProductVariant::query()
            ->with(['product', 'options.attribute'])
            ->where('is_active', true)
            ->where(fn (Builder $query): Builder => $query->where('barcode', $code)->orWhere('sku', $code))
            ->orderByRaw('CASE WHEN barcode = ? THEN 0 ELSE 1 END', [$code])
            ->first();
    }
}
