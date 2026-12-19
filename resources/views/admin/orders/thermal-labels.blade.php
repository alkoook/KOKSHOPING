<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>إيصالات الطلبات — KOKILO</title>
    <style>
        @page { size: auto; margin: 0; }
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body { background: #e9e9e9; color: #111; font-family: Tahoma, sans-serif; }
        .controls { max-width: 720px; margin: 16px auto; padding: 16px; background: #fff; display: flex; flex-wrap: wrap; align-items: center; gap: 12px; }
        .controls a, .controls button { border: 1px solid #222; padding: 9px 14px; color: #111; background: #fff; font: inherit; text-decoration: none; cursor: pointer; }
        .controls button { background: #111; color: #fff; }
        .controls p { width: 100%; margin: 0; font-size: 13px; }
        .preview { margin: 0 auto; padding: 0 0 16px; width: 80mm; max-width: 100%; }
        .receipt { margin: 0 auto 12px !important; padding: 3mm 4mm; width: 80mm !important; max-width: 100%; box-shadow: 0 1px 6px #0002; }
        @media print {
            html, body { width: 80mm; background: #fff; }
            .controls { display: none; }
            .preview { width: 80mm; padding: 0; }
            .receipt { margin: 0 !important; box-shadow: none; break-after: page; page-break-after: always; }
            .receipt:last-child { break-after: auto; page-break-after: auto; }
        }
    </style>
</head>
<body>
    <nav class="controls" aria-label="معاينة إيصالات الطلبات">
        <a href="{{ request()->fullUrlWithQuery(['format' => 'pdf']) }}" target="_blank" rel="noopener">معاينة PDF وطباعته</a>
        <button type="button" onclick="window.print()">طباعة مباشرة حسب إعداد الطابعة</button>
        <p>ورق حراري 80 مم، عرض المحتوى الأقصى 72 مم. اختر الطباعة بحجم 100٪ وهوامش صفر، وأوقف رؤوس المتصفح وتذييلاته. هذا إيصال طلب وليس فاتورة مالية.</p>
    </nav>
    <main class="preview">
        @foreach($orders as $order)
            @include('admin.orders.thermal-receipt', ['order' => $order, 'amountDue' => $amountsDue[$order->id], 'pdf' => false])
        @endforeach
    </main>
</body>
</html>
