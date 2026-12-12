<!doctype html>
<html lang="ar" dir="rtl">
<head><meta charset="utf-8"><title>إيصال تسوية {{ $settlement->reference }}</title>
<style>
@page { size: A5; margin: 12mm; }
* { box-sizing: border-box; }
body { margin: 0; color: #171717; font-family: 'DejaVu Sans', Tahoma, sans-serif; font-size: 13px; }
header { display: flex; align-items: center; justify-content: space-between; gap: 12px; border-bottom: 2px solid #222; padding-bottom: 12px; }
header img { width: 110px; height: auto; }
h1 { margin: 0; font-size: 20px; }
.meta { margin: 18px 0; display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.item { border-bottom: 1px solid #bbb; padding-bottom: 8px; overflow-wrap: anywhere; }
.item span { display: block; color: #555; font-size: 11px; }
.amount { border: 2px solid #222; padding: 14px; text-align: center; font-size: 20px; font-weight: bold; }
footer { margin-top: 26px; border-top: 1px solid #bbb; padding-top: 12px; font-size: 11px; }
button { margin-bottom: 18px; padding: 8px 18px; }
@media print { button { display: none; } }
</style></head>
<body>
<button type="button" onclick="window.print()">طباعة الإيصال</button>
<header><div><h1>إيصال تسوية عهدة</h1><p>دفعة توصيل {{ $settlement->batch->batch_number }}</p></div><img src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="كوكيلو"></header>
<div class="meta">
    <div class="item"><span>المرجع</span>{{ $settlement->reference }}</div>
    <div class="item"><span>التاريخ</span>{{ $settlement->created_at->format('Y-m-d H:i') }}</div>
    <div class="item"><span>المندوب</span>{{ $settlement->courier->name }}</div>
    <div class="item"><span>المسؤول</span>{{ $settlement->approver->name }}</div>
    <div class="item"><span>من عهدة</span>{{ $settlement->sourceTreasury->name }}</div>
    <div class="item"><span>إلى خزينة</span>{{ $settlement->destinationTreasury->name }}</div>
</div>
<div class="amount" dir="ltr">{{ $settlement->amount }} {{ $settlement->currency_code }} {{ $settlement->syp_denomination === 'old' ? '(ليرة قديمة)' : ($settlement->syp_denomination === 'new' ? '(ليرة جديدة)' : '') }}</div>
@if($settlement->syp_denomination === 'old')<p>القيمة المعيارية المسجلة: {{ $settlement->normalized_amount }} ليرة جديدة.</p>@endif
<footer>هذا الإيصال يوثّق تحويل العهدة فقط؛ لا يثبت بيعاً أو قبضاً جديداً من العميل.</footer>
</body></html>
