
<div class="space-y-6">
    @php
        $salesIsDraft = $invoice->status === \App\Enums\DocumentStatus::Draft;
        $salesIsCancelled = $invoice->status === \App\Enums\DocumentStatus::Cancelled;
        $salesDeletable = ($salesIsDraft || $salesIsCancelled) && $invoice->posted_at === null;
        $salesArchivable = ! $salesIsDraft && $invoice->archived_at === null;
    @endphp
    <x-page-header :title="$invoice->invoice_number" description="فاتورة بيع قابلة للتتبع: بنود، مخزون، دفعات، مرتجعات، وقيم تكلفة تاريخية.">
        <div class="flex flex-wrap gap-2 print:hidden">
            @if(! $salesIsCancelled)
                <a href="{{ route('admin.sales.thermal-print', $invoice) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V3h12v6M6 18H4a2 2 0 0 0-2 2v5a2 2 0 0 0 2 2h2m12 0h2a2 2 0 0 0 2-2v-5a2 2 0 0 0-2-2h-2M6 15h12v6H6z"/></svg><span>طباعة حرارية</span></a>
            @endif
            <button type="button" x-on:click="window.kokiloPrintInvoice('a4')" class="kok-btn kok-btn-secondary">طباعة A4</button>
            <a href="{{ route('admin.sales.index') }}" wire:navigate class="kok-btn kok-btn-secondary">العودة</a>
            @if($invoice->status === \App\Enums\DocumentStatus::Draft && $invoice->order_id === null && auth()->user()->can('sales.create'))
                <a href="{{ route('admin.sales.edit', $invoice) }}" wire:navigate class="kok-btn kok-btn-secondary">تعديل</a>
            @endif
            @if($salesDeletable && auth()->user()->can('sales.create'))
                <button type="button" wire:click="delete" wire:loading.attr="disabled" data-kok-confirm="تأكيد حذف فاتورة البيع {{ $invoice->invoice_number }} نهائياً؟ لا يمكن التراجع." class="kok-btn kok-btn-danger">حذف</button>
            @endif
            @if($salesArchivable && auth()->user()->can('sales.create'))
                <button type="button" wire:click="archive" wire:loading.attr="disabled" data-kok-confirm="تأكيد أرشفة فاتورة البيع {{ $invoice->invoice_number }}؟ ستُخفى من القائمة دون المساس بقيودها." class="kok-btn kok-btn-secondary">أرشفة</button>
            @endif
            @if($invoice->status === \App\Enums\DocumentStatus::Draft && $invoice->customer_id !== null && auth()->user()->can('sales.create'))
                <button wire:click="post" wire:loading.attr="disabled" @disabled(! $controlTransferredConfirmed) class="kok-btn kok-btn-primary">اعتماد الفاتورة</button>
            @endif
        </div>
    </x-page-header>
    @include('livewire.admin.invoices.print', ['invoice' => $invoice, 'documentPresentation' => $documentPresentation, 'documentType' => 'sales'])
    @error('invoice')<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-600">{{ $message }}</div>@enderror

    @if($accountingSummary['entry'])
        <details class="kok-card p-4 text-sm"><summary class="cursor-pointer font-bold">تفاصيل المحاسبة المتقدمة</summary>
        <section class="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="الترحيل المحاسبي">
            <p><span class="text-[var(--kok-muted)]">الحالة المحاسبية:</span> <strong>{{ $accountingSummary['status'] === 'integrity_error' ? 'تعارض يحتاج مراجعة' : ($accountingSummary['status'] === 'reversed' ? 'معكوسة بقيد موثق' : 'مرحّلة') }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">قيد الإيراد والذمم:</span> <strong dir="ltr">{{ $accountingSummary['entry']->entry_number }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">الذمة:</span> <strong>{{ $accountingSummary['receivable']?->item_number ?? 'غير مكتملة' }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">تاريخ / فترة القيد:</span> <strong dir="ltr">{{ $accountingSummary['entry']->entry_date->format('Y-m-d') }} / {{ $accountingSummary['entry']->period?->name }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">القيمة الأصلية:</span> <strong dir="ltr">{{ number_format((float) $invoice->grand_total, 4) }} {{ $invoice->currency }}</strong>@if($invoice->currency === 'SYP') <span>· {{ $invoice->syp_denomination?->value === 'old' ? 'الليرة القديمة' : ($invoice->syp_denomination?->value === 'new' ? 'الليرة الجديدة' : 'التسمية التاريخية غير محددة') }}</span>@endif</p>
            <p><span class="text-[var(--kok-muted)]">قيمة الذمم الوظيفية:</span> <strong dir="ltr">{{ number_format((float) $accountingSummary['functional_receivable_amount'], 4) }} {{ $accountingSummary['functional_currency'] }}</strong></p>
            <p><span class="text-[var(--kok-muted)]">الذمم المتبقية:</span> <strong dir="ltr">{{ number_format((float) ($accountingSummary['receivable']?->outstanding_functional_amount ?? 0), 4) }} {{ $accountingSummary['functional_currency'] }}</strong></p>
            @if($accountingSummary['reversal'])<p><span class="text-[var(--kok-muted)]">قيد العكس:</span> <strong dir="ltr">{{ $accountingSummary['reversal']->entry_number }}</strong></p>@endif
        </section>
        </details>
    @elseif($invoice->status !== \App\Enums\DocumentStatus::Draft)
        <section class="kok-card border-amber-500/30 p-4 text-sm" role="status">
            <p class="font-bold">الفاتورة {{ $invoice->status === \App\Enums\DocumentStatus::Cancelled ? 'ملغاة' : 'مرحلة' }} تشغيلياً دون ترحيل محاسبي مرتبط.</p>
            <p class="mt-1 text-[var(--kok-muted)]">سجل تاريخي أو غير مدمج؛ لا ينشأ له قيد رجعي تلقائياً. راجع تاريخه محاسبياً.</p>
            @if($invoice->currency === 'SYP' && $invoice->syp_denomination === null)<p class="mt-1 text-[var(--kok-muted)]">تسمية SYP التاريخية غير محفوظة ولا يجوز استنتاجها.</p>@endif
            @if(bccomp((string) $invoice->cost_total, '0', 4) > 0)<p class="mt-1 text-amber-700 dark:text-amber-300">التكلفة التاريخية ظاهرة في المستند، لكن لا يوجد قيد مرتبط يثبت أثرها المحاسبي؛ راجع السجل قبل اعتماد الربح.</p>@endif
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

    @if($accountingSummary['cost_posting_status'] === 'missing')
        <p class="kok-card border-red-500/30 p-4 text-sm text-red-700 dark:text-red-300" role="alert">قيمة تكلفة محفوظة دون سطري تكلفة بضاعة ومخزون متوازنين في قيد الفاتورة. أوقف التسوية واطلب مراجعة محاسبية.</p>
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

    @if($invoice->status === \App\Enums\DocumentStatus::Draft && $invoice->customer_id === null && $invoice->order_id === null && auth()->user()->can('sales.create'))
        <section class="kok-card space-y-3 p-5 print:hidden">
            <h2 class="font-black">بيع مباشر مقبوض بالكامل</h2>
            <p class="text-sm text-[var(--kok-muted)]">اختر الخزينة ووسيلة القبض الفعلي، ثم أكّد التسليم. سيتم ترحيل الفاتورة والقبض معاً أو لن يُحفظ أيّ منهما. للذمة الجزئية أو الآجلة، اربط المسودة بعميل معروف أولاً.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <label class="kok-field"><span class="kok-label">خزينة القبض</span><select wire:model="treasuryAccountId" class="kok-input"><option value="">اختر خزينة بنفس عملة الفاتورة</option>@foreach($treasuryAccounts->where('currency_code', $invoice->currency) as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }}</option>@endforeach</select>@error('treasuryAccountId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                <label class="kok-field"><span class="kok-label">وسيلة القبض الفعلي</span><select wire:model="paymentMethod" class="kok-input">@foreach($methods as $method)@if($method !== \App\Enums\PaymentMethod::CashOnDelivery)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endif @endforeach</select></label>
            </div>
            <button type="button" wire:click="postDirectPaid" wire:loading.attr="disabled" @disabled(! $controlTransferredConfirmed) class="kok-btn kok-btn-primary">اعتماد البيع وقبض {{ $invoice->grand_total }} {{ $invoice->currency }}</button>
            @error('controlTransferredConfirmed')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
        </section>
    @endif

    <section class="kok-card grid gap-4 p-5 sm:grid-cols-2 xl:grid-cols-5">
        <div><p class="text-xs text-[var(--kok-muted)]">الحالة</p><p class="mt-1 font-black">{{ $invoice->status->label() }}</p></div>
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
        <article class="kok-card p-5"><p class="text-xs text-[var(--kok-muted)]">المتبقي</p><p class="mt-2 text-2xl font-black" dir="ltr">{{ $accountingSummary['receivable'] ? number_format((float) $accountingSummary['receivable']->outstanding_amount, 2) : ($invoice->status->value === 'draft' ? number_format((float) bcsub($invoice->grand_total, $invoice->paid_total, 4), 2) : '—') }}</p></article>
    </section>

    @if($invoice->currency === 'SYP' && $invoice->syp_denomination === \App\Enums\SypDenomination::Old && $accountingSummary['receivable'])
        <p class="text-sm text-[var(--kok-muted)]">إجمالي الفاتورة والمدفوع بالليرة القديمة؛ الرصيد المحاسبي المتبقي معروض بالليرة الجديدة.</p>
    @endif

    @if($invoice->status !== \App\Enums\DocumentStatus::Cancelled && auth()->user()->can('sales.create'))
        <details name="sales-invoice-action" class="kok-card border-red-500/25 p-5 print:hidden"><summary class="cursor-pointer font-bold">إلغاء الفاتورة</summary><form wire:submit="cancelInvoice" class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-end"><label class="kok-field flex-1"><span class="kok-label">سبب الإلغاء *</span><input wire:model="cancellationReason" class="kok-input" placeholder="سبب واضح وقابل للتدقيق">@error('cancellationReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label><button class="kok-btn kok-btn-danger" data-kok-confirm="تأكيد إلغاء الفاتورة؟ سيعكس المخزون إن كانت معتمدة." wire:loading.attr="disabled">إلغاء الفاتورة</button></form></details>
    @elseif($invoice->status === \App\Enums\DocumentStatus::Cancelled)
        <div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-700 dark:text-red-300"><strong>فاتورة ملغاة:</strong> {{ $invoice->cancellation_reason }}</div>
    @endif

    @if($invoice->status === \App\Enums\DocumentStatus::Posted)
        @if(auth()->user()->can('sales.create') || auth()->user()->can('accounting.payments.manage'))
            <details id="sales-payment-action" name="sales-invoice-action" wire:ignore.self @if(request()->query('action') === 'payment') open @endif class="kok-card p-5 print:hidden"><summary class="cursor-pointer font-bold">استلام دفعة من العميل</summary><form wire:submit="recordPayment" class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                <div class="sm:col-span-2 xl:col-span-3"><h2 class="font-black">تسجيل قبض وربطه بالذمم والخزينة</h2><p class="text-xs text-[var(--kok-muted)]">قيمة الفاتورة: <bdi>{{ number_format((float) $invoice->grand_total, 4) }} {{ $invoice->currency }}</bdi> · المقبوض: <bdi>{{ number_format((float) $invoice->paid_total, 4) }} {{ $invoice->currency }}</bdi> · المتبقي محاسبياً: <bdi>{{ number_format((float) ($accountingSummary['receivable']?->outstanding_amount ?? 0), 4) }} {{ $invoice->currency }}</bdi></p></div>
                @if($accountingSummary['status'] !== 'recognized' || $accountingSummary['receivable'] === null)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm" role="status">لا يمكن تسجيل دفعة محاسبية لهذه الفاتورة؛ لا يوجد رصيد ذمم معترف به ومرتبط بقيد صالح. الفواتير التاريخية تحتاج إلى مطابقة مستقلة، ولا تُرحّل تلقائياً.</div>
                @elseif(bccomp((string) $accountingSummary['receivable']->outstanding_amount, '0', 4) <= 0)
                    <div class="sm:col-span-2 xl:col-span-3 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm">تمت تسوية الذمم المحاسبية لهذه الفاتورة.</div>
                @else
                    <label class="kok-field"><span class="kok-label">حساب الخزينة</span><select wire:model.live="treasuryAccountId" class="kok-input" required>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }} · {{ $account->type->label() }}</option>@endforeach</select>@error('treasuryAccountId')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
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
            </form></details>
        @endif

        @can('sales.refund')
            <details name="sales-invoice-action" class="kok-card p-5 print:hidden">
                <summary class="cursor-pointer font-bold">منح خصم للعميل</summary>
                <p class="mt-2 text-sm text-[var(--kok-muted)]">يسجّل الخصم إشعاراً دائناً يخفّض الإيراد والذمم دون مساس بالفاتورة الأصلية أو الدفعات أو المخزون.</p>
                <form wire:submit="grantDiscount" class="mt-4 grid gap-4 sm:grid-cols-2"
                    x-data="{ type: @js($discountType), amount: @js($discountValue), invoiceTotal: Number(@js((string) $invoice->grand_total)), outstanding: Number(@js((string) ($accountingSummary['receivable']?->outstanding_amount ?? '0'))), currency: @js($invoice->currency), get preview() { const value = Number(this.amount); return Number.isFinite(value) && value > 0 ? (this.type === 'percentage' ? this.invoiceTotal * value / 100 : value) : 0 }, money(value) { return new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value) + ' ' + this.currency } }">
                    <label class="kok-field"><span class="kok-label">نوع الخصم</span><select wire:model="discountType" x-model="type" class="kok-input"><option value="fixed">مبلغ ثابت</option><option value="percentage">نسبة مئوية من قيمة الفاتورة</option></select></label>
                    <label class="kok-field"><span class="kok-label">قيمة الخصم <span x-text="type === 'percentage' ? '٪' : '(بالعملة)'"></span></span><input wire:model="discountValue" x-model="amount" inputmode="decimal" dir="ltr" class="kok-input" placeholder="500">@error('discountValue')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <label class="kok-field sm:col-span-2"><span class="kok-label">ملاحظة (اختياري)</span><input wire:model="discountReason" class="kok-input" maxlength="1000" placeholder="يمكن إضافة توضيح للخصم">@error('discountReason')<span class="text-xs text-red-600">{{ $message }}</span>@enderror</label>
                    <div class="sm:col-span-2 rounded-xl bg-[var(--kok-surface-2)] p-3 text-sm" role="status" x-show="preview > 0" x-cloak>
                        <p class="text-xs text-[var(--kok-muted)]">معاينة تقديرية؛ يعتمد المبلغ النهائي عند الترحيل:</p>
                        <p>الذمة قبل الخصم: <strong dir="ltr" x-text="money(outstanding)"></strong> · قيمة الخصم: <strong dir="ltr" x-text="money(preview)"></strong> · الذمة بعد الخصم: <strong dir="ltr" x-text="money(outstanding - preview)"></strong></p>
                        <p class="mt-1 text-amber-700 dark:text-amber-300" x-show="preview > outstanding">تنبيه: قيمة الخصم تتجاوز الذمة المتبقية ولن يُقبل الترحيل.</p>
                    </div>
                    <button class="kok-btn kok-btn-primary justify-self-start sm:col-span-2" data-kok-confirm="تأكيد منح خصم العميل؟ سيسجّل إشعاراً دائناً لا يمكن التراجع عنه." wire:loading.attr="disabled" wire:target="grantDiscount">منح الخصم وترحيل الإشعار الدائن</button>
                </form>
                @if($invoice->discounts->isNotEmpty())
                    <div class="mt-4 space-y-2">@foreach($invoice->discounts->sortByDesc('id') as $discount)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3 text-sm"><div><strong dir="ltr">{{ $discount->discount_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $discount->discount_type === 'percentage' ? 'نسبة مئوية' : 'مبلغ ثابت' }} · {{ $discount->reason }} · {{ $discount->postedBy?->name ?? '—' }}</p></div><span class="font-black" dir="ltr">−{{ number_format((float) $discount->amount, 2) }} {{ $invoice->currency }}</span></div>@endforeach</div>
                @endif
            </details>
            <details name="sales-invoice-action" class="kok-card p-5 print:hidden">
                <summary class="cursor-pointer font-bold">إنشاء مرتجع وإشعار دائن</summary>
                <p class="mt-2 text-sm text-[var(--kok-muted)]">حدد الكمية بعد الاستلام والفحص. الصالح للبيع فقط يعود للمخزون المتاح؛ المعزول والتالف لا يعودان للبيع.</p>
                <form wire:submit="createReturn" class="mt-4 grid gap-4">
                    @foreach($invoice->items as $item)
                        <div class="grid gap-3 rounded-xl border border-[var(--kok-border)] p-3 sm:grid-cols-[minmax(0,1fr)_8rem_11rem] sm:items-center" wire:key="sale-return-line-{{ $item->id }}">
                            <span class="min-w-0 text-sm font-semibold">{{ $item->product_name }} <small dir="ltr">{{ $item->sku }}</small> · المبيع {{ $item->quantity }}</span>
                            <label class="text-xs">الكمية<input class="kok-input mt-1 w-full" type="number" min="0" max="{{ $item->quantity }}" step="0.0001" wire:model="returnQuantities.{{ $item->id }}"></label>
                            <label class="text-xs">نتيجة الفحص<select class="kok-input mt-1 w-full" wire:model="returnDispositions.{{ $item->id }}"><option value="sellable">صالح للبيع</option><option value="quarantined">قيد الحجر والفحص</option><option value="damaged">تالف</option></select></label>
                        </div>
                    @endforeach
                    <label class="text-sm">سبب المرتجع<input class="kok-input mt-1 w-full" type="text" wire:model="returnReason" maxlength="1000" required></label>
                    @error('returnReason')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('returnQuantities')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                    <button class="kok-btn kok-btn-primary justify-self-start" wire:loading.attr="disabled">ترحيل المرتجع والإشعار الدائن</button>
                </form>
            </details>
            @can('inventory.adjust')
                @if($quarantinedItems->isNotEmpty())
                    <details name="sales-invoice-action" class="kok-card p-5 print:hidden">
                        <summary class="cursor-pointer font-bold">فحص المخزون المعزول</summary>
                        <p class="mt-2 text-sm text-[var(--kok-muted)]">لا تصبح الكمية متاحة للبيع إلا بعد إطلاقها بفحص موثق. الشطب ينقل قيمتها التاريخية إلى خسائر المخزون.</p>
                        <form wire:submit="inspectReturn" class="mt-4 grid gap-3 sm:grid-cols-2">
                            <label class="text-sm sm:col-span-2">بند الحجر<select class="kok-input mt-1 w-full" wire:model="inspectionItemId" required><option value="">اختر بنداً</option>@foreach($quarantinedItems as $item)<option value="{{ $item->id }}">{{ $item->invoiceItem?->product_name ?? 'صنف تاريخي #'.$item->product_variant_id }} · متبقٍ {{ bcsub((string)$item->quantity, (string)$item->inspections->sum('quantity'), 4) }}</option>@endforeach</select></label>
                            <label class="text-sm">الكمية<input class="kok-input mt-1 w-full" type="number" min="0.0001" step="0.0001" wire:model="inspectionQuantity" required></label>
                            <label class="text-sm">نتيجة الفحص<select class="kok-input mt-1 w-full" wire:model="inspectionOutcome"><option value="release">إطلاق للبيع</option><option value="write_off">شطب لتلف أو فقد</option></select></label>
                            <label class="text-sm sm:col-span-2">السبب الموثق<input class="kok-input mt-1 w-full" wire:model="inspectionReason" maxlength="1000" required></label>
                            @error('inspectionQuantity')<p class="text-sm text-red-600 sm:col-span-2">{{ $message }}</p>@enderror
                            <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">ترحيل نتيجة الفحص</button>
                        </form>
                    </details>
                @endif
            @endcan
            @can('accounting.treasury.manage')
                @if($invoice->returns->contains(fn ($return) => bccomp((string) $return->refund_liability, (string) $return->refund_total, 4) > 0))
                    <details name="sales-invoice-action" class="kok-card p-5 print:hidden">
                        <summary class="cursor-pointer font-bold">رد مستحق للعميل</summary>
                        <p class="mt-2 text-sm text-[var(--kok-muted)]">سجّل الرد بعد تسليم النقد أو تأكيد التحويل الخارجي فقط.</p>
                        <form wire:submit="refund" class="mt-4 grid gap-3 sm:grid-cols-2">
                            <p class="text-xs text-[var(--kok-muted)] sm:col-span-2">مبلغ الإشعار بعملة الفاتورة: {{ $invoice->currency }}. عند اختيار خزينة بعملة مختلفة، أدخل أيضاً المبلغ الفعلي بعملة الخزينة؛ يجب مطابقته بسعر الصرف المحاسبي بتاريخ الرد.</p>
                            <label class="text-sm">المبلغ الفعلي بعملة الخزينة المختارة<input class="kok-input mt-1 w-full" type="number" min="0.0001" step="0.0001" wire:model="refundTreasuryAmount" placeholder="مطلوب عند اختلاف العملة"></label>
                            @error('refundTreasuryAmount')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                            <label class="text-sm">الإشعار الدائن<select class="kok-input mt-1 w-full" wire:model="selectedReturnId" required><option value="">اختر المرتجع</option>@foreach($invoice->returns as $return)@if(bccomp((string) $return->refund_liability, (string) $return->refund_total, 4) > 0)<option value="{{ $return->id }}">{{ $return->return_number }} · المتبقي {{ bcsub((string) $return->refund_liability, (string) $return->refund_total, 4) }}</option>@endif @endforeach</select></label>
                            <label class="text-sm">المبلغ<input class="kok-input mt-1 w-full" type="number" min="0.0001" step="0.0001" wire:model="refundAmount" required></label>
                            <label class="text-sm">الخزينة<select class="kok-input mt-1 w-full" wire:model="treasuryAccountId" required>@foreach($treasuryAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }} · {{ $account->currency_code }}</option>@endforeach</select></label>
                            <label class="text-sm">طريقة الرد<select class="kok-input mt-1 w-full" wire:model="paymentMethod">@foreach($methods as $method)@if(in_array($method, [\App\Enums\PaymentMethod::Cash, \App\Enums\PaymentMethod::BankTransfer, \App\Enums\PaymentMethod::Wallet, \App\Enums\PaymentMethod::ShamCash], true))<option value="{{ $method->value }}">{{ $method->label() }}</option>@endif @endforeach</select></label>
                            <label class="text-sm">مرجع الدفع الفعلي<input class="kok-input mt-1 w-full" type="text" wire:model="refundReference" required></label>
                            <label class="text-sm">تاريخ الرد<input class="kok-input mt-1 w-full" type="datetime-local" wire:model="paymentDate" required></label>
                            <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" wire:model="refundConfirmed" required> أؤكد خروج المبلغ فعلياً من الخزينة أو نجاح التحويل</label>
                            @error('refundAmount')<p class="text-sm text-red-600 sm:col-span-2">{{ $message }}</p>@enderror
                            <button class="kok-btn kok-btn-primary sm:col-span-2" wire:loading.attr="disabled">تسجيل الرد النقدي والقيد</button>
                        </form>
                    </details>
                @endif
            @endcan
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
        <section class="kok-card p-5"><h2 class="mb-4 font-black">المرتجعات</h2><div class="space-y-3">@forelse($invoice->returns->sortByDesc('id') as $return)<div class="flex items-center justify-between rounded-xl bg-[var(--kok-surface-2)] p-3"><div><strong>{{ $return->return_number }}</strong><p class="text-xs text-[var(--kok-muted)]">{{ $return->return_date->format('Y-m-d') }} · {{ $return->reason }}</p><a href="{{ route('admin.sales.returns.thermal-print', ['invoice' => $invoice, 'return' => $return]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary mt-2">طباعة إشعار المرتجع</a></div><span class="font-black" dir="ltr">{{ number_format((float)$return->total, 2) }}</span></div>@empty<p class="text-sm text-[var(--kok-muted)]">لا توجد مرتجعات.</p>@endforelse</div></section>
    </div>
</div>
