<div class="space-y-6">
    <x-page-header :title="$invoice->invoice_number" description="فاتورة بيع قابلة للتتبع: بنود، مخزون، دفعات، مرتجعات، وقيم تكلفة تاريخية.">
        <div class="flex flex-wrap gap-2 print:hidden">
            <button type="button" x-on:click="window.print()" class="kok-btn kok-btn-secondary">طباعة</button>
            <a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة</a>
            @if($invoice->status === \App\Enums\DocumentStatus::Draft && auth()->user()->can('sales.create'))
                <button wire:click="post" wire:confirm="اعتماد الفاتورة وخصم المخزون؟" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">اعتماد الفاتورة</button>
            @endif
        </div>
    </x-page-header>
    @error('invoice')<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-600">{{ $message }}</div>@enderror

    <section class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-5">
        <div><p class="text-xs text-[var(--kok-muted)]">الحالة</p><p class="mt-1 font-black">{{ $invoice->status->value }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">العميل</p><p class="mt-1 font-black">{{ $invoice->customer?->name ?? 'بيع مباشر' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">المستودع</p><p class="mt-1 font-black">{{ $invoice->warehouse->name }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">التاريخ</p><p class="mt-1 font-black" dir="ltr">{{ $invoice->invoice_date->format('Y-m-d') }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">المنشئ</p><p class="mt-1 font-black">{{ $invoice->creator->name }}</p></div>
    </section>

    <section class="kok-table-wrap"><table class="kok-table"><thead><tr><th>الصنف</th><th>SKU</th><th>الكمية</th><th>السعر</th><th>تكلفة محفوظة</th><th>الإجمالي</th><th>الربح</th></tr></thead><tbody>
        @foreach($invoice->items as $item)<tr><td class="font-extrabold">{{ $item->product_name }}</td><td dir="ltr">{{ $item->sku }}</td><td dir="ltr">{{ $item->quantity }}</td><td dir="ltr">{{ number_format((float)$item->unit_price, 2) }}</td><td dir="ltr">{{ number_format((float)$item->unit_cost_snapshot, 2) }}</td><td dir="ltr">{{ number_format((float)$item->line_total, 2) }}</td><td dir="ltr">{{ number_format((float)$item->line_profit, 2) }}</td></tr>@endforeach
    </tbody><tfoot><tr><th colspan="5">الإجمالي الفرعي</th><th colspan="2" dir="ltr">{{ number_format((float)$invoice->subtotal, 2) }}</th></tr>@if(bccomp($invoice->discount_total, '0', 4) !== 0)<tr><th colspan="5">الخصم</th><th colspan="2" dir="ltr">−{{ number_format((float)$invoice->discount_total, 2) }}</th></tr>@endif @if(bccomp($invoice->tax_total, '0', 4) !== 0)<tr><th colspan="5">الضريبة</th><th colspan="2" dir="ltr">{{ number_format((float)$invoice->tax_total, 2) }}</th></tr>@endif @if(bccomp($invoice->shipping_total, '0', 4) !== 0)<tr><th colspan="5">الشحن</th><th colspan="2" dir="ltr">{{ number_format((float)$invoice->shipping_total, 2) }}</th></tr>@endif<tr><th colspan="5">الإجمالي النهائي</th><th colspan="2" dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }} {{ $invoice->currency }}</th></tr></tfoot></table></section>

    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">إجمالي الفاتورة</p><p class="mt-2 text-2xl font-black" dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }}</p></article>
        <article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المدفوع</p><p class="mt-2 text-2xl font-black text-emerald-600" dir="ltr">{{ number_format((float)$invoice->paid_total, 2) }}</p></article>
        <article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المردود ماليًا</p><p class="mt-2 text-2xl font-black text-amber-600" dir="ltr">{{ number_format((float)$invoice->refunded_total, 2) }}</p></article>
        <article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المتبقي</p><p class="mt-2 text-2xl font-black" dir="ltr">{{ number_format((float)bcsub($invoice->grand_total, $invoice->paid_total, 4), 2) }}</p></article>
    </section>

    @if($invoice->status !== \App\Enums\DocumentStatus::Cancelled && auth()->user()->can('sales.create'))
        <form wire:submit="cancelInvoice" class="kok-card flex flex-col gap-3 border-red-500/25 p-5 sm:flex-row sm:items-end print:hidden"><label class="kok-field flex-1"><span class="kok-label">سبب الإلغاء *</span><input wire:model="cancellationReason" class="kok-input" placeholder="سبب واضح وقابل للتدقيق">@error('cancellationReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><button class="kok-btn kok-btn-danger" wire:confirm="تأكيد إلغاء الفاتورة؟ سيعكس المخزون إن كانت معتمدة." wire:loading.attr="disabled">إلغاء الفاتورة</button></form>
    @elseif($invoice->status === \App\Enums\DocumentStatus::Cancelled)
        <div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-700 dark:text-red-300"><strong>فاتورة ملغاة:</strong> {{ $invoice->cancellation_reason }}</div>
    @endif

    @if($invoice->status === \App\Enums\DocumentStatus::Posted)
        <div class="grid gap-6 xl:grid-cols-2 print:hidden">
            @can('sales.create')
                <form wire:submit="recordPayment" class="kok-card grid gap-4 p-5 sm:grid-cols-2">
                    <div class="sm:col-span-2"><h2 class="font-black">تسجيل دفعة واردة</h2><p class="text-xs text-[var(--kok-muted)]">لا يمكن أن تتجاوز الرصيد المتبقي.</p></div>
                    <label class="kok-field"><span class="kok-label">المبلغ</span><input wire:model="paymentAmount" inputmode="decimal" dir="ltr" class="kok-input">@error('paymentAmount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">الطريقة</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)<option value="{{ $method->value }}">{{ $method->value }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">التاريخ</span><input type="datetime-local" wire:model="paymentDate" class="kok-input"></label>
                    <label class="kok-field"><span class="kok-label">المرجع</span><input wire:model="paymentReference" class="kok-input"></label>
                    <label class="kok-field sm:col-span-2"><span class="kok-label">ملاحظات</span><input wire:model="paymentNotes" class="kok-input"></label>
                    <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">تسجيل الدفعة</button>
                </form>
            @endcan

            @can('sales.refund')
                <form wire:submit="refund" class="kok-card grid gap-4 p-5 sm:grid-cols-2">
                    <div class="sm:col-span-2"><h2 class="font-black">رد مبلغ</h2><p class="text-xs text-[var(--kok-muted)]">يسجل حركة مالية خارجة منفصلة ولا يغيّر المخزون.</p></div>
                    <label class="kok-field"><span class="kok-label">المبلغ</span><input wire:model="refundAmount" inputmode="decimal" dir="ltr" class="kok-input">@error('refundAmount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">الطريقة</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)<option value="{{ $method->value }}">{{ $method->value }}</option>@endforeach</select></label>
                    <p class="text-xs text-[var(--kok-muted)] sm:col-span-2">يستخدم التاريخ والمرجع والملاحظات المدخلة في نموذج الدفعة المجاور.</p>
                    <button class="kok-btn kok-btn-danger sm:col-span-2" wire:confirm="تأكيد رد المبلغ؟" wire:loading.attr="disabled">تسجيل رد المبلغ</button>
                </form>
            @endcan
        </div>

        @can('sales.refund')
            <form wire:submit="createReturn" class="kok-card p-5 print:hidden">
                <h2 class="font-black">مرتجع أصناف</h2><p class="mb-4 text-xs text-[var(--kok-muted)]">يعيد الكمية للمخزون. رد الأموال عملية مالية منفصلة أعلاه.</p>
                <div class="overflow-x-auto"><table class="kok-table"><thead><tr><th>الصنف</th><th>المباع</th><th>كمية المرتجع الآن</th></tr></thead><tbody>@foreach($invoice->items as $item)<tr><td>{{ $item->product_name }}</td><td dir="ltr">{{ $item->quantity }}</td><td><input wire:model="returnQuantities.{{ $item->id }}" inputmode="decimal" dir="ltr" class="kok-input w-40" placeholder="0"></td></tr>@endforeach</tbody></table></div>
                @error('returnQuantities')<p class="mt-3 text-sm text-red-600">{{ $message }}</p>@enderror
                <label class="kok-field mt-4"><span class="kok-label">سبب المرتجع *</span><input wire:model="returnReason" class="kok-input">@error('returnReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                <button class="kok-btn kok-btn-danger mt-4" wire:confirm="اعتماد المرتجع وإعادة المخزون؟" wire:loading.attr="disabled">اعتماد المرتجع</button>
            </form>
        @endcan
    @endif

    <div class="grid gap-6 xl:grid-cols-2">
        <section class="kok-card p-5"><h2 class="mb-4 font-black">سجل الدفعات</h2><div class="space-y-3">@forelse($invoice->payments->sortByDesc('paid_at') as $payment)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3"><div><strong>{{ $payment->payment_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $payment->method->value }} · {{ $payment->paid_at->format('Y-m-d H:i') }} · {{ $payment->creator->name }}</p></div><span @class(['font-black','text-emerald-600'=>$payment->direction==='incoming','text-red-600'=>$payment->direction==='outgoing']) dir="ltr">{{ $payment->direction === 'outgoing' ? '−' : '+' }}{{ number_format((float)$payment->amount, 2) }}</span></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد دفعات.</p>@endforelse</div></section>
        <section class="kok-card p-5"><h2 class="mb-4 font-black">المرتجعات</h2><div class="space-y-3">@forelse($invoice->returns->sortByDesc('id') as $return)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3"><div><strong>{{ $return->return_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $return->return_date->format('Y-m-d') }} · {{ $return->reason }}</p></div><span class="font-black" dir="ltr">{{ number_format((float)$return->total, 2) }}</span></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد مرتجعات.</p>@endforelse</div></section>
    </div>
</div>
