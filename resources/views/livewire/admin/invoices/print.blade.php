@php
    $snapshot = $documentPresentation['snapshot'];
    $seller = $snapshot['seller'];
    $party = $snapshot['party'];
    $presentation = $snapshot['presentation'];
    $assetUrls = $documentPresentation['assetUrls'];
    $logoUrl = $documentType === 'purchases'
        ? ($assetUrls['alternate-logo'] ?? $assetUrls['logo'] ?? null)
        : ($assetUrls['logo'] ?? $assetUrls['alternate-logo'] ?? null);
    $formatAmount = static function ($amount) use ($presentation): string {
        $formatted = number_format((float) $amount, 2, '.', ',');

        return $presentation['number_format'] === 'arabic'
            ? strtr($formatted, ['0' => '٠', '1' => '١', '2' => '٢', '3' => '٣', '4' => '٤', '5' => '٥', '6' => '٦', '7' => '٧', '8' => '٨', '9' => '٩', ',' => '٬', '.' => '٫'])
            : $formatted;
    };
    $formattedDate = $invoice->invoice_date->format($presentation['date_format']);
@endphp

<article class="invoice-print-document" dir="rtl" lang="ar">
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
                <th>#</th><th>الصنف</th><th>SKU</th><th>الكمية</th>
                <th>{{ $documentType === 'sales' ? 'سعر الوحدة' : 'تكلفة الوحدة' }}</th><th>الخصم</th><th>الضريبة</th><th>الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            @foreach($invoice->items as $index => $item)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $item->product_name }}</td>
                    <td dir="ltr">{{ $item->sku ?: '—' }}</td>
                    <td dir="ltr">{{ $item->quantity }}</td>
                    <td dir="ltr">{{ $formatAmount($documentType === 'sales' ? $item->unit_price : $item->unit_cost) }}</td>
                    <td dir="ltr">{{ $formatAmount($item->discount_total) }}</td>
                    <td dir="ltr">{{ $formatAmount($item->tax_total) }}</td>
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
        @if($documentType === 'sales')<div><span>المبلغ المسترد</span><bdi dir="ltr">{{ $formatAmount($invoice->refunded_total) }} {{ $invoice->currency }}</bdi></div>@endif
        <div><span>حالة السداد</span><strong>{{ $invoice->payment_status->value }}</strong></div>
    </section>

    @if($invoice->payments->isNotEmpty())
        <section class="invoice-print-payments">
            <h3>سجل الدفعات</h3>
            <table class="invoice-print-table">
                <thead><tr><th>رقم الدفعة</th><th>التاريخ</th><th>الطريقة</th><th>المرجع</th><th>الحالة</th><th>المبلغ</th></tr></thead>
                <tbody>
                    @foreach($invoice->payments->sortBy('paid_at') as $payment)
                        <tr>
                            <td dir="ltr">{{ $payment->payment_number }}</td>
                            <td dir="ltr">{{ $payment->paid_at?->format($presentation['date_format']) }}</td>
                            <td>{{ $payment->method->value }}</td>
                            <td dir="ltr">{{ $payment->reference ?: '—' }}</td>
                            <td>{{ $payment->status->value }}</td>
                            <td dir="ltr">{{ $payment->direction === 'outgoing' ? '−' : '' }}{{ $formatAmount($payment->amount) }} {{ $payment->currency }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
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
