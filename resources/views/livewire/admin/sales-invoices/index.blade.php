<div class="space-y-6">
    <x-page-header title="فواتير البيع" description="القيم التاريخية والتكلفة والربح تحفظ عند الاعتماد ولا تعاد من أسعار المنتج الحالية.">
        @can('sales.create')<a href="{{ route('admin.sales.create') }}" wire:navigate class="kok-btn kok-btn-primary">فاتورة بيع جديدة</a>@endcan
    </x-page-header>
    <div class="kok-card grid gap-3 p-4 md:grid-cols-3">
        <input wire:model.live.debounce.350ms="search" class="kok-input md:col-span-2" placeholder="رقم الفاتورة أو العميل…">
        <select wire:model.live="status" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
    </div>
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>الفاتورة</th><th>العميل</th><th>المستودع</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th>الإجراءات</th></tr></thead><tbody>
        @forelse($invoices as $invoice)
            <tr>
                <td><a href="{{ route('admin.sales.show', $invoice) }}" wire:navigate class="font-extrabold text-[var(--kok-accent)]">{{ $invoice->invoice_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $invoice->invoice_date->format('Y-m-d') }}</p></td>
                <td>{{ $invoice->customer?->name ?? 'بيع مباشر' }}</td><td>{{ $invoice->warehouse->name }}</td><td>{{ $invoice->items_count }}</td>
                <td dir="ltr">{{ number_format((float) $invoice->grand_total, 2) }} {{ $invoice->currency }}</td>
                <td><span class="kok-badge">{{ $invoice->payment_status->label() }}</span></td><td><span class="kok-badge">{{ $invoice->status->label() }}</span></td>
                <td><div class="flex flex-wrap gap-2"><a href="{{ route('admin.sales.show', $invoice) }}" wire:navigate class="kok-btn kok-btn-secondary">فتح</a><a href="{{ route('admin.sales.thermal-print', $invoice) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary" aria-label="طباعة حرارية للفاتورة {{ $invoice->invoice_number }}"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V3h12v6M6 18H4a2 2 0 0 0-2 2v5a2 2 0 0 0 2 2h2m12 0h2a2 2 0 0 0 2-2v-5a2 2 0 0 0-2-2h-2M6 15h12v6H6z"/></svg><span>طباعة حرارية</span></a></div></td>
            </tr>
        @empty<tr><td colspan="8"><x-empty-state title="لا توجد فواتير بيع" description="أنشئ فاتورة البيع الأولى وراجعها قبل الاعتماد."/></td></tr>@endforelse
    </tbody></table></div>{{ $invoices->links() }}
</div>
