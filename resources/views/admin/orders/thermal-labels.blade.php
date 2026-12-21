<!doctype html>
<html lang="ar" dir="rtl" style="--thermal-paper: {{ $width }}mm; --thermal-content: {{ $contentWidth }}mm; --thermal-font: {{ $font }}pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>طباعة إيصالات الطلبات — KOKILO</title>
    @include('admin.invoices.thermal-styles')
</head>
<body>
    <nav class="thermal-controls" aria-label="أدوات طباعة الطلبات"><button type="button" onclick="window.kokiloThermalPrint()">طباعة</button><span>إيصالات الطلبات الحرارية</span></nav>
    @foreach($orders as $order)
        <main class="thermal-sheet">@include('admin.orders.thermal-receipt', ['order' => $order, 'amountDue' => $amountsDue[$order->id]])</main>
    @endforeach
    @include('admin.invoices.thermal-autoprint')
</body>
</html>
