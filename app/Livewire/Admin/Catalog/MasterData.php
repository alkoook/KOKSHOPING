<?php

namespace App\Livewire\Admin\Catalog;

use App\Enums\AttributeType;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Tag;
use App\Models\Unit;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class MasterData extends Component
{
    use WithPagination;

    public string $brandName = '';

    public string $brandDescription = '';

    public string $unitName = '';

    public string $unitSymbol = '';

    public int $unitDecimalPlaces = 0;

    public string $tagName = '';

    public string $attributeName = '';

    public string $attributeCode = '';

    public string $attributeType = 'text';

    public bool $attributeFilterable = false;

    public bool $attributeVariantAxis = false;

    public ?int $optionAttributeId = null;

    public string $optionLabel = '';

    public string $optionCode = '';

    public ?int $selectedCategoryId = null;

    /** @var list<int|string> */
    public array $categoryAttributeIds = [];

    public function createBrand(): void
    {
        abort_unless(auth()->user()->can('brands.manage'), 403);
        $validated = $this->validate([
            'brandName' => ['required', 'string', 'max:255'],
            'brandDescription' => ['nullable', 'string', 'max:2000'],
        ]);
        $slug = Str::slug($validated['brandName']);
        $slug = $slug !== '' ? $slug : 'brand-'.Str::lower(Str::random(8));

        Brand::query()->create([
            'name' => $validated['brandName'],
            'slug' => $this->uniqueBrandSlug($slug),
            'description' => $validated['brandDescription'] ?: null,
            'is_active' => true,
        ]);
        $this->reset(['brandName', 'brandDescription']);
        session()->flash('success', 'تم إنشاء العلامة التجارية.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء العلامة التجارية.');
    }

    public function toggleBrand(int $brandId): void
    {
        abort_unless(auth()->user()->can('brands.manage'), 403);
        $brand = Brand::query()->findOrFail($brandId);
        $brand->update(['is_active' => ! $brand->is_active]);
    }

    public function createUnit(): void
    {
        abort_unless(auth()->user()->can('brands.manage'), 403);
        $validated = $this->validate([
            'unitName' => ['required', 'string', 'max:255'],
            'unitSymbol' => ['required', 'string', 'max:20', 'unique:units,symbol'],
            'unitDecimalPlaces' => ['required', 'integer', 'min:0', 'max:4'],
        ]);
        Unit::query()->create(['name' => $validated['unitName'], 'symbol' => $validated['unitSymbol'], 'decimal_places' => $validated['unitDecimalPlaces'], 'is_active' => true]);
        $this->reset(['unitName', 'unitSymbol', 'unitDecimalPlaces']);
        session()->flash('success', 'تم إنشاء وحدة القياس.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء وحدة القياس.');
    }

    public function createTag(): void
    {
        abort_unless(auth()->user()->can('brands.manage'), 403);
        $validated = $this->validate(['tagName' => ['required', 'string', 'max:100']]);
        $base = Str::slug($validated['tagName']) ?: 'tag-'.Str::lower(Str::random(8));
        $slug = $base;
        $suffix = 2;

        while (Tag::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        Tag::query()->create(['name' => $validated['tagName'], 'slug' => $slug, 'is_active' => true]);
        $this->reset('tagName');
        session()->flash('success', 'تم إنشاء الوسم.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء الوسم.');
    }

    public function createAttribute(): void
    {
        abort_unless(auth()->user()->can('attributes.manage'), 403);
        $this->attributeCode = $this->attributeCode !== '' ? Str::snake($this->attributeCode) : Str::snake($this->attributeName);
        $validated = $this->validate([
            'attributeName' => ['required', 'string', 'max:255'],
            'attributeCode' => ['required', 'string', 'max:255', 'unique:attributes,code'],
            'attributeType' => ['required', Rule::enum(AttributeType::class)],
            'attributeFilterable' => ['boolean'],
            'attributeVariantAxis' => ['boolean'],
        ]);
        Attribute::query()->create([
            'name' => $validated['attributeName'], 'code' => $validated['attributeCode'], 'type' => $validated['attributeType'],
            'is_filterable' => $validated['attributeFilterable'], 'is_variant_axis' => $validated['attributeVariantAxis'],
        ]);
        $this->reset(['attributeName', 'attributeCode', 'attributeFilterable', 'attributeVariantAxis']);
        $this->attributeType = AttributeType::Text->value;
        session()->flash('success', 'تم إنشاء الخاصية.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم إنشاء الخاصية.');
    }

    public function createOption(): void
    {
        abort_unless(auth()->user()->can('attributes.manage'), 403);
        $this->optionCode = $this->optionCode !== '' ? Str::slug($this->optionCode) : Str::slug($this->optionLabel);
        $validated = $this->validate([
            'optionAttributeId' => ['required', 'exists:attributes,id'],
            'optionLabel' => ['required', 'string', 'max:255'],
            'optionCode' => ['required', 'string', 'max:255', Rule::unique('attribute_options', 'code')->where('attribute_id', $this->optionAttributeId)],
        ]);
        AttributeOption::query()->create([
            'attribute_id' => $validated['optionAttributeId'], 'label' => $validated['optionLabel'], 'code' => $validated['optionCode'],
            'sort_order' => AttributeOption::query()->where('attribute_id', $validated['optionAttributeId'])->max('sort_order') + 1,
        ]);
        $this->reset(['optionLabel', 'optionCode']);
        session()->flash('success', 'تمت إضافة خيار الخاصية.');
        $this->dispatch('kok-toast', type: 'success', message: 'تمت إضافة خيار الخاصية.');
    }

    public function updatedSelectedCategoryId(?int $categoryId): void
    {
        $this->categoryAttributeIds = $categoryId
            ? Category::query()->findOrFail($categoryId)->attributes()->pluck('attributes.id')->all()
            : [];
    }

    public function saveCategoryAttributes(): void
    {
        abort_unless(auth()->user()->can('attributes.manage'), 403);
        $validated = $this->validate([
            'selectedCategoryId' => ['required', 'exists:categories,id'],
            'categoryAttributeIds' => ['array'],
            'categoryAttributeIds.*' => ['integer', 'distinct', 'exists:attributes,id'],
        ]);
        $attributes = Attribute::query()->whereIn('id', $validated['categoryAttributeIds'])->get()->keyBy('id');
        $sync = collect($validated['categoryAttributeIds'])->values()->mapWithKeys(function ($id, int $index) use ($attributes): array {
            $attribute = $attributes->get((int) $id);

            return [(int) $id => [
                'sort_order' => $index,
                'is_required' => $attribute->is_required_by_default,
                'is_filterable' => $attribute->is_filterable,
                'is_variant_axis' => $attribute->is_variant_axis,
            ]];
        })->all();
        Category::query()->findOrFail($validated['selectedCategoryId'])->attributes()->sync($sync);
        session()->flash('success', 'تم تحديث خصائص التصنيف.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث خصائص التصنيف.');
    }

    public function render(): View
    {
        return view('livewire.admin.catalog.master-data', [
            'brands' => Brand::query()->withCount('products')->orderBy('name')->paginate(12, pageName: 'brandsPage'),
            'units' => Unit::query()->withCount('products')->orderBy('name')->paginate(12, pageName: 'unitsPage'),
            'tags' => Tag::query()->withCount('products')->orderBy('name')->paginate(12, pageName: 'tagsPage'),
            'catalogAttributes' => Attribute::query()->with(['options:id,attribute_id,label,code'])->withCount('categories')->orderBy('name')->paginate(12, pageName: 'attributesPage'),
            'attributeChoices' => Attribute::query()->orderBy('name')->get(['id', 'name', 'type']),
            'categories' => Category::query()->orderBy('name')->limit(500)->get(['id', 'name']),
            'types' => AttributeType::cases(),
        ])->layout('layouts.app', ['title' => 'بيانات الكتالوج']);
    }

    private function uniqueBrandSlug(string $base): string
    {
        $slug = $base;
        $suffix = 2;

        while (Brand::query()->withTrashed()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        return $slug;
    }
}
