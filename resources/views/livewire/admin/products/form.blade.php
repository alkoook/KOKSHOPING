<div class="space-y-6">
    <x-page-header :title="$productId ? 'تعديل المنتج' : 'منتج جديد'" description="حقول مشتركة منظمة، خصائص typed بحسب التصنيف، متغيرات مستقلة، ووسائط عبر قرص تخزين قابل للتبديل."><a href="{{ route('admin.products.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للمنتجات</a></x-page-header>

    <form wire:submit="save" class="space-y-6">
        <section class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-3">
            <div class="md:col-span-2 xl:col-span-3"><h2 class="font-black">البيانات الأساسية</h2></div>
            <label class="kok-field md:col-span-2"><span class="kok-label">اسم المنتج *</span><input wire:model="name" class="kok-input">@error('name')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">SKU الأساسي *</span><input wire:model="sku" dir="ltr" class="kok-input">@error('sku')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">التصنيف *</span><select wire:model.live="categoryId" class="kok-input"><option value="">اختر</option>@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select>@error('categoryId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">العلامة التجارية</span><select wire:model="brandId" class="kok-input"><option value="">بدون</option>@foreach($brands as $brand)<option value="{{ $brand->id }}">{{ $brand->name }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">الوحدة</span><select wire:model="unitId" class="kok-input"><option value="">بدون</option>@foreach($units as $unit)<option value="{{ $unit->id }}">{{ $unit->name }} ({{ $unit->symbol }})</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">النوع *</span><select wire:model.live="type" class="kok-input">@foreach($types as $option)<option value="{{ $option->value }}">{{ $option->value }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">طريقة تلبية الطلب *</span><select wire:model.live="fulfillmentMode" class="kok-input">@foreach($fulfillmentModes as $mode)<option value="{{ $mode->value }}">{{ $mode->value === 'supplier_sourced' ? 'توريد من المورد بعد الطلب' : 'مخزون مملوك للمتجر' }}</option>@endforeach</select><span class="text-xs text-[var(--kok-muted)]">المنتج المورد لا ينشئ مخزوناً أو فاتورة شراء عند النشر أو التحقق.</span>@error('fulfillmentMode')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">الحالة *</span><select wire:model.live="status" class="kok-input">@foreach($statuses as $option)<option value="{{ $option->value }}">{{ $option->value }}</option>@endforeach</select></label>
            @if($status === \App\Enums\ProductStatus::Scheduled->value)<label class="kok-field"><span class="kok-label">موعد النشر *</span><input type="datetime-local" wire:model="publishAt" class="kok-input">@error('publishAt')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>@endif
            <label class="kok-field"><span class="kok-label">الرابط المختصر</span><input wire:model="slug" dir="ltr" class="kok-input">@error('slug')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
        </section>

        <section class="kok-card grid gap-4 p-5 md:grid-cols-3">
            <div class="md:col-span-3"><h2 class="font-black">التسعير والمخزون</h2><p class="text-xs text-[var(--kok-muted)]">تخزن القيم بدقة عشرية ثابتة، ولا تستخدم عمليات float في سير العمل المالي.</p></div>
            <label class="kok-field"><span class="kok-label">التكلفة</span><input wire:model="cost" inputmode="decimal" dir="ltr" class="kok-input">@error('cost')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">سعر البيع</span><input wire:model="price" inputmode="decimal" dir="ltr" class="kok-input">@error('price')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">سعر المقارنة</span><input wire:model="compareAtPrice" inputmode="decimal" dir="ltr" class="kok-input">@error('compareAtPrice')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="trackInventory" class="size-4 accent-gold-500"> تتبع المخزون</label>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="isFeatured" class="size-4 accent-gold-500"> منتج مميز</label>
            <label class="kok-field"><span class="kok-label">باركود المنتج الأساسي</span><input wire:model="defaultVariantBarcode" dir="ltr" class="kok-input">@error('defaultVariantBarcode')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            @if($tags->isNotEmpty())<fieldset class="md:col-span-3 rounded-xl border p-4"><legend class="px-2 text-xs font-bold text-[var(--kok-muted)]">الوسوم</legend><div class="flex flex-wrap gap-3">@foreach($tags as $tag)<label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="selectedTagIds" value="{{ $tag->id }}"> {{ $tag->name }}</label>@endforeach</div></fieldset>@endif
        </section>

        @if($categoryAttributes->isNotEmpty())
            <section class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-3">
                <div class="md:col-span-2 xl:col-span-3"><h2 class="font-black">خصائص التصنيف</h2><p class="text-xs text-[var(--kok-muted)]">تخزن كل قيمة في عمود typed قابل للفهرسة بحسب نوعها.</p></div>
                @foreach($categoryAttributes as $attribute)
                    <label class="kok-field">
                        <span class="kok-label">{{ $attribute->name }} {{ $attribute->pivot->is_required ? '*' : '' }}</span>
                        @switch($attribute->type)
                            @case(\App\Enums\AttributeType::Number)<input wire:model="attributeValues.{{ $attribute->id }}" type="number" step="any" class="kok-input">@break
                            @case(\App\Enums\AttributeType::Boolean)<select wire:model="attributeValues.{{ $attribute->id }}" class="kok-input"><option value="">غير محدد</option><option value="1">نعم</option><option value="0">لا</option></select>@break
                            @case(\App\Enums\AttributeType::Date)<input wire:model="attributeValues.{{ $attribute->id }}" type="date" class="kok-input">@break
                            @case(\App\Enums\AttributeType::Select)<select wire:model="attributeValues.{{ $attribute->id }}" class="kok-input"><option value="">اختر</option>@foreach($attribute->options as $option)<option value="{{ $option->id }}">{{ $option->label }}</option>@endforeach</select>@break
                            @case(\App\Enums\AttributeType::MultiSelect)<div class="grid gap-2 rounded-xl border p-3">@foreach($attribute->options as $option)<label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="attributeValues.{{ $attribute->id }}" value="{{ $option->id }}"> {{ $option->label }}</label>@endforeach</div>@break
                            @default<input wire:model="attributeValues.{{ $attribute->id }}" class="kok-input">
                        @endswitch
                        @error('attributeValues.'.$attribute->id)<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                    </label>
                @endforeach
            </section>
        @endif

        <section class="kok-card grid gap-4 p-5">
            <h2 class="font-black">الوصف والبحث</h2>
            <label class="kok-field"><span class="kok-label">وصف مختصر</span><textarea wire:model="shortDescription" rows="2" class="kok-input"></textarea></label>
            <label class="kok-field"><span class="kok-label">الوصف الكامل</span><textarea wire:model="description" rows="6" class="kok-input"></textarea></label>
            <div class="grid gap-4 md:grid-cols-2"><label class="kok-field"><span class="kok-label">عنوان SEO</span><input wire:model="seoTitle" class="kok-input"></label><label class="kok-field"><span class="kok-label">وصف SEO</span><textarea wire:model="seoDescription" rows="2" class="kok-input"></textarea></label></div>
        </section>
        <div class="flex justify-end gap-2"><a href="{{ route('admin.products.index') }}" wire:navigate class="kok-btn kok-btn-secondary">إلغاء</a><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled"><span wire:loading.remove>حفظ المنتج</span><span wire:loading>جارٍ الحفظ…</span></button></div>
    </form>

    @if($product)
            @if($fulfillmentMode === \App\Enums\FulfillmentMode::SupplierSourced->value)
                <section class="kok-card space-y-4 p-5">
                    <div><h2 class="font-black">اعتماد توفر المورد لكل SKU</h2><p class="text-xs text-[var(--kok-muted)]">الكمية هنا تأكيد مؤقت من المورد وليست مخزوناً مملوكاً. صلاحية التأكيد الافتراضية 24 ساعة، وتُمنع الطلبات آلياً بعد انتهائها.</p></div>
                    @foreach($product->variants->where('is_active', true) as $variant)
                        @php($availability = $variant->supplierAvailability)
                        <article class="rounded-xl border p-4" wire:key="supplier-availability-{{ $variant->id }}">
                            <div class="flex flex-wrap items-center justify-between gap-2"><div><strong>{{ $variant->name }}</strong><span class="ms-2 font-mono text-xs" dir="ltr">{{ $variant->sku }}</span></div><span class="kok-badge">{{ $availability?->effectiveStatus() ?? 'unverified' }}</span></div>
                            <p class="mt-2 text-xs text-[var(--kok-muted)]">مؤكد: {{ $availability?->confirmed_quantity ?? '0.0000' }} · محجوز: {{ $availability?->reserved_quantity ?? '0.0000' }} · متبقٍ: {{ $availability?->remainingQuantity() ?? '0.0000' }}</p>
                            @if($availability)<p class="mt-1 text-xs text-[var(--kok-muted)]">آخر تحقق: {{ $availability->verified_at?->format('Y-m-d H:i') ?? '—' }} · ينتهي: {{ $availability->expires_at?->format('Y-m-d H:i') ?? '—' }} · بواسطة: {{ $availability->verifier?->name ?? '—' }} · المورد: {{ $availability->supplier?->name ?? '—' }}</p>@if($availability->estimated_unit_cost)<p class="mt-1 text-xs">التكلفة المقدرة فقط: {{ $availability->estimated_unit_cost }} {{ $availability->estimated_currency }}</p>@endif @endif
                            @can('supplier_availability.manage')
                                <div class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                                    <label class="kok-field"><span class="kok-label">الكمية المؤكدة *</span><input wire:model="availabilityInputs.{{ $variant->id }}.quantity" value="{{ $availability?->confirmed_quantity ?? '' }}" inputmode="decimal" class="kok-input"></label>
                                    <label class="kok-field"><span class="kok-label">الصلاحية بالساعات *</span><input wire:model="availabilityInputs.{{ $variant->id }}.validity_hours" value="24" type="number" min="1" max="720" class="kok-input"></label>
                                    <label class="kok-field"><span class="kok-label">المورد</span><select wire:model="availabilityInputs.{{ $variant->id }}.supplier_id" class="kok-input"><option value="">غير محدد</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select></label>
                                    <label class="kok-field"><span class="kok-label">تكلفة المورد المقدرة (اختياري)</span><input wire:model="availabilityInputs.{{ $variant->id }}.estimated_unit_cost" inputmode="decimal" class="kok-input"></label>
                                    <label class="kok-field"><span class="kok-label">عملة التقدير</span><select wire:model="availabilityInputs.{{ $variant->id }}.estimated_currency" class="kok-input"><option value="">—</option>@foreach($currencies as $currency)<option value="{{ $currency->code }}">{{ $currency->code }}</option>@endforeach</select></label>
                                    <label class="kok-field"><span class="kok-label">مرجع المورد</span><input wire:model="availabilityInputs.{{ $variant->id }}.reference" class="kok-input"></label>
                                    <label class="kok-field sm:col-span-2"><span class="kok-label">ملاحظة التحقق</span><input wire:model="availabilityInputs.{{ $variant->id }}.note" class="kok-input"></label>
                                </div>
                                @error('availabilityInputs.'.$variant->id)<p class="mt-2 text-sm text-red-600">{{ $message }}</p>@enderror
                                <div class="mt-3 flex flex-wrap gap-2"><button type="button" wire:click="confirmAvailability({{ $variant->id }})" class="kok-btn kok-btn-primary">تأكيد/تحديث التوفر</button>@if($availability)<button type="button" wire:click="markUnavailable({{ $variant->id }})" class="kok-btn kok-btn-danger">إيقاف الطلب</button>@endif</div>
                            @endcan
                        </article>
                    @endforeach
                </section>
            @endif
        <section class="kok-card p-5">
            <div class="mb-4"><h2 class="font-black">صور المنتج</h2><p class="text-xs text-[var(--kok-muted)]">JPG أو PNG أو WebP، بحد 10MB للصورة. التخزين قابل للنقل إلى S3/CDN.</p></div>
            <form wire:submit="uploadImages" class="grid gap-4 md:grid-cols-[1fr_auto]"><label class="kok-field"><span class="kok-label">صور جديدة (حتى 10)</span><input type="file" wire:model="newImages" multiple accept="image/jpeg,image/png,image/webp" class="kok-input">@error('newImages.*')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><button class="kok-btn kok-btn-primary self-end" wire:loading.attr="disabled" wire:target="newImages,uploadImages">رفع الصور</button></form>
            @if($newImages)<div class="mt-4 flex flex-wrap gap-3">@foreach($newImages as $preview)<img src="{{ $preview->temporaryUrl() }}" alt="معاينة" class="size-24 rounded-xl object-cover">@endforeach</div>@endif
            <div class="mt-5 grid gap-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-6">@foreach($product->images as $image)<article class="overflow-hidden rounded-xl border"><img src="{{ \Illuminate\Support\Facades\Storage::disk($image->disk)->url($image->path) }}" alt="{{ $image->alt_text }}" class="aspect-square w-full object-cover"><div class="flex flex-wrap gap-2 p-3">@if($image->is_primary)<span class="kok-badge text-amber-600">رئيسية</span>@else<button wire:click="setPrimaryImage({{ $image->id }})" class="kok-btn kok-btn-secondary">اجعلها رئيسية</button>@endif<button wire:click="deleteImage({{ $image->id }})" wire:confirm="حذف الصورة من التخزين؟" class="kok-btn kok-btn-danger">حذف</button></div></article>@endforeach</div>
        </section>

        <section class="kok-card p-5">
            <div class="mb-4"><h2 class="font-black">متغيرات المنتج</h2><p class="text-xs text-[var(--kok-muted)]">لكل متغير SKU ومخزون مستقل. المتغير الأساسي يبقى مرجع الحقول العامة.</p></div>
            <div class="overflow-x-auto"><table class="kok-table"><thead><tr><th>المتغير</th><th>SKU</th><th>الباركود</th><th>الخيارات</th><th>السعر</th><th>الحالة</th><th></th></tr></thead><tbody>@foreach($product->variants as $variant)<tr wire:key="variant-barcode-{{ $variant->id }}"><td class="font-extrabold">{{ $variant->name ?: 'Default' }}</td><td dir="ltr">{{ $variant->sku }}</td><td><input wire:model="variantBarcodes.{{ $variant->id }}" dir="ltr" class="kok-input min-w-40">@error('barcode')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</td><td>{{ $variant->options->pluck('label')->join('، ') ?: 'أساسي' }}</td><td dir="ltr">{{ number_format((float)$variant->effectivePrice(), 2) }}</td><td>{{ $variant->is_active ? 'نشط' : 'معطل' }}</td><td class="flex gap-2"><button type="button" wire:click="saveVariantBarcode({{ $variant->id }})" class="kok-btn kok-btn-secondary">حفظ الباركود</button>@if($variant->option_signature !== 'default')<button type="button" wire:click="toggleVariant({{ $variant->id }})" class="kok-btn kok-btn-secondary">{{ $variant->is_active ? 'تعطيل' : 'تفعيل' }}</button>@endif</td></tr>@endforeach</tbody></table></div>

            @if($variantAttributes->isNotEmpty())
                <form wire:submit="addVariant" class="mt-6 grid gap-4 border-t pt-5 md:grid-cols-2 xl:grid-cols-3">
                    <label class="kok-field"><span class="kok-label">اسم المتغير *</span><input wire:model="variantName" class="kok-input"></label><label class="kok-field"><span class="kok-label">SKU *</span><input wire:model="variantSku" dir="ltr" class="kok-input">@error('variantSku')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">الباركود</span><input wire:model="variantBarcode" dir="ltr" class="kok-input"></label><label class="kok-field"><span class="kok-label">تكلفة خاصة</span><input wire:model="variantCost" inputmode="decimal" dir="ltr" class="kok-input"></label><label class="kok-field"><span class="kok-label">سعر خاص</span><input wire:model="variantPrice" inputmode="decimal" dir="ltr" class="kok-input"></label>
                    <div class="md:col-span-2 xl:col-span-3 grid gap-3 md:grid-cols-2 xl:grid-cols-3">@foreach($variantAttributes as $attribute)<fieldset class="rounded-xl border p-3"><legend class="px-1 text-xs font-bold">{{ $attribute->name }}</legend><div class="grid gap-2">@foreach($attribute->options as $option)<label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="variantOptionIds" value="{{ $option->id }}"> {{ $option->label }}</label>@endforeach</div></fieldset>@endforeach</div>@error('variantOptionIds')<p class="text-sm text-red-600 md:col-span-2 xl:col-span-3">{{ $message }}</p>@enderror
                    <button class="kok-btn kok-btn-primary md:col-span-2 xl:col-span-3">إضافة المتغير</button>
                </form>
            @else<p class="mt-4 text-sm text-[var(--kok-muted)]">اربط خاصية واحدة على الأقل كمحور متغيرات ضمن بيانات الكتالوج لإضافة متغيرات.</p>@endif
        </section>
    @endif
</div>
