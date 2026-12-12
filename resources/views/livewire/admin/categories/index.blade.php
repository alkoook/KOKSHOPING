<div class="space-y-6">
    <x-page-header title="التصنيفات" description="هيكل مرن ومتداخل لتنظيم كتالوج واسع من المنتجات والخدمات.">
        <button type="button" wire:click="create" class="kok-btn kok-btn-primary">تصنيف جديد</button>
    </x-page-header>

    @if ($showForm)
        <form wire:submit="save" class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-4">
            <div class="md:col-span-2 xl:col-span-4 flex items-center justify-between"><h2 class="font-black">{{ $editingId ? 'تعديل التصنيف' : 'تصنيف جديد' }}</h2><button type="button" wire:click="cancel" class="text-sm text-[var(--kok-muted)]">إغلاق</button></div>
            <label class="kok-field"><span class="kok-label">الاسم *</span><input wire:model="name" class="kok-input">@error('name')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">الرابط المختصر</span><input wire:model="slug" dir="ltr" class="kok-input">@error('slug')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">التصنيف الأب</span><select wire:model="parentId" class="kok-input"><option value="">بدون</option>@foreach($parentOptions as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach</select>@error('parentId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">الترتيب</span><input type="number" min="0" wire:model="sortOrder" class="kok-input">@error('sortOrder')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field md:col-span-2 xl:col-span-3"><span class="kok-label">الوصف</span><textarea wire:model="description" rows="3" class="kok-input"></textarea></label>
            <label class="flex items-center gap-2 self-end pb-3 text-sm"><input type="checkbox" wire:model="isActive" class="size-4 accent-gold-500"> نشط</label>
            <div class="flex gap-2 md:col-span-2 xl:col-span-4"><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled">حفظ التصنيف</button><button type="button" wire:click="cancel" class="kok-btn kok-btn-secondary">إلغاء</button></div>
        </form>
    @endif

    @error('delete')<div class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-600">{{ $message }}</div>@enderror
    <div class="kok-card p-4"><input type="search" wire:model.live.debounce.350ms="search" class="kok-input max-w-lg" placeholder="ابحث بالاسم أو الرابط…"></div>

    <div class="kok-table-wrap">
        <table class="kok-table">
            <thead><tr><th>التصنيف</th><th>الأب</th><th>المنتجات</th><th>الفروع</th><th>الحالة</th><th></th></tr></thead>
            <tbody>
                @forelse ($categories as $category)
                    <tr wire:key="category-{{ $category->id }}">
                        <td><p class="font-extrabold">{{ $category->name }}</p><p class="text-xs text-[var(--kok-muted)]" dir="ltr">/{{ $category->slug }}</p></td>
                        <td>{{ $category->parent?->name ?? '—' }}</td><td>{{ $category->products_count }}</td><td>{{ $category->children_count }}</td>
                        <td><span @class(['kok-badge', 'text-emerald-600' => $category->is_active, 'text-[var(--kok-muted)]' => ! $category->is_active])>{{ $category->is_active ? 'نشط' : 'متوقف' }}</span></td>
                        <td><div class="flex justify-end gap-2"><button wire:click="edit({{ $category->id }})" class="kok-btn kok-btn-secondary">تعديل</button><button wire:click="delete({{ $category->id }})" data-kok-confirm="هل تريد حذف هذا التصنيف؟" class="kok-btn kok-btn-danger">حذف</button></div></td>
                    </tr>
                @empty <tr><td colspan="6"><x-empty-state title="لا توجد تصنيفات" description="أنشئ أول تصنيف لبدء تنظيم الكتالوج."/></td></tr> @endforelse
            </tbody>
        </table>
    </div>
    {{ $categories->links() }}
</div>
