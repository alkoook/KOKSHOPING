<?php

namespace App\Models;

use Database\Factories\CategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['parent_id', 'name', 'slug', 'description', 'image_path', 'is_active', 'sort_order'])]
class Category extends Model
{
    /** @use HasFactory<CategoryFactory> */
    use HasFactory, SoftDeletes;

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * Restrict to active categories that actually offer at least one published
     * product, either directly or anywhere in their descendant tree. Empty
     * categories are hidden from the public storefront without being deleted.
     */
    public function scopeStorefrontVisible(Builder $query): Builder
    {
        return $query->whereIn('id', static::storefrontVisibleIds());
    }

    /** @return list<int> */
    private static function storefrontVisibleIds(): array
    {
        $seeded = Product::query()->published()->whereNotNull('category_id')
            ->pluck('category_id')->map(fn ($id): int => (int) $id)->unique()->all();

        if ($seeded === []) {
            return [];
        }

        $nonEmpty = array_fill_keys($seeded, true);
        $categories = static::query()->where('is_active', true)->get(['id', 'parent_id']);

        do {
            $changed = false;
            foreach ($categories as $category) {
                if (isset($nonEmpty[$category->id]) && $category->parent_id !== null && ! isset($nonEmpty[$category->parent_id])) {
                    $nonEmpty[$category->parent_id] = true;
                    $changed = true;
                }
            }
        } while ($changed);

        return array_map('intval', array_keys($nonEmpty));
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('sort_order')->orderBy('name');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function attributes(): BelongsToMany
    {
        return $this->belongsToMany(Attribute::class, 'category_attribute')
            ->withPivot(['is_required', 'is_filterable', 'is_variant_axis', 'sort_order'])
            ->orderByPivot('sort_order');
    }
}
