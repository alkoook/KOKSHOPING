<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Promotion extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'title', 'description', 'badge', 'image_path', 'scope', 'product_id', 'product_variant_id', 'category_id',
        'discount_type', 'value', 'currency_code', 'minimum_quantity', 'usage_limit', 'usage_count', 'priority',
        'is_active', 'show_on_home', 'starts_at', 'ends_at', 'created_by', 'quantity_tiers', 'overflow_strategy',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'decimal:4', 'minimum_quantity' => 'integer', 'usage_limit' => 'integer',
            'usage_count' => 'integer', 'priority' => 'integer', 'is_active' => 'boolean',
            'show_on_home' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
            'quantity_tiers' => 'array',
        ];
    }

    public function scopeAvailable(Builder $query, string $at): Builder
    {
        return $query->where('is_active', true)
            ->where(fn (Builder $builder): Builder => $builder->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn (Builder $builder): Builder => $builder->whereNull('ends_at')->orWhere('ends_at', '>=', $at))
            ->where(fn (Builder $builder): Builder => $builder->whereNull('usage_limit')->orWhereColumn('usage_count', '<', 'usage_limit'));
    }

    public function scopePubliclyBrowsable(Builder $query): Builder
    {
        return $query->where(function (Builder $builder): void {
            $builder->where(fn (Builder $target): Builder => $target->where('scope', 'product')
                ->whereHas('product', fn (Builder $product): Builder => $product->published()))
                ->orWhere(fn (Builder $target): Builder => $target->where('scope', 'variant')
                    ->whereHas('variant', fn (Builder $variant): Builder => $variant->where('is_active', true)
                        ->whereHas('product', fn (Builder $product): Builder => $product->published())))
                ->orWhere(fn (Builder $target): Builder => $target->where('scope', 'category')
                    ->whereHas('category', fn (Builder $category): Builder => $category->publiclyVisible()))
                ->orWhere(fn (Builder $target): Builder => $target->where('scope', 'multi')
                    ->where(fn (Builder $multi): Builder => $multi
                        ->whereHas('products', fn (Builder $product): Builder => $product->published())
                        ->orWhereHas('variants', fn (Builder $variant): Builder => $variant->where('is_active', true)
                            ->whereHas('product', fn (Builder $product): Builder => $product->published()))));
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'promotion_products');
    }

    public function variants(): BelongsToMany
    {
        return $this->belongsToMany(ProductVariant::class, 'promotion_variants');
    }
}
