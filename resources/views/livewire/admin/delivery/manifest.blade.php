<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><style>
body { font-family: DejaVu Sans, sans-serif; color: #201d19; font-size: 10px; }
header { border-bottom: 2px solid #444; padding-bottom: 10px; margin-bottom: 12px; }
img { width: 110px; height: auto; object-fit: contain; }
h1 { display: inline-block; font-size: 18px; margin: 0 18px; }
table { width: 100%; border-collapse: collapse; table-layout: fixed; }
th, td { border: 1px solid #bbb; padding: 6px; text-align: right; overflow-wrap: anywhere; }
th { background: #eee; } tr { page-break-inside: avoid; }
.meta { margin: 10px 0; } .totals { margin-top: 14px; }
</style></head><body>
<header><img src="data:image/png;base64,{{ $logo }}" alt="كوكيلو"><h1>كشف دفعة التوصيل {{ $batch->batch_number }}</h1></header>
<div class="meta">المندوب: {{ $batch->courier->name }} · {{ $batch->courier->phone }} | تاريخ الإنشاء: {{ $batch->created_at->format('Y-m-d H:i') }} | عدد الطلبات: {{ $batch->assignments->count() }}</div>
<table><thead><tr><th>رقم الطلب</th><th>العميل</th><th>الهاتف</th><th>العنوان والمنطقة</th><th>القطع</th><th>الدفع</th><th>التحصيل المتوقع</th><th>نتيجة التوصيل</th></tr></thead><tbody>
@foreach($batch->assignments as $assignment)
@php($order = $assignment->order)
<tr><td>{{ $order->order_number }}</td><td>{{ $order->customer_name }}</td><td dir="ltr">{{ $order->customer_phone }}</td><td>{{ $order->shipping_address }} · {{ $order->shipping_area }}</td><td>{{ $order->items->sum('quantity') }}</td><td>{{ $order->payment_method?->label() }}</td><td dir="ltr">{{ $order->payment_method?->value === 'cash_on_delivery' ? $order->grand_total : '0.0000' }} {{ $order->currency }}</td><td>{{ $assignment->outcome_notes ?: 'بانتظار النتيجة' }}</td></tr>
@endforeach
</tbody></table>
<div class="totals"><strong>التحصيل المتوقع حسب العملة:</strong>
@foreach($batch->assignments->filter(fn($item) => $item->order->payment_method?->value === 'cash_on_delivery')->groupBy(fn($item) => $item->order->currency) as $currency => $assignments)
    @php($total = $assignments->reduce(fn($carry, $item) => bcadd($carry, (string) $item->order->grand_total, 4), '0.0000'))
    <span>{{ $total }} {{ $currency }}؛ </span>
@endforeach
</div>
</body></html>
