<div class="space-y-6">
    <x-page-header title="فواتير الشراء" description="اعتماد الفاتورة يزيد المخزون داخل معاملة واحدة ويحفظ تكلفة كل بند.">
        @can('purchases.create')<a href="{{ route('admin.purchases.create') }}" wire:navigate class="kok-btn kok-btn-primary">فاتورة شراء جديدة</a>@endcan
    </x-page-header>
    <div class="kok-card grid gap-3 p-4 md:grid-cols-4">
        <input wire:model.live.debounce.350ms="search" class="kok-input md:col-span-2" placeholder="رقم الفاتورة أو المورد…">
        <select wire:model.live="status" class="kok-input"><option value="">كل الحالات</option>@foreach($statuses as $item)<option value="{{ $item->value }}">{{ $item->label() }}</option>@endforeach</select>
        <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model.live="showArchived" class="size-4"> إظهار المؤرشفة</label>
    </div>
    @error('invoiceAction')<div class="rounded-xl border border-red-500/30 bg-red-500/10 p-4 text-sm text-red-600" role="alert">{{ $message }}</div>@enderror
    <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>الفاتورة</th><th>المورد</th><th>المستودع</th><th>العناصر</th><th>الإجمالي</th><th>الدفع</th><th>الحالة</th><th>الإجراءات</th></tr></thead><tbody>
        @forelse($invoices as $invoice)
            @php
                $isDraft = $invoice->status === \App\Enums\DocumentStatus::Draft;
                $isCancelled = $invoice->status === \App\Enums\DocumentStatus::Cancelled;
                $wasPosted = $invoice->posted_at !== null;
                $deletable = ($isDraft || $isCancelled) && ! $wasPosted;
                $archivable = ! $isDraft && $invoice->archived_at === null;
            @endphp
            <tr wire:key="purchase-invoice-row-{{ $invoice->id }}">
                <td><a href="{{ route('admin.purchases.show', $invoice) }}" wire:navigate class="font-extrabold text-[var(--kok-accent)]">{{ $invoice->invoice_number }}</a><p class="text-xs text-[var(--kok-muted)]">{{ $invoice->invoice_date->format('Y-m-d') }}</p></td>
                <td>{{ $invoice->supplier->name }}</td><td>{{ $invoice->warehouse->name }}</td><td>{{ $invoice->items_count }}</td>
                <td dir="ltr">{{ number_format((float) $invoice->grand_total, 2) }} {{ $invoice->currency }}</td>
                <td><span class="kok-badge">{{ $invoice->payment_status->label() }}</span></td>
                <td><span class="kok-badge">{{ $invoice->status->label() }}</span>@if($invoice->archived_at)<span class="kok-badge" title="مؤرشفة">مؤرشفة</span>@endif</td>
                <td>
                    <div class="flex flex-wrap gap-2">
                        <a href="{{ route('admin.purchases.show', $invoice) }}" wire:navigate class="kok-btn kok-btn-secondary">فتح</a>
                        @if(! $isCancelled)
                            <a href="{{ route('admin.purchases.thermal-print', $invoice) }}" target="_blank" rel="noopener" class="kok-btn kok-btn-secondary" aria-label="طباعة حرارية للفاتورة {{ $invoice->invoice_number }}"><svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" class="size-4"><path stroke-linecap="round" stroke-linejoin="round" d="M6 9V3h12v6M6 18H4a2 2 0 0 0-2 2v5a2 2 0 0 0 2 2h2m12 0h2a2 2 0 0 0 2-2v-5a2 2 0 0 0-2-2h-2M6 15h12v6H6z"/></svg><span>طباعة حرارية</span></a>
                        @endif
                        @if($isDraft && auth()->user()->can('purchases.create'))
                            <a href="{{ route('admin.purchases.edit', $invoice) }}" wire:navigate class="kok-btn kok-btn-secondary">تعديل</a>
                        @endif
                        @if($deletable && auth()->user()->can('purchases.create'))
                            <button type="button" wire:click="delete({{ $invoice->id }})" wire:loading.attr="disabled" data-kok-confirm="تأكيد حذف فاتورة الشراء {{ $invoice->invoice_number }} نهائياً؟ لا يمكن التراجع." class="kok-btn kok-btn-danger">حذف</button>
                        @endif
                        @if($archivable && auth()->user()->can('purchases.create'))
                            <button type="button" wire:click="archive({{ $invoice->id }})" wire:loading.attr="disabled" data-kok-confirm="تأكيد أرشفة فاتورة الشراء {{ $invoice->invoice_number }}؟ ستُخفى من القائمة دون المساس بقيودها." class="kok-btn kok-btn-secondary">أرشفة</button>
                        @endif
                    </div>
                </td>
            </tr>
        @empty<tr><td colspan="8"><x-empty-state title="لا توجد فواتير شراء" description="أنشئ فاتورة الشراء الأولى وراجعها قبل الاعتماد."/></td></tr>@endforelse
    </tbody></table></div>{{ $invoices->links() }}
</div>
