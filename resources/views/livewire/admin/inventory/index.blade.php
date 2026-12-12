<div class="space-y-6">
    <x-page-header title="المخزون" description="كل تغيير يسجل كحركة مستقلة مع الكمية قبل وبعد والمستخدم المنفذ.">@can('inventory.adjust')<button wire:click="$set('showWarehouseForm', true)" class="kok-btn kok-btn-secondary">مستودع جديد</button>@endcan</x-page-header>
    @if($showWarehouseForm)
        <form wire:submit="createWarehouse" class="kok-card grid gap-4 p-5 md:grid-cols-4"><div class="flex items-center justify-between md:col-span-4"><h2 class="font-black">مستودع جديد</h2><button type="button" wire:click="$set('showWarehouseForm', false)" class="text-sm text-[var(--kok-muted)]">إغلاق</button></div><label class="kok-field"><span class="kok-label">الاسم *</span><input wire:model="warehouseName" class="kok-input"></label><label class="kok-field"><span class="kok-label">الكود *</span><input wire:model="warehouseCode" dir="ltr" class="kok-input">@error('warehouseCode')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">العنوان</span><input wire:model="warehouseAddress" class="kok-input"></label><button class="kok-btn kok-btn-primary self-end">إنشاء المستودع</button></form>
    @endif
    @if($adjustVariantId)
        <form wire:submit="adjust" class="kok-card grid gap-4 p-5 md:grid-cols-3">
            <div class="md:col-span-3 flex items-center justify-between"><div><h2 class="font-black">تسوية يدوية</h2><p class="text-xs text-[var(--kok-muted)]">التالف والفاقد في المخزون المقوّم يرحّلان التكلفة التاريخية إلى خسائر المخزون؛ التسوية العامة للمخزون المقوّم تبقى محجوبة.</p></div><button type="button" wire:click="$set('adjustVariantId', null)" class="text-sm text-[var(--kok-muted)]">إغلاق</button></div>
            <label class="kok-field"><span class="kok-label">نوع الحركة</span><select wire:model="movementType" class="kok-input"><option value="adjustment">تسوية</option><option value="damage">تالف</option><option value="loss">فاقد</option></select></label>
            <label class="kok-field"><span class="kok-label">التغيير (+ أو -)</span><input wire:model="quantityChange" inputmode="decimal" dir="ltr" class="kok-input">@error('quantityChange')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">السبب *</span><input wire:model="adjustmentNotes" class="kok-input">@error('adjustmentNotes')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <div><button class="kok-btn kok-btn-primary">تسجيل الحركة</button></div>
        </form>
    @endif
    @if($transferVariantId)
        <form wire:submit="moveStock" class="kok-card grid gap-4 p-5 md:grid-cols-4"><div class="flex items-center justify-between md:col-span-4"><div><h2 class="font-black">نقل بين المستودعات</h2><p class="text-xs text-[var(--kok-muted)]">تسجل حركتا خروج ودخول داخل معاملة واحدة وبمفتاح منع تكرار.</p></div><button type="button" wire:click="$set('transferVariantId', null)" class="text-sm text-[var(--kok-muted)]">إغلاق</button></div><label class="kok-field"><span class="kok-label">من</span><select wire:model="transferSourceWarehouseId" class="kok-input" disabled>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label><label class="kok-field"><span class="kok-label">إلى *</span><select wire:model="transferDestinationWarehouseId" class="kok-input"><option value="">اختر</option>@foreach($warehouses as $warehouse)@if($warehouse->id !== $transferSourceWarehouseId)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endif @endforeach</select>@error('transferDestinationWarehouseId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">الكمية *</span><input wire:model="transferQuantity" inputmode="decimal" dir="ltr" class="kok-input">@error('transferQuantity')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">السبب *</span><input wire:model="transferNotes" class="kok-input">@error('transferNotes')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><button class="kok-btn kok-btn-primary md:col-span-4" wire:loading.attr="disabled">تنفيذ النقل</button></form>
    @endif
    @if($openingLevelId)
        <form wire:submit="approveOpening" class="kok-card grid gap-4 p-5 md:grid-cols-3">
            <div class="flex items-start justify-between gap-3 md:col-span-3"><div><h2 class="font-black">اعتماد تقييم الرصيد الافتتاحي</h2><p class="text-sm text-[var(--kok-muted)]">تأكد من الجرد والتكلفة الفعلية وحساب حقوق الملكية. سيُنشأ قيد دائم ولا يمكن تعديل المستند بعد الاعتماد.</p></div><button type="button" wire:click="$set('openingLevelId', null)" class="kok-btn kok-btn-secondary">إغلاق</button></div>
            <label class="kok-field"><span class="kok-label">الكمية المجرودة *</span><input wire:model="openingQuantity" inputmode="decimal" dir="ltr" class="kok-input">@error('openingQuantity')<span role="alert" class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">تكلفة الوحدة بالعملة الوظيفية *</span><input wire:model="openingUnitCost" inputmode="decimal" dir="ltr" class="kok-input">@error('openingUnitCost')<span role="alert" class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">تاريخ القيد *</span><input type="date" wire:model="openingDate" class="kok-input">@error('openingDate')<span role="alert" class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">حساب حقوق الملكية المقابل *</span><select wire:model="openingAccountId" class="kok-input"><option value="">اختر الحساب المعتمد</option>@foreach($openingAccounts as $account)<option value="{{ $account->id }}">{{ $account->code }} — {{ $account->name }}</option>@endforeach</select>@error('openingAccountId')<span role="alert" class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field md:col-span-2"><span class="kok-label">مرجع الجرد والتحقق من التكلفة *</span><input wire:model="openingNote" class="kok-input" placeholder="رقم محضر الجرد ومصدر تكلفة الوحدة">@error('openingNote')<span role="alert" class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <div class="md:col-span-3"><button class="kok-btn kok-btn-primary" data-kok-confirm="اعتماد الجرد والتكلفة وإنشاء قيد افتتاحي دائم؟" wire:loading.attr="disabled">اعتماد الرصيد والقيد</button></div>
        </form>
    @endif
    @can('accounting.accounts.manage')
        <div class="kok-card p-5 space-y-3"><div class="flex flex-wrap items-center justify-between gap-3"><div><h2 class="font-black">مطابقة قيمة المخزون مع الأستاذ</h2><p class="text-sm text-[var(--kok-muted)]">تجمع القيم المقوّمة وتقارنها بحساب أصل المخزون في العملة الوظيفية؛ لا تُنشئ قيوداً أو تصحح الفروق تلقائياً.</p></div><button type="button" wire:click="reconcileValuation" class="kok-btn kok-btn-secondary" wire:loading.attr="disabled">فحص المطابقة</button></div>@error('valuationReconciliation')<p role="alert" class="text-sm text-red-600">{{ $message }}</p>@enderror
            @if($valuationReconciliation)<dl class="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-4"><div><dt class="text-[var(--kok-muted)]">قيمة المخزون</dt><dd dir="ltr" class="font-bold">{{ $valuationReconciliation['stock_value'] }} {{ $valuationReconciliation['functional_currency'] }}</dd></div><div><dt class="text-[var(--kok-muted)]">رصيد الأستاذ</dt><dd dir="ltr" class="font-bold">{{ $valuationReconciliation['ledger_value'] }} {{ $valuationReconciliation['functional_currency'] }}</dd></div><div><dt class="text-[var(--kok-muted)]">الفرق</dt><dd dir="ltr" class="font-bold">{{ $valuationReconciliation['difference'] }}</dd></div><div><dt class="text-[var(--kok-muted)]">أرصدة بلا تقييم / غير متسقة</dt><dd dir="ltr" class="font-bold">{{ $valuationReconciliation['unvalued_levels'] }} / {{ $valuationReconciliation['inconsistent_levels'] }}</dd></div></dl><p class="text-sm font-bold {{ $valuationReconciliation['matched'] ? 'text-emerald-700 dark:text-emerald-400' : 'text-amber-700 dark:text-amber-400' }}" role="status">{{ $valuationReconciliation['matched'] ? 'القيمة مطابقة في السجلات الحالية.' : 'توجد فروق أو أرصدة غير مقوّمة؛ يلزم فحص موثق.' }}</p>@endif
        </div>
    @endcan
    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input type="search" wire:model.live.debounce.350ms="search" class="kok-input" placeholder="المنتج، SKU، الباركود…">
        <select wire:model.live="warehouseId" class="kok-input"><option value="">كل المستودعات</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select>
        <label class="flex items-center gap-2 px-2 text-sm"><input type="checkbox" wire:model.live="lowOnly" class="size-4 accent-gold-500"> المنخفض فقط</label>
    </div>
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>المنتج</th><th>المستودع</th><th>الكمية</th><th>محجوز</th><th>متاح</th><th>القيمة الدفترية</th><th>حد الطلب</th><th></th></tr></thead><tbody>
        @forelse($levels as $level)
            @php
                $variant = $level->variant;
                $product = $variant?->product;
                $relationshipIssue = ! $variant || ! $product || ! $level->warehouse;
                $archivedItem = $variant?->trashed() || $product?->trashed();
            @endphp
            <tr wire:key="level-{{ $level->id }}">
                <td>
                    <p class="font-extrabold">{{ $product?->name ?? 'منتج مرتبط مفقود' }}</p>
                    <p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $variant?->sku ?? 'Variant #'.$level->product_variant_id }}</p>
                    @if($relationshipIssue)<p role="status" class="mt-1 text-xs font-bold text-amber-700 dark:text-amber-300">ارتباط مخزني مفقود — الرصيد #{{ $level->id }}، المنتج المتغير #{{ $level->product_variant_id }}</p>@elseif($archivedItem)<p role="status" class="mt-1 text-xs font-bold text-amber-700 dark:text-amber-300">منتج أو نوع مؤرشف — الرصيد محفوظ للمراجعة</p>@endif
                </td>
                <td>{{ $level->warehouse?->name ?? 'مستودع مفقود #'.$level->warehouse_id }}</td>
                <td dir="ltr">{{ $level->quantity }}</td><td dir="ltr">{{ $level->reserved_quantity }}</td><td dir="ltr">{{ $level->availableQuantity() }}</td>
                <td>@if($level->valuation_value !== null)<span dir="ltr">{{ $level->valuation_value }} {{ $level->valuation_currency_code }}</span>@else<span class="kok-badge">غير مقوّم</span>@endif</td>
                <td dir="ltr">{{ $level->reorder_point }}</td>
                <td>@can('inventory.adjust')@if(! $relationshipIssue && ! $archivedItem)<div class="flex flex-wrap gap-2"><button wire:click="openAdjustment({{ $level->product_variant_id }}, {{ $level->warehouse_id }})" class="kok-btn kok-btn-secondary">تسوية</button><button wire:click="openTransfer({{ $level->product_variant_id }}, {{ $level->warehouse_id }})" class="kok-btn kok-btn-secondary">نقل</button>@if($level->valuation_quantity === null && bccomp((string) $level->quantity, '0', 4) > 0 && auth()->user()->can('accounting.accounts.manage') && auth()->user()->can('accounting.control-accounts.post'))<button wire:click="openValuation({{ $level->id }})" class="kok-btn kok-btn-primary">افتتاح مقوّم</button>@endif</div>@else<span class="text-xs text-amber-700 dark:text-amber-300">تتطلب مراجعة الارتباط قبل الإجراء</span>@endif @endcan</td>
            </tr>
        @empty<tr><td colspan="8"><x-empty-state title="لا توجد أرصدة" description="أنشئ منتجًا قابلًا للتتبع ليظهر رصيده هنا."/></td></tr>@endforelse
    </tbody></table></div>
    {{ $levels->links() }}
</div>
