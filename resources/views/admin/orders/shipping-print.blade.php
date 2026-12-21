<!doctype html>
<html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>كشف شحن الطلبات</title>
<style>
@page{size:A4 landscape;margin:10mm}body{font-family:"Readex Pro",Tahoma,sans-serif;color:#221f1a;margin:0;font-size:11px}h1{font-size:21px;margin:0 0 8px}p{margin:4px 0}.meta{display:flex;flex-wrap:wrap;gap:12px;margin:12px 0;border:1px solid #bbb;padding:10px}.summary{display:flex;flex-wrap:wrap;gap:16px;margin:12px 0}table{width:100%;border-collapse:collapse;table-layout:fixed}th,td{border:1px solid #aaa;padding:5px;text-align:right;vertical-align:top;overflow-wrap:anywhere}th{background:#eee}tr{break-inside:avoid}.actions{margin:12px 0}button{padding:9px 16px;cursor:pointer}@media print{.actions{display:none}}
</style></head><body>
<h1>كشف شحن الطلبات</h1><p>تاريخ الإنشاء: {{ $generatedAt->format('Y-m-d H:i') }} · عدد الطلبات: {{ $summary['count'] }}</p>
<div class="meta">@foreach($filters as $key => $value)@if(filled($value))<span>{{ match($key) {'status' => 'حالة الطلب', 'payment_status' => 'حالة الدفع', 'order_source' => 'مصدر الطلب', 'from' => 'من', 'to' => 'إلى', 'area_id' => 'المنطقة', 'shipping_method_id' => 'طريقة الشحن', 'search' => 'البحث', default => $key} }}: {{ $value }}</span>@endif @endforeach</div>
<div class="summary">@foreach($summary['totals'] as $currency => $amounts)<strong>{{ $currency }} · إجمالي الطلبات: {{ number_format((float) $amounts['orders'], 2) }} · للتحصيل عند التسليم: {{ number_format((float) $amounts['collect'], 2) }}</strong>@endforeach</div>
<div class="actions"><button type="button" onclick="window.print()">طباعة الكشف</button></div>
<table><thead><tr><th>الطلب والتاريخ</th><th>العميل والهاتف</th><th>المحافظة والمنطقة والعنوان</th><th>المنتجات والكميات</th><th>ملاحظات العميل</th><th>الشحن</th><th>الدفع</th><th>الإجمالي</th><th>للتحصيل</th><th>الحالة</th></tr></thead><tbody>
@forelse($rows as $row)<tr><td>{{ $row[0] }}<br>{{ $row[1] }}<br>{{ $row[15] }}</td><td>{{ $row[2] }}<br><span dir="ltr">{{ $row[3] }}</span></td><td>{{ $row[4] }}، {{ $row[5] }}<br>{{ $row[6] }}</td><td>{{ $row[7] }}</td><td>{{ $row[8] ?: '—' }}</td><td>{{ $row[9] }}</td><td>{{ $row[10] }}</td><td dir="ltr">{{ $row[11] }} {{ $row[13] }}</td><td dir="ltr">{{ $row[12] }} {{ $row[13] }}</td><td>{{ $row[14] }}</td></tr>
@empty<tr><td colspan="10">لا توجد طلبات تطابق عوامل التصفية.</td></tr>@endforelse
</tbody></table></body></html>
