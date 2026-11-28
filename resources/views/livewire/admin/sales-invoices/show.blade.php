<div class="space-y-6">
    <x-page-header :title="$invoice->invoice_number" description="فاتورة بيع قابلة للتتبع: بنود، مخزون، دفعات، مرتجعات، وقيم تكلفة تاريخية.">
        <div class="flex flex-wrap gap-2 print:hidden">
            <button type="button" x-on:click="window.print()" class="kok-btn kok-btn-secondary">طباعة</button>
            <a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة</a>
            @if($invoice->status === \App\Enums\DocumentStatus::Draft && auth()->user()->can('sales.create'))
                <button wire:click="post" wire:loading.attr="disabled" @disabled(! $controlTransferredConfirmed) class="kok-btn kok-btn-primary">اعتماد الفاتورة</button>
            @endif
        </div>
    </x-page-header>
    @include('livewire.admin.invoices.print', ['invoice' => $invoice, 'documentPresentation' => $documentPresentation, 'documentType' => 'sales'])
    @error('invoice')<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-600">{{ $message }}</div>@enderror

    @if($accountingSummary['entry'])
        <section class="kok-card grid gap-3 p-4 text-sm sm:grid-cols-2 xl:grid-cols-4" aria-label="الترحيل المحاسبي">
            <p><span class="text-[var(--kok-muted)]">الحالة المحاسبية:</span> <strong>{{ $accountingSummary['status'] === 'integrity_error' ? 'تعارض يحتاج مراجعة' : ($accountingSummary['status'] === 'reversed' ? 'معكوسة بقيد موثق' : 'مرحّلة') }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">قيد الإيراد والذمم:</span> <strong dir="ltr">{{ $accountingSummary['entry']->entry_number }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">الذمة:</span> <strong>{{ $accountingSummary['receivable']?->item_number ?? 'غير مكتملة' }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">تاريخ / فترة القيد:</span> <strong dir="ltr">{{ $accountingSummary['entry']->entry_date->format('Y-m-d') }} / {{ $accountingSummary['entry']->period?->name }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">القيمة الأصلية:</span> <strong dir="ltr">{{ number_format((float) $invoice->grand_total, 4) }} {{ $invoice->currency }}</strong>@if($invoice->currency === 'SYP') <span>· {{ $invoice->syp_denomination?->value === 'old' ? 'الليرة القديمة' : ($invoice->syp_denomination?->value === 'new' ? 'الليرة الجديدة' : 'التسمية التاريخية غير محددة') }}</span>@endif</p>
            <p><span class="text-[var(--kok-muted)]">قيمة الذمم الوظيفية:</span> <strong dir="ltr">{{ number_format((float) $accountingSummary['functional_receivable_amount'], 4) }} {{ $accountingSummary['functional_currency'] }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">الذمم المتبقية:</span> <strong dir="ltr">{{ number_format((float) ($accountingSummary['receivable']?->outstanding_functional_amount ?? 0), 4) }} {{ $accountingSummary['functional_currency'] }}</strong></p>
            @if($accountingSummary['reversal'])<p><span class="text-[var(--kok-muted)]">قيد العكس:</span> <strong dir="ltr">{{ $accountingSummary['reversal']->entry_number }}</strong></p>@endif
            <p class="text-amber-700 dark:text-amber-300 xl:col-span-4">محاسبة تكلفة البضاعة المباعة (COGS) وأصل المخزون غير مفعّلة في هذه المرحلة.</p>
        </section>
    @elseif($invoice->status !== \App\Enums\DocumentStatus::Draft)
        <section class="kok-card border-amber-500/30 p-4 text-sm" role="status">
            <p class="font-bold">الفاتورة {{ $invoice->status === \App\Enums\DocumentStatus::Cancelled ? 'ملغاة' : 'مرحلة' }} تشغيلياً دون ترحيل محاسبي مرتبط.</p>
            <p class="mt-1 text-[var(--kok-muted)]">سجل تاريخي أو غير مدمج؛ لا ينشأ له قيد رجعي تلقائياً. راجع تاريخه محاسبياً.</p>
            @if($invoice->currency === 'SYP' && $invoice->syp_denomination === null)<p class="mt-1 text-[var(--kok-muted)]">تسمية SYP التاريخية غير محفوظة ولا يجوز استنتاجها.</p>@endif
            <p class="mt-1 text-amber-700 dark:text-amber-300">محاسبة COGS وأصل المخزون غير مفعّلة في هذه المرحلة.</p>
        </section>
    @elseif($accountingSummary['readiness'] && $invoice->status === \App\Enums\DocumentStatus::Draft)
        <section class="kok-card border-amber-500/30 p-4 text-sm" aria-live="polite">
            <p class="font-bold">الجاهزية المحاسبية: {{ $accountingSummary['readiness']['status'] === 'ready' ? 'جاهزة بعد تأكيد التسليم' : 'غير جاهزة' }}</p>
            <p class="mt-1 text-[var(--kok-muted)]">تاريخ الاعتراف المتوقع عند التأكيد: <span dir="ltr">{{ $accountingSummary['readiness']['entry_date'] }}</span> · العملة الوظيفية: {{ $accountingSummary['readiness']['functional_currency'] ?? 'غير معتمدة' }}</p>
            @foreach(array_merge($accountingSummary['readiness']['missing_configuration'], $accountingSummary['readiness']['business_decisions'], $accountingSummary['readiness']['reasons'], $accountingSummary['readiness']['next_actions']) as $issue)
                <p class="mt-1 text-[var(--kok-muted)]">{{ $issue }}</p>
            @endforeach
        </section>
    @endif

    @if($accountingSummary['status'] === 'integrity_error')
        <div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-700 dark:text-red-300" role="alert">مرجع القيد وسجل الذمم غير متطابقين. أوقف أي تسوية واطلب مراجعة محاسبية.</div>
    @endif

    @if($invoice->status === \App\Enums\DocumentStatus::Draft && auth()->user()->can('sales.create'))
        <label class="kok-card flex cursor-pointer items-start gap-3 p-4 text-sm">
            <input type="checkbox" wire:model.live="controlTransferredConfirmed" class="mt-1 size-4 rounded border-[var(--kok-border)]">
            <span>أؤكد أن البضاعة سُلّمت للعميل وأن السيطرة عليها انتقلت إليه. سيؤدي الاعتماد إلى تسجيل الإيراد والذمم وخصم المخزون مرة واحدة.</span>
        </label>
    @endif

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
        @if(auth()->user()->can('sales.create') || auth()->user()->can('accounting.payments.manage'))
            <form wire:submit="recordPayment" class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-3 print:hidden">
                <div class="sm:col-span-2 xl:col-span-3"><h2 class="font-black">تسجيل قبض وربطه بالذمم والخزينة</h2><p class="text-xs text-[var(--kok-muted)]">قيمة الفاتورة: <bdi>{{ number_format((float) $invoice->grand_total, 4) }} {{ $invoice->currency }}</bdi> · المقبوض: <bdi>{{ number_format((float) $invoice->paid_total, 4) }} {{ $invoice->currency }}</bdi> · المتبقي محاسبياً: <bdi>{{ number_format((float) ($accountingSummary['receivable']?->outstanding_amount ?? 0), 4) }} {{ $invoice->currency }}</bdi></p></div>
                @if($accountingSummary['status'] !== 'recognized' || $accountingSummary['receivable'] === null)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm" role="status">لا يمكن تسجيل دفعة محاسبية لهذه الفاتورة؛ لا يوجد رصيد ذمم معترف به ومرتبط بقيد صالح. الفواتير التاريخية تحتاج إلى مطابقة مستقلة، ولا تُرحّل تلقائياً.</div>
                @elseif(bccomp((string) $accountingSummary['receivable']->outstanding_amount, '0', 4) <= 0)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm">تمت تسوية الذمم المحاسبية لهذه الفاتورة.</div>
                @else
                    <label class="kok-field"><span class="kok-label">حساب الخزينة</span><select wire:model.live="treasuryAccountId" class="kok-input" required>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }} · {{ $account->type->value }}</option>@endforeach</select>@error('treasuryAccountId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">المبلغ المقبوض بعملة الحساب</span><input wire:model="paymentAmount" inputmode="decimal" dir="ltr" class="kok-input" required>@error('paymentAmount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    @if($treasuryAccounts->firstWhere('id', (int) $treasuryAccountId)?->currency_code === 'SYP')
                        <label class="kok-field"><span class="kok-label">تسمية الليرة المقبوضة</span><select wire:model="paymentDenomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select>@error('paymentDenomination')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    @endif
                    <label class="kok-field"><span class="kok-label">طريقة القبض</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">التاريخ والوقت</span><input type="datetime-local" wire:model="paymentDate" class="kok-input" required>@error('paymentDate')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">مرجع القبض</span><input wire:model="paymentReference" class="kok-input" maxlength="255"></label>
                    <label class="kok-field sm:col-span-2 xl:col-span-3"><span class="kok-label">ملاحظات</span><input wire:model="paymentNotes" class="kok-input" maxlength="1000"></label>
                    @if($paymentRatePreview)
                        <div class="sm:col-span-2 xl:col-span-3 rounded-xl bg-[var(--kok-surface-2)] p-3 text-xs text-[var(--kok-muted)]">
                            @if($paymentRatePreview['functional_rate'])<p>سعر العملة الوظيفية: 1 {{ $paymentRatePreview['functional_rate']->base_currency_code }} = {{ $paymentRatePreview['functional_rate']->rate }} {{ $paymentRatePreview['functional_rate']->quote_currency_code }} · {{ $paymentRatePreview['functional_rate']->effective_on->format('Y-m-d') }} · {{ $paymentRatePreview['functional_rate']->source }}</p>@endif
                            @if($paymentRatePreview['settlement_rate'])<p>سعر تخصيص الفاتورة: 1 {{ $paymentRatePreview['settlement_rate']->base_currency_code }} = {{ $paymentRatePreview['settlement_rate']->rate }} {{ $paymentRatePreview['settlement_rate']->quote_currency_code }} · {{ $paymentRatePreview['settlement_rate']->effective_on->format('Y-m-d') }} · {{ $paymentRatePreview['settlement_rate']->source }}</p>@endif
                            @if($paymentRatePreview['functional_error'] || $paymentRatePreview['settlement_error'])<p class="text-amber-700 dark:text-amber-300">{{ $paymentRatePreview['functional_error'] ?? $paymentRatePreview['settlement_error'] }}</p>@endif
                        </div>
                    @endif
                    @error('paymentAmount')<p class="sm:col-span-2 xl:col-span-3 text-sm text-red-600">{{ $message }}</p>@enderror
                    <button class="kok-btn kok-btn-primary sm:col-span-2 xl:col-span-3" wire:loading.attr="disabled">تسجيل القبض والقيد والتخصيص</button>
                @endif
            </form>
        @endif

        @can('sales.refund')
            <form wire:submit="createReturn" class="kok-card p-5 print:hidden">
                <h2 class="font-black">مرتجع أصناف</h2><p class="mb-4 text-xs text-[var(--kok-muted)]">يعيد الكمية للمخزون. لا يُنفّذ رد نقدي حتى يتوفر مسار إشعار دائن واسترداد معتمد.</p>
                <div class="overflow-x-auto"><table class="kok-table"><thead><tr><th>الصنف</th><th>المباع</th><th>كمية المرتجع الآن</th></tr></thead><tbody>@foreach($invoice->items as $item)<tr><td>{{ $item->product_name }}</td><td dir="ltr">{{ $item->quantity }}</td><td><input wire:model="returnQuantities.{{ $item->id }}" inputmode="decimal" dir="ltr" class="kok-input w-40" placeholder="0"></td></tr>@endforeach</tbody></table></div>
                @error('returnQuantities')<p class="mt-3 text-sm text-red-600">{{ $message }}</p>@enderror
                <label class="kok-field mt-4"><span class="kok-label">سبب المرتجع *</span><input wire:model="returnReason" class="kok-input">@error('returnReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                <button class="kok-btn kok-btn-danger mt-4" wire:confirm="اعتماد المرتجع وإعادة المخزون؟" wire:loading.attr="disabled">اعتماد المرتجع</button>
            </form>
        @endcan
    @endif

    <div class="grid gap-6 xl:grid-cols-2">
        <section class="kok-card p-5"><h2 class="mb-4 font-black">سجل الدفعات والتخصيصات</h2><div class="space-y-3">
            @forelse($invoice->payments->sortByDesc('paid_at') as $payment)
                <div class="rounded-xl bg-[var(--kok-surface-2)] p-3"><div class="flex items-center justify-between gap-3"><div><strong>{{ $payment->payment_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $payment->method->label() }} · {{ $payment->paid_at->format('Y-m-d H:i') }} · {{ $payment->creator->name }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $payment->settlementPayment?->treasuryAccount?->name ?? 'سجل تاريخي غير مربوط بالخزينة المحاسبية' }} · {{ $payment->currency }} · {{ $payment->status->label() }}</p>@if($payment->reference)<p class="text-xs">المرجع: {{ $payment->reference }}</p>@endif</div><span @class(['font-black','text-emerald-600'=>$payment->direction==='incoming','text-red-600'=>$payment->direction==='outgoing']) dir="ltr">{{ $payment->direction === 'outgoing' ? '−' : '+' }}{{ number_format((float)$payment->amount, 4) }} {{ $payment->currency }}</span></div></div>
            @empty<p class="text-sm text-[var(--kok-muted)]">لا توجد دفعات مسجلة.</p>@endforelse
            @foreach($paymentAllocations as $allocation)
                <div class="rounded-xl border border-[var(--kok-border)] p-3 text-sm"><div class="flex flex-wrap justify-between gap-2"><strong>تخصيص {{ $allocation->payment->operationalPayment?->payment_number ?? $allocation->payment->payment_number }}</strong><span dir="ltr">{{ number_format((float) $allocation->document_amount, 4) }} {{ $invoice->currency }}</span></div><p class="mt-1 text-xs text-[var(--kok-muted)]">المقابل المدفوع: <bdi>{{ number_format((float) $allocation->payment_amount, 4) }} {{ $allocation->payment->currency_code }}</bdi> · {{ $allocation->allocated_on->format('Y-m-d') }} · القيد {{ $allocation->journalEntry?->entry_number ?? 'غير متاح' }}</p>@if(bccomp((string) $allocation->realized_fx_gain, '0', 4) > 0 || bccomp((string) $allocation->realized_fx_loss, '0', 4) > 0)<p class="text-xs">فرق محقق: ربح {{ $allocation->realized_fx_gain }} / خسارة {{ $allocation->realized_fx_loss }} {{ $accountingSummary['functional_currency'] }}</p>@endif</div>
            @endforeach
        </div></section>
        <section class="kok-card p-5"><h2 class="mb-4 font-black">المرتجعات</h2><div class="space-y-3">@forelse($invoice->returns->sortByDesc('id') as $return)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3"><div><strong>{{ $return->return_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $return->return_date->format('Y-m-d') }} · {{ $return->reason }}</p></div><span class="font-black" dir="ltr">{{ number_format((float)$return->total, 2) }}</span></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد مرتجعات.</p>@endforelse</div></section>
    </div>
</div>
