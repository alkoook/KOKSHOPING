<?php

namespace App\Models;

use App\Enums\ProductStatus;
use App\Enums\ProductType;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['category_id', 'brand_id', 'unit_id', 'name', 'slug', 'sku_base', 'type', 'status', 'short_description', 'description', 'cost', 'price', 'compare_at_price', 'track_inventory', 'is_featured', 'published_at', 'seo_title', 'seo_description'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'status' => ProductStatus::class,
            'cost' => 'decimal:4',
            'price' => 'decimal:4',
            'compare_at_price' => 'decimal:4',
            'track_inventory' => 'boolean',
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->whereHas('category', fn (Builder $categoryQuery): Builder => $categoryQuery->where('is_active', true))
            ->where(function (Builder $statusQuery): void {
                $statusQuery
                    ->where(function (Builder $activeQuery): void {
                        $activeQuery->where('status', ProductStatus::Active)
                            ->where(fn (Builder $publishQuery): Builder => $publishQuery->whereNull('published_at')->orWhere('published_at', '<=', now()));
                    })
                    ->orWhere(function (Builder $scheduledQuery): void {
                        $scheduledQuery->where('status', ProductStatus::Scheduled)->where('published_at', '<=', now());
                    });
            });
    }

    public function scopeWithStorefrontCardData(Builder $query): Builder
    {
        return $query->with([
            'category:id,name,slug',
            'brand:id,name,slug',
            'images',
            'variants' => fn (HasMany $variants): HasMany => $variants
                ->where('is_active', true)
                ->with('inventoryLevels'),
        ]);
    }

    public function storefrontPrice(): string
    {
        return $this->variants
            ->filter(fn (ProductVariant $variant): bool => $variant->is_active)
            ->map(fn (ProductVariant $variant): string => $variant->effectivePrice())
            ->sort(fn (string $left, string $right): int => bccomp($left, $right, 4))
            ->first() ?? $this->price;
    }

    public function hasAvailableStock(): bool
    {
        return $this->variants->contains(
            fn (ProductVariant $variant): bool => $variant->is_active && bccomp($variant->availableQuantity(), '0', 4) > 0,
        );
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class)->orderByDesc('is_primary')->orderBy('sort_order');
    }

    public function attributeValues(): HasMany
    {
        return $this->hasMany(ProductAttributeValue::class);
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class);
    }
}
