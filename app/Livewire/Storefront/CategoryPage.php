<?php

namespace App\Livewire\Storefront;

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Tag;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class CategoryPage extends Component
{
    use WithPagination;

    public Category $category;

    #[Url]
    public string $sort = 'newest';

    #[Url]
    public string $minPrice = '';

    #[Url]
    public string $maxPrice = '';

    #[Url]
    public bool $inStock = false;

    /** @var list<int|string> */
    #[Url]
    public array $brands = [];

    /** @var list<int|string> */
    #[Url]
    public array $tags = [];

    /** @var list<int|string> */
    #[Url]
    public array $options = [];

    public function mount(Category $category): void
    {
        abort_unless($category->is_active, 404);
        $this->category = $category;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['sort', 'minPrice', 'maxPrice', 'inStock', 'brands', 'tags', 'options'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->reset(['minPrice', 'maxPrice', 'inStock', 'brands', 'tags', 'options']);
        $this->resetPage();
    }

    public function render(StorefrontSettings $settings): View
    {
        $validated = validator([
            'sort' => $this->sort,
            'minPrice' => $this->minPrice,
            'maxPrice' => $this->maxPrice,
            'brands' => $this->brands,
            'tags' => $this->tags,
            'options' => $this->options,
        ], [
            'sort' => ['required', Rule::in(['newest', 'price_asc', 'price_desc', 'name'])],
            'minPrice' => ['nullable', 'numeric', 'min:0'],
            'maxPrice' => ['nullable', 'numeric', 'min:0'],
            'brands' => ['array'],
            'brands.*' => ['integer'],
            'tags' => ['array'],
            'tags.*' => ['integer'],
            'options' => ['array'],
            'options.*' => ['integer'],
        ])->validate();
        $categoryIds = $this->category->children()->publiclyVisible()->pluck('id')->prepend($this->category->id);
        $productsQuery = Product::query()->published()->withStorefrontCardData()->whereIn('category_id', $categoryIds)
            ->when($validated['minPrice'] !== '', fn (Builder $query): Builder => $query->where('price', '>=', $validated['minPrice']))
            ->when($validated['maxPrice'] !== '', fn (Builder $query): Builder => $query->where('price', '<=', $validated['maxPrice']))
            ->when($validated['brands'] !== [], fn (Builder $query): Builder => $query->whereIn('brand_id', $validated['brands']))
            ->when($validated['tags'] !== [], fn (Builder $query): Builder => $query->whereHas('tags', fn (Builder $tagQuery): Builder => $tagQuery->whereIn('tags.id', $validated['tags'])))
            ->when($validated['options'] !== [], fn (Builder $query): Builder => $query->whereHas('variants.options', fn (Builder $optionQuery): Builder => $optionQuery->whereIn('attribute_options.id', $validated['options'])))
            ->when($this->inStock, fn (Builder $query): Builder => $query->where(function (Builder $stockQuery): void {
                $stockQuery->where('track_inventory', false)->orWhereHas('variants', fn (Builder $variantQuery): Builder => $variantQuery
                    ->where('is_active', true)
                    ->where(fn (Builder $trackingQuery): Builder => $trackingQuery->where('track_inventory', false)->orWhereHas('inventoryLevels', fn (Builder $levelQuery): Builder => $levelQuery->whereColumn('quantity', '>', 'reserved_quantity'))));
            }));

        match ($validated['sort']) {
            'price_asc' => $productsQuery->orderBy('price')->orderBy('id'),
            'price_desc' => $productsQuery->orderByDesc('price')->orderByDesc('id'),
            'name' => $productsQuery->orderBy('name')->orderBy('id'),
            default => $productsQuery->latest('published_at')->latest('id'),
        };

        $brands = Brand::query()->where('is_active', true)
            ->whereHas('products', fn (Builder $query): Builder => $query->published()->whereIn('category_id', $categoryIds))
            ->orderBy('name')->limit(100)->get(['id', 'name']);
        $tags = Tag::query()->where('is_active', true)
            ->whereHas('products', fn (Builder $query): Builder => $query->published()->whereIn('category_id', $categoryIds))
            ->orderBy('name')->limit(100)->get(['id', 'name']);
        $attributes = Attribute::query()->whereHas('categories', fn (Builder $query): Builder => $query->whereIn('categories.id', $categoryIds)->where('category_attribute.is_filterable', true))
            ->with(['options' => fn (HasMany $query): HasMany => $query->where('is_active', true)->whereHas('variants.product', fn (Builder $productQuery): Builder => $productQuery->published()->whereIn('category_id', $categoryIds))])
            ->where('is_filterable', true)->orderBy('name')->get();

        return view('livewire.storefront.category-page', [
            'products' => $productsQuery->paginate(12),
            'subcategories' => $this->category->children()->storefrontVisible()->get(),
            'filterBrands' => $brands,
            'filterTags' => $tags,
            'filterAttributes' => $attributes->filter(fn (Attribute $attribute): bool => $attribute->options->isNotEmpty()),
            'activeFilterCount' => count($this->brands) + count($this->tags) + count($this->options) + (int) $this->inStock + (int) ($this->minPrice !== '') + (int) ($this->maxPrice !== ''),
            'currency' => $settings->get('currency.default', 'USD'),
        ])->layout('layouts.store', [
            'title' => $this->category->name,
            'metaDescription' => $this->category->description,
        ]);
    }
}
