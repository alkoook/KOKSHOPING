<div class="admin-dashboard space-y-6">
    <x-page-header title="لوحة القيادة" description="ملخص تشغيلي حقيقي للفترة المحددة، من دون خلط العملات أو اختلاق مؤشرات غير مدعومة.">
        <div class="flex flex-wrap items-end gap-2">
            <label class="kok-field"><span class="kok-label">من</span><input type="date" wire:model.live="dateFrom" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">إلى</span><input type="date" wire:model.live="dateTo" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">العملة</span><select wire:model.live="currency" class="kok-input"><option>USD</option><option>SYP</option><option>EUR</option></select></label>
        </div>
    </x-page-header>

    @if($merchantOverview)
        <section class="space-y-4" aria-labelledby="merchant-money-title">
            <div class="flex flex-wrap items-end justify-between gap-3"><div><h2 id="merchant-money-title" class="text-xl font-black">مصاري المتجر والتزاماته</h2><p class="mt-1 text-sm text-[var(--kok-muted)]">أرصدة حالية حسب العملة؛ المبالغ مع المندوبين لا تدخل في النقد المتاح.</p></div><div class="flex flex-wrap gap-2">@can('customers.manage')<a href="{{ route('admin.customers.index') }}" wire:navigate class="kok-btn kok-btn-secondary">إلي مصاري</a>@endcan @can('suppliers.manage')<a href="{{ route('admin.suppliers.index') }}" wire:navigate class="kok-btn kok-btn-secondary">عليي مصاري</a>@endcan</div></div>
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                <article class="kok-card p-4"><h3 class="font-bold">المتاح بالصندوق والمحافظ</h3>@forelse($merchantOverview['availableBalances'] as $balance)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $balance->original, 2) }} {{ $balance->currency_code }}</p>@if($merchantOverview['functionalCurrency'] && $balance->currency_code !== $merchantOverview['functionalCurrency'])<p class="text-xs text-[var(--kok-muted)]">قيمة دفترية: {{ number_format((float) $balance->functional, 2) }} {{ $merchantOverview['functionalCurrency'] }}</p>@endif @empty<p class="mt-2 text-sm text-[var(--kok-muted)]">لا توجد خزائن نشطة مهيأة.</p>@endforelse @foreach($merchantOverview['inactiveBalances'] as $inactive)<p class="mt-2 text-xs text-amber-700 dark:text-amber-300">غير متاح في خزينة متوقفة: {{ number_format((float) $inactive->original, 2) }} {{ $inactive->currency_code }}</p>@endforeach</article>
                <article class="kok-card p-4"><h3 class="font-bold">إلي من العملاء</h3>@forelse($merchantOverview['debts']->filter(fn($row) => $row->type === \App\Enums\OpenItemType::Receivable) as $debt)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $debt->original, 2) }} {{ $debt->currency_code }}</p>@if($merchantOverview['functionalCurrency'] && $debt->currency_code !== $merchantOverview['functionalCurrency'])<p class="text-xs text-[var(--kok-muted)]">قيمة دفترية: {{ number_format((float) $debt->functional, 2) }} {{ $merchantOverview['functionalCurrency'] }}</p>@endif @empty<p class="mt-2 text-sm text-[var(--kok-muted)]">لا توجد ذمم مفتوحة.</p>@endforelse</article>
                <article class="kok-card p-4"><h3 class="font-bold">عليي للموردين</h3>@forelse($merchantOverview['debts']->filter(fn($row) => $row->type === \App\Enums\OpenItemType::Payable) as $debt)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $debt->original, 2) }} {{ $debt->currency_code }}</p>@if($merchantOverview['functionalCurrency'] && $debt->currency_code !== $merchantOverview['functionalCurrency'])<p class="text-xs text-[var(--kok-muted)]">قيمة دفترية: {{ number_format((float) $debt->functional, 2) }} {{ $merchantOverview['functionalCurrency'] }}</p>@endif @empty<p class="mt-2 text-sm text-[var(--kok-muted)]">لا توجد ذمم مفتوحة.</p>@endforelse</article>
                <article class="kok-card p-4"><h3 class="font-bold">مع المندوبين</h3>@forelse($merchantOverview['courierBalances'] as $balance)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $balance->original, 2) }} {{ $balance->currency_code }}</p>@if($merchantOverview['functionalCurrency'] && $balance->currency_code !== $merchantOverview['functionalCurrency'])<p class="text-xs text-[var(--kok-muted)]">قيمة دفترية: {{ number_format((float) $balance->functional, 2) }} {{ $merchantOverview['functionalCurrency'] }}</p>@endif @empty<p class="mt-2 text-sm text-[var(--kok-muted)]">لا توجد عهد مندوبين.</p>@endforelse</article>
            </div>
            <div class="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                <article class="kok-card p-4"><h3 class="font-bold">قيمة المخزون المملوك</h3>@forelse($merchantOverview['inventoryValues'] as $value)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $value->total, 2) }} {{ $value->currency_code }}</p>@empty<p class="mt-2 text-sm text-[var(--kok-muted)]">لا توجد قيمة مخزون مثبتة.</p>@endforelse @if($merchantOverview['unvaluedInventoryCount'])<p class="mt-2 text-sm text-amber-700 dark:text-amber-300">{{ $merchantOverview['unvaluedInventoryCount'] }} أرصدة كمية بلا عملة تقييم؛ راجع المخزون.</p>@endif</article>
                <article class="kok-card p-4"><h3 class="font-bold">الربح الإجمالي الدفتري</h3>@if($merchantOverview['grossProfit'] !== null)<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $merchantOverview['grossProfit'], 2) }} {{ $merchantOverview['functionalCurrency'] }}</p><p class="mt-1 text-xs text-[var(--kok-muted)]">بعد تكلفة البضاعة والمرتجعات؛ قبل المصروفات التشغيلية.</p>@else<p class="mt-2 text-sm text-amber-700 dark:text-amber-300">غير متاح حتى تهيئة المحاسبة وتوازن القيود.</p>@endif</article>
                <article class="kok-card p-4"><h3 class="font-bold">صافي الربح الدفتري للفترة</h3>@if($merchantOverview['income'])<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">{{ number_format((float) $merchantOverview['income']['net_income'], 2) }} {{ $merchantOverview['functionalCurrency'] }}</p><p class="mt-1 text-xs text-[var(--kok-muted)]">من القيود المرحّلة فقط؛ لا يساوي النقد المقبوض.</p>@else<p class="mt-2 text-sm text-amber-700 dark:text-amber-300">غير متاح حتى تهيئة العملة الوظيفية وتوازن القيود.</p>@endif</article>
                <article class="kok-card p-4"><h3 class="font-bold">طلبات وتحصيلات تنتظر إجراء</h3><p class="mt-2 text-sm">{{ $merchantOverview['pendingOrders'] }} طلب بانتظار التأكيد أو التجهيز</p><p class="mt-1 text-sm">{{ $merchantOverview['pendingCollections'] }} طلب مسلّم ينتظر تحصيل COD</p><a href="{{ route('admin.orders.index') }}" wire:navigate class="mt-2 inline-block text-sm underline">افتح الطلبات</a></article>
                <article class="kok-card p-4"><h3 class="font-bold">سعر الصرف لليوم</h3>@if($merchantOverview['dailyRate'])<p class="mt-2 text-lg font-black tabular-nums" dir="ltr">1 USD = {{ $merchantOverview['dailyRate']->rate }} SYP</p><p class="mt-1 text-xs text-[var(--kok-muted)]">ساري منذ {{ $merchantOverview['dailyRate']->effective_on->format('Y-m-d') }} · {{ $merchantOverview['dailyRate']->source }}</p>@else<p class="mt-2 text-sm text-amber-700 dark:text-amber-300">لم يُعتمد سعر صرف ساري.</p>@endif</article>
            </div>
        </section>
    @endif

    @can('reports.daily-summary.send')
        <section class="kok-card p-5 sm:p-6" aria-labelledby="daily-summary-title">
            <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
                <div>
                    <h2 id="daily-summary-title" class="text-lg font-black">نهاية اليوم</h2>
                    <p class="mt-1 text-sm text-[var(--kok-muted)]">معاينة مؤشرات اليوم ثم إرسالها إلى Telegram؛ لا يُقفل هذا الإجراء الفترة المحاسبية.</p>
                </div>
                <div class="flex flex-wrap items-end gap-3">
                    <label class="kok-field"><span class="kok-label">تاريخ العمل</span><input type="date" wire:model.live="summaryDate" class="kok-input"></label>
                    <button type="button" wire:click="previewEndOfDay" class="kok-btn kok-btn-secondary">معاينة الملخص</button>
                </div>
            </div>
            @error('summaryDate') <p role="alert" class="mt-2 text-sm text-rose-600">{{ $message }}</p> @enderror
            @if ($latestSummary)
                <p class="mt-4 text-sm">آخر نسخة: {{ $latestSummary->revision }} · الحالة: {{ match($latestSummary->status) { 'queued' => 'في الطابور', 'sending' => 'قيد الإرسال', 'sent' => 'أُرسلت', default => 'تعذر الإرسال' } }}</p>
                @if ($summaryNeedsRecalculation)
                    <p class="mt-2 text-sm text-amber-700 dark:text-amber-300">أُضيفت قيود بتاريخ هذا اليوم أو قبله بعد إنشاء الملخص؛ يُنصح بإعادة الإنشاء.</p>
                @endif
            @endif
            @if ($summaryPreview !== '' && $previewedDate === $summaryDate)
                <div class="mt-5 rounded-xl border border-[var(--kok-border)] bg-[var(--kok-surface)] p-4">
                    <h3 class="font-bold">المعاينة قبل التأكيد</h3>
                    <pre class="mt-3 whitespace-pre-wrap break-words font-sans text-sm leading-7">{{ $summaryPreview }}</pre>
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    @unless ($latestSummary)
                        <button type="button" wire:click="queueEndOfDay" class="kok-btn kok-btn-primary">تأكيد الإرسال</button>
                    @endunless
                    @can('reports.daily-summary.regenerate')
                        @if ($latestSummary)
                            <button type="button" wire:click="queueEndOfDay(true)" class="kok-btn kok-btn-secondary">إنشاء نسخة جديدة وإرسالها</button>
                        @endif
                    @endcan
                </div>
            @endif
        </section>
    @endcan

    @php
        $cards = [
            ['label' => 'إجمالي فواتير البيع', 'value' => $current['sales'], 'previous' => $previous['sales'], 'dot' => 'bg-gold-500'],
            ['label' => 'هامش بنود الفواتير قبل المرتجعات', 'value' => $current['profit'], 'previous' => $previous['profit'], 'dot' => 'bg-emerald-500'],
            ['label' => 'المشتريات', 'value' => $current['purchases'], 'previous' => $previous['purchases'], 'dot' => 'bg-gold-500'],
            ['label' => 'المصروفات', 'value' => $current['expenses'], 'previous' => $previous['expenses'], 'dot' => 'bg-rose-500'],
        ];
    @endphp
    <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach ($cards as $card)
            @php $difference = (float) $card['value'] - (float) $card['previous']; @endphp
            <article class="kok-card admin-kpi p-5">
                <div class="flex items-center justify-between"><p class="text-xs font-bold text-[var(--kok-muted)]">{{ $card['label'] }}</p><span @class(['size-2 rounded-full', $card['dot']])></span></div>
                <p class="mt-5 text-2xl font-black" dir="ltr">{{ number_format((float) $card['value'], 2) }} <span class="text-xs text-[var(--kok-muted)]">{{ $currency }}</span></p>
                <p @class(['mt-2 text-xs', 'text-emerald-600' => $difference >= 0, 'text-rose-600' => $difference < 0]) dir="ltr">{{ $difference >= 0 ? '+' : '' }}{{ number_format($difference, 2) }} عن الفترة السابقة</p>
            </article>
        @endforeach
    </section>

    <section class="grid gap-4 lg:grid-cols-3">
        <article class="kok-card p-5"><p class="text-xs font-bold text-[var(--kok-muted)]">فواتير بيع معتمدة</p><p class="mt-3 text-3xl font-black">{{ $current['documents'] }}</p></article>
        <article class="kok-card p-5"><p class="text-xs font-bold text-[var(--kok-muted)]">طلبات خلال الفترة</p><p class="mt-3 text-3xl font-black">{{ $current['orders'] }}</p></article>
        <article class="kok-card p-5"><p class="text-xs font-bold text-[var(--kok-muted)]">تنبيهات انخفاض المخزون</p><p class="mt-3 text-3xl font-black">{{ $lowStock->count() }}</p></article>
    </section>

    <section class="grid gap-6 xl:grid-cols-2">
        <article class="kok-card overflow-hidden">
            <div class="border-b p-5"><h2 class="font-black">الأعلى أداءً</h2><p class="text-xs text-[var(--kok-muted)]">بحسب إيراد الفواتير المعتمدة</p></div>
            @forelse ($topProducts as $product)
                <div class="grid grid-cols-[1fr_auto_auto] items-center gap-4 border-b px-5 py-3 last:border-0"><span class="truncate text-sm font-bold">{{ $product->product_name }}</span><span class="text-xs text-[var(--kok-muted)]">{{ number_format((float) $product->units, 2) }} وحدة</span><strong class="text-sm" dir="ltr">{{ number_format((float) $product->revenue, 2) }}</strong></div>
            @empty <x-empty-state title="لا توجد مبيعات في الفترة" description="ستظهر المنتجات الأعلى أداءً بعد اعتماد فواتير البيع."/> @endforelse
        </article>

        <article class="kok-card overflow-hidden">
            <div class="border-b p-5"><h2 class="font-black">مخزون يحتاج الانتباه</h2><p class="text-xs text-[var(--kok-muted)]">الكميات التي بلغت حد إعادة الطلب</p></div>
@forelse ($lowStock as $level)
    <div class="grid grid-cols-[1fr_auto] items-center gap-4 border-b px-5 py-3 last:border-0">
        <div class="min-w-0">
            <p class="truncate text-sm font-bold">
                {{ $level->variant?->product?->name ?? 'منتج غير متاح' }}
            </p>

            <p class="text-xs text-[var(--kok-muted)]">
                {{ $level->variant?->sku ?? 'رمز غير متاح' }}
                ·
                {{ $level->warehouse?->name ?? 'مستودع غير متاح' }}
            </p>

            @if (!$level->variant?->product || !$level->warehouse)
                <p class="mt-1 text-xs text-rose-500">
                    سجل مخزني يحتاج إلى مراجعة
                </p>
            @elseif ($level->variant->trashed() || $level->variant->product->trashed())
                <p class="mt-1 text-xs text-amber-700 dark:text-amber-300">منتج أو نوع مؤرشف — الرصيد محفوظ للمراجعة</p>
            @endif
        </div>

        <span class="kok-badge border-rose-500/30 text-rose-600">
            {{ $level->quantity }}
        </span>
    </div>
@empty
    <x-empty-state
        title="المخزون ضمن الحدود"
        description="لا توجد كميات عند حد إعادة الطلب حاليًا."
    />
@endforelse
        </article>
    </section>

    <section class="grid gap-6 xl:grid-cols-2">
        <article class="kok-card overflow-hidden"><div class="border-b p-5"><h2 class="font-black">أحدث الطلبات</h2></div>@forelse($recentOrders as $order)<div class="flex items-center justify-between border-b px-5 py-3 last:border-0"><div><p class="text-sm font-bold">{{ $order->order_number }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $order->customer_name }}</p></div><div class="text-left"><span class="kok-badge">{{ $order->status->label() }}</span><p class="mt-1 text-xs" dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</p></div></div>@empty<x-empty-state title="لا توجد طلبات" description="لم تسجل طلبات بعد."/>@endforelse</article>
        <article class="kok-card overflow-hidden"><div class="border-b p-5"><h2 class="font-black">أحدث فواتير البيع</h2></div>@forelse($recentSales as $invoice)<div class="flex items-center justify-between border-b px-5 py-3 last:border-0"><div><p class="text-sm font-bold">{{ $invoice->invoice_number }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $invoice->customer?->name ?? 'بيع مباشر' }}</p></div><div class="text-left"><span class="kok-badge">{{ $invoice->status->label() }}</span><p class="mt-1 text-xs" dir="ltr">{{ number_format((float) $invoice->grand_total, 2) }} {{ $invoice->currency }}</p></div></div>@empty<x-empty-state title="لا توجد فواتير" description="لم تسجل فواتير بيع بعد."/>@endforelse</article>
    </section>
</div>
