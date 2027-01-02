@extends('master.layout')
@section('title', 'الإدارة المركزية')
@section('content')
    @php
        $labels = ['branch1' => 'الفرع الأول', 'branch2' => 'الفرع الثاني'];
        $statusLabels = ['online' => 'متصل', 'stale' => 'بيانات قديمة', 'offline' => 'غير متصل'];
        $metricLabels = ['revenue' => 'الإيراد الدفتري', 'cogs' => 'تكلفة البضاعة', 'gross_profit' => 'الربح الإجمالي', 'expenses' => 'مصروفات أخرى', 'net_profit' => 'صافي الربح'];
        $totals = $report['totals'];
        $currency = $totals['functional_currency'] ?? null;
        $maxRevenue = '0.0000';
        $maxProfit = '0.0000';
        foreach ($report['branches'] as $branch) {
            if ($branch['state'] === 'online' && bccomp($branch['snapshot']['revenue'], $maxRevenue, 4) > 0) {
                $maxRevenue = $branch['snapshot']['revenue'];
            }
            if ($branch['state'] === 'online' && bccomp($branch['snapshot']['net_profit'], $maxProfit, 4) > 0) {
                $maxProfit = $branch['snapshot']['net_profit'];
            }
        }
    @endphp

    <div class="master-page-head">
        <div>
            <h1>الإدارة المركزية</h1>
            <p class="master-muted">أرقام معتمدة من دفاتر الفروع، مع حالة اتصال كل مصدر.</p>
        </div>
        <form method="post" action="{{ route('master.dashboard.refresh') }}">
            @csrf
            <input type="hidden" name="period" value="{{ $period }}">
            <input type="hidden" name="from" value="{{ $report['from'] }}">
            <input type="hidden" name="to" value="{{ $report['to'] }}">
            <button type="submit" class="master-action">تحديث الآن</button>
        </form>
    </div>

    <form method="get" action="{{ route('master.dashboard') }}" class="master-filters master-panel" aria-label="تصفية التقرير">
        <label>الفترة
            <select class="master-input" name="period" id="master-period">
                @foreach(['today' => 'اليوم', 'yesterday' => 'أمس', 'week' => 'هذا الأسبوع', 'month' => 'هذا الشهر', 'custom' => 'فترة مخصصة'] as $value => $label)
                    <option value="{{ $value }}" @selected($period === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        <label>من
            <input class="master-input" type="date" name="from" value="{{ $report['from'] }}">
        </label>
        <label>إلى
            <input class="master-input" type="date" name="to" value="{{ $report['to'] }}">
        </label>
        <button class="master-action" type="submit">عرض الفترة</button>
        <span class="master-muted master-filter-note">{{ $report['from'] }} — {{ $report['to'] }}</span>
    </form>

    @if($totals === null)
        <div class="master-alert" role="status">الإجمالي الموحد غير متاح حتى تتصل جميع الفروع وتُراجع عملاتها. تظهر آخر بيانات كل فرع أدناه مع حالتها.</div>
    @else
        <section aria-labelledby="consolidated-title" class="master-section">
            <div class="master-section-head"><h2 id="consolidated-title">الإجمالي الموحد</h2><span class="master-muted">القيم الدفترية بالعملة الوظيفية المتوافقة فقط</span></div>
            <div class="master-kpis">
                @foreach($metricLabels as $key => $label)
                    <article class="master-kpi"><h3>{{ $label }}</h3><strong>{{ $totals[$key] ?? 'غير متاح' }}</strong><small>{{ $totals[$key] === null ? 'تحتاج مطابقة' : $currency }}</small></article>
                @endforeach
            </div>
            <div class="master-grid master-section">
                <article class="master-panel"><h3>مبيعات الفواتير المرحّلة</h3><ul class="master-data-list">@forelse($totals['sales'] as $sale)<li><span>{{ $sale['currency'] }} {{ $sale['denomination'] ? '('.$sale['denomination'].')' : '' }} · {{ $sale['documents'] }} فاتورة</span><strong>{{ $sale['amount'] }}</strong></li>@empty<li>لا توجد فواتير في الفترة</li>@endforelse</ul></article>
                <article class="master-panel"><h3>السيولة في خزائن المنصة</h3><ul class="master-data-list">@forelse($totals['treasury'] as $code => $amount)<li><span>{{ $code }}</span><strong>{{ $amount }}</strong></li>@empty<li>لا توجد أرصدة</li>@endforelse</ul></article>
                <article class="master-panel"><h3>الذمم حتى نهاية الفترة</h3><h4>عملاء</h4><ul class="master-data-list">@forelse($totals['receivables'] as $code => $amount)<li><span>{{ $code }}</span><strong>{{ $amount }}</strong></li>@empty<li>لا توجد ذمم عملاء</li>@endforelse</ul><h4>موردون</h4><ul class="master-data-list">@forelse($totals['payables'] as $code => $amount)<li><span>{{ $code }}</span><strong>{{ $amount }}</strong></li>@empty<li>لا توجد ذمم موردين</li>@endforelse</ul></article>
                <article class="master-panel"><h3>المخزون الحالي</h3><dl class="master-data-list"><div><dt>الكمية المملوكة</dt><dd>{{ $totals['inventory']['quantity'] }}</dd></div><div><dt>المحجوز</dt><dd>{{ $totals['inventory']['reserved'] }}</dd></div><div><dt>التقييم</dt><dd>{{ $totals['inventory']['value'] ?? 'غير متاح' }} {{ $totals['inventory']['value'] !== null ? $totals['inventory']['currency'] : '' }}</dd></div></dl><small class="master-muted">لقطة حالية؛ لا تتغير مع مرشح التاريخ.</small></article>
            </div>
            <div class="master-grid master-section"><article class="master-panel"><h3>الطلبات حسب الحالة</h3><ul class="master-data-list">@forelse($totals['orders'] as $status => $count)<li><span>{{ \App\Enums\OrderStatus::tryFrom($status)?->label() ?? $status }}</span><strong>{{ $count }}</strong></li>@empty<li>لا توجد طلبات في الفترة</li>@endforelse</ul></article></div>
        </section>
    @endif

    <section aria-labelledby="comparison-title" class="master-section">
        <div class="master-section-head"><h2 id="comparison-title">مقارنة الفروع</h2><span class="master-muted">الإيراد الدفتري حسب العملة الوظيفية لكل فرع</span></div>
        @if($totals !== null && $totals['revenue'] !== null)
            <div class="master-grid">
                @foreach(['revenue' => ['الإيراد', $maxRevenue], 'net_profit' => ['صافي الربح', $maxProfit]] as $metric => [$title, $maximum])
                    <div class="master-panel master-chart"><h3>{{ $title }}</h3>
                        @foreach($report['branches'] as $id => $branch)
                            @php $snapshot = $branch['snapshot']; $percent = $maximum !== '0.0000' && bccomp($snapshot[$metric], '0', 4) > 0 ? (int) bcdiv(bcmul($snapshot[$metric], '100', 4), $maximum, 0) : 0; @endphp
                            <div class="master-chart-row"><span>{{ $labels[$id] }}</span><div class="master-chart-track"><span style="width: {{ min(100, max(0, $percent)) }}%"></span></div><strong>{{ $snapshot[$metric] }} {{ $snapshot['functional_currency'] }}</strong></div>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @else
            <div class="master-panel master-muted">المقارنة العددية غير متاحة حتى تتصل الفروع وتستخدم عملة وظيفية متوافقة.</div>
        @endif
    </section>

    <section aria-labelledby="branches-title" class="master-section">
        <h2 id="branches-title">تفاصيل الفروع</h2>
        <div class="master-grid master-branch-grid">
            @foreach($report['branches'] as $id => $branch)
                @php $snapshot = $branch['snapshot']; @endphp
                <article class="master-panel master-branch">
                    <div class="master-branch-head"><h3>{{ $labels[$id] }}</h3><span class="master-state master-state-{{ $branch['state'] }}">{{ $statusLabels[$branch['state']] }}</span></div>
                    <p class="master-muted">آخر مزامنة ناجحة: {{ $branch['synced_at'] ? \Carbon\CarbonImmutable::parse($branch['synced_at'])->timezone(config('app.business_timezone'))->format('Y-m-d H:i') : 'لا توجد' }}</p>
                    @if($snapshot)
                        <dl class="master-data-list master-metrics">@foreach($metricLabels as $key => $label)<div><dt>{{ $label }}</dt><dd>{{ $snapshot[$key] ?? 'غير متاح' }} {{ $snapshot[$key] !== null ? $snapshot['functional_currency'] : '' }}</dd></div>@endforeach</dl>
                        <h4>المبيعات</h4><ul class="master-data-list">@forelse($snapshot['sales'] as $sale)<li><span>{{ $sale['currency'] }} {{ $sale['denomination'] ? '('.$sale['denomination'].')' : '' }} · {{ $sale['documents'] }} فاتورة</span><strong>{{ $sale['amount'] }}</strong></li>@empty<li>لا توجد مبيعات في الفترة</li>@endforelse</ul>
                        <h4>الخزائن والذمم</h4><ul class="master-data-list">@foreach(['treasury' => 'الخزينة', 'receivables' => 'ذمم العملاء', 'payables' => 'ذمم الموردين'] as $key => $label) @foreach($snapshot[$key] as $code => $amount)<li><span>{{ $label }} · {{ $code }}</span><strong>{{ $amount }}</strong></li>@endforeach @endforeach</ul>
                        <h4>الطلبات</h4><ul class="master-data-list">@forelse($snapshot['orders'] as $status => $count)<li><span>{{ \App\Enums\OrderStatus::tryFrom($status)?->label() ?? $status }}</span><strong>{{ $count }}</strong></li>@empty<li>لا توجد طلبات في الفترة</li>@endforelse</ul>
                        <p class="master-muted">المخزون الآن: {{ $snapshot['inventory']['quantity'] }} وحدة · التقييم {{ $snapshot['inventory']['value'] ?? 'غير متاح' }} {{ $snapshot['inventory']['value'] !== null ? $snapshot['inventory']['currency'] : '' }}</p>
                        @foreach($snapshot['warnings'] as $warning)<p class="master-warning">{{ $warning }}</p>@endforeach
                    @else <p class="master-muted">تعذر الاتصال بمصدر بيانات هذا الفرع.</p> @endif
                    @if($branchUrls[$id])<a class="master-link" href="{{ $branchUrls[$id] }}" rel="noopener noreferrer">دخول إدارة {{ $labels[$id] }} <span aria-hidden="true">↗</span></a>@endif
                </article>
            @endforeach
        </div>
    </section>
@endsection
