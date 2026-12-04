<?php

namespace App\Livewire\Admin\Categories;

use App\Models\Category;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public ?int $editingId = null;

    public string $name = '';

    public string $slug = '';

    public ?int $parentId = null;

    public string $description = '';

    public bool $isActive = true;

    public int $sortOrder = 0;

    public bool $showForm = false;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function create(): void
    {
        abort_unless(auth()->user()->can('categories.manage'), 403);
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $categoryId): void
    {
        abort_unless(auth()->user()->can('categories.manage'), 403);
        $category = Category::query()->findOrFail($categoryId);
        $this->editingId = $category->id;
        $this->name = $category->name;
        $this->slug = $category->slug;
        $this->parentId = $category->parent_id;
        $this->description = $category->description ?? '';
        $this->isActive = $category->is_active;
        $this->sortOrder = $category->sort_order;
        $this->showForm = true;
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can('categories.manage'), 403);
        $this->slug = $this->slug !== '' ? Str::slug($this->slug) : Str::slug($this->name);
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', Rule::unique('categories', 'slug')->ignore($this->editingId)],
            'parentId' => ['nullable', 'integer', Rule::exists('categories', 'id')->whereNull('deleted_at'), Rule::notIn(array_filter([$this->editingId]))],
            'description' => ['nullable', 'string', 'max:5000'],
            'isActive' => ['boolean'],
            'sortOrder' => ['integer', 'min:0', 'max:4294967295'],
        ]);

        Category::query()->updateOrCreate(
            ['id' => $this->editingId],
            ['name' => $validated['name'], 'slug' => $validated['slug'], 'parent_id' => $validated['parentId'], 'description' => $validated['description'] ?: null, 'is_active' => $validated['isActive'], 'sort_order' => $validated['sortOrder']],
        );

        session()->flash('success', $this->editingId ? 'تم تحديث التصنيف.' : 'تم إنشاء التصنيف.');
        $this->dispatch('kok-toast', type: 'success', message: $this->editingId ? 'تم تحديث التصنيف.' : 'تم إنشاء التصنيف.');
        $this->resetForm();
    }

    public function delete(int $categoryId): void
    {
        abort_unless(auth()->user()->can('categories.manage'), 403);
        $category = Category::query()->withCount(['children', 'products'])->findOrFail($categoryId);

        if ($category->children_count > 0 || $category->products_count > 0) {
            $this->addError('delete', 'لا يمكن حذف تصنيف مرتبط بتصنيفات فرعية أو منتجات.');

            return;
        }

        $category->delete();
        session()->flash('success', 'تم حذف التصنيف بأمان.');
        $this->dispatch('kok-toast', type: 'success', message: 'تم حذف التصنيف بأمان.');
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function render(): View
    {
        $categories = Category::query()
            ->with('parent:id,name')
            ->withCount(['children', 'products'])
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', '%'.$this->search.'%')->orWhere('slug', 'like', '%'.$this->search.'%')))
            ->orderBy('sort_order')->orderBy('name')->paginate(15);
        $parentOptions = Category::query()->when($this->editingId, fn ($query) => $query->whereKeyNot($this->editingId))->orderBy('name')->limit(500)->get(['id', 'name']);

        return view('livewire.admin.categories.index', compact('categories', 'parentOptions'))
            ->layout('layouts.app', ['title' => 'التصنيفات']);
    }

    private function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'slug', 'parentId', 'description', 'sortOrder', 'showForm']);
        $this->isActive = true;
        $this->resetValidation();
    }
}
