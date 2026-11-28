<div class="space-y-6">
    <x-page-header title="فاتورة بيع جديدة" description="أنشئ مسودة بقيم تاريخية واضحة، ثم راجعها واعتمدها لخصم المخزون.">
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
            <div class="relative max-w-2xl">
                <div class="mb-3 flex gap-2">
                    <input wire:model="barcodeInput" wire:keydown.enter.prevent="scanBarcode" autofocus inputmode="none" dir="ltr" class="kok-input min-w-0 flex-1" placeholder="Scan barcode / enter SKU" autocomplete="off">
                    <button type="button" wire:click="scanBarcode" class="kok-btn kok-btn-primary">Scan / Add</button>
                </div>
                @error('barcodeInput')<span class="mb-2 block text-xs text-red-600">{{ $message }}</span>@enderror
                <input wire:model.live.debounce.300ms="variantSearch" class="kok-input" placeholder="ابحث عن منتج أو SKU…" autocomplete="off">
                @error('variantSearch')<span class="text-xs text-red-600">{{ $message }}</span>@enderror
                @if($variantSearch !== '')
                    <div class="absolute inset-x-0 top-full z-20 mt-2 max-h-72 overflow-y-auto rounded-xl border bg-[var(--kok-surface)] p-2 shadow-xl">
                        @forelse($variants as $variant)
                            <button type="button" wire:click="addVariant({{ $variant->id }})" class="flex w-full items-center justify-between rounded-lg px-3 py-2 text-start hover:bg-[var(--kok-surface-2)]">
                                <span><strong>{{ $variant->product->name }}</strong><small class="block text-[var(--kok-muted)]">{{ $variant->options->map(fn ($option) => $option->attribute->name.': '.$option->label)->join(', ') }}</small><small class="block text-[var(--kok-muted)]" dir="ltr">{{ $variant->sku }}{{ $variant->barcode ? ' · '.$variant->barcode : '' }}</small></span>
                                <span dir="ltr">{{ number_format((float) $variant->effectivePrice(), 2) }} {{ $currency }}</span>
                            </button>
                        @empty
                            <p class="p-3 text-sm text-[var(--kok-muted)]">لا توجد نتائج.</p>
                        @endforelse
                    </div>
                @endif
            </div>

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
        <div class="flex justify-end gap-2"><a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">إلغاء</a><button class="kok-btn kok-btn-primary" wire:loading.attr="disabled"><span wire:loading.remove>حفظ المسودة</span><span wire:loading>جارٍ الحفظ…</span></button></div>
    </form>
</div>
