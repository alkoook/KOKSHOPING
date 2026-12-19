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
    $fontSize = max(8, min(14, (int) ($font ?? 10)));
    $small = max(7, $fontSize - 1);
    $tiny = max(6, $fontSize - 2);
    $big = $fontSize + 2;
    $hero = $fontSize + 4;
    $currency = $invoice->currency;
    $documentNumber = $return?->return_number ?? $invoice->invoice_number;
    $documentDate = ($return?->return_date ?? $invoice->invoice_date)->format($settings['date_format']);
    $documentTitle = $return
        ? ($isSale ? 'إشعار دائن — مرتجع بيع' : 'إشعار مدين — مرتجع شراء')
        : ($isSale ? 'فاتورة مبيعات' : 'فاتورة مشتريات');
    $partyLabel = $isSale ? 'العميل' : 'المورد';
    $labelCell = 'width:62%;text-align:right;vertical-align:middle;padding:0.7mm 0;';
    $valueCell = 'width:38%;text-align:left;vertical-align:middle;padding:0.7mm 0;direction:ltr;';
    $returnRemaining = $return === null ? null : ($isSale
        ? bcsub((string) $return->refund_liability, (string) $return->refund_total, 4)
        : bcsub((string) $return->reimbursement_due, (string) $return->reimbursed_total, 4));
    $outstandingPositive = $outstanding !== null && bccomp((string) $outstanding, '0', 4) > 0;
    $paymentBadge = match (true) {
        $invoice->payment_status === \App\Enums\PaymentStatus::Paid => ['label' => 'مدفوعة', 'style' => 'background:#dcfce7;border:0.3mm solid #16a34a;color:#166534;'],
        in_array($invoice->payment_status, [\App\Enums\PaymentStatus::PartiallyPaid, \App\Enums\PaymentStatus::PendingVerification], true) => ['label' => 'مدفوع جزئياً', 'style' => 'background:#fef3c7;border:0.3mm solid #d97706;color:#92400e;'],
        default => ['label' => 'غير مدفوعة', 'style' => 'background:#fee2e2;border:0.3mm solid #dc2626;color:#991b1b;'],
    };
    $badgeStyle = 'font-size:'.$small.'pt;font-weight:bold;padding:0.6mm 2mm;'.$paymentBadge['style'];
@endphp










<div dir="rtl" style="direction:rtl;font-family:dejavusans;color:#111;font-size:{{ $fontSize }}pt;line-height:1.45;">
    {{-- ترويسة المستند --}}
    <div style="text-align:center;padding-bottom:2mm;border-bottom:0.3mm dashed #555;">
        @if($settings['show_logo'])
            <div style="text-align:center;margin-bottom:1mm;"><img src="{{ public_path('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO" style="width:auto;max-width:38mm;max-height:15mm;"></div>
        @endif
        @if($settings['show_seller'])
            <div style="font-size:{{ $hero }}pt;font-weight:bold;line-height:1.25;">{{ $seller['name'] }}</div>
        @endif
        <div style="font-size:{{ $small }}pt;color:#333;margin-top:0.6mm;">{{ $documentTitle }}</div>
        <div dir="ltr" style="direction:ltr;font-size:{{ $tiny }}pt;color:#444;margin-top:0.6mm;">{{ $documentNumber }} · {{ $documentDate }}</div>
    </div>








    {{-- قسم العميل / المورد --}}
    @if($settings['show_customer'])
        <div style="padding:1.8mm 0;border-bottom:0.25mm dashed #999;">
            <div style="font-size:{{ $tiny }}pt;font-weight:bold;color:#555;">{{ $partyLabel }}</div>
            <div style="font-size:{{ $fontSize }}pt;font-weight:bold;line-height:1.3;">{{ $party['name'] }}</div>
            <div style="font-size:{{ $small }}pt;color:#333;margin-top:0.4mm;">
                @if($party['phone'])هاتف: <span dir="ltr" style="direction:ltr;">{{ $party['phone'] }}</span> · @endif
                التاريخ: <span dir="ltr" style="direction:ltr;">{{ $documentDate }}</span>
            </div>


            @if($party['address'])<div style="font-size:{{ $small }}pt;color:#444;margin-top:0.4mm;">{{ $party['address'] }}</div>@endif
        </div>
    @endif
    {{-- جدول الأصناف --}}
    <table style="width:100%;border-collapse:collapse;table-layout:fixed;margin-top:1.5mm;">
        <thead>
            <tr>
                <th style="width:46%;text-align:right;font-size:{{ $tiny }}pt;font-weight:bold;color:#333;border-bottom:0.35mm solid #333;padding:0 0 0.8mm;">البند</th>
                <th style="width:16%;text-align:right;font-size:{{ $tiny }}pt;font-weight:bold;color:#333;border-bottom:0.35mm solid #333;padding:0 0 0.8mm;">الكمية</th>
                <th style="width:18%;text-align:right;font-size:{{ $tiny }}pt;font-weight:bold;color:#333;border-bottom:0.35mm solid #333;padding:0 0 0.8mm;">السعر</th>
                <th style="width:20%;text-align:left;font-size:{{ $tiny }}pt;font-weight:bold;color:#333;border-bottom:0.35mm solid #333;padding:0 0 0.8mm;">الإجمالي</th>
            </tr>
        </thead>
        <tbody>
            @foreach($return?->items ?? $invoice->items as $item)
                @php
                    $itemName = $return ? ($item->invoiceItem?->product_name ?? 'صنف تاريخي') : $item->product_name;
                    $itemSku = $return ? $item->invoiceItem?->sku : $item->sku;
                    $itemPrice = $return ? ($isSale ? $item->unit_price : $item->unit_cost) : ($isSale ? $item->unit_price : $item->unit_cost);
                @endphp
                <tr>
                    <td style="text-align:right;vertical-align:top;padding:1.2mm 0 0.3mm;border-top:0.2mm solid #ccc;word-wrap:break-word;">
                        <span style="font-weight:bold;">{{ $itemName }}</span>@if($itemSku)<span dir="ltr" style="direction:ltr;font-size:{{ $tiny }}pt;color:#555;"> · {{ $itemSku }}</span>@endif
                    </td>
                    <td dir="ltr" style="direction:ltr;text-align:right;vertical-align:top;padding:1.2mm 0 0.3mm;border-top:0.2mm solid #ccc;font-size:{{ $small }}pt;word-wrap:break-word;">{{ $format($item->quantity) }}</td>
                    <td dir="ltr" style="direction:ltr;text-align:right;vertical-align:top;padding:1.2mm 0 0.3mm;border-top:0.2mm solid #ccc;font-size:{{ $small }}pt;word-wrap:break-word;">{{ $format($itemPrice) }}</td>
                    <td dir="ltr" style="direction:ltr;text-align:left;vertical-align:top;padding:1.2mm 0 0.3mm;border-top:0.2mm solid #ccc;font-size:{{ $small }}pt;font-weight:bold;word-wrap:break-word;">{{ $format($item->line_total) }}</td>
                </tr>
                <tr>
                    <td colspan="4" style="padding:0 0 1.1mm;border-bottom:0.2mm dashed #bbb;">
                        <span dir="ltr" style="direction:ltr;font-size:{{ $tiny }}pt;color:#555;">{{ $format($item->quantity) }} × {{ $format($itemPrice) }}</span>@if(! $return && bccomp((string) $item->discount_total, '0', 4) > 0)<span style="font-size:{{ $tiny }}pt;color:#555;"> · خصم البند: <span dir="ltr" style="direction:ltr;">{{ $format($item->discount_total) }} {{ $currency }}</span></span>@endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
    {{-- الإجماليات و حالة السداد --}}
    @if($return)




        <table style="width:100%;border-collapse:collapse;table-layout:fixed;margin-top:1.5mm;">
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.35mm solid #111;border-bottom:0.35mm solid #111;">قيمة المرتجع</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.35mm solid #111;border-bottom:0.35mm solid #111;">{{ $format($return->total) }} {{ $currency }}</td>
            </tr>
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;">{{ $isSale ? 'المبلغ المسترد' : 'المبلغ المحصل' }}</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;">{{ $format($isSale ? $return->refund_total : $return->reimbursed_total) }} {{ $currency }}</td>
            </tr>
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.25mm solid #999;">{{ $isSale ? 'المتبقي للرد' : 'المتبقي للتحصيل' }}</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.25mm solid #999;">{{ $format($returnRemaining) }} {{ $currency }}</td>
            </tr>
        </table>
        @if($return->reason)<div style="margin-top:1.2mm;padding-top:1mm;border-top:0.25mm dashed #999;font-size:{{ $small }}pt;color:#333;">السبب: {{ $return->reason }}</div>@endif
    @else








        <table style="width:100%;border-collapse:collapse;table-layout:fixed;margin-top:1.5mm;">
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;border-top:0.25mm solid #999;">المجموع الفرعي</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;border-top:0.25mm solid #999;">{{ $format($invoice->subtotal) }} {{ $currency }}</td>
            </tr>
            @if(bccomp((string) $invoice->discount_total, '0', 4) > 0)
                <tr>
                    <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;">الخصم</td>
                    <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;">−{{ $format($invoice->discount_total) }} {{ $currency }}</td>
                </tr>
            @endif
            @if(bccomp((string) $invoice->tax_total, '0', 4) > 0)
                <tr>
                    <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;">الضريبة</td>
                    <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;">{{ $format($invoice->tax_total) }} {{ $currency }}</td>
                </tr>
            @endif
            @if(bccomp((string) $invoice->shipping_total, '0', 4) > 0)
                <tr>
                    <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;">الشحن</td>
                    <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;">{{ $format($invoice->shipping_total) }} {{ $currency }}</td>
                </tr>
            @endif
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.35mm solid #111;">الإجمالي</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $big }}pt;font-weight:bold;border-top:0.35mm solid #111;">{{ $format($invoice->grand_total) }} {{ $currency }}</td>
            </tr>
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $fontSize }}pt;">المدفوع</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $fontSize }}pt;">{{ $format($invoice->paid_total) }} {{ $currency }}</td>
            </tr>
            <tr>
                <td style="{{ $labelCell }}font-size:{{ $outstandingPositive ? $big : $fontSize }}pt;font-weight:bold;border-top:0.25mm solid #999;border-bottom:0.3mm solid #111;padding-top:1.1mm;padding-bottom:1.1mm;">المتبقي</td>
                <td dir="ltr" style="{{ $valueCell }}font-size:{{ $outstandingPositive ? $hero : $fontSize }}pt;font-weight:bold;border-top:0.25mm solid #999;border-bottom:0.3mm solid #111;padding-top:1.1mm;padding-bottom:1.1mm;">{{ $outstanding === null ? '—' : $format($outstanding).' '.$currency }}</td>
            </tr>
        </table>
        <div style="margin-top:1.4mm;padding-top:1mm;border-top:0.25mm dashed #999;font-size:{{ $small }}pt;">
            <span style="color:#555;">حالة السداد:</span> <span style="{{ $badgeStyle }}">{{ $paymentBadge['label'] }}</span>
        </div>
        @if($invoice->payments->isNotEmpty())
            <table style="width:100%;border-collapse:collapse;table-layout:fixed;margin-top:1mm;">
                @foreach($invoice->payments as $payment)
                    <tr>
                        <td style="{{ $labelCell }}font-size:{{ $small }}pt;color:#444;">{{ $payment->method->label() }}</td>
                        <td dir="ltr" style="{{ $valueCell }}font-size:{{ $small }}pt;color:#444;">{{ $format($payment->amount) }} {{ $payment->currency }}</td>
                    </tr>
                @endforeach
            </table>
        @endif
    @endif

    {{-- التذييل --}}
    <div style="margin-top:4mm;padding-top:2mm;border-top:0.25mm dashed #999;text-align:center;">
        <div style="font-size:{{ $small }}pt;font-weight:bold;">شكراً لتعاملكم معنا</div>
        <div style="font-size:{{ $tiny }}pt;color:#555;margin-top:0.6mm;">KOKILO — A Little Magic</div>
        @if($settings['footer'])<div style="font-size:{{ $tiny }}pt;color:#666;margin-top:0.6mm;">{{ $settings['footer'] }}</div>@endif
    </div>
</div>
