@php
    $seller = $presentation['snapshot']['seller'];
    $party = $presentation['snapshot']['party'];
    $settings = $presentation['snapshot']['presentation'];
    $isSale = $invoice instanceof \App\Models\SalesInvoice;
    $format = static function ($amount): string {
        $parts = explode('.', (string) $amount, 2);
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $fraction = rtrim($parts[1] ?? '', '0');
        return $integer.($fraction !== '' ? '.'.$fraction : '');
    };
@endphp
<style>
    body{font-family:dejavusans;color:#111;direction:rtl;font-size:{{ $font }}pt;line-height:1.35}h1,h2,p{margin:0 0 1mm}h1{font-size:11pt}h2{font-size:9pt}.head{text-align:center;border-bottom:.3mm dashed #555;padding-bottom:2mm}.logo{display:block;width:auto;max-width:28mm;max-height:10mm;margin:0 auto 1mm}.section{border-bottom:.25mm dashed #777;padding:2mm 0}.row{width:100%;border-collapse:collapse;table-layout:fixed}.row td{padding:.6mm 0;vertical-align:top;word-wrap:break-word}.row td:first-child{width:42%}.row td:last-child{width:58%;text-align:left;direction:ltr}.item{padding:1.5mm 0;border-bottom:.2mm solid #bbb}.item-name{font-weight:bold;word-wrap:break-word}.amount{font-weight:bold;border-top:.3mm solid #111;border-bottom:.3mm solid #111}small{font-size:7pt}.foot{text-align:center;margin-top:3mm}
</style>
<div dir="rtl">
    <div class="head">
        @if($settings['show_logo'])<img class="logo" src="{{ public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO">@endif
        @if($settings['show_seller'])<p><strong>{{ $seller['name'] }}</strong></p>@endif
        <h1>{{ $return ? ($isSale ? 'إشعار دائن — مرتجع بيع' : 'إشعار مدين — مرتجع شراء') : ($isSale ? 'فاتورة مبيعات' : 'فاتورة مشتريات') }}</h1>
        <p dir="ltr">{{ $return?->return_number ?? $invoice->invoice_number }}</p>
        <p dir="ltr">{{ ($return?->return_date ?? $invoice->invoice_date)->format($settings['date_format']) }}</p>
    </div>
    @if($settings['show_customer'])<div class="section"><p><strong>{{ $isSale ? 'العميل' : 'المورد' }}:</strong> {{ $party['name'] }}</p>@if($party['phone'])<p dir="ltr">{{ $party['phone'] }}</p>@endif @if($party['address'])<p>{{ $party['address'] }}</p>@endif</div>@endif
    <div class="section">
        <h2>البنود</h2>
        @foreach($return?->items ?? $invoice->items as $item)
            <div class="item"><div class="item-name">{{ $return ? ($item->invoiceItem?->product_name ?? 'صنف تاريخي') : $item->product_name }}</div>
                @if(($return ? $item->invoiceItem?->sku : $item->sku))<small dir="ltr">{{ $return ? $item->invoiceItem?->sku : $item->sku }}</small>@endif
                <table class="row"><tr><td dir="ltr">{{ $format($item->quantity) }} × {{ $format($return ? ($isSale ? $item->unit_price : $item->unit_cost) : ($isSale ? $item->unit_price : $item->unit_cost)) }}</td><td dir="ltr">{{ $format($item->line_total) }} {{ $invoice->currency }}</td></tr></table>
                @if(! $return && bccomp((string) $item->discount_total, '0', 4) > 0)<small>خصم البند: <span dir="ltr">{{ $format($item->discount_total) }} {{ $invoice->currency }}</span></small>@endif
            </div>
        @endforeach
    </div>
    @if($return)
        <table class="row amount"><tr><td>قيمة المرتجع</td><td>{{ $format($return->total) }} {{ $invoice->currency }}</td></tr></table>
        <table class="row"><tr><td>{{ $isSale ? 'المبلغ المسترد' : 'المبلغ المحصل' }}</td><td>{{ $format($isSale ? $return->refund_total : $return->reimbursed_total) }} {{ $invoice->currency }}</td></tr>
        <tr><td>{{ $isSale ? 'المتبقي للرد' : 'المتبقي للتحصيل' }}</td><td>{{ $format($isSale ? bcsub((string) $return->refund_liability, (string) $return->refund_total, 4) : bcsub((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4)) }} {{ $invoice->currency }}</td></tr></table>
        @if($return->reason)<p>السبب: {{ $return->reason }}</p>@endif
    @else
        <table class="row"><tr><td>المجموع الفرعي</td><td>{{ $format($invoice->subtotal) }} {{ $invoice->currency }}</td></tr>
            @if(bccomp((string) $invoice->discount_total, '0', 4) > 0)<tr><td>الخصم</td><td>−{{ $format($invoice->discount_total) }} {{ $invoice->currency }}</td></tr>@endif
            @if(bccomp((string) $invoice->tax_total, '0', 4) > 0)<tr><td>الضريبة</td><td>{{ $format($invoice->tax_total) }} {{ $invoice->currency }}</td></tr>@endif
            @if(bccomp((string) $invoice->shipping_total, '0', 4) > 0)<tr><td>الشحن</td><td>{{ $format($invoice->shipping_total) }} {{ $invoice->currency }}</td></tr>@endif</table>
        <table class="row amount"><tr><td>الإجمالي</td><td>{{ $format($invoice->grand_total) }} {{ $invoice->currency }}</td></tr></table>
        <table class="row"><tr><td>المدفوع</td><td>{{ $format($invoice->paid_total) }} {{ $invoice->currency }}</td></tr><tr><td>المتبقي</td><td>{{ $outstanding === null ? '—' : $format($outstanding).' '.$invoice->currency }}</td></tr></table>
        <p>حالة السداد: {{ $invoice->payment_status->label() }}</p>
        @foreach($invoice->payments as $payment)<table class="row"><tr><td>{{ $payment->method->label() }}</td><td>{{ $format($payment->amount) }} {{ $payment->currency }}</td></tr></table>@endforeach
    @endif
    @if($settings['footer'])<div class="foot">{{ $settings['footer'] }}</div>@endif
</div>
