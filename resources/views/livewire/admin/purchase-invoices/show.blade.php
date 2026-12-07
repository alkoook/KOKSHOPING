<div class="space-y-6">
    <x-page-header :title="$invoice->invoice_number" description="فاتورة شراء مترابطة مع المورد والمخزون والدفعات والمرتجعات.">
        <div class="flex flex-wrap gap-2 print:hidden"><button type="button" x-on:click="window.print()" class="kok-btn kok-btn-secondary">طباعة</button><a href="{{ route('admin.purchases.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة</a></div>
    </x-page-header>
    @include('livewire.admin.invoices.print', ['invoice' => $invoice, 'documentPresentation' => $documentPresentation, 'documentType' => 'purchases'])
    @error('invoice')<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-600">{{ $message }}</div>@enderror
    @if($invoice->status === \App\Enums\DocumentStatus::Draft && auth()->user()->can('purchases.create'))
        <section class="kok-card space-y-4 p-5 print:hidden">
            <div><h2 class="font-black">اعتماد الفاتورة والاستلام</h2><p class="mt-1 text-sm text-[var(--kok-muted)]">الاعتماد يسجل الاستلام التشغيلي ويثبت أصل المخزون وذمة المورد في قيد واحد. لا يوجد مسار مستقل لاستلام البضاعة حالياً.</p></div>
            @if($accountingOverview['readiness']['status'] !== 'ready')
                <div class="rounded-xl border border-amber-500/30 bg-amber-500/10 p-4 text-sm"><strong>الفاتورة غير جاهزة للترحيل:</strong><ul class="mt-2 list-inside list-disc space-y-1">@foreach(array_merge($accountingOverview['readiness']['missing_configuration'], $accountingOverview['readiness']['business_decisions']) as $issue)<li>{{ $issue }}</li>@endforeach</ul><p class="mt-2">الإجراء التالي: {{ implode(' ', $accountingOverview['readiness']['next_actions']) }}</p></div>
            @endif
            <label class="flex items-start gap-3 text-sm"><input type="checkbox" wire:model="goodsReceivedAndControlTransferred" class="mt-1 rounded"><span>أؤكد أن البضاعة استُلمت وفُحصت وأن السيطرة عليها انتقلت إلى المنشأة.</span></label>
            @error('goodsReceivedAndControlTransferred')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
            <button wire:click="post" wire:loading.attr="disabled" @disabled(! $goodsReceivedAndControlTransferred || $accountingOverview['readiness']['status'] !== 'ready') class="kok-btn kok-btn-primary">اعتماد الفاتورة والاستلام</button>
        </section>
    @endif
    <section class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-5"><div><p class="text-xs text-[var(--kok-muted)]">الحالة</p><p class="mt-1 font-black">{{ $invoice->status->value }}</p></div><div><p class="text-xs text-[var(--kok-muted)]">المورد</p><p class="mt-1 font-black">{{ $invoice->supplier?->name ?? 'مورد غير متاح' }}</p></div><div><p class="text-xs text-[var(--kok-muted)]">المستودع</p><p class="mt-1 font-black">{{ $invoice->warehouse->name }}</p></div><div><p class="text-xs text-[var(--kok-muted)]">التاريخ</p><p class="mt-1 font-black" dir="ltr">{{ $invoice->invoice_date->format('Y-m-d') }}</p></div><div><p class="text-xs text-[var(--kok-muted)]">رقم المورد</p><p class="mt-1 font-black" dir="ltr">{{ $invoice->supplier_invoice_number ?: '—' }}</p></div></section>
    <section class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-4">
        <div><p class="text-xs text-[var(--kok-muted)]">الاعتراف المحاسبي</p><p class="mt-1 font-black">{{ match($accountingOverview['status']) { 'recognized' => 'مرحّل', 'reversed' => 'معكوس', 'integrity_error' => 'يتطلب مراجعة', 'pending' => 'بانتظار الاعتماد', 'legacy_or_unintegrated' => 'فاتورة تاريخية / غير مرتبطة', default => 'غير معروف' } }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">حساب المورد المفتوح</p><p class="mt-1 font-black" dir="ltr">{{ $accountingOverview['payable']?->item_number ?? '—' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">قيد اليومية</p><p class="mt-1 font-black" dir="ltr">{{ $accountingOverview['entry']?->entry_number ?? '—' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">تاريخ القيد / الفترة</p><p class="mt-1 font-black" dir="ltr">{{ $accountingOverview['entry']?->entry_date?->format('Y-m-d') ?? '—' }} · {{ $accountingOverview['entry']?->period?->name ?? '—' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">قيمة الذمة بالعملة الوظيفية</p><p class="mt-1 font-black" dir="ltr">{{ $accountingOverview['functional_amount'] ?? '—' }} {{ $accountingOverview['functional_currency'] ?? '' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">عملة المستند / التسمية</p><p class="mt-1 font-black" dir="ltr">{{ $invoice->currency }}{{ $invoice->currency === 'SYP' ? ' · '.match($invoice->syp_denomination?->value) { 'old' => 'ليرة قديمة', 'new' => 'ليرة جديدة', default => 'تسمية غير معروفة تاريخياً' } : '' }}</p></div>
        <div><p class="text-xs text-[var(--kok-muted)]">قيمة المخزون المثبتة</p><p class="mt-1 font-black">{{ $accountingOverview['status'] === 'recognized' ? 'مثبتة بالقيد المرتبط' : ($accountingOverview['status'] === 'reversed' ? 'عُكست بالقيد المرتبط' : 'غير مثبتة محاسبياً') }}</p></div>
    </section>
    <section class="kok-table-wrap"><table class="kok-table"><thead><tr><th>الصنف</th><th>SKU</th><th>الكمية</th><th>التكلفة</th><th>الإجمالي</th></tr></thead><tbody>@foreach($invoice->items as $item)<tr><td class="font-extrabold">{{ $item->product_name }}</td><td dir="ltr">{{ $item->sku }}</td><td dir="ltr">{{ $item->quantity }}</td><td dir="ltr">{{ number_format((float)$item->unit_cost, 2) }}</td><td dir="ltr">{{ number_format((float)$item->line_total, 2) }}</td></tr>@endforeach</tbody><tfoot><tr><th colspan="4">الإجمالي الفرعي</th><th dir="ltr">{{ number_format((float)$invoice->subtotal, 2) }}</th></tr>@if(bccomp($invoice->discount_total, '0', 4) !== 0)<tr><th colspan="4">الخصم</th><th dir="ltr">−{{ number_format((float)$invoice->discount_total, 2) }}</th></tr>@endif @if(bccomp($invoice->tax_total, '0', 4) !== 0)<tr><th colspan="4">الضريبة</th><th dir="ltr">{{ number_format((float)$invoice->tax_total, 2) }}</th></tr>@endif @if(bccomp($invoice->shipping_total, '0', 4) !== 0)<tr><th colspan="4">الشحن</th><th dir="ltr">{{ number_format((float)$invoice->shipping_total, 2) }}</th></tr>@endif<tr><th colspan="4">الإجمالي النهائي</th><th dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }} {{ $invoice->currency }}</th></tr></tfoot></table></section>
    <section class="grid gap-4 sm:grid-cols-3"><article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">إجمالي الفاتورة</p><p class="mt-2 text-2xl font-black" dir="ltr">{{ number_format((float)$invoice->grand_total, 2) }}</p></article><article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المدفوع</p><p class="mt-2 text-2xl font-black text-emerald-600" dir="ltr">{{ number_format((float)$invoice->paid_total, 2) }}</p></article><article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المتبقي</p><p class="mt-2 text-2xl font-black" dir="ltr">{{ number_format((float)bcsub($invoice->grand_total, $invoice->paid_total, 4), 2) }}</p></article></section>
    @if($invoice->status !== \App\Enums\DocumentStatus::Cancelled && auth()->user()->can('purchases.create'))<form wire:submit="cancelInvoice" class="kok-card flex flex-col gap-3 border-red-500/25 p-5 sm:flex-row sm:items-end print:hidden"><label class="kok-field flex-1"><span class="kok-label">سبب الإلغاء *</span><input wire:model="cancellationReason" class="kok-input" placeholder="سبب واضح وقابل للتدقيق">@error('cancellationReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><button class="kok-btn kok-btn-danger" wire:confirm="تأكيد إلغاء الفاتورة؟ سيعكس المخزون إن كانت معتمدة." wire:loading.attr="disabled">إلغاء الفاتورة</button></form>@elseif($invoice->status === \App\Enums\DocumentStatus::Cancelled)<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-700 dark:text-red-300"><strong>فاتورة ملغاة:</strong> {{ $invoice->cancellation_reason }}</div>@endif

    @if($invoice->status === \App\Enums\DocumentStatus::Posted)
        @if(auth()->user()->can('purchases.create') || auth()->user()->can('accounting.payments.manage'))
            <form wire:submit="recordPayment" class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-3 print:hidden">
                <div class="sm:col-span-2 xl:col-span-3"><h2 class="font-black">تسجيل صرف وربطه بالذمم والخزينة</h2><p class="text-xs text-[var(--kok-muted)]">قيمة الفاتورة: <bdi>{{ number_format((float) $invoice->grand_total, 4) }} {{ $invoice->currency }}</bdi> · المدفوع: <bdi>{{ number_format((float) $invoice->paid_total, 4) }} {{ $invoice->currency }}</bdi> · المتبقي محاسبياً: <bdi>{{ number_format((float) ($accountingOverview['payable']?->outstanding_amount ?? 0), 4) }} {{ $invoice->currency }}</bdi></p></div>
                @if($accountingOverview['status'] !== 'recognized' || $accountingOverview['payable'] === null)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm" role="status">لا يمكن تسجيل دفعة محاسبية لهذه الفاتورة؛ لا يوجد رصيد ذمم مورد معترف به ومرتبط بقيد صالح. الفواتير التاريخية تحتاج إلى مطابقة مستقلة، ولا تُرحّل تلقائياً.</div>
                @elseif(bccomp((string) $accountingOverview['payable']->outstanding_amount, '0', 4) <= 0)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm">تمت تسوية ذمم المورد لهذه الفاتورة.</div>
                @else
                    <label class="kok-field"><span class="kok-label">حساب الخزينة</span><select wire:model.live="treasuryAccountId" class="kok-input" required>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }} · {{ $account->type->value }}</option>@endforeach</select>@error('treasuryAccountId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">المبلغ المصروف بعملة الحساب</span><input wire:model="paymentAmount" inputmode="decimal" dir="ltr" class="kok-input" required>@error('paymentAmount')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    @if($treasuryAccounts->firstWhere('id', (int) $treasuryAccountId)?->currency_code === 'SYP')
                        <label class="kok-field"><span class="kok-label">تسمية الليرة المدفوعة</span><select wire:model="paymentDenomination" class="kok-input"><option value="new">الليرة الجديدة</option><option value="old">الليرة القديمة</option></select>@error('paymentDenomination')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    @endif
                    <label class="kok-field"><span class="kok-label">طريقة الصرف</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select></label>
                    <label class="kok-field"><span class="kok-label">التاريخ والوقت</span><input type="datetime-local" wire:model="paymentDate" class="kok-input" required>@error('paymentDate')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field"><span class="kok-label">مرجع الصرف</span><input wire:model="paymentReference" class="kok-input" maxlength="255"></label>
                    <label class="kok-field sm:col-span-2 xl:col-span-3"><span class="kok-label">ملاحظات</span><input wire:model="paymentNotes" class="kok-input" maxlength="1000"></label>
                    @if($paymentRatePreview)
                        <div class="sm:col-span-2 xl:col-span-3 rounded-xl bg-[var(--kok-surface-2)] p-3 text-xs text-[var(--kok-muted)]">
                            @if($paymentRatePreview['functional_rate'])<p>سعر العملة الوظيفية: 1 {{ $paymentRatePreview['functional_rate']->base_currency_code }} = {{ $paymentRatePreview['functional_rate']->rate }} {{ $paymentRatePreview['functional_rate']->quote_currency_code }} · {{ $paymentRatePreview['functional_rate']->effective_on->format('Y-m-d') }} · {{ $paymentRatePreview['functional_rate']->source }}</p>@endif
                            @if($paymentRatePreview['settlement_rate'])<p>سعر تخصيص الفاتورة: 1 {{ $paymentRatePreview['settlement_rate']->base_currency_code }} = {{ $paymentRatePreview['settlement_rate']->rate }} {{ $paymentRatePreview['settlement_rate']->quote_currency_code }} · {{ $paymentRatePreview['settlement_rate']->effective_on->format('Y-m-d') }} · {{ $paymentRatePreview['settlement_rate']->source }}</p>@endif
                            @if($paymentRatePreview['functional_error'] || $paymentRatePreview['settlement_error'])<p class="text-amber-700 dark:text-amber-300">{{ $paymentRatePreview['functional_error'] ?? $paymentRatePreview['settlement_error'] }}</p>@endif
                        </div>
                    @endif
                    <button class="kok-btn kok-btn-primary sm:col-span-2 xl:col-span-3" wire:loading.attr="disabled">تسجيل الصرف والقيد والتخصيص</button>
                @endif
            </form>
        @endif
        @can('purchases.return')
            <section class="kok-card p-5 print:hidden">
                <h2 class="font-black">إنشاء مرتجع مورد وإشعار مدين</h2>
                <p class="mt-2 text-sm text-[var(--kok-muted)]">تُحسب قيمة البند بعد الخصم وتُعكس تكلفة الاستلام التاريخية. لا يمكن رد كمية غير متاحة في المستودع.</p>
                <form wire:submit="createReturn" class="mt-4 grid gap-4">
                    @foreach($invoice->items as $item)
                        <label class="grid gap-3 rounded-xl border border-[var(--kok-border)] p-3 text-sm sm:grid-cols-[minmax(0,1fr)_8rem] sm:items-center" wire:key="purchase-return-line-{{ $item->id }}"><span class="min-w-0 font-semibold">{{ $item->product_name }} <small dir="ltr">{{ $item->sku }}</small> · المستلم {{ $item->quantity }}</span><input class="kok-input w-full" type="number" min="0" max="{{ $item->quantity }}" step="0.0001" wire:model="returnQuantities.{{ $item->id }}" aria-label="كمية المرتجع"></label>
                    @endforeach
                    <label class="text-sm">سبب المرتجع<input class="kok-input mt-1 w-full" type="text" wire:model="returnReason" maxlength="1000" required></label>
                    @error('returnReason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('returnQuantities')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <button class="kok-btn kok-btn-primary justify-self-start" wire:loading.attr="disabled">ترحيل مرتجع المورد والإشعار المدين</button>
                </form>
            </section>
            @can('accounting.treasury.manage')
                @if($invoice->returns->contains(fn ($return) => bccomp((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4) > 0))
                    <section class="kok-card p-5 print:hidden">
                        <h2 class="font-black">تحصيل تعويض المورد</h2>
                        <p class="mt-2 text-sm text-[var(--kok-muted)]">سجّل التحصيل بعد ظهور المبلغ فعلياً في الخزينة أو الحساب البنكي.</p>
                        <form wire:submit="receiveReimbursement" class="mt-4 grid gap-3 sm:grid-cols-2">
                            <p class="text-xs text-[var(--kok-muted)] sm:col-span-2">مبلغ الإشعار بعملة الفاتورة: {{ $invoice->currency }}. عند اختلاف عملة الخزينة، أدخل المبلغ المقبوض فعلياً بعملتها وفق سعر الصرف المحاسبي بتاريخ التحصيل.</p>
                            <label class="text-sm">المبلغ المقبوض بعملة الخزينة<input class="kok-input mt-1 w-full" type="number" min="0.0001" step="0.0001" wire:model="reimbursementTreasuryAmount" placeholder="مطلوب عند اختلاف العملة"></label>
                            @error('reimbursementTreasuryAmount')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                            <label class="text-sm">الإشعار المدين<select class="kok-input mt-1 w-full" wire:model="reimbursementReturnId" required><option value="">اختر المرتجع</option>@foreach($invoice->returns as $return)@if(bccomp((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4) > 0)<option value="{{ $return->id }}">{{ $return->return_number }} · المتبقي {{ bcsub((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4) }}</option>@endif @endforeach</select></label>
                            <label class="text-sm">المبلغ<input class="kok-input mt-1 w-full" type="number" min="0.0001" step="0.0001" wire:model="reimbursementAmount" required></label>
                            <label class="text-sm">الخزينة<select class="kok-input mt-1 w-full" wire:model="treasuryAccountId" required>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }}</option>@endforeach</select></label>
                            <label class="text-sm">طريقة التحصيل<select class="kok-input mt-1 w-full" wire:model="reimbursementMethod"><option value="bank_transfer">تحويل مصرفي</option><option value="cash">نقداً</option><option value="wallet">محفظة</option><option value="sham_cash">Sham Cash</option></select></label>
                            <label class="text-sm">مرجع التحصيل<input class="kok-input mt-1 w-full" type="text" wire:model="reimbursementReference" required></label>
                            <label class="text-sm">تاريخ التحصيل<input class="kok-input mt-1 w-full" type="datetime-local" wire:model="paymentDate" required></label>
                            <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="reimbursementConfirmed" required> أؤكد قبض المبلغ فعلياً</label>
                            @error('reimbursementAmount')<p class="text-sm text-red-600 sm:col-span-2">{{ $message }}</p>@enderror
                            <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">إثبات التحصيل والقيد</button>
                        </form>
                    </section>
                @endif
            @endcan
        @endcan
    @endif

    <div class="grid gap-6 xl:grid-cols-2"><section class="kok-card p-5"><h2 class="mb-4 font-black">سجل دفعات المورد والتخصيصات</h2><div class="space-y-3">
        @forelse($invoice->payments->sortByDesc('paid_at') as $payment)
            <div class="rounded-xl bg-[var(--kok-surface-2)] p-3"><div class="flex items-center justify-between gap-3"><div><strong>{{ $payment->payment_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $payment->method->label() }} · {{ $payment->paid_at->format('Y-m-d H:i') }} · {{ $payment->creator->name }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $payment->settlementPayment?->treasuryAccount?->name ?? 'سجل تاريخي غير مربوط بالخزينة المحاسبية' }} · {{ $payment->currency }} · {{ $payment->status->label() }}</p>@if($payment->reference)<p class="text-xs">المرجع: {{ $payment->reference }}</p>@endif</div><span class="font-black text-red-600" dir="ltr">−{{ number_format((float) $payment->amount, 4) }} {{ $payment->currency }}</span></div></div>
        @empty<p class="text-sm text-[var(--kok-muted)]">لا توجد دفعات مسجلة.</p>@endforelse
        @foreach($paymentAllocations as $allocation)
            <div class="rounded-xl border border-[var(--kok-border)] p-3 text-sm"><div class="flex flex-wrap justify-between gap-2"><strong>تخصيص {{ $allocation->payment->operationalPayment?->payment_number ?? $allocation->payment->payment_number }}</strong><span dir="ltr">{{ number_format((float) $allocation->document_amount, 4) }} {{ $invoice->currency }}</span></div><p class="mt-1 text-xs text-[var(--kok-muted)]">المقابل المدفوع: <bdi>{{ number_format((float) $allocation->payment_amount, 4) }} {{ $allocation->payment->currency_code }}</bdi> · {{ $allocation->allocated_on->format('Y-m-d') }} · القيد {{ $allocation->journalEntry?->entry_number ?? 'غير متاح' }}</p>@if(bccomp((string) $allocation->realized_fx_gain, '0', 4) > 0 || bccomp((string) $allocation->realized_fx_loss, '0', 4) > 0)<p class="text-xs">فرق محقق: ربح {{ $allocation->realized_fx_gain }} / خسارة {{ $allocation->realized_fx_loss }} {{ $accountingOverview['functional_currency'] }}</p>@endif</div>
        @endforeach
    </div></section><section class="kok-card p-5"><h2 class="mb-4 font-black">المرتجعات</h2><div class="space-y-3">@forelse($invoice->returns->sortByDesc('id') as $return)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3"><div><strong>{{ $return->return_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $return->return_date->format('Y-m-d') }} · {{ $return->reason }}</p></div><span class="font-black" dir="ltr">{{ number_format((float)$return->total, 2) }}</span></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد مرتجعات.</p>@endforelse</div></section></div>
</div>
