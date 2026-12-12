<!doctype html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>ملصقات {{ $batch->batch_number }}</title>
<style>
@page { size: {{ $paperWidth }}mm auto; margin: 0; }
* { box-sizing: border-box; }
body { margin: 0; font-family: 'DejaVu Sans', Tahoma, sans-serif; color: #000; }
.label { width: {{ $paperWidth }}mm; max-width: 100%; padding: 3mm; page-break-after: always; break-after: page; overflow: hidden; }
.label:last-child { page-break-after: auto; break-after: auto; }
.logo { display: block; max-width: 29mm; max-height: 12mm; width: auto; height: auto; object-fit: contain; margin: 0 auto 2mm; }
.center { text-align: center; }.number { font-weight: 800; font-size: 15px; letter-spacing: .3px; }
.line { border-top: 1px solid #000; padding-top: 1.5mm; margin-top: 1.5mm; }
.row { display: flex; justify-content: space-between; gap: 2mm; font-size: 10px; line-height: 1.6; overflow-wrap: anywhere; }
.row strong { font-weight: 700; }.barcode { direction: ltr; text-align: center; margin-top: 2mm; }
.barcode svg { display: block; max-width: 100%; }
.controls { position: sticky; top: 0; padding: 10px; background: #fff; display: flex; gap: 8px; justify-content: center; }
@media print { .controls { display: none; } }
</style></head>
<body><div class="controls"><button onclick="window.print()">طباعة</button><span>عرض {{ $paperWidth }} مم</span></div>
@foreach($batch->assignments as $assignment)
    @php($order = $assignment->order)
    <article class="label">
        <img class="logo" src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="كوكيلو">
        <div class="center number" dir="ltr">{{ $order->order_number }}</div>
        <div class="row line"><strong>العميل</strong><span>{{ $order->customer_name }}</span></div>
        <div class="row"><strong>الهاتف</strong><span dir="ltr">{{ $order->customer_phone }}</span></div>
        <div class="row"><strong>العنوان</strong><span>{{ $order->shipping_address }}</span></div>
        <div class="row"><strong>المنطقة</strong><span>{{ $order->shipping_area ?: '—' }}</span></div>
        <div class="row"><strong>القطع</strong><span>{{ $order->items->sum('quantity') }}</span></div>
        <div class="row line"><strong>الدفع</strong><span>{{ $order->payment_method?->label() }}</span></div>
        @php($collect = $order->payment_method?->value === 'cash_on_delivery' ? ($order->salesInvoice ? bcsub((string) $order->salesInvoice->grand_total, (string) $order->salesInvoice->paid_total, 4) : (string) $order->grand_total) : '0.0000')
        <div class="row"><strong>المتبقي للتحصيل</strong><span dir="ltr">{{ $collect }} {{ $order->currency }}</span></div>
        @if($order->currency === 'SYP' && $order->payment_method?->value === 'cash_on_delivery')<div class="row"><strong>فئة الليرة</strong><span>تُوثّق عند التحصيل</span></div>@endif
        <div class="row"><strong>الدفعة</strong><span dir="ltr">{{ $batch->batch_number }}</span></div>
        <div class="barcode">{{ app(\App\Services\Code39Barcode::class)->svg($order->order_number) }}</div>
    </article>
@endforeach
</body></html>
