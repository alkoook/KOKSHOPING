<?php

namespace App\Models;

use App\Enums\FulfillmentMode;
use Database\Factories\ProductVariantFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

#[Fillable(['product_id', 'name', 'sku', 'barcode', 'option_signature', 'cost', 'price', 'price_syp', 'weight', 'track_inventory', 'is_active'])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        static::deleting(fn (self $variant) => $variant->assertCanDelete());
        static::updating(function (self $variant): void {
            if ($variant->isDirty('track_inventory') && ! $variant->track_inventory) {
                $variant->assertCanDisableInventoryTracking();
            }
        });
    }

    public function assertCanDisableInventoryTracking(): void
    {
        $levels = $this->inventoryLevels()->lockForUpdate()->get();
        if ($levels->contains(fn (InventoryLevel $level): bool => bccomp((string) $level->reserved_quantity, '0', 4) !== 0)
            || $this->supplierReservations()->where('status', 'reserved')->exists()) {
            throw new DomainException('لا يمكن تعطيل تتبع المخزون مع وجود حجوزات قائمة.');
        }
    }

    public function assertCanDelete(): void
    {
        if ($this->inventoryLevels()->where(fn (Builder $query) => $query->where('quantity', '!=', 0)->orWhere('reserved_quantity', '!=', 0))->exists()
            || $this->stockMovements()->exists() || $this->supplierReservations()->exists()) {
            throw new DomainException('لا يمكن حذف صنف له مخزون أو حجوزات أو حركات سابقة؛ أوقفه بدلاً من حذفه.');
        }
        foreach (['order_items', 'sales_invoice_items', 'purchase_invoice_items', 'supplier_procurements', 'bundle_items'] as $table) {
            if (DB::table($table)->where('product_variant_id', $this->id)->exists()) {
                throw new DomainException('لا يمكن حذف صنف مرتبط بمستندات؛ أوقفه مع الاحتفاظ بمراجعه.');
            }
        }
    }

    protected function casts(): array
    {
        return ['cost' => 'decimal:4', 'price' => 'decimal:4', 'price_syp' => 'decimal:4', 'weight' => 'decimal:4', 'track_inventory' => 'boolean', 'is_active' => 'boolean'];
    }

    public function scopeSellable(Builder $query): Builder
    {
        return $query->where(fn (Builder $builder): Builder => $builder
            ->where('option_signature', '!=', 'default')
            ->orWhereDoesntHave('product.variants', fn (Builder $variants): Builder => $variants
                ->where('is_active', true)->where('option_signature', '!=', 'default')));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function options(): BelongsToMany
    {
        return $this->belongsToMany(AttributeOption::class);
    }

    public function inventoryLevels(): HasMany
    {
        return $this->hasMany(InventoryLevel::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }

    public function supplierAvailability(): HasOne
    {
        return $this->hasOne(SupplierAvailability::class);
    }

    public function supplierReservations(): HasMany
    {
        return $this->hasMany(SupplierQuantityReservation::class);
    }

    public function effectivePrice(string $currency = 'USD'): string
    {
        $variantPrice = $currency === 'SYP' ? $this->price_syp : $this->price;
        $productPrice = $currency === 'SYP' ? $this->product->price_syp : $this->product->price;

        return $variantPrice !== null && bccomp((string) $variantPrice, '0', 4) > 0
            ? (string) $variantPrice
            : (string) ($productPrice ?? '0.0000');
    }

    public function effectiveCost(): string
    {
        return $this->cost ?? $this->product->cost;
    }

    public function availableQuantity(): string
    {
        if ($this->product?->fulfillment_mode === FulfillmentMode::SupplierSourced) {
            $availability = $this->relationLoaded('supplierAvailability')
                ? $this->supplierAvailability
                : $this->supplierAvailability()->first();

            return $availability?->effectiveStatus() === 'available'
                ? $availability->remainingQuantity()
                : '0.0000';
        }

        if (! $this->track_inventory || ! $this->product->track_inventory) {
            return '999999.0000';
        }

        return $this->inventoryLevels->reduce(
            fn (string $available, InventoryLevel $level): string => bcadd($available, $level->availableQuantity(), 4),
            '0.0000',
        );
    }

    public function storefrontAvailabilityLabel(): string
    {
        if ($this->product?->fulfillment_mode === FulfillmentMode::SupplierSourced) {
            $availability = $this->relationLoaded('supplierAvailability')
                ? $this->supplierAvailability
                : $this->supplierAvailability()->first();

            return match ($availability?->effectiveStatus() ?? 'unverified') {
                'available' => 'متوفر بعد تأكيد المورد',
                'unavailable' => 'غير متاح من المورد حالياً',
                'expired' => 'انتهت صلاحية التحقق من المورد',
                'exhausted' => 'نفدت الكمية المؤكدة من المورد',
                default => 'بانتظار تأكيد توفر المورد',
            };
        }

        return bccomp($this->availableQuantity(), '0', 4) > 0 ? 'متوفر للطلب' : 'نفد المخزون';
    }
}
