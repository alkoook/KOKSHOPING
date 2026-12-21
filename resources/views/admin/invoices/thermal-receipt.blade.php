@php
    $seller = $presentation['snapshot']['seller'];
    $party = $presentation['snapshot']['party'];
    $options = $presentation['snapshot']['presentation'];
    $isSale = $invoice instanceof \App\Models\SalesInvoice;
    $format = static function ($amount): string {
        $parts = explode('.', (string) $amount, 2);
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $decimal = rtrim($parts[1] ?? '', '0');

        return $whole.($decimal !== '' ? '.'.$decimal : '');
    };
    $currency = $invoice->currency;
@endphp
<article class="thermal-receipt" dir="rtl" lang="ar">
    <header class="thermal-head">
        @if($options['show_logo'] && is_file(public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png')))
            <img class="thermal-logo" src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO">
        @elseif($options['show_seller'])
            <strong>{{ $seller['name'] }}</strong>
        @endif
        <h1>{{ $return ? ($isSale ? 'إشعار دائن · مرتجع بيع' : 'إشعار مدين · مرتجع شراء') : ($isSale ? 'فاتورة مبيعات' : 'فاتورة مشتريات') }}</h1>
        <div class="thermal-reference" dir="ltr">{{ $return?->return_number ?? $invoice->invoice_number }}</div>
    </header>
    <dl class="thermal-meta">
        <div><dt>التاريخ</dt><dd dir="ltr">{{ ($return?->return_date ?? $invoice->invoice_date)->format($options['date_format']) }}</dd></div>
        @if($options['show_customer'])
            <div><dt>{{ $isSale ? 'العميل' : 'المورد' }}</dt><dd>{{ $party['name'] }}</dd></div>
            @if($party['phone'])<div><dt>الهاتف</dt><dd dir="ltr">{{ $party['phone'] }}</dd></div>@endif
            @if($party['address'])<div><dt>العنوان</dt><dd>{{ $party['address'] }}</dd></div>@endif
        @endif
    </dl>
    <section class="thermal-items">
        <h2>المنتجات</h2>
        @foreach($return?->items ?? $invoice->items as $item)
            @php
                $originalItem = $return ? $item->invoiceItem : $item;
                $unitPrice = $isSale ? $item->unit_price : $item->unit_cost;
            @endphp
            <div class="thermal-item">
                <strong>{{ $originalItem?->product_name ?? 'صنف تاريخي' }}</strong>
                @if($originalItem?->variant_name)<small>{{ $originalItem->variant_name }}</small>@endif
                @if($originalItem?->sku)<small dir="ltr">{{ $originalItem->sku }}</small>@endif
                <div class="thermal-line"><span><bdi dir="ltr">{{ $format($item->quantity) }}</bdi> × <bdi dir="ltr">{{ $format($unitPrice) }}</bdi></span><bdi dir="ltr">{{ $format($item->line_total) }} {{ $currency }}</bdi></div>
                @if(! $return && bccomp((string) $item->discount_total, '0', 4) > 0)
                    <small>خصم البند: <bdi dir="ltr">{{ $format($item->discount_total) }} {{ $currency }}</bdi></small>
                @endif
            </div>
        @endforeach
    </section>
    <section class="thermal-totals">
        @if($return)
            <div class="thermal-grand"><strong>قيمة المرتجع</strong><strong dir="ltr">{{ $format($return->total) }} {{ $currency }}</strong></div>
            <div><span>{{ $isSale ? 'المبلغ المسترد' : 'المبلغ المحصّل' }}</span><bdi dir="ltr">{{ $format($isSale ? $return->refund_total : $return->reimbursed_total) }} {{ $currency }}</bdi></div>
            <div class="thermal-balance"><strong>{{ $isSale ? 'المتبقي للرد' : 'المتبقي للتحصيل' }}</strong><strong dir="ltr">{{ $format($isSale ? bcsub((string) $return->refund_liability, (string) $return->refund_total, 4) : bcsub((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4)) }} {{ $currency }}</strong></div>
            @if($return->reason)<p>السبب: {{ $return->reason }}</p>@endif
        @else
            <div><span>المجموع الفرعي</span><bdi dir="ltr">{{ $format($invoice->subtotal) }} {{ $currency }}</bdi></div>
            @if(bccomp((string) $invoice->discount_total, '0', 4) > 0)<div><span>الخصم</span><bdi dir="ltr">−{{ $format($invoice->discount_total) }} {{ $currency }}</bdi></div>@endif
            @if(bccomp((string) $invoice->tax_total, '0', 4) > 0)<div><span>الضريبة</span><bdi dir="ltr">{{ $format($invoice->tax_total) }} {{ $currency }}</bdi></div>@endif
            @if(bccomp((string) $invoice->shipping_total, '0', 4) > 0)<div><span>الشحن</span><bdi dir="ltr">{{ $format($invoice->shipping_total) }} {{ $currency }}</bdi></div>@endif
            @foreach($invoice->returns as $invoiceReturn)
                <div><span>مرتجع <bdi dir="ltr">{{ $invoiceReturn->return_number }}</bdi></span><bdi dir="ltr">{{ $format($invoiceReturn->total) }} {{ $currency }}</bdi></div>
            @endforeach
            <div class="thermal-grand"><strong>الإجمالي</strong><strong dir="ltr">{{ $format($invoice->grand_total) }} {{ $currency }}</strong></div>
            <div class="thermal-paid"><strong>المدفوع</strong><strong dir="ltr">{{ $format($invoice->paid_total) }} {{ $currency }}</strong></div>
            <div class="thermal-balance"><strong>الرصيد المتبقي</strong><strong dir="ltr">{{ $outstanding === null ? '—' : $format($outstanding).' '.$currency }}</strong></div>
            <div><span>حالة السداد</span><strong>{{ $invoice->payment_status->label() }}</strong></div>
            @foreach($invoice->payments as $payment)
                <div><span>{{ $payment->method->label() }}</span><bdi dir="ltr">{{ $format($payment->amount) }} {{ $payment->currency }}</bdi></div>
            @endforeach
        @endif
    </section>
    @if($options['show_seller'] || $options['footer'])
        <footer class="thermal-footer">
            @if($options['show_seller'])
                @if(! $options['show_logo'])<div>{{ $seller['name'] }}</div>@endif
                @if($seller['phone'])<div dir="ltr">{{ $seller['phone'] }}</div>@endif
                @if($seller['address'])<div>{{ $seller['address'] }}</div>@endif
            @endif
            @if($options['footer'])<div>{{ $options['footer'] }}</div>@endif
        </footer>
    @endif
</article>
