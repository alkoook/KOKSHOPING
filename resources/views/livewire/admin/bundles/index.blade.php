<div class="space-y-6">
    <x-page-header title="الباقات" description="اختر المكوّنات والكميات ثم حدّد السعر النهائي للباقة بعملة البيع. تُحتسب تكلفة المكوّنات من طبقات FIFO عند الترحيل.">
        <button type="button" wire:click="create" class="kok-btn kok-btn-primary">إنشاء باقة</button>
    </x-page-header>

    @if($showForm)
        <section class="kok-card space-y-5 p-4 sm:p-6" aria-label="بيانات الباقة">
            <div class="flex items-center justify-between gap-3"><h2 class="text-lg font-black">{{ $editingId ? 'تعديل الباقة' : 'باقة جديدة' }}</h2><button type="button" wire:click="cancel" class="kok-btn kok-btn-secondary">إغلاق</button></div>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <label class="kok-field"><span class="kok-label">اسم الباقة *</span><input wire:model="name" class="kok-input" maxlength="255">@error('name')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">عملة الباقة *</span><select wire:model.live="bundleCurrency" class="kok-input"><option value="SYP">ليرة سورية (SYP)</option><option value="USD">دولار أمريكي (USD)</option></select>@error('bundleCurrency')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">السعر النهائي للباقة ({{ $bundleCurrency }}) *</span><input type="number" step="0.0001" min="0.0001" wire:model="bundlePrice" class="kok-input" inputmode="decimal">@error('bundlePrice')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">حد مرات الاستخدام</span><input type="number" min="1" wire:model="usageLimit" class="kok-input" placeholder="دون حد">@error('usageLimit')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">بداية الباقة</span><input type="datetime-local" wire:model="startsAt" class="kok-input"></label>
                <label class="kok-field"><span class="kok-label">نهاية الباقة</span><input type="datetime-local" wire:model="endsAt" class="kok-input">@error('endsAt')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
            </div>
            <label class="kok-field"><span class="kok-label">صورة الباقة</span><input type="file" wire:model="image" accept="image/*" class="kok-input">@error('image')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
            <label class="kok-field"><span class="kok-label">وصف الباقة</span><textarea wire:model="description" rows="3" class="kok-input"></textarea></label>

            <fieldset class="rounded-xl border border-[var(--kok-border)] p-4">
                <legend class="px-2 text-xs font-bold">مكوّنات الباقة *</legend>
                @error('items')<p role="alert" class="mb-2 text-rose-600">{{ $message }}</p>@enderror
                <div class="space-y-3">
                    @foreach($items as $index => $item)
                        <div wire:key="bundle-item-{{ $index }}" class="grid items-end gap-2 sm:grid-cols-[1fr_10rem_auto]">
                            <label class="kok-field"><span class="kok-label">خيار المنتج</span><select wire:model="items.{{ $index }}.product_variant_id" class="kok-input"><option value="">اختر خياراً</option>@foreach($variants as $variant)<option value="{{ $variant->id }}">{{ $variant->product?->name }} — {{ $variant->sku }}</option>@endforeach</select>@error('items.'.$index.'.product_variant_id')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                            <label class="kok-field"><span class="kok-label">الكمية</span><input type="number" step="0.0001" min="0.0001" wire:model="items.{{ $index }}.quantity" class="kok-input" inputmode="decimal">@error('items.'.$index.'.quantity')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                            <button type="button" wire:click="removeItem({{ $index }})" class="kok-btn kok-btn-secondary">إزالة</button>
                        </div>
                    @endforeach
                </div>
                <button type="button" wire:click="addItem" class="kok-btn kok-btn-secondary mt-3">إضافة مكوّن</button>
            </fieldset>

            <div class="flex flex-wrap gap-5 text-sm"><label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="isActive"> نشطة</label><label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="showOnHome"> إبرازها في الصفحة الرئيسية</label></div>
            <button type="button" wire:click="save" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">حفظ الباقة</button>
        </section>
    @endif

    <section class="kok-card p-4 sm:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 class="font-black">الباقات المسجلة</h2><input wire:model.live.debounce.300ms="search" class="kok-input max-w-sm" placeholder="البحث باسم الباقة" aria-label="البحث في الباقات"></div>
        <div class="space-y-3">
            @forelse($bundles as $bundle)
                <article wire:key="bundle-{{ $bundle->id }}" class="rounded-xl border border-[var(--kok-border)] p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div><h3 class="font-bold">{{ $bundle->name }}</h3><p class="mt-1 text-xs text-[var(--kok-muted)]">{{ $bundle->items_count }} مكوّن @if(bccomp((string) $bundle->price_syp, '0', 4) > 0) · {{ $bundle->price_syp }} SYP @endif @if(bccomp((string) $bundle->price_usd, '0', 4) > 0) · {{ $bundle->price_usd }} USD @endif</p><p class="mt-1 text-xs text-[var(--kok-muted)]">استخدامات: {{ $bundle->usage_count }}{{ $bundle->usage_limit ? ' / '.$bundle->usage_limit : '' }}</p></div>
                        <span class="text-sm {{ $bundle->is_active ? 'text-emerald-700 dark:text-emerald-300' : 'text-[var(--kok-muted)]' }}">{{ $bundle->is_active ? 'نشطة' : 'متوقفة' }}</span>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2"><button type="button" wire:click="edit({{ $bundle->id }})" class="kok-btn kok-btn-secondary">تعديل</button><button type="button" wire:click="toggle({{ $bundle->id }})" class="kok-btn kok-btn-secondary">{{ $bundle->is_active ? 'إيقاف' : 'تفعيل' }}</button><button type="button" wire:click="askDelete({{ $bundle->id }})" class="kok-btn kok-btn-secondary">حذف</button></div>
                    @if($deleteId === $bundle->id)<div class="mt-3 rounded-lg border border-rose-500/30 p-3 text-sm"><p>تأكيد إزالة الباقة؟ تبقى سجلات الطلبات والفواتير السابقة محفوظة.</p><div class="mt-2 flex gap-2"><button type="button" wire:click="delete({{ $bundle->id }})" class="kok-btn kok-btn-secondary">تأكيد الحذف</button><button type="button" wire:click="$set('deleteId', null)" class="kok-btn kok-btn-secondary">تراجع</button></div></div>@endif
                </article>
            @empty
                <x-empty-state title="لا توجد باقات بعد" description="أنشئ باقة تجمع منتجات بسعر مجمّع." />
            @endforelse
        </div>
        <div class="mt-4">{{ $bundles->links() }}</div>
    </section>
</div>
