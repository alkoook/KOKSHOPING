<div class="space-y-6" dir="rtl">
    <x-page-header title="التقارير والتحليلات" description="نتائج تشغيلية منفصلة عن القوائم المالية الرسمية، مع عرض واضح لعملة كل تقرير."></x-page-header>
    @if($filterError)<p role="alert" class="border border-red-500 p-3 text-sm">{{ $filterError }}</p>@endif
    <div class="grid gap-5 xl:grid-cols-[17rem_minmax(0,1fr)]">
        <aside class="kok-card self-start p-4 xl:sticky xl:top-24" x-data="{ query: '' }">
            <label class="kok-field"><span class="kok-label">ابحث عن تقرير</span><input class="kok-input" x-model="query" placeholder="المبيعات، المخزون، الذمم..."></label>
            <nav class="mt-4 max-h-[60vh] space-y-3 overflow-y-auto" aria-label="أنواع التقارير">
                @foreach(collect($catalog)->groupBy(fn($row) => $row[1], preserveKeys: true) as $group => $reports)
                    <section><h2 class="mb-1 text-sm font-bold">{{ $group }}</h2><div class="space-y-1">@foreach($reports as $slug => $details)
                        @if(!in_array($slug, ['customers', 'receivables'], true) || auth()->user()->can('customers.manage'))
                            @if(!in_array($slug, ['suppliers', 'payables'], true) || auth()->user()->can('suppliers.manage'))
                                <a x-show="!query || @js($details[0]).includes(query)" class="block rounded-md px-3 py-2 text-sm transition hover:bg-[var(--kok-surface-alt)] {{ $this->slug === $slug ? 'font-bold underline' : '' }}" href="{{ route('admin.reports.center', ['slug' => $slug]) }}" wire:navigate>{{ $details[0] }}</a>
                            @endif
                        @endif
                    @endforeach</div></section>
                @endforeach
            </nav>
        </aside>
        <main class="min-w-0 space-y-5">
            @if($result)
                <section class="kok-card space-y-4 p-5">
                    <div><h2 class="text-xl font-bold">{{ $result['title'] }}</h2><p class="text-sm">{{ $result['basis'] }}</p><p class="mt-1 text-xs kok-muted">الفترة: {{ $from }} — {{ $to }} · أُنشئ: {{ now()->timezone(config('app.business_timezone'))->format('Y-m-d H:i') }}</p></div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        @forelse($result['summary'] as $label => $value)<div class="kok-card p-3"><strong class="block text-lg tabular-nums" dir="ltr">{{ $value }}</strong><span class="text-sm">{{ $label }}</span>@if(isset($result['comparison'][$label]))<small class="block text-xs tabular-nums">الفترة السابقة: {{ $result['comparison'][$label] }}</small>@endif</div>@empty<div class="kok-card p-3"><strong class="block text-lg tabular-nums">{{ $result['rows']->total() }}</strong><span class="text-sm">سجل مطابق</span></div>@endforelse
                    </div>
                    <div class="flex flex-wrap gap-2 print:hidden">@foreach(['today' => 'اليوم', 'yesterday' => 'أمس', 'week' => 'الأسبوع', 'month' => 'الشهر', 'quarter' => 'الربع', 'year' => 'السنة'] as $period => $label)<button type="button" class="kok-btn kok-btn-secondary" wire:click="preset('{{ $period }}')">{{ $label }}</button>@endforeach</div>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4 print:hidden">
                        <label class="kok-field"><span class="kok-label">من</span><input type="date" class="kok-input" wire:model.live="from"></label>
                        <label class="kok-field"><span class="kok-label">إلى</span><input type="date" class="kok-input" wire:model.live="to"></label>
                        @if(!in_array($this->slug, ['profit-loss', 'receivables', 'payables', 'treasury', 'financial-position'], true))<label class="kok-field"><span class="kok-label">العملة الأصلية</span><select class="kok-input" wire:model.live="currency">@foreach($currencies as $currencyOption)<option value="{{ $currencyOption->code }}">{{ $currencyOption->name }} ({{ $currencyOption->code }})</option>@endforeach</select></label>@endif
                        <label class="kok-field"><span class="kok-label">بحث في السجلات</span><input class="kok-input" wire:model.live.debounce.400ms="search"></label>
                        @if(in_array($this->slug, ['inventory-valuation', 'inventory-movements', 'inventory-performance'], true))
                            <label class="kok-field"><span class="kok-label">المستودع</span><select class="kok-input" wire:model.live="warehouseId"><option value="">كل المستودعات</option>@foreach($warehouses as $warehouse)<option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>@endforeach</select></label>
                        @endif
                        @if($this->slug === 'orders')
                            <label class="kok-field"><span class="kok-label">منطقة التوصيل</span><select class="kok-input" wire:model.live="areaId"><option value="">كل المناطق</option>@foreach($areas as $area)<option value="{{ $area->id }}">{{ $area->name }}</option>@endforeach</select></label>
                            <label class="kok-field"><span class="kok-label">طريقة التوصيل</span><select class="kok-input" wire:model.live="shippingMethodId"><option value="">كل الطرق</option>@foreach($shippingMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select></label>
                        @endif
                        @if(in_array($this->slug, ['orders', 'payments'], true))
                            <label class="kok-field"><span class="kok-label">طريقة الدفع</span><select class="kok-input" wire:model.live="paymentMethod"><option value="">كل الطرق</option>@foreach(\App\Enums\PaymentMethod::cases() as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select></label>
                        @endif
                        @if($this->slug === 'couriers')
                            <label class="kok-field"><span class="kok-label">المندوب</span><select class="kok-input" wire:model.live="courierId"><option value="">كل المندوبين</option>@foreach($couriers as $courier)<option value="{{ $courier->id }}">{{ $courier->name }}</option>@endforeach</select></label>
                        @endif
                        @if($this->slug === 'expenses')
                            <label class="kok-field"><span class="kok-label">تصنيف المصروف</span><select class="kok-input" wire:model.live="categoryId"><option value="">كل التصنيفات</option>@foreach($expenseCategories as $category)<option value="{{ $category->id }}">{{ $category->name }}</option>@endforeach</select></label>
                        @endif
                    </div>
                    @if($result['warning'])<p class="border border-amber-500 p-3 text-sm" role="alert">{{ $result['warning'] }}</p>@endif
                    @error('export')<p class="text-red-600" role="alert">{{ $message }}</p>@enderror
                    <div class="flex flex-wrap gap-2 print:hidden">
                        <button type="button" class="kok-btn kok-btn-secondary" wire:click="requestExport('xlsx')" wire:loading.attr="disabled">تصدير XLSX</button>
                        <button type="button" class="kok-btn kok-btn-secondary" wire:click="requestExport('pdf')" wire:loading.attr="disabled">تصدير PDF</button>
                        <a class="kok-btn kok-btn-secondary" href="{{ route('admin.background-tasks.index') }}" wire:navigate>ملفات التقارير</a>
                        <button type="button" class="kok-btn kok-btn-secondary" onclick="window.print()">طباعة</button>
                    </div>
                    <p class="text-xs print:hidden">عند تجاوز حجم الملف، يُقدّم التنزيل كأرشيف ZIP يحوي جميع أجزاء XLSX أو PDF دون حذف أي صف.</p>
                </section>
                @if($result['columns'])
                    <section class="kok-table-wrap overflow-x-auto"><table class="kok-table min-w-[640px]"><thead><tr>@foreach($result['columns'] as $label)<th>{{ $label }}</th>@endforeach</tr></thead><tbody>
                        @forelse($result['rows'] as $row)<tr>@foreach($result['columns'] as $key => $label)<td dir="{{ in_array($key, ['amount', 'total', 'grand_total', 'paid_total', 'line_total', 'line_cost', 'gross_profit', 'quantity', 'rate', 'valuation_value', 'valuation_quantity'], true) ? 'ltr' : 'rtl' }}">@if(data_get($row, 'record_id') && (($key === 'invoice_number' && in_array($this->slug, ['sales', 'purchases'], true)) || ($key === 'order_number' && $this->slug === 'orders')))<a class="font-bold text-[var(--kok-accent)] underline-offset-4 hover:underline" href="{{ route(match($this->slug) {'sales' => 'admin.sales.show', 'purchases' => 'admin.purchases.show', default => 'admin.orders.show'}, data_get($row, 'record_id')) }}" wire:navigate>{{ data_get($row, $key) }}</a>@else{{ data_get($row, $key) ?? '—' }}@endif</td>@endforeach</tr>@empty<tr><td colspan="{{ count($result['columns']) }}">لا توجد بيانات موثقة لهذه الفترة والتصفية.</td></tr>@endforelse
                    </tbody></table></section>
                    <div class="print:hidden">{{ $result['rows']->links() }}</div>
                @endif
            @else
                <section class="kok-card p-6"><h2 class="text-xl font-bold">اختر تقريراً للبدء</h2><p class="mt-2 text-sm">تتوفر تقارير المبيعات والمخزون والمالية والتوصيل من القائمة. تعرض التقارير المالية قيوداً مرحّلة فقط، ولا تُعامل قيمة الطلبات كإيراد معترف به.</p><a class="kok-btn kok-btn-secondary mt-4" href="{{ route('admin.reports.index') }}">التقارير المحاسبية التفصيلية الحالية</a></section>
            @endif
        </main>
    </div>
</div>
