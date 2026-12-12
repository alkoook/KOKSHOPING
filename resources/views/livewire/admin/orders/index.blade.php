<div class="space-y-6">
    <x-page-header title="الطلبات" description="طلبات الإدارة والمتجر العام في دورة تشغيلية واحدة." />
    @error('orderStatus')<div class="kok-card border-rose-500/40 p-4 text-sm text-rose-700 dark:text-rose-300" role="alert">{{ $message }}</div>@enderror

    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input wire:model.live.debounce.350ms="search" class="kok-input" placeholder="رقم الطلب أو العميل أو الهاتف…">
        <select wire:model.live="status" class="kok-input">
            <option value="">كل الحالات</option>
            @foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach
        </select>
        <select wire:model.live="paymentStatus" class="kok-input"><option value="">كل حالات الدفع</option>@foreach($paymentStatuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
        <label class="kok-field"><span class="kok-label">من تاريخ</span><input wire:model.live="from" type="date" class="kok-input"></label>
        <label class="kok-field"><span class="kok-label">إلى تاريخ</span><input wire:model.live="to" type="date" class="kok-input"></label>
        <select wire:model.live="areaId" class="kok-input"><option value="">كل المناطق</option>@foreach($areas as $area)<option value="{{ $area->id }}">{{ $area->name }}</option>@endforeach</select>
        <select wire:model.live="shippingMethodId" class="kok-input"><option value="">كل شركات/طرق الشحن</option>@foreach($shippingMethods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach</select>
    </div>

    <section class="kok-card space-y-3 p-4 print:hidden"><h2 class="font-black">طباعة وتصدير الطلبات</h2><p class="text-sm kok-muted">تُطبق جميع المرشحات الحالية على الصفحات كلها، أو على الطلبات المحددة فقط. المبالغ المطلوب تحصيلها تخص الدفع عند التسليم وغير المقبوض فعلياً.</p>
        <div class="flex flex-wrap gap-2"><a href="{{ route('admin.orders.print', ['filters' => $this->activeFilters()]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-primary">طباعة كل النتائج</a><button type="button" wire:click="requestExport('pdf')" class="kok-btn kok-btn-secondary">PDF لكل النتائج</button><button type="button" wire:click="requestExport('xlsx')" class="kok-btn kok-btn-secondary">XLSX لكل النتائج</button>
            @if($selectedIds !== [])<a href="{{ route('admin.orders.print', ['filters' => $this->activeFilters(), 'selected_ids' => $selectedIds]) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary">طباعة المحدد ({{ count($selectedIds) }})</a><button type="button" wire:click="requestExport('pdf', 'selected')" class="kok-btn kok-btn-secondary">PDF للمحدد</button><button type="button" wire:click="requestExport('xlsx', 'selected')" class="kok-btn kok-btn-secondary">XLSX للمحدد</button>@endif
            <a href="{{ route('admin.background-tasks.index') }}" wire:navigate class="kok-btn kok-btn-secondary">ملفات التصدير</a></div>
        @error('selectedIds')<p role="alert" class="text-red-600">{{ $message }}</p>@enderror
    </section>

    <div class="kok-table-wrap">
        <table class="kok-table">
            <thead><tr><th>تحديد</th><th>الطلب</th><th>العميل</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th>الإجراء</th></tr></thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td><input type="checkbox" wire:model.live="selectedIds" value="{{ $order->id }}" aria-label="تحديد الطلب {{ $order->order_number }}"></td>
                        <td><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="font-extrabold hover:text-[var(--kok-accent-strong)]">{{ $order->order_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $order->created_at->format('Y-m-d H:i') }}</p></td>
                        <td><p>{{ $order->customer_name }}</p><p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $order->customer_phone }}</p></td>
                        <td>{{ $order->items_count }}</td>
                        <td dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</td>
                        <td><span class="kok-badge" data-status="{{ $order->payment_status->value }}">{{ $order->payment_status->label() }}</span></td>
                        <td><span class="kok-badge" data-status="{{ $order->status->value }}">{{ $order->status->label() }}</span></td>
                        <td><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="kok-btn kok-btn-secondary">إدارة الطلب</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8"><x-empty-state title="لا توجد طلبات" description="ستظهر الطلبات هنا عند تسجيلها." /></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $orders->links() }}
</div>
