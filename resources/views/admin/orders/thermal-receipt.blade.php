@php
    $money = static function ($value): string {
        $parts = explode('.', (string) $value, 2);
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $fraction = rtrim($parts[1] ?? '', '0');
        return $integer.($fraction !== '' ? '.'.$fraction : '');
    };
    $logo = $pdf ? public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') : asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png');
@endphp
<style>
    .receipt{box-sizing:border-box;width:72mm;margin:0 auto;color:#111;background:#fff;font-family:DejaVu Sans,Tahoma,sans-serif;font-size:8pt;line-height:1.35;overflow-wrap:anywhere;word-wrap:break-word}
    .receipt *{box-sizing:border-box;max-width:100%}
    .receipt-head{text-align:center}.receipt-head img{display:block;width:auto;max-width:28mm;max-height:9mm;margin:0 auto 1mm;object-fit:contain}.receipt h1{font-size:9pt;margin:0 0 1mm}.receipt h2{font-size:8pt;margin:0 0 1mm}.receipt p{margin:0 0 1mm}
    .receipt-section{border-top:.25mm dashed #555;padding:2mm 0 1mm}.receipt-section>p strong:first-child{margin-inline-end:1.5mm}.receipt-item{padding:1.2mm 0;border-bottom:.15mm solid #bbb;page-break-inside:avoid}.receipt-item>strong{display:block;font-weight:600}.receipt-item>div,.receipt-totals>p{display:flex;justify-content:space-between;align-items:flex-start;gap:2mm}.receipt-item bdi,.receipt-totals bdi,.receipt-totals strong[dir=ltr]{direction:ltr;unicode-bidi:isolate;white-space:nowrap}.receipt-grand{border-top:.3mm solid #111;padding-top:1.5mm;font-size:9pt}
</style>
<section class="receipt" dir="rtl" lang="ar">
    <header class="receipt-head">
        <img src="{{ $logo }}" alt="KOKILO">
        <h1>إيصال طلب — ليس فاتورة مالية</h1>
        <p><bdi dir="ltr">{{ $order->order_number }}</bdi> · <bdi dir="ltr">{{ $order->created_at->timezone(config('app.business_timezone'))->format('Y-m-d H:i') }}</bdi></p>
    </header>
    <div class="receipt-section">
        <p><strong>العميل</strong> {{ $order->customer_name }}</p>
        <p><strong>الهاتف</strong> <bdi dir="ltr">{{ $order->customer_phone }}</bdi></p>
        <p><strong>العنوان</strong> {{ $order->shipping_address }}</p>
        <p><strong>التوصيل</strong> {{ $order->shipping_method_name ?: 'غير محدد' }}</p>
    </div>
    <div class="receipt-section">
        <h2>المنتجات</h2>
        @foreach($order->items as $item)
            <div class="receipt-item"><strong>{{ $item->fulfillmentLabel() }}</strong><div><span><bdi dir="ltr">{{ $money($item->quantity) }}</bdi> × <bdi dir="ltr">{{ $money($item->unit_price) }}</bdi></span><bdi dir="ltr">{{ $money($item->line_total) }} {{ $order->currency }}</bdi></div></div>
        @endforeach
    </div>
    <div class="receipt-section receipt-totals">
        <p><span>المنتجات</span><bdi dir="ltr">{{ $money($order->subtotal) }} {{ $order->currency }}</bdi></p>
        @if(bccomp((string) $order->discount_total, '0', 4) > 0)<p><span>الخصم</span><bdi dir="ltr">−{{ $money($order->discount_total) }} {{ $order->currency }}</bdi></p>@endif
        <p><span>رسوم التوصيل</span><bdi dir="ltr">{{ $money($order->shipping_total) }} {{ $order->currency }}</bdi></p>
        <p class="receipt-grand"><strong>الإجمالي</strong><strong dir="ltr">{{ $money($order->grand_total) }} {{ $order->currency }}</strong></p>
        <p><span>طريقة الدفع</span><strong>{{ $order->payment_method?->label() ?? 'غير محددة' }}</strong></p>
        <p><span>المطلوب تحصيله عند التسليم</span><strong dir="ltr">{{ $money($amountDue) }} {{ $order->currency }}</strong></p>
    </div>
</section>
