<div class="space-y-6" x-data="{ openPrintTab(url) { window.open(url, '_blank', 'noopener') } }" x-on:kok-open-print-tab.window="openPrintTab($event.detail.url)">
    <x-page-header title="الطلبات" description="طلبات الإدارة والمتجر العام في دورة تشغيلية واحدة."><a href="{{ route('admin.orders.create') }}" wire:navigate class="kok-btn kok-btn-primary">+ إنشاء طلب يدوي</a></x-page-header>
    @error('orderStatus')<div class="kok-card border-rose-500/40 p-4 text-sm text-rose-700 dark:text-rose-300" role="alert">{{ $message }}</div>@enderror

    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input wire:model.live.debounce.350ms="search" class="kok-input" placeholder="رقم الطلب أو العميل أو الهاتف…">
        <select wire:model.live="status" class="kok-input">
            <option value="">كل الحالات</option>
            @foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach
        </select>
        <select wire:model.live="paymentStatus" class="kok-input"><option value="">كل حالات الدفع</option>@foreach($paymentStatuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
        <select wire:model.live="orderSource" class="kok-input"><option value="">كل مصادر الطلبات</option><option value="storefront">المتجر الإلكتروني</option><option value="facebook">فيسبوك</option><option value="instagram">إنستغرام</option><option value="whatsapp">واتساب</option><option value="phone">اتصال هاتفي</option><option value="direct">طلب مباشر</option><option value="other">أخرى</option></select>
        <label class="kok-field"><span class="kok-label">من تاريخ</span><input wire:model.live="from" type="date" class="kok-input"></label>
        <label class="kok-field"><span class="kok-label">إلى تاريخ</span><input wire:model.live="to" type="date" class="kok-input"></label>
        <select wire:model.live="areaId" class="kok-input"><option value="">كل المناطق</option>@foreach($areas as $area)<option value="{{ $area->id }}">{{ $area->name }}</option>@endforeach</select>
        <select wire:model.live="shippingMethodId" class="kok-input"><option value="">كل شركات/طرق الشحن</option>@foreach($shippingMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>
    </div>

    <section class="kok-card space-y-3 p-4 print:hidden"><h2 class="font-black">طباعة وتصدير الطلبات</h2><p class="text-sm kok-muted">تُطبق جميع المرشحات الحالية على الصفحات كلها، أو على الطلبات المحددة فقط. المبالغ المطلوب تحصيلها تخص الدفع عند التسليم وغير المقبوض فعلياً.</p>
        <div class="flex flex-wrap gap-2"><a href="{{ route('admin.orders.print', ['filters' => $this->activeFilters()]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-primary">طباعة كشف الشحن A4 لكل النتائج</a><button type="button" wire:click="requestExport('pdf')" class="kok-btn kok-btn-secondary">PDF لكل النتائج</button><button type="button" wire:click="requestExport('xlsx')" class="kok-btn kok-btn-secondary">XLSX لكل النتائج</button>
            @if($selectedIds !== [])<a href="{{ route('admin.orders.print', ['filters' => $this->activeFilters(), 'selected_ids' => $selectedIds]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary">طباعة كشف الشحن A4 للمحدد ({{ count($selectedIds) }})</a><button type="button" wire:click="requestExport('pdf', 'selected')" class="kok-btn kok-btn-secondary">PDF للمحدد</button><button type="button" wire:click="requestExport('xlsx', 'selected')" class="kok-btn kok-btn-secondary">XLSX للمحدد</button>@endif
            <a href="{{ route('admin.background-tasks.index') }}" wire:navigate class="kok-btn kok-btn-secondary">ملفات التصدير</a></div>
        @error('selectedIds')<p role="alert" class="text-red-600">{{ $message }}</p>@enderror
        @if($printIneligible !== [])
            <div class="kok-card border-amber-500/40 p-4 text-sm text-amber-800 dark:text-amber-300" role="alert" aria-label="طلبات غير قابلة للطباعة">
                <strong class="block font-bold">تعذّرت طباعة إيصالات بعض الطلبات المحددة</strong>
                <p class="mt-1">تُطبع إيصالات الطلبات المؤكدة ومراحلها اللاحقة فقط، والحالات التالية لا تسمح بالطباعة. ألغِ تحديد هذه الطلبات ثم أعد المحاولة.</p>
                <ul class="mt-2 space-y-1">
                    @foreach($printIneligible as $item)
                        <li class="flex flex-wrap items-center gap-2"><span dir="ltr" class="font-extrabold">{{ $item['order_number'] }}</span><span class="kok-badge" data-status="{{ $item['status_value'] }}">{{ $item['status_label'] }}</span></li>
                    @endforeach
                </ul>
                <button type="button" wire:click="deselectIneligible" class="kok-btn kok-btn-secondary mt-3">إلغاء تحديد الطلبات غير المؤهلة ({{ count($printIneligible) }})</button>
            </div>
        @endif
        @if($selectedIds !== [])<button type="button" wire:click="printSelectedLabels" class="kok-btn kok-btn-secondary">طباعة حرارية 80 مم لإيصالات المحدد ({{ count($selectedIds) }})</button>@endif
    </section>

    <section class="kok-card space-y-3 p-4" aria-label="تصدير لشركة التوصيل">
        <h2 class="font-black">تصدير لشركة التوصيل</h2>
        <p class="text-sm kok-muted">يُستخدم قالب الشركة الأصلي. يشمل الملف الطلبات المؤكدة فقط؛ ثمن البضاعة المتبقي منفصل عن أجور الشحن.</p>
        <div class="flex flex-wrap items-end gap-3">
            <label class="kok-field"><span class="kok-label">نوع الطرد</span><select wire:model="shippingPackageType" class="kok-input">@foreach($packageTypes as $packageType)<option value="{{ $packageType }}">{{ $packageType }}</option>@endforeach</select></label>
            <button type="button" wire:click="exportForShippingCompany('all')" wire:loading.attr="disabled" class="kok-btn kok-btn-primary">تصدير جميع النتائج المرشّحة</button>
            @if($selectedIds !== [])<button type="button" wire:click="exportForShippingCompany('selected')" wire:loading.attr="disabled" class="kok-btn kok-btn-secondary">تصدير المحدد ({{ count($selectedIds) }})</button>@endif
        </div>
        @error('shippingPackageType')<p role="alert" class="text-sm text-rose-600">{{ $message }}</p>@enderror
    </section>

    <section class="kok-card space-y-3 p-4" aria-label="إدارة الطلبات المحددة">
        <div class="flex flex-wrap items-center gap-2"><strong>الطلبات المحددة: {{ count($selectedIds) }}</strong><button type="button" wire:click="selectPage" class="kok-btn kok-btn-secondary">تحديد كل طلبات الصفحة</button><button type="button" wire:click="selectAllFiltered" class="kok-btn kok-btn-secondary">تحديد جميع النتائج المرشّحة</button><button type="button" wire:click="clearSelection" class="kok-btn kok-btn-secondary">إلغاء التحديد</button></div>
        @can('orders.update')
            <div class="flex flex-wrap items-end gap-3">
                <label class="kok-field"><span class="kok-label">المرحلة التالية</span><select wire:model.live.change="bulkStatus" class="kok-input"><option value="">اختر الحالة</option>@foreach($statuses as $item)@if(in_array($item->value, ['confirmed', 'processing', 'shipped', 'delivered', 'failed_delivery', 'cancelled'], true))<option value="{{ $item->value }}">{{ $item->label() }}</option>@endif @endforeach</select></label>
                <button type="button" wire:click="changeSelectedStatus" wire:loading.attr="disabled" data-kok-confirm="{{ $bulkStatus === 'delivered' ? 'سيتم اعتماد الطلبات المحددة كطلبات مسلّمة وتسجيل تحصيل المبالغ المتبقية وإنشاء فواتير المبيعات تلقائياً.' : 'تأكيد تحديث حالة الطلبات المحددة؟' }}" class="kok-btn kok-btn-primary">تحديث حالة المحدد</button>
                @if($bulkStatus === 'delivered')<p class="text-sm">قيمة الطلبات المحددة: @foreach($selectedTotals as $code => $total)<span dir="ltr">{{ $total }} {{ $code }}</span> @endforeach — يُحصّل المتبقي الفعلي بعد الدفعات والمقدمات والخصومات.</p>@endif
                <label class="kok-field"><span class="kok-label">شركة التوصيل</span><select wire:model.change="bulkShippingMethodId" class="kok-input"><option value="">اختر الشركة</option>@foreach($companyMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select></label>
                <button type="button" wire:click="assignSelectedShippingMethod" wire:loading.attr="disabled" class="kok-btn kok-btn-secondary">إسناد الشركة للمحدد</button>
            </div>
            <p class="text-sm kok-muted">تُنفّذ انتقالات الحالة المسموحة فقط، ويُعرض سبب فشل كل طلب.</p>
            @error('bulkStatus')<p role="alert" class="text-sm text-rose-600">{{ $message }}</p>@enderror
            @error('bulkShippingMethodId')<p role="alert" class="text-sm text-rose-600">{{ $message }}</p>@enderror
            @if($bulkResult !== '')<div role="status" aria-live="polite" class="rounded-lg border border-[var(--kok-border)] p-3 text-sm"><strong>{{ $bulkResult }}</strong>@if($bulkFailures !== [])<ul class="mt-2 list-inside list-disc space-y-1">@foreach($bulkFailures as $failure)<li>{{ $failure }}</li>@endforeach</ul>@endif</div>@endif
        @endcan
    </section>

    <div class="kok-table-wrap">
        <table class="kok-table">
            <thead><tr><th>تحديد</th><th>الطلب</th><th>العميل</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th>الإجراء</th></tr></thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td><input type="checkbox" wire:model.live="selectedIds" value="{{ $order->id }}" wire:key="order-select-{{ $order->id }}" aria-label="تحديد الطلب {{ $order->order_number }}"></td>
                        <td><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="font-extrabold hover:text-[var(--kok-accent-strong)]">{{ $order->order_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $order->created_at->format('Y-m-d H:i') }} · {{ $order->sourceLabel() }}</p></td>
                        <td><p>{{ $order->customer_name }}</p><p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $order->customer_phone }}</p></td>
                        <td>{{ $order->items_count }}</td>
                        <td dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</td>
                        <td><span class="kok-badge" data-status="{{ $order->payment_status->value }}">{{ $order->payment_status->label() }}</span></td>
                        <td><span class="kok-badge" data-status="{{ $order->status->value }}">{{ $order->status->label() }}</span></td>
                        <td class="space-y-1"><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="kok-btn kok-btn-secondary">إدارة الطلب</a>@if(in_array($order->status, [\App\Enums\OrderStatus::Confirmed, \App\Enums\OrderStatus::Processing, \App\Enums\OrderStatus::Shipped, \App\Enums\OrderStatus::Delivered, \App\Enums\OrderStatus::FailedDelivery], true))<a href="{{ route('admin.orders.labels', ['selected_ids' => [$order->id]]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary">طباعة الطلب</a>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="8"><x-empty-state title="لا توجد طلبات" description="ستظهر الطلبات هنا عند تسجيلها." /></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $orders->links() }}
</div>
