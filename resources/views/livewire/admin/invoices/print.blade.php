@php
    $snapshot = $documentPresentation['snapshot'];
    $seller = $snapshot['seller'];
    $party = $snapshot['party'];
    $presentation = $snapshot['presentation'];
    $assetUrls = $documentPresentation['assetUrls'];
    $logoUrl = $documentType === 'purchases'
        ? ($assetUrls['alternate-logo'] ?? $assetUrls['logo'] ?? null)
        : ($assetUrls['logo'] ?? $assetUrls['alternate-logo'] ?? null);
    $logoUrl ??= asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png');
    $formatAmount = static function ($amount) use ($presentation): string {
        $parts = explode('.', (string) $amount, 2);
        $integer = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $parts[0]);
        $fraction = rtrim($parts[1] ?? '', '0');
        $formatted = $integer.($fraction !== '' ? '.'.$fraction : '');

        return $presentation['number_format'] === 'arabic'
            ? strtr($formatted, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩', ',' => '٬', '.' => '٫'])
            : $formatted;
    };
    $formattedDate = $invoice->invoice_date->format($presentation['date_format']);
    $printSettings = app(\App\Services\StorefrontSettings::class);
    $paperWidth = in_array($printSettings->getManaged('invoice.thermal_width'), ['80', '72', '58'], true) ? (int) $printSettings->getManaged('invoice.thermal_width') : 80;
    $paperMargin = max(0, min(9, (int) $printSettings->getManaged('invoice.thermal_margin', '4')));
    $contentWidth = max(40, min($paperWidth - 2 * $paperMargin, (int) $printSettings->getManaged('invoice.thermal_content_width', '72')));
    $fontSize = max(8, min(14, (int) $printSettings->getManaged('invoice.thermal_font_size', '10')));
    $accountingEntry = $documentType === 'sales' ? ($accountingSummary['entry'] ?? null) : ($accountingOverview['entry'] ?? null);
    $exchangeRateLine = $accountingEntry?->lines?->first(fn ($line) => $line->exchange_rate_snapshot !== null);
@endphp

<style id="kokilo-invoice-page-size" media="print">@page { size: {{ $paperWidth }}mm 297mm; margin: 0; }</style>
<script>
    window.kokiloPrintInvoice = function (format) {
        const document = window.document.querySelector('.invoice-print-document');
        const pageStyle = window.document.getElementById('kokilo-invoice-page-size');
        if (!document || !pageStyle) return;
        const thermal = format !== 'a4';
        document.classList.toggle('invoice-thermal-document', thermal);
        pageStyle.textContent = thermal
            ? '@page { size: {{ $paperWidth }}mm 297mm; margin: 0; }'
            : '@page { size: A4 portrait; margin: 12mm; }';
        window.addEventListener('afterprint', () => document.classList.add('invoice-thermal-document'), { once: true });
        window.requestAnimationFrame(() => window.print());
    };
</script>

<article class="invoice-print-document invoice-thermal-document" style="--thermal-paper: {{ $paperWidth }}mm; --thermal-content: {{ $contentWidth }}mm; --thermal-margin: {{ $paperMargin }}mm; --thermal-font: {{ $fontSize }}pt" dir="rtl" lang="ar">
    <header class="invoice-print-header">
        <div class="invoice-print-brand">
            @if($presentation['show_logo'] && $logoUrl)
                <img src="{{ $logoUrl }}" alt="{{ $seller['name'] }}" class="invoice-print-logo">
            @endif
            @if($presentation['show_seller'])
                <div>
                    <h1>{{ $seller['name'] }}</h1>
                    @if($seller['address'])<p>{{ $seller['address'] }}</p>@endif
                    @if($seller['phone'] || $seller['email'])<p dir="ltr">{{ collect([$seller['phone'], $seller['email']])->filter()->implode(' · ') }}</p>@endif
                    @if($presentation['show_tax_registration'] && $seller['registration'])<p>رقم التسجيل: <bdi dir="ltr">{{ $seller['registration'] }}</bdi></p>@endif
                </div>
            @endif
        </div>
        <div class="invoice-print-title">
            <h2>{{ $documentType === 'sales' ? 'فاتورة مبيعات' : 'فاتورة مشتريات' }}</h2>
            <p><strong>رقم الفاتورة:</strong> <bdi dir="ltr">{{ $invoice->invoice_number }}</bdi></p>
            <p><strong>التاريخ:</strong> <bdi dir="ltr">{{ $formattedDate }}</bdi></p>
            @if($invoice->due_date)<p><strong>تاريخ الاستحقاق:</strong> <bdi dir="ltr">{{ $invoice->due_date->format($presentation['date_format']) }}</bdi></p>@endif
            @if($documentType === 'purchases' && $invoice->supplier_invoice_number)<p><strong>رقم فاتورة المورد:</strong> <bdi dir="ltr">{{ $invoice->supplier_invoice_number }}</bdi></p>@endif
        </div>
    </header>

    @if($presentation['show_customer'])
        <section class="invoice-print-party">
            <h3>{{ $documentType === 'sales' ? 'بيانات العميل' : 'بيانات المورد' }}</h3>
            <p><strong>{{ $party['name'] }}</strong></p>
            @if($party['phone'])<p dir="ltr">{{ $party['phone'] }}</p>@endif
            @if($party['email'])<p dir="ltr">{{ $party['email'] }}</p>@endif
            @if($party['address'])<p>{{ $party['address'] }}</p>@endif
        </section>
    @endif

    <table class="invoice-print-table">
        <thead>
            <tr>
                <th>الصنف</th><th>الكمية × السعر</th><th>الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->items as $index => $item)
                <tr>
                    <td>{{ $item->product_name }}<small dir="ltr">{{ $item->sku ?: '' }}</small>@if($documentType === 'sales' && $item->promotion_id && $item->original_unit_price)<small>عرض مطبق · السعر الأصلي <bdi dir="ltr">{{ $formatAmount($item->original_unit_price) }} {{ $invoice->currency }}</bdi> · خصم السطر <bdi dir="ltr">{{ $formatAmount($item->discount_total) }} {{ $invoice->currency }}</bdi></small>@endif</td>
                    <td dir="ltr">{{ $item->quantity }} × {{ $formatAmount($documentType === 'sales' ? $item->unit_price : $item->unit_cost) }}</td>
                    <td dir="ltr">{{ $formatAmount($item->line_total) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <section class="invoice-print-totals">
        <div><span>المجموع الفرعي</span><bdi dir="ltr">{{ $formatAmount($invoice->subtotal) }} {{ $invoice->currency }}</bdi></div>
        @if(bccomp($invoice->discount_total, '0', 4) !== 0)<div><span>الخصم</span><bdi dir="ltr">−{{ $formatAmount($invoice->discount_total) }}</bdi></div>@endif
        @if(bccomp($invoice->tax_total, '0', 4) !== 0)<div><span>الضريبة</span><bdi dir="ltr">{{ $formatAmount($invoice->tax_total) }}</bdi></div>@endif
        @if(bccomp($invoice->shipping_total, '0', 4) !== 0)<div><span>الشحن</span><bdi dir="ltr">{{ $formatAmount($invoice->shipping_total) }}</bdi></div>@endif
        <div class="invoice-print-grand-total"><strong>الإجمالي النهائي</strong><strong dir="ltr">{{ $formatAmount($invoice->grand_total) }} {{ $invoice->currency }}</strong></div>
        <div><span>المدفوع</span><bdi dir="ltr">{{ $formatAmount($invoice->paid_total) }} {{ $invoice->currency }}</bdi></div>
        <div><span>الرصيد المتبقي</span><bdi dir="ltr">@if(($documentType === 'sales' ? ($accountingSummary['receivable'] ?? null) : ($accountingOverview['payable'] ?? null)) !== null){{ $formatAmount($documentType === 'sales' ? $accountingSummary['receivable']->outstanding_amount : $accountingOverview['payable']->outstanding_amount) }} {{ $invoice->currency }}@else—@endif</bdi></div>
        @if($documentType === 'sales')<div><span>المبلغ المسترد</span><bdi dir="ltr">{{ $formatAmount($invoice->refunded_total) }} {{ $invoice->currency }}</bdi></div>@endif
        <div><span>حالة السداد</span><strong>{{ $invoice->payment_status->label() }}</strong></div>
        @if($exchangeRateLine)
            <div><span>سعر الصرف المحاسبي</span><bdi dir="ltr">1 {{ $exchangeRateLine->exchange_rate_base_currency_code }} = {{ $exchangeRateLine->exchange_rate_snapshot }} {{ $exchangeRateLine->exchange_rate_quote_currency_code }}</bdi></div>
        @endif
    </section>

    @if($invoice->payments->isNotEmpty())
        <section class="invoice-print-payments">
            <h3>سجل الدفعات</h3>
            @foreach($invoice->payments->sortBy('paid_at') as $payment)
                <div class="invoice-thermal-payment"><span>{{ $payment->method->label() }} · {{ $payment->paid_at?->format($presentation['date_format']) }}</span><strong dir="ltr">{{ $payment->direction === 'outgoing' ? '−' : '' }}{{ $formatAmount($payment->amount) }} {{ $payment->currency }}</strong></div>
            @endforeach
        </section>
    @endif

    @if($invoice->notes)<p class="invoice-print-notes"><strong>ملاحظات:</strong> {{ $invoice->notes }}</p>@endif
    @if($presentation['terms'])<p class="invoice-print-notes"><strong>الشروط:</strong> {{ $presentation['terms'] }}</p>@endif
    @if($presentation['footer'])<footer class="invoice-print-footer">{{ $presentation['footer'] }}</footer>@endif

    @if($presentation['show_signature_stamp'] && (! empty($assetUrls['signature']) || ! empty($assetUrls['stamp'])))
        <div class="invoice-print-signatures">
            @if(! empty($assetUrls['signature']))<div><img src="{{ $assetUrls['signature'] }}" alt="التوقيع"><span>التوقيع</span></div>@endif
            @if(! empty($assetUrls['stamp']))<div><img src="{{ $assetUrls['stamp'] }}" alt="الختم"><span>الختم</span></div>@endif
        </div>
    @endif
</article>
