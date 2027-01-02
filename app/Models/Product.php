<?php

namespace App\Models;

use App\Enums\FulfillmentMode;
use App\Enums\ProductStatus;
use App\Enums\ProductType;
use Database\Factories\ProductFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[Fillable(['category_id', 'brand_id', 'unit_id', 'name', 'slug', 'sku_base', 'type', 'status', 'short_description', 'description', 'cost', 'price', 'price_syp', 'compare_at_price', 'track_inventory', 'fulfillment_mode', 'is_featured', 'published_at', 'seo_title', 'seo_description'])]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::deleting(function (self $product): void {
            foreach ($product->variants()->withTrashed()->lockForUpdate()->get() as $variant) {
                $variant->assertCanDelete();
            }
        });
        static::updating(function (self $product): void {
            if ($product->isDirty('track_inventory') && ! $product->track_inventory) {
                foreach ($product->variants()->withTrashed()->lockForUpdate()->get() as $variant) {
                    $variant->assertCanDisableInventoryTracking();
                }
            }
            if ($product->isDirty('fulfillment_mode')) {
                $product->assertCanChangeFulfillmentMode($product->fulfillment_mode ?? FulfillmentMode::StockOwned);
            }
        });
    }

    public function assertCanChangeFulfillmentMode(FulfillmentMode $newMode): void
    {
        $currentMode = $this->getOriginal('fulfillment_mode');
        $currentMode = match (true) {
            $currentMode instanceof FulfillmentMode => $currentMode,
            $currentMode === null => FulfillmentMode::StockOwned,
            default => FulfillmentMode::from((string) $currentMode),
        };

        if ($currentMode === $newMode) {
            return;
        }

        $variantIds = $this->variants()->pluck('id');

        if ($currentMode === FulfillmentMode::StockOwned && $newMode === FulfillmentMode::SupplierSourced) {
            $hasOwnedStock = InventoryLevel::query()->whereIn('product_variant_id', $variantIds)
                ->where(fn (Builder $query): Builder => $query->where('quantity', '>', 0)->orWhere('reserved_quantity', '>', 0))
                ->exists();

            if ($hasOwnedStock) {
                throw new DomainException('لا يمكن تحويل المنتج إلى توريد من المورد مع وجود مخزون مملوك أو محجوز.');
            }
        }

        if ($currentMode === FulfillmentMode::SupplierSourced && $newMode === FulfillmentMode::StockOwned) {
            $hasOpenSupplierReservation = SupplierQuantityReservation::query()->whereIn('product_variant_id', $variantIds)->where('status', 'reserved')->exists();
            $hasSupplierProcurement = SupplierProcurement::query()->whereIn('product_variant_id', $variantIds)->exists();

            if ($hasOpenSupplierReservation || $hasSupplierProcurement) {
                throw new DomainException('لا يمكن تغيير نمط التلبية مع وجود حجوزات أو مشتريات مورد مرتبطة بطلبات.');
            }
        }
    }

    protected function casts(): array
    {
        return [
            'type' => ProductType::class,
            'status' => ProductStatus::class,
            'cost' => 'decimal:4',
            'price' => 'decimal:4',
            'price_syp' => 'decimal:4',
            'compare_at_price' => 'decimal:4',
            'track_inventory' => 'boolean',
            'fulfillment_mode' => FulfillmentMode::class,
            'is_featured' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query
            ->whereNull('products.deleted_at')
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
                ->with(['inventoryLevels', 'supplierAvailability']),
        ]);
    }

    public function storefrontPrice(string $currency = 'USD'): string
    {
        $activeVariants = $this->storefrontVariants();

        return $activeVariants
            ->map(fn (ProductVariant $variant): string => $currency === 'SYP'
                ? ($variant->price_syp ?? $this->price_syp ?? '0.0000')
                : ($variant->price ?? $this->price))
            ->filter(fn (string $price): bool => bccomp($price, '0', 4) > 0)
            ->sort(fn (string $left, string $right): int => bccomp($left, $right, 4))
            ->first() ?? ($activeVariants->isEmpty() ? ($currency === 'SYP' ? ($this->price_syp ?? '0.0000') : $this->price) : '0.0000');
    }

    public function hasAvailableStock(): bool
    {
        return $this->storefrontVariants()->contains(function (ProductVariant $variant): bool {
            if (! $variant->is_active) {
                return false;
            }

            if ($this->fulfillment_mode === FulfillmentMode::SupplierSourced) {
                return bccomp($variant->availableQuantity(), '0', 4) > 0;
            }

            if (! $this->track_inventory || ! $variant->track_inventory) {
                return true;
            }

            $availableQuantity = $variant->inventoryLevels->reduce(
                fn (string $available, InventoryLevel $level): string => bcadd($available, $level->availableQuantity(), 4),
                '0.0000',
            );

            return bccomp($availableQuantity, '0.0000', 4) > 0;
        });
    }

    /** @return Collection<int, ProductVariant> */
    public function storefrontVariants(): Collection
    {
        $active = $this->variants->filter(fn (ProductVariant $variant): bool => $variant->is_active);

        return $active->contains(fn (ProductVariant $variant): bool => $variant->option_signature !== 'default')
            ? $active->filter(fn (ProductVariant $variant): bool => $variant->option_signature !== 'default')
            : $active;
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

    public function freeShippingMethods(): BelongsToMany
    {
        return $this->belongsToMany(ShippingMethod::class, 'product_free_shipping_methods');
    }
}
