<div class="space-y-6">
    <x-page-header title="العروض" description="عروض محددة المدة أو الكمية، بأسعار تُحتسب وتُراجع على الخادم. لا تُعدّل العروض المستندات السابقة.">
        <button type="button" wire:click="create" class="kok-btn kok-btn-primary">إنشاء عرض</button>
    </x-page-header>

    @if($showForm)
        <section class="kok-card space-y-5 p-4 sm:p-6" aria-label="بيانات العرض">
            <div class="flex items-center justify-between gap-3"><h2 class="text-lg font-black">{{ $editingId ? 'تعديل العرض' : 'عرض جديد' }}</h2><button type="button" wire:click="cancel" class="kok-btn kok-btn-secondary">إغلاق</button></div>
            <p class="text-sm text-[var(--kok-muted)]">عند تداخل العروض، يُطبّق الأعلى أولوية فقط. عند تساوي الأولوية يُختار الأكبر خصماً، ثم الأقدم. السعر الثابت والمبلغ الثابت يخصان العملة المحددة فقط.</p>
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                <label class="kok-field"><span class="kok-label">عنوان العرض *</span><input wire:model="title" class="kok-input" maxlength="255">@error('title')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">شارة العرض</span><input wire:model="badge" class="kok-input" maxlength="80">@error('badge')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">نطاق العرض *</span><select wire:model.live="scope" class="kok-input"><option value="product">منتج</option><option value="variant">خيار منتج</option><option value="category">تصنيف</option><option value="multi">عدة منتجات وخيارات</option></select>@error('scope')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                @if($scope === 'product')
                    <label class="kok-field"><span class="kok-label">المنتج *</span><select wire:model="productId" class="kok-input"><option value="">اختر منتجاً</option>@foreach($products as $product)<option value="{{ $product->id }}">{{ $product->name }}</option>@endforeach</select></label>
                @elseif($scope === 'variant')
                    <label class="kok-field"><span class="kok-label">خيار المنتج *</span><select wire:model="variantId" class="kok-input"><option value="">اختر خياراً</option>@foreach($variants as $variant)<option value="{{ $variant->id }}">{{ $variant->product?->name }} — {{ $variant->sku }}</option>@endforeach</select></label>
                @elseif($scope === 'category')
                    <label class="kok-field"><span class="kok-label">التصنيف *</span><select wire:model="categoryId" class="kok-input"><option value="">اختر تصنيفاً</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select></label>
                @else
                    <fieldset x-data="{ targetSearch: '' }" class="md:col-span-2 rounded-xl border border-[var(--kok-border)] p-4"><legend class="px-2 text-xs font-bold">المنتجات والخيارات المستهدفة *</legend><p class="mb-2 text-xs text-[var(--kok-muted)]">حدد منتجاً واحداً أو أكثر، أو خيارات محددة، أو الاثنين معاً. يسري العرض على أي من الأهداف المحددة.</p><input type="search" x-model="targetSearch" class="kok-input mb-3" placeholder="ابحث عن منتج أو رمز خيار" aria-label="البحث في المنتجات المؤهلة">
                        <div class="grid gap-3 sm:grid-cols-2">
                            <div class="max-h-56 overflow-y-auto rounded-lg border border-[var(--kok-border)] p-2"><strong class="mb-1 block text-xs">منتجات</strong>@foreach($products as $product)<label x-show="!targetSearch || @js(mb_strtolower($product->name)).includes(targetSearch.toLocaleLowerCase())" class="flex min-h-9 items-center gap-2 text-sm"><input type="checkbox" wire:model="multiProductIds" value="{{ $product->id }}"> {{ $product->name }}</label>@endforeach</div>
                            <div class="max-h-56 overflow-y-auto rounded-lg border border-[var(--kok-border)] p-2"><strong class="mb-1 block text-xs">خيارات</strong>@foreach($variants as $variant)<label x-show="!targetSearch || @js(mb_strtolower(($variant->product?->name ?? '').' '.$variant->sku)).includes(targetSearch.toLocaleLowerCase())" class="flex min-h-9 items-center gap-2 text-sm"><input type="checkbox" wire:model="multiVariantIds" value="{{ $variant->id }}"> {{ $variant->product?->name }} — {{ $variant->sku }}</label>@endforeach</div>
                        </div>
                    </fieldset>
                @endif
                <label class="kok-field"><span class="kok-label">نوع الخصم *</span><select wire:model.live="discountType" class="kok-input"><option value="percentage">نسبة مئوية</option><option value="fixed_amount">مبلغ ثابت لكل قطعة</option><option value="fixed_price">سعر بيع ثابت</option><option value="quantity_price">سعر عند بلوغ كمية</option><option value="mixed_quantity_total">اختار ألعابك ووفّر</option></select></label>
                @if($discountType !== 'mixed_quantity_total')
                    <label class="kok-field"><span class="kok-label">{{ $discountType === 'percentage' ? 'النسبة %' : 'القيمة' }} *</span><input type="number" step="0.0001" min="0.0001" wire:model="value" class="kok-input" inputmode="decimal">@error('value')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                @else
                    <label class="kok-field md:col-span-2"><span class="kok-label">شرائح الكمية وسعر المجموعة *</span><textarea wire:model="tierLines" rows="3" class="kok-input" dir="ltr" placeholder="2 = 1800&#10;3 = 2500"></textarea><small>سطر لكل شريحة. السعر إجمالي القطع المؤهلة، وليس سعر القطعة.</small>@error('tierLines')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                    <label class="kok-field"><span class="kok-label">سياسة الكميات الأكبر *</span><select wire:model="overflowStrategy" class="kok-input"><option value="">اختر سياسة صريحة</option><option value="exact">الشريحة المطابقة فقط</option><option value="repeat">تكرار أفضل مجموعات وتسعير الباقي عادياً</option></select>@error('overflowStrategy')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                @endif
                @if($discountType !== 'percentage')
                    <label class="kok-field"><span class="kok-label">عملة العرض *</span><select wire:model="currencyCode" class="kok-input">@foreach($currencies as $currency)<option value="{{ $currency->code }}">{{ $currency->code }}</option>@endforeach</select>@error('currencyCode')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                @endif
                @if($discountType !== 'mixed_quantity_total')<label class="kok-field"><span class="kok-label">الحد الأدنى للقطع {{ $discountType === 'quantity_price' ? '*' : '' }}</span><input type="number" min="{{ $discountType === 'quantity_price' ? 2 : 1 }}" max="99" wire:model="minimumQuantity" class="kok-input">@error('minimumQuantity')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>@endif
                <label class="kok-field"><span class="kok-label">حد مرات الاستخدام</span><input type="number" min="1" wire:model="usageLimit" class="kok-input" placeholder="دون حد">@error('usageLimit')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">الأولوية</span><input type="number" min="0" wire:model="priority" class="kok-input"></label>
                <label class="kok-field"><span class="kok-label">بداية العرض</span><input type="datetime-local" wire:model="startsAt" class="kok-input"></label>
                <label class="kok-field"><span class="kok-label">نهاية العرض</span><input type="datetime-local" wire:model="endsAt" class="kok-input">@error('endsAt')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
                <label class="kok-field"><span class="kok-label">صورة العرض</span><input type="file" wire:model="image" accept="image/*" class="kok-input">@error('image')<small role="alert" class="text-rose-600">{{ $message }}</small>@enderror</label>
            </div>
            <label class="kok-field"><span class="kok-label">وصف العرض</span><textarea wire:model="description" rows="3" class="kok-input"></textarea></label>
            <div class="flex flex-wrap gap-5 text-sm"><label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="isActive"> نشط</label><label class="inline-flex items-center gap-2"><input type="checkbox" wire:model="showOnHome"> إبرازه في الصفحة الرئيسية</label></div>
            <button type="button" wire:click="save" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">حفظ العرض</button>
        </section>
    @endif

    <section class="kok-card p-4 sm:p-6">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3"><h2 class="font-black">العروض المسجلة</h2><input wire:model.live.debounce.300ms="search" class="kok-input max-w-sm" placeholder="البحث باسم العرض" aria-label="البحث في العروض"></div>
        <div class="space-y-3">
            @forelse($promotions as $promotion)
                <article wire:key="promotion-{{ $promotion->id }}" class="rounded-xl border border-[var(--kok-border)] p-4">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div><h3 class="font-bold">{{ $promotion->title }}</h3><p class="mt-1 text-xs text-[var(--kok-muted)]">{{ $promotion->scope === 'multi' ? ($promotion->products_count.' منتج · '.$promotion->variants_count.' خيار') : ($promotion->product?->name ?? $promotion->variant?->sku ?? $promotion->category?->name) }} · {{ match($promotion->discount_type) { 'percentage' => 'نسبة مئوية', 'fixed_amount' => 'خصم ثابت', 'fixed_price' => 'سعر ثابت', 'quantity_price' => 'سعر كمية', 'mixed_quantity_total' => 'عرض الكميات المختلطة', default => 'عرض' } }} · {{ $promotion->discount_type === 'mixed_quantity_total' ? collect($promotion->quantity_tiers)->map(fn ($price, $qty) => $qty.' قطعة = '.$price)->implode('، ') : $promotion->value }} {{ $promotion->currency_code ?? '%' }}</p><p class="mt-1 text-xs text-[var(--kok-muted)]">استخدامات: {{ $promotion->usage_count }}{{ $promotion->usage_limit ? ' / '.$promotion->usage_limit : '' }} · أولوية: {{ $promotion->priority }}</p></div>
                        <span class="text-sm {{ $promotion->is_active ? 'text-emerald-700 dark:text-emerald-300' : 'text-[var(--kok-muted)]' }}">{{ $promotion->is_active ? 'نشط' : 'متوقف' }}</span>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2"><button type="button" wire:click="edit({{ $promotion->id }})" class="kok-btn kok-btn-secondary">تعديل</button><button type="button" wire:click="toggle({{ $promotion->id }})" class="kok-btn kok-btn-secondary">{{ $promotion->is_active ? 'إيقاف' : 'تفعيل' }}</button><button type="button" wire:click="askDelete({{ $promotion->id }})" class="kok-btn kok-btn-secondary">حذف</button></div>
                    @if($deleteId === $promotion->id)<div class="mt-3 rounded-lg border border-rose-500/30 p-3 text-sm"><p>تأكيد إزالة العرض؟ تبقى سجلات الطلبات والفواتير السابقة محفوظة.</p><div class="mt-2 flex gap-2"><button type="button" wire:click="delete({{ $promotion->id }})" class="kok-btn kok-btn-secondary">تأكيد الحذف</button><button type="button" wire:click="$set('deleteId', null)" class="kok-btn kok-btn-secondary">تراجع</button></div></div>@endif
                </article>
            @empty
                <x-empty-state title="لا توجد عروض بعد" description="أنشئ عرضاً مرتبطاً بمنتج أو خيار أو تصنيف." />
            @endforelse
        </div>
        <div class="mt-4">{{ $promotions->links() }}</div>
    </section>
</div>
