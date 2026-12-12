@props(['customers', 'parties', 'totals', 'invoices'])
<div class="space-y-6" dir="rtl">
    <x-page-header :title="$customers ? 'إلي من العملاء' : 'عليي للموردين'" description="الذمم المعترف بها والمتبقية حسب العملة؛ القبض والدفع منفصلان عن التصحيحات والمرتجعات.">
        <a href="{{ route($customers ? 'admin.customers.index' : 'admin.suppliers.index') }}" wire:navigate class="kok-btn kok-btn-secondary">{{ $customers ? 'دليل العملاء' : 'دليل الموردين' }}</a>
        <button type="button" wire:click="requestExport('pdf')" wire:loading.attr="disabled" class="kok-btn kok-btn-secondary">تصدير PDF</button>
        <button type="button" wire:click="requestExport('xlsx')" wire:loading.attr="disabled" class="kok-btn kok-btn-secondary">تصدير XLSX</button>
        <a href="{{ route('admin.background-tasks.index') }}" wire:navigate class="kok-btn kok-btn-secondary">ملفات التصدير</a>
        @can('reports.view')<a href="{{ route('admin.reports.center', $customers ? 'receivables' : 'payables') }}" wire:navigate class="kok-btn kok-btn-secondary">أعمار الذمم</a>@endcan
    </x-page-header>
    <section class="kok-card p-5"><h2 class="mb-3 font-black">الإجمالي المتبقي حسب العملة</h2><div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @forelse($totals as $total)<div class="rounded-xl bg-[var(--kok-surface-muted)] p-4"><span class="kok-muted" dir="ltr">{{ $total->currency_code }}</span><strong class="mt-2 block text-xl" dir="ltr">{{ number_format((float) $total->remaining, 2) }}</strong></div>
        @empty<p class="kok-muted">لا توجد ذمم مستحقة موثقة.</p>@endforelse
    </div></section>
    <section class="kok-card space-y-4 p-5">
        <div class="grid gap-3 sm:grid-cols-2"><label class="kok-field"><span class="kok-label">بحث بالاسم</span><input wire:model.live.debounce.350ms="search" class="kok-input" placeholder="اسم {{ $customers ? 'العميل' : 'المورد' }}"></label><label class="kok-field"><span class="kok-label">العملة</span><select wire:model.live="currency" class="kok-input"><option value="">كل العملات</option><option value="USD">USD</option><option value="SYP">SYP</option></select></label></div>
        <div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>{{ $customers ? 'العميل' : 'المورد' }}</th><th>العملة</th><th>الفواتير المرحّلة</th><th>المقبوض / المدفوع</th><th>الذمم المتبقية</th><th>أقرب استحقاق</th><th>كشف الحساب</th></tr></thead><tbody>
            @forelse($parties as $party)<tr><td class="font-bold">{{ $party->name }}</td><td dir="ltr">{{ $party->currency_code }}</td><td dir="ltr">{{ number_format((float) $party->invoiced, 2) }}</td><td dir="ltr">{{ number_format((float) $party->paid, 2) }}</td><td class="font-bold" dir="ltr">{{ number_format((float) $party->remaining, 2) }}</td><td dir="ltr">{{ $party->earliest_due ?: 'غير محدد' }}</td><td><a href="{{ route($customers ? 'admin.customers.show' : 'admin.suppliers.show', $party->party_id) }}" wire:navigate class="kok-btn kok-btn-secondary">عرض التفاصيل</a></td></tr>
            @empty<tr><td colspan="7">لا توجد ذمم مطابقة للبحث.</td></tr>@endforelse
        </tbody></table></div>{{ $parties->links() }}
    </section>
    <section class="kok-card space-y-3 p-5"><h2 class="font-black">الفواتير المفتوحة ومواعيد الاستحقاق</h2><div class="kok-table-wrap"><table class="kok-table"><thead><tr><th>المستند</th><th>{{ $customers ? 'العميل' : 'المورد' }}</th><th>التاريخ</th><th>الاستحقاق</th><th>العملة</th><th>الأصل</th><th>المتبقي</th><th>الإجراء</th></tr></thead><tbody>
        @forelse($invoices as $item)<tr><td dir="ltr">{{ $item->invoice_number ?: $item->item_number }}</td><td>{{ $item->party_name }}</td><td dir="ltr">{{ $item->recognized_on }}</td><td dir="ltr">{{ $item->due_date ?: 'غير محدد' }}</td><td dir="ltr">{{ $item->currency_code }}</td><td dir="ltr">{{ number_format((float) $item->normalized_amount, 2) }}</td><td dir="ltr">{{ number_format((float) $item->outstanding_amount, 2) }}</td><td>@if($item->invoice_id)<a href="{{ route($customers ? 'admin.sales.show' : 'admin.purchases.show', $item->invoice_id) }}?action=payment" wire:navigate class="kok-btn kok-btn-secondary">{{ $customers ? 'قبض' : 'دفع' }}</a>@else<a href="{{ route($customers ? 'admin.customers.show' : 'admin.suppliers.show', $item->party_id) }}" wire:navigate>كشف الحساب</a>@endif</td></tr>
        @empty<tr><td colspan="8">لا توجد فواتير مفتوحة.</td></tr>@endforelse
    </tbody></table></div>{{ $invoices->links() }}</section>
</div>
