<?php

namespace App\Livewire\Storefront;

use App\Models\Product;
use App\Services\StorefrontSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Search extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $query = '';

    public function updatedQuery(): void
    {
        $this->resetPage();
    }

    public function render(StorefrontSettings $settings): View
    {
        $term = Str::limit(Str::squish($this->query), 100, '');
        $products = Product::query()->published()->withStorefrontCardData()
            ->when(Str::length($term) >= 2, function (Builder $query) use ($term): void {
                $search = '%'.$term.'%';
                $query->where(function (Builder $searchQuery) use ($search): void {
                    $searchQuery->where('name', 'like', $search)
                        ->orWhere('sku_base', 'like', $search)
                        ->orWhereHas('brand', fn (Builder $brandQuery): Builder => $brandQuery->where('name', 'like', $search))
                        ->orWhereHas('category', fn (Builder $categoryQuery): Builder => $categoryQuery->where('name', 'like', $search))
                        ->orWhereHas('tags', fn (Builder $tagQuery): Builder => $tagQuery->where('name', 'like', $search))
                        ->orWhereHas('variants', fn (Builder $variantQuery): Builder => $variantQuery->where('sku', 'like', $search)->orWhere('barcode', 'like', $search))
                        ->orWhereHas('attributeValues', fn (Builder $attributeQuery): Builder => $attributeQuery->where('value_string', 'like', $search));
                });
            })
            ->when(Str::length($term) < 2, fn (Builder $query): Builder => $query->whereRaw('1 = 0'))
            ->orderBy('name')->orderBy('id')->paginate(16);

        return view('livewire.storefront.search', ['products' => $products, 'term' => $term, 'currency' => $settings->get('currency.default', 'USD')])
            ->layout('layouts.store', ['title' => $term === '' ? 'البحث' : 'نتائج البحث عن '.$term]);
    }
}
