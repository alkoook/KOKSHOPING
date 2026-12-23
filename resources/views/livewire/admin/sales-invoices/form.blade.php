<div class="space-y-6">
    <x-page-header :title="$editingInvoiceId ? 'تصحيح مسودة البيع' : 'فاتورة بيع جديدة'" description="اختر بيعاً مباشراً للقبض الكامل عند الاعتماد، أو اربط الفاتورة بعميل للبيع الجزئي والآجل.">
        <a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة للمبيعات</a>
    </x-page-header>

    <form wire:submit="save" class="space-y-6">
        <section class="kok-card grid gap-4 p-5 md:grid-cols-2 xl:grid-cols-4">
            <label class="kok-field">
                <span class="kok-label">العميل</span>
                <select wire:model="customerId" class="kok-input">
                    <option value="">بيع مباشر</option>
                    @foreach($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                    @endforeach
                </select>
            </label>
            <label class="kok-field">
                <span class="kok-label">المستودع *</span>
                <select wire:model="warehouseId" class="kok-input">
                    <option value="">اختر</option>
                    @foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach
                </select>
                @error('warehouseId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
            </label>
            <label class="kok-field"><span class="kok-label">التاريخ *</span><input type="date" wire:model="invoiceDate" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">العملة *</span><select wire:model.live="currency" class="kok-input">@foreach($currencies as $currencyOption)<option value="{{ $currencyOption->code }}">{{ $currencyOption->code }} · {{ $currencyOption->name }}</option>@endforeach</select></label>
            @if($currency === 'SYP')
                <label class="kok-field"><span class="kok-label">تسمية الليرة *</span><select wire:model="sypDenomination" class="kok-input"><option value="">اختر التسمية التاريخية</option><option value="old">الليرة القديمة</option><option value="new">الليرة الجديدة</option></select>@error('sypDenomination')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
            @endif
        </section>

        <section class="kok-card p-5">
            <div class="mb-4">
                <h2 class="font-black">بنود الفاتورة</h2>
                <p class="text-xs text-[var(--kok-muted)]">ابحث بالاسم أو SKU أو الباركود. تظهر أول 20 نتيجة فقط.</p>
            </div>
            <x-admin.product-entry-search :variants="$variants" :currency="$currency" price-mode="sale" />
            <div class="mt-5 overflow-x-auto">
                <table class="kok-table min-w-[760px]">
                    <thead><tr><th>الصنف</th><th>الكمية</th><th>سعر الوحدة</th><th>الإجمالي</th><th></th></tr></thead>
                    <tbody>
                        @forelse($lines as $index => $line)
                            <tr wire:key="sale-line-{{ $index }}-{{ $line['variant_id'] }}">
                                <td><strong>{{ $line['product_name'] }}</strong><small class="block text-[var(--kok-muted)]" dir="ltr">{{ $line['sku'] }}</small></td>
                                <td><input wire:model.live.debounce.250ms="lines.{{ $index }}.quantity" inputmode="decimal" dir="ltr" class="kok-input w-36">@error("lines.$index.quantity")<span class="text-xs text-red-600">{{ $message }}</span>@enderror</td>
                                <td><input wire:model.live.debounce.250ms="lines.{{ $index }}.unit_price" inputmode="decimal" dir="ltr" class="kok-input w-40">@error("lines.$index.unit_price")<span class="text-xs text-red-600">{{ $message }}</span>@enderror</td>
                                <td dir="ltr">{{ number_format((float) $this->lineTotal($index), 2) }} {{ $currency }}</td>
                                <td><button type="button" wire:click="removeLine({{ $index }})" class="kok-btn kok-btn-danger">إزالة</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="5"><x-empty-state title="لا توجد بنود" description="ابحث عن صنف وأضفه إلى الفاتورة."/></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @error('lines')<p class="mt-3 text-sm text-red-600">{{ $message }}</p>@enderror

            <div class="mt-5 grid gap-4 border-t pt-5 md:grid-cols-3"><label class="kok-field"><span class="kok-label">خصم المستند</span><input wire:model.live.debounce.250ms="discountTotal" inputmode="decimal" dir="ltr" class="kok-input">@error('discountTotal')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><label class="kok-field"><span class="kok-label">الضريبة</span><input wire:model.live.debounce.250ms="taxTotal" inputmode="decimal" dir="ltr" class="kok-input"></label><label class="kok-field"><span class="kok-label">الشحن</span><input wire:model.live.debounce.250ms="shippingTotal" inputmode="decimal" dir="ltr" class="kok-input"></label></div>
            <div class="mt-5 flex justify-end"><div class="min-w-64 rounded-xl bg-[var(--kok-surface-2)] px-6 py-4 text-end"><div class="flex justify-between gap-6 text-xs text-[var(--kok-muted)]"><span>الإجمالي الفرعي</span><span dir="ltr">{{ number_format((float) $this->subtotal, 2) }}</span></div><p class="mt-2 text-xs text-[var(--kok-muted)]">الإجمالي النهائي</p><p class="text-2xl font-black" dir="ltr">{{ number_format((float) $this->grandTotal, 2) }} {{ $currency }}</p></div></div>
        </section>

        <section class="kok-card p-5"><label class="kok-field"><span class="kok-label">ملاحظات</span><textarea wire:model="notes" rows="3" class="kok-input"></textarea></label></section>
        <div class="flex justify-end gap-2"><a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">إلغاء</a><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled"><span wire:loading.remove>{{ $editingInvoiceId ? 'حفظ التصحيح' : 'حفظ المسودة' }}</span><span wire:loading>جارٍ الحفظ…</span></button></div>
    </form>
</div>
