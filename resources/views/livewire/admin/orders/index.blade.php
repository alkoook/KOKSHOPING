<div class="space-y-6">
    <x-page-header title="الطلبات" description="طلبات الإدارة والمتجر العام في دورة تشغيلية واحدة." />
    @error('orderStatus')<div class="kok-card border-rose-500/40 p-4 text-sm text-rose-700 dark:text-rose-300" role="alert">{{ $message }}</div>@enderror

    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input wire:model.live.debounce.350ms="search" class="kok-input md:col-span-2" placeholder="رقم الطلب أو العميل أو الهاتف…">
        <select wire:model.live="status" class="kok-input">
            <option value="">كل الحالات</option>
            @foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach
        </select>
    </div>

    <div class="kok-table-wrap">
        <table class="kok-table">
            <thead><tr><th>الطلب</th><th>العميل</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th>الإجراء</th></tr></thead>
            <tbody>
                @forelse($orders as $order)
                    <tr>
                        <td><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="font-extrabold hover:text-[var(--kok-accent-strong)]">{{ $order->order_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $order->created_at->format('Y-m-d H:i') }}</p></td>
                        <td><p>{{ $order->customer_name }}</p><p class="text-xs text-[var(--kok-muted)]" dir="ltr">{{ $order->customer_phone }}</p></td>
                        <td>{{ $order->items_count }}</td>
                        <td dir="ltr">{{ number_format((float) $order->grand_total, 2) }} {{ $order->currency }}</td>
                        <td><span class="kok-badge" data-status="{{ $order->payment_status->value }}">{{ $order->payment_status->label() }}</span></td>
                        <td><span class="kok-badge" data-status="{{ $order->status->value }}">{{ $order->status->label() }}</span></td>
                        <td><div class="flex flex-wrap gap-1"><a href="{{ route('admin.orders.show', $order) }}" wire:navigate class="kok-btn kok-btn-secondary">التفاصيل</a>@can('orders.update')@foreach($order->status->allowedTransitions() as $next)@if($next !== \App\Enums\OrderStatus::Delivered || auth()->user()->can('sales.create'))<button wire:click="changeStatus({{ $order->id }}, '{{ $next->value }}')" wire:confirm="تغيير حالة الطلب إلى {{ $next->label() }}؟" class="kok-btn kok-btn-secondary">{{ $next->label() }}</button>@endif @endforeach@endcan</div></td>
                    </tr>
                @empty
                    <tr><td colspan="7"><x-empty-state title="لا توجد طلبات" description="ستظهر الطلبات هنا عند تسجيلها." /></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $orders->links() }}
</div>
