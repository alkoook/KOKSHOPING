<?php

namespace App\Livewire\Admin\Products;

use App\Enums\ProductStatus;
use App\Models\Category;
use App\Models\InventoryLevel;
use App\Models\Product;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public string $categoryId = '';

    public string $sort = 'newest';

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'status', 'categoryId', 'sort'], true)) {
            $this->resetPage();
        }
    }

    public function delete(int $productId): void
    {
        abort_unless(auth()->user()->can('products.delete'), 403);
        $product = Product::query()->withCount(['variants as referenced_variants_count' => fn ($query) => $query->whereHas('stockMovements')])->findOrFail($productId);

        if ($product->referenced_variants_count > 0) {
            $this->addError('delete', 'لا يمكن حذف منتج له حركة مخزون. قم بأرشفته بدلًا من ذلك.');

            return;
        }

        try {
            DB::transaction(fn () => $product->delete(), attempts: 3);
        } catch (DomainException $exception) {
            $this->addError('delete', $exception->getMessage());

            return;
        }
        session()->flash('success', 'تم حذف المنتج.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف المنتج.');
    }

    public function render(): View
    {
        $sorts = [
            'newest' => ['created_at', 'desc'],
            'name' => ['name', 'asc'],
            'price_high' => ['price', 'desc'],
            'price_low' => ['price', 'asc'],
        ];
        [$sortColumn, $sortDirection] = $sorts[$this->sort] ?? $sorts['newest'];

        $products = Product::query()
            ->with(['category:id,name', 'brand:id,name'])
            ->withCount('variants')
            ->select('products.*')
            ->selectSub(
                InventoryLevel::query()
                    ->join('product_variants', 'product_variants.id', '=', 'inventory_levels.product_variant_id')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->selectRaw('COALESCE(SUM(inventory_levels.quantity), 0)'),
                'stock_total',
            )
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('sku_base', 'like', '%'.$this->search.'%')->orWhereHas('variants', fn ($query) => $query->where('sku', 'like', '%'.$this->search.'%')->orWhere('barcode', 'like', '%'.$this->search.'%'))))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->when($this->categoryId !== '', fn ($query) => $query->where('category_id', $this->categoryId))
            ->orderBy($sortColumn, $sortDirection)->orderBy('id')->paginate(20);
        $categories = Category::query()->orderBy('name')->limit(500)->get(['id', 'name']);

        return view('livewire.admin.products.index', ['products' => $products, 'categories' => $categories, 'statuses' => ProductStatus::cases()])
            ->layout('layouts.app', ['title' => 'المنتجات']);
    }
}
