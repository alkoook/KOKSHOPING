@php
    $money = static function ($amount): string {
        $parts = explode('.', (string) $amount, 2);
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $decimal = rtrim($parts[1] ?? '', '0');

        return $whole.($decimal !== '' ? '.'.$decimal : '');
    };
@endphp
<article class="thermal-receipt" dir="rtl" lang="ar">
    <header class="thermal-head">
        <img class="thermal-logo" src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO">
        <h1>إيصال طلب — ليس فاتورة مالية</h1>
        <div class="thermal-reference" dir="ltr">{{ $order->order_number }}</div>
        <div dir="ltr">{{ $order->created_at->timezone(config('app.business_timezone'))->format('Y-m-d H:i') }}</div>
    </header>
    <dl class="thermal-meta">
        <div><dt>العميل</dt><dd>{{ $order->customer_name }}</dd></div>
        <div><dt>الهاتف</dt><dd dir="ltr">{{ $order->customer_phone }}</dd></div>
        <div><dt>العنوان</dt><dd>{{ $order->shipping_address }}</dd></div>
        <div><dt>التوصيل</dt><dd>{{ $order->shipping_method_name ?: 'غير محدد' }}</dd></div>
    </dl>
    <section class="thermal-items">
        <h2>المنتجات</h2>
        @foreach($order->items as $item)
            <div class="thermal-item">
                <strong>{{ $item->fulfillmentLabel() }}</strong>
                <div class="thermal-line"><span><bdi dir="ltr">{{ $money($item->quantity) }}</bdi> × <bdi dir="ltr">{{ $money($item->unit_price) }}</bdi></span><bdi dir="ltr">{{ $money($item->line_total) }} {{ $order->currency }}</bdi></div>
            </div>
        @endforeach
    </section>
    <section class="thermal-totals">
        <div><span>المنتجات</span><bdi dir="ltr">{{ $money($order->subtotal) }} {{ $order->currency }}</bdi></div>
        @if(bccomp((string) $order->discount_total, '0', 4) > 0)<div><span>الخصم</span><bdi dir="ltr">−{{ $money($order->discount_total) }} {{ $order->currency }}</bdi></div>@endif
        <div><span>رسوم التوصيل</span><bdi dir="ltr">{{ $money($order->shipping_total) }} {{ $order->currency }}</bdi></div>
        <div class="thermal-grand"><strong>الإجمالي</strong><strong dir="ltr">{{ $money($order->grand_total) }} {{ $order->currency }}</strong></div>
        <div><span>طريقة الدفع</span><strong>{{ $order->payment_method?->label() ?? 'غير محددة' }}</strong></div>
        <div class="thermal-balance"><strong>المطلوب تحصيله</strong><strong dir="ltr">{{ $money($amountDue) }} {{ $order->currency }}</strong></div>
    </section>
</article>
