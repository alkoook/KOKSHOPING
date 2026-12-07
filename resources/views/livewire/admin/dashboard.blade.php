<div class="admin-dashboard space-y-6">
    <x-page-header title="لوحة القيادة" description="ملخص تشغيلي حقيقي للفترة المحددة، من دون خلط العملات أو اختلاق مؤشرات غير مدعومة.">
        <div class="flex flex-wrap items-end gap-2">
            <label class="kok-field"><span class="kok-label">من</span><input type="date" wire:model.live="dateFrom" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">إلى</span><input type="date" wire:model.live="dateTo" class="kok-input"></label>
            <label class="kok-field"><span class="kok-label">العملة</span><select wire:model.live="currency" class="kok-input"><option>USD</option><option>SYP</option><option>EUR</option></select></label>
        </div>
    </x-page-header>

    @php
        $cards = [
            ['label' => 'صافي المبيعات', 'value' => $current['sales'], 'previous' => $previous['sales'], 'dot' => 'bg-gold-500'],
            ['label' => 'إجمالي الربح', 'value' => $current['profit'], 'previous' => $previous['profit'], 'dot' => 'bg-emerald-500'],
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
        <article class="kok-card overflow-hidden"><div class="border-b p-5"><h2 class="font-black">أحدث الطلبات</h2></div>@forelse($recentOrders as $order)<div class="flex items-center justify-between border-b px-5 py-3 last:border-0"><div><p class="text-sm font-bold">{{ $order->order_number }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $order->customer_name }}</p></div><div class="text-left"><span class="kok-badge">{{ $order->status->value }}</span><p class="mt-1 text-xs" dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</p></div></div>@empty<x-empty-state title="لا توجد طلبات" description="لم تسجل طلبات بعد."/>@endforelse</article>
        <article class="kok-card overflow-hidden"><div class="border-b p-5"><h2 class="font-black">أحدث فواتير البيع</h2></div>@forelse($recentSales as $invoice)<div class="flex items-center justify-between border-b px-5 py-3 last:border-0"><div><p class="text-sm font-bold">{{ $invoice->invoice_number }}</p><p class="text-xs text-[var(--kok-muted)]">{{ $invoice->customer?->name ?? 'بيع مباشر' }}</p></div><div class="text-left"><span class="kok-badge">{{ $invoice->status->value }}</span><p class="mt-1 text-xs" dir="ltr">{{ number_format((float) $invoice->grand_total, 2) }} {{ $invoice->currency }}</p></div></div>@empty<x-empty-state title="لا توجد فواتير" description="لم تسجل فواتير بيع بعد."/>@endforelse</article>
    </section>
</div>
