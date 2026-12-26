<div class="space-y-6">
    <x-page-header title="فاتورة شراء جديدة" description="سجّل مسودة التوريد ثم اعتمدها لإضافة المخزون وتحديث تكلفة الأصناف.">
        <a href="{{ route('admin.purchases.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للمشتريات</a>
    </x-page-header>

    <form wire:submit="save" class="space-y-6">
        <section class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-5">
            <label class="kok-field"><span class="kok-label">المورد *</span><select wire:model="supplierId" class="kok-input"><option value="">اختر</option>@foreach($suppliers as $supplier)<option value="{{ $supplier->id }}">{{ $supplier->name }}</option>@endforeach</select>@error('supplierId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            <label class="kok-field"><span class="kok-label">المستودع *</span><select wire:model="warehouseId" class="kok-input"><option value="">اختر</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label>
            <label class="kok-field"><span class="kok-label">رقم فاتورة المورد</span><input wire:model="supplierInvoiceNumber" dir="ltr" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">التاريخ *</span><input type="date" wire:model="invoiceDate" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">العملة *</span><select wire:model.live="currency" dir="ltr" class="kok-input">@foreach($currencies as $currencyOption)<option value="{{ $currencyOption->code }}">{{ $currencyOption->code }} — {{ $currencyOption->name }}</option>@endforeach</select></label>
            @if(strtoupper($currency) === 'SYP')<label class="kok-field"><span class="kok-label">تسمية الليرة *</span><select wire:model="sypDenomination" class="kok-input"><option value="">اختر التسمية</option><option value="old">ليرة قديمة</option><option value="new">ليرة جديدة</option></select>@error('sypDenomination')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>@endif
        </section>

        <section class="kok-card p-5">
            <div class="mb-4"><h2 class="font-black">بنود الفاتورة</h2><p class="text-xs text-[var(--kok-muted)]">ابحث بالاسم أو SKU أو الباركود. تظهر أول 20 نتيجة فقط.</p></div>
            <x-admin.product-entry-search :variants="$variants" :currency="$currency" price-mode="purchase" />
            <div class="mt-5 overflow-x-auto"><table class="kok-table min-w-[760px]"><thead><tr><th>الصنف</th><th>الكمية</th><th>تكلفة الوحدة</th><th>الإجمالي</th><th></th></tr></thead><tbody>
                @forelse($lines as $index => $line)
                    <tr wire:key="purchase-line-{{ $index }}-{{ $line['variant_id'] }}"><td><strong>{{ $line['product_name'] }}</strong><small class="block text-[var(--kok-muted)]" dir="ltr">{{ $line['sku'] }}</small></td><td><input wire:model.live.debounce.250ms="lines.{{ $index }}.quantity" inputmode="decimal" dir="ltr" class="kok-input w-36">@error("lines.$index.quantity")<span class="text-xs text-red-600">{{ $message }}</span>@enderror</td><td><input wire:model.live.debounce.250ms="lines.{{ $index }}.unit_cost" inputmode="decimal" dir="ltr" class="kok-input w-40">@error("lines.$index.unit_cost")<span class="text-xs text-red-600">{{ $message }}</span>@enderror</td><td dir="ltr">{{ number_format((float) $this->lineTotal($index), 2) }} {{ $currency }}</td><td><button type="button" wire:click="removeLine({{ $index }})" class="kok-btn kok-btn-danger">إزالة</button></td></tr>
                @empty<tr><td colspan="5"><x-empty-state title="لا توجد بنود" description="ابحث عن صنف وأضفه إلى الفاتورة."/></td></tr>@endforelse
            </tbody></table></div>
            @error('lines')<p class="mt-3 text-sm text-red-600">{{ $message }}</p>@enderror
            <div class="mt-5 grid gap-4 border-t pt-5 md:grid-cols-3"><label class="kok-field"><span class="kok-label">خصم المستند</span><input wire:model.live.debounce.250ms="discountTotal" inputmode="decimal" dir="ltr" class="kok-input">@error('discountTotal')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">الضريبة</span><input wire:model.live.debounce.250ms="taxTotal" inputmode="decimal" dir="ltr" class="kok-input"></label><label class="kok-field"><span class="kok-label">الشحن</span><input wire:model.live.debounce.250ms="shippingTotal" inputmode="decimal" dir="ltr" class="kok-input"></label></div>
            <div class="mt-5 flex justify-end"><div class="min-w-64 rounded-xl bg-[var(--kok-surface-2)] px-6 py-4 text-end"><div class="flex justify-between gap-6 text-xs text-[var(--kok-muted)]"><span>الإجمالي الفرعي</span><span dir="ltr">{{ number_format((float) $this->subtotal, 2) }}</span></div><p class="mt-2 text-xs text-[var(--kok-muted)]">الإجمالي النهائي</p><p class="text-2xl font-black" dir="ltr">{{ number_format((float) $this->grandTotal, 2) }} {{ $currency }}</p></div></div>
        </section>

        <section class="kok-card p-5"><label class="kok-field"><span class="kok-label">ملاحظات</span><textarea wire:model="notes" rows="3" class="kok-input"></textarea></label></section>
        <section class="kok-card space-y-4 p-5">
            <div><h2 class="font-black">الاعتماد ودفع المورد</h2><p class="text-sm text-[var(--kok-muted)]">يمكن اعتماد الشراء على الحساب دون دفع. سجّل دفعة فقط بعد خروج المال فعلياً من الخزينة المحددة.</p></div>
            <label class="kok-field max-w-xl"><span class="kok-label">الإجراء</span><select wire:model.live="completionAction" class="kok-input"><option value="draft">حفظ مسودة</option><option value="post">اعتماد دون دفع</option><option value="post_pay">اعتماد وتسجيل دفعة فعلية</option><option value="post_print">اعتماد ثم طباعة حرارية</option><option value="post_pay_print">اعتماد ودفع ثم طباعة حرارية</option></select></label>
            @if($completionAction !== 'draft')
                <label class="flex items-start gap-3 text-sm"><input type="checkbox" wire:model="goodsReceivedAndControlTransferred" class="mt-1"><span>أؤكد استلام البضاعة فعلياً وانتقال السيطرة عليها. سيُزاد المخزون وتُثبت ذمة المورد مرة واحدة.</span></label>
                @error('goodsReceivedAndControlTransferred')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            @endif
            @if(in_array($completionAction, ['post_pay', 'post_pay_print'], true))
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <label class="kok-field"><span class="kok-label">المبلغ المدفوع فعلياً *</span><input wire:model.live.debounce.250ms="paymentAmount" inputmode="decimal" dir="ltr" class="kok-input" required>@error('paymentAmount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">الخزينة المصروفة منها *</span><select wire:model="treasuryAccountId" class="kok-input" required><option value="">اختر الخزينة</option>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} — {{ $account->currency_code }}</option>@endforeach</select>@error('treasuryAccountId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">وسيلة الدفع *</span><select wire:model="paymentMethod" class="kok-input">@foreach($paymentMethods as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">تسمية الليرة المدفوعة عند استخدام خزينة SYP</span><select wire:model="paymentDenomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select></label>
                    <label class="kok-field"><span class="kok-label">تاريخ الدفع *</span><input type="datetime-local" wire:model="paymentDate" class="kok-input" required></label>
                    <label class="kok-field"><span class="kok-label">مرجع الدفع</span><input wire:model="paymentReference" class="kok-input" maxlength="255"></label>
                    <label class="kok-field sm:col-span-2 xl:col-span-3"><span class="kok-label">ملاحظات الدفع</span><input wire:model="paymentNotes" class="kok-input" maxlength="1000"></label>
                </div>
            @endif
            <div class="grid gap-3 border-t border-[var(--kok-border)] pt-4 text-sm sm:grid-cols-3" role="status" aria-live="polite">
                <p><span class="block text-[var(--kok-muted)]">الإجمالي النهائي</span><strong dir="ltr">{{ $this->grandTotal }} {{ $currency }}</strong></p>
                <p><span class="block text-[var(--kok-muted)]">المدفوع الآن</span><strong dir="ltr">{{ $this->paymentPreview['paid'] }} {{ $currency }}</strong></p>
                <p><span class="block text-[var(--kok-muted)]">{{ $this->paymentPreview['status'] }} · المتبقي</span><strong dir="ltr">{{ $this->paymentPreview['remaining'] }} {{ $currency }}</strong></p>
            </div>
        </section>
        <div class="flex flex-wrap justify-end gap-2"><a href="{{ route('admin.purchases.index') }}" wire:navigate class="kok-btn kok-btn-secondary">إلغاء</a><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled"><span wire:loading.remove>{{ $completionAction === 'draft' ? 'حفظ المسودة' : 'تنفيذ الاعتماد' }}</span><span wire:loading>جارٍ التنفيذ…</span></button></div>
    </form>
</div>
