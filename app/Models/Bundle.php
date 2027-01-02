<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'description', 'image_path', 'price_usd', 'price_syp', 'is_active', 'show_on_home', 'usage_limit', 'usage_count', 'starts_at', 'ends_at', 'created_by'])]
class Bundle extends Model
{
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return [
            'price_usd' => 'decimal:4', 'price_syp' => 'decimal:4',
            'is_active' => 'boolean', 'show_on_home' => 'boolean',
            'usage_limit' => 'integer', 'usage_count' => 'integer',
            'starts_at' => 'datetime', 'ends_at' => 'datetime',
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
        return $query->has('items')->whereDoesntHave('items', fn (Builder $items): Builder => $items
            ->whereDoesntHave('variant', fn (Builder $variant): Builder => $variant->where('is_active', true)
                ->whereHas('product', fn (Builder $product): Builder => $product->published()->whereNull('products.deleted_at'))));
    }

    public function price(string $currency): string
    {
        return strtoupper($currency) === 'SYP' ? $this->price_syp : $this->price_usd;
    }

    public function items(): HasMany
    {
        return $this->hasMany(BundleItem::class)->orderBy('sort_order')->orderBy('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
