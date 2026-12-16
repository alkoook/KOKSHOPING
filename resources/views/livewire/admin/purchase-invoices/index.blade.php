<div class="space-y-6">
    <x-page-header title="فواتير الشراء" description="اعتماد الفاتورة يزيد المخزون داخل معاملة واحدة ويحفظ تكلفة كل بند.">
        @can('purchases.create')<a href="{{ route('admin.purchases.create') }}" wire:navigate class="kok-btn kok-btn-primary">فاتورة شراء جديدة</a>@endcan
    </x-page-header>
    <div class="kok-card grid gap-3 p-4 md:grid-cols-3"><input wire:model.live.debounce.350ms="search" class="kok-input md:col-span-2" placeholder="رقم الفاتورة أو المورد…"><select wire:model.live="status" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select></div>
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>الفاتورة</th><th>المورد</th><th>المستودع</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th></th></tr></thead><tbody>
        @forelse($invoices as $invoice)<tr><td><a href="{{ route('admin.purchases.show', $invoice) }}" wire:navigate class="font-extrabold text-[var(--kok-accent)]">{{ $invoice->invoice_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $invoice->invoice_date->format('Y-m-d') }}</p></td><td>{{ $invoice->supplier->name }}</td><td>{{ $invoice->warehouse->name }}</td><td>{{ $invoice->items_count }}</td><td dir="ltr">{{ number_format((float)$invoice->grand_total,2) }} {{ $invoice->currency }}</td><td><span class="kok-badge">{{ $invoice->payment_status->label() }}</span></td><td><span class="kok-badge">{{ $invoice->status->label() }}</span></td><td><a href="{{ route('admin.purchases.show', $invoice) }}" wire:navigate class="kok-btn kok-btn-secondary">فتح</a></td></tr>
        @empty<tr><td colspan="8"><x-empty-state title="لا توجد فواتير شراء" description="أنشئ فاتورة الشراء الأولى وراجعها قبل الاعتماد."/></td></tr>@endforelse
    </tbody></table></div>{{ $invoices->links() }}
</div>
