@php
    $seller = $presentation['snapshot']['seller'];
    $party = $presentation['snapshot']['party'];
    $settings = $presentation['snapshot']['presentation'];
    $isSale = $invoice instanceof \App\Models\SalesInvoice;
    $logo = public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png');
    $format = static function ($amount): string {
        $parts = explode('.', (string) $amount, 2);
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $fraction = rtrim($parts[1] ?? '', '0');

        return $integer.($fraction !== '' ? '.'.$fraction : '');
    };
    $currency = $invoice->currency;
@endphp
<style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; width: 100%; color: #111; font-family: dejavusans, sans-serif; font-size: {{ $font }}pt; line-height: 1.38; direction: rtl; }
    .receipt { width: 100%; overflow-wrap: anywhere; }
    .brand { text-align: center; padding-bottom: 2mm; }
    .logo { display: block; width: auto; max-width: 27mm; max-height: 9mm; margin: 0 auto 1.5mm; }
    .brand-name { font-weight: bold; font-size: 10pt; }
    .document-type { font-size: 11pt; font-weight: bold; text-align: center; border-top: .3mm solid #111; padding: 2mm 0 1mm; }
    .reference { text-align: center; font-weight: bold; font-size: 9pt; margin-bottom: 2mm; }
    .meta, .totals, .item-values { width: 100%; border-collapse: collapse; table-layout: fixed; }
    .meta td, .totals td { vertical-align: top; padding: .5mm 0; overflow-wrap: anywhere; }
    .meta td:first-child, .totals td:first-child { width: 37%; }
    .meta td:last-child, .totals td:last-child { width: 63%; text-align: left; }
    .section { border-top: .2mm solid #777; padding: 1.8mm 0; }
    .section-title { font-weight: bold; margin-bottom: .7mm; }
    .item { border-top: .15mm dashed #999; padding: 1.6mm 0; page-break-inside: avoid; }
    .item:first-child { border-top: 0; }
    .item-name { font-weight: bold; line-height: 1.45; }
    .item-detail { font-size: 7pt; color: #333; }
    .item-values { margin-top: .6mm; }
    .item-values td { padding: .2mm 0; vertical-align: top; }
    .item-values td:first-child { width: 43%; }
    .item-values td:last-child { width: 57%; text-align: left; font-weight: bold; }
    .money { direction: ltr; unicode-bidi: isolate; overflow-wrap: anywhere; font-family: dejavusans, sans-serif; }
    .code { direction: ltr; unicode-bidi: isolate; overflow-wrap: anywhere; }
    .grand { border-top: .45mm solid #111; border-bottom: .45mm solid #111; margin: 1.5mm 0; font-size: 11pt; font-weight: bold; }
    .balance { font-weight: bold; }
    .foot { border-top: .2mm solid #777; margin-top: 2mm; padding-top: 1.5mm; text-align: center; font-size: 7pt; line-height: 1.45; }
</style>
<div class="receipt" dir="rtl" lang="ar">
    <div class="brand">
        @if($settings['show_logo'] && is_file($logo))
            <img class="logo" src="{{ $logo }}" alt="KOKILO">
        @elseif($settings['show_seller'])
            <div class="brand-name">{{ $seller['name'] }}</div>
        @endif
    </div>
    <div class="document-type">{{ $return ? ($isSale ? 'إشعار دائن · مرتجع بيع' : 'إشعار مدين · مرتجع شراء') : ($isSale ? 'فاتورة مبيعات' : 'فاتورة مشتريات') }}</div>
    <div class="reference"><bdi class="code">{{ $return?->return_number ?? $invoice->invoice_number }}</bdi></div>
    <table class="meta">
        <tr><td>التاريخ</td><td><bdi class="code">{{ ($return?->return_date ?? $invoice->invoice_date)->format($settings['date_format']) }}</bdi></td></tr>
        @if($settings['show_customer'])
            <tr><td>{{ $isSale ? 'العميل' : 'المورد' }}</td><td>{{ $party['name'] }}</td></tr>
            @if($party['phone'])<tr><td>الهاتف</td><td><bdi class="code">{{ $party['phone'] }}</bdi></td></tr>@endif
            @if($party['address'])<tr><td>العنوان</td><td>{{ $party['address'] }}</td></tr>@endif
        @endif
    </table>
    <div class="section">
        <div class="section-title">المنتجات</div>
        @foreach($return?->items ?? $invoice->items as $item)
            @php
                $originalItem = $return ? $item->invoiceItem : $item;
                $unitPrice = $isSale ? $item->unit_price : $item->unit_cost;
            @endphp
            <div class="item">
                <div class="item-name">{{ $originalItem?->product_name ?? 'صنف تاريخي' }}</div>
                @if($originalItem?->variant_name)<div class="item-detail">{{ $originalItem->variant_name }}</div>@endif
                @if($originalItem?->sku)<div class="item-detail"><bdi class="code">{{ $originalItem->sku }}</bdi></div>@endif
                <table class="item-values"><tr>
                    <td><bdi class="money">{{ $format($item->quantity) }}</bdi> × <bdi class="money">{{ $format($unitPrice) }}</bdi></td>
                    <td><bdi class="money">{{ $format($item->line_total) }} {{ $currency }}</bdi></td>
                </tr></table>
                @if(! $return && bccomp((string) $item->discount_total, '0', 4) > 0)
                    <div class="item-detail">خصم البند: <bdi class="money">{{ $format($item->discount_total) }} {{ $currency }}</bdi></div>
                @endif
            </div>
        @endforeach
    </div>
    @if($return)
        <table class="totals grand"><tr><td>قيمة المرتجع</td><td><bdi class="money">{{ $format($return->total) }} {{ $currency }}</bdi></td></tr></table>
        <table class="totals">
            <tr><td>{{ $isSale ? 'المبلغ المسترد' : 'المبلغ المحصّل' }}</td><td><bdi class="money">{{ $format($isSale ? $return->refund_total : $return->reimbursed_total) }} {{ $currency }}</bdi></td></tr>
            <tr class="balance"><td>{{ $isSale ? 'المتبقي للرد' : 'المتبقي للتحصيل' }}</td><td><bdi class="money">{{ $format($isSale ? bcsub((string) $return->refund_liability, (string) $return->refund_total, 4) : bcsub((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4)) }} {{ $currency }}</bdi></td></tr>
        </table>
        @if($return->reason)<div class="section">السبب: {{ $return->reason }}</div>@endif
    @else
        <table class="totals">
            <tr><td>المجموع الفرعي</td><td><bdi class="money">{{ $format($invoice->subtotal) }} {{ $currency }}</bdi></td></tr>
            @if(bccomp((string) $invoice->discount_total, '0', 4) > 0)<tr><td>الخصم</td><td><bdi class="money">−{{ $format($invoice->discount_total) }} {{ $currency }}</bdi></td></tr>@endif
            @if(bccomp((string) $invoice->tax_total, '0', 4) > 0)<tr><td>الضريبة</td><td><bdi class="money">{{ $format($invoice->tax_total) }} {{ $currency }}</bdi></td></tr>@endif
            @if(bccomp((string) $invoice->shipping_total, '0', 4) > 0)<tr><td>الشحن</td><td><bdi class="money">{{ $format($invoice->shipping_total) }} {{ $currency }}</bdi></td></tr>@endif
            @foreach($invoice->returns as $invoiceReturn)
                <tr><td>مرتجع <bdi class="code">{{ $invoiceReturn->return_number }}</bdi></td><td><bdi class="money">{{ $format($invoiceReturn->total) }} {{ $currency }}</bdi></td></tr>
            @endforeach
        </table>
        <table class="totals grand"><tr><td>الإجمالي</td><td><bdi class="money">{{ $format($invoice->grand_total) }} {{ $currency }}</bdi></td></tr></table>
        <table class="totals">
            <tr><td>المدفوع</td><td><bdi class="money">{{ $format($invoice->paid_total) }} {{ $currency }}</bdi></td></tr>
            <tr class="balance"><td>الرصيد المتبقي</td><td>{{ $outstanding === null ? '—' : $format($outstanding).' '.$currency }}</td></tr>
            <tr><td>حالة السداد</td><td>{{ $invoice->payment_status->label() }}</td></tr>
        </table>
        @foreach($invoice->payments as $payment)
            <table class="totals"><tr><td>{{ $payment->method->label() }}</td><td><bdi class="money">{{ $format($payment->amount) }} {{ $payment->currency }}</bdi></td></tr></table>
        @endforeach
    @endif
    @if($settings['show_seller'] || $settings['footer'])
        <div class="foot">
            @if($settings['show_seller'])
                @if(! $settings['show_logo'])<div>{{ $seller['name'] }}</div>@endif
                @if($seller['phone'])<div><bdi class="code">{{ $seller['phone'] }}</bdi></div>@endif
                @if($seller['address'])<div>{{ $seller['address'] }}</div>@endif
            @endif
            @if($settings['footer'])<div>{{ $settings['footer'] }}</div>@endif
        </div>
    @endif
</div>
