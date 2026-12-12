<div class="space-y-6">
    <x-page-header title="المنتجات" description="كتالوج موحد للسلع والخدمات والعقارات والمركبات مع متغيرات مستقلة.">
        @can('products.create')<a href="{{ route('admin.products.create') }}" wire:navigate class="kok-btn kok-btn-primary">منتج جديد</a>@endcan
    </x-page-header>
    @error('delete')<div class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-600">{{ $message }}</div>@enderror
    <div class="kok-card grid gap-3 p-4 md:grid-cols-2 xl:grid-cols-4">
        <input type="search" wire:model.live.debounce.350ms="search" class="kok-input md:col-span-2" placeholder="الاسم، SKU، أو الباركود…">
        <select wire:model.live="categoryId" class="kok-input"><option value="">كل التصنيفات</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select>
        <div class="grid grid-cols-2 gap-2"><select wire:model.live="status" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $option)<option value="{{ $option->value }}">{{ $option->label() }}</option>@endforeach</select><select wire:model.live="sort" class="kok-input"><option value="newest">الأحدث</option><option value="name">الاسم</option><option value="price_high">السعر الأعلى</option><option value="price_low">السعر الأقل</option></select></div>
    </div>
    <div class="kok-table-wrap">
        <table class="kok-table">
            <thead><tr><th>المنتج</th><th>التصنيف</th><th>النوع</th><th>السعر</th><th>المخزون</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse($products as $product)
                    <tr wire:key="product-{{ $product->id }}">
                        <td><p class="font-extrabold">{{ $product->name }}</p><p class="text-xs text-[var(--kok-muted)]">رمز: <span dir="ltr">{{ $product->sku_base }}</span> · {{ $product->variants_count }} خيارات</p></td>
                        <td>{{ $product->category?->name ?? 'تصنيف غير متاح' }}</td><td>{{ $product->type->label() }}</td><td dir="ltr">{{ number_format((float) $product->price, 2) }}</td><td dir="ltr">{{ number_format((float) $product->stock_total, 2) }}</td><td><span class="kok-badge">{{ $product->status->label() }}</span></td>
                        <td><div class="flex justify-end gap-2">@can('products.update')<a href="{{ route('admin.products.edit', $product) }}" wire:navigate class="kok-btn kok-btn-secondary">تعديل</a>@endcan @can('products.delete')<button wire:click="delete({{ $product->id }})" data-kok-confirm="حذف المنتج نهائيًا؟" class="kok-btn kok-btn-danger">حذف</button>@endcan</div></td>
                    </tr>
                @empty<tr><td colspan="7"><x-empty-state title="الكتالوج فارغ" description="أضف أول منتج أو خدمة مع SKU فريد."/></td></tr>@endforelse
            </tbody>
        </table>
    </div>
    {{ $products->links() }}
</div>
