<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ملصقات طلبات KOKILO</title>
    <style id="page-size">@page { size: 80mm 50mm; margin: 0; }</style>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; background: #e9e9e9; font-family: Tahoma, 'DejaVu Sans', sans-serif; }
        .controls { max-width: 900px; margin: 1rem auto; padding: 1rem; background: white; display: flex; flex-wrap: wrap; gap: .75rem; align-items: end; border-radius: .5rem; }
        .controls label { display: grid; gap: .25rem; font-size: .85rem; }
        .controls input, .controls select, .controls button { min-height: 2.5rem; padding: .3rem .6rem; font: inherit; }
        .controls input[type=number] { width: 5.5rem; }
        .controls button { cursor: pointer; background: #111; color: white; border: 0; border-radius: .3rem; }
        .warning { width: 100%; color: #842e05; font-weight: 700; }
        .label { width: var(--label-width, 80mm); height: var(--label-height, 50mm); margin: 1rem auto; padding: var(--label-margin, 2mm); background: white; overflow: hidden; break-after: page; page-break-after: always; font-size: var(--label-font, 11pt); line-height: 1.35; }
        .label:last-child { break-after: auto; page-break-after: auto; }
        .label-inner { width: 100%; height: 100%; transform: translate(var(--offset-x, 0mm), var(--offset-y, 0mm)); overflow-wrap: anywhere; display: flex; flex-direction: column; justify-content: center; }
        .label img { display: block; width: auto; height: auto; max-width: 42%; max-height: 22%; object-fit: contain; margin: 0 auto .5mm; }
        .label h1 { margin: 0 0 .5mm; text-align: center; font-size: 1.1em; }
        .label p { margin: .25mm 0; }
        .label .address { border-top: 1px solid #222; margin-top: .5mm; padding-top: .5mm; }
        .label strong { font-weight: 800; }
        @media print { body { background: white; } .controls { display: none; } .label { margin: 0; box-shadow: none; } }
    </style>
</head>
<body>
    <form class="controls" id="settings" aria-label="إعدادات طباعة الملصقات">
        <label>المقاس
            <select name="preset" id="preset">
                @foreach(['102x152', '100x150', '100x100', '100x75', '80x60', '80x50', '70x50', '60x40', '58x40', '50x40', '50x30', '40x30', '40x20', '30x20'] as $size)
                    <option value="{{ $size }}" @selected($size === '80x50')>{{ str_replace('x', ' × ', $size) }} مم</option>
                @endforeach
                <option value="custom">مقاس مخصص</option>
            </select>
        </label>
        <label>العرض مم<input name="width" type="number" min="30" max="200" step="1" value="80"></label>
        <label>الارتفاع مم<input name="height" type="number" min="20" max="300" step="1" value="50"></label>
        <label>الاتجاه<select name="orientation"><option value="landscape">أفقي</option><option value="portrait">عمودي</option></select></label>
        <label>الهامش مم<input name="margin" type="number" min="0" max="10" step=".5" value="2"></label>
        <label>الخط pt<input name="font" type="number" min="6" max="20" step=".5" value="11"></label>
        <label>الإزاحة الأفقية مم<input name="offsetX" type="number" min="-10" max="10" step=".5" value="0"></label>
        <label>الإزاحة العمودية مم<input name="offsetY" type="number" min="-10" max="10" step=".5" value="0"></label>
        <button type="button" id="print">طباعة بالحجم الفعلي</button>
        <p class="warning" id="warning" role="status" aria-live="polite"></p>
        <small>عطّل «الملاءمة للصفحة» والرؤوس والتذييلات في نافذة الطباعة، واختر مقياس 100٪.</small>
    </form>
    @foreach($orders as $order)
        <article class="label" data-content-length="{{ mb_strlen($order->customer_name.' '.$order->shipping_address) }}">
            <div class="label-inner">
                <img src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO">
                <h1 dir="ltr">{{ $order->order_number }}</h1>
                <p><strong>الاسم:</strong> {{ $order->customer_name }}</p>
                <p><strong>الهاتف:</strong> <bdi>{{ $order->customer_phone }}</bdi></p>
                <p class="address"><strong>العنوان:</strong> {{ $order->shipping_address }}</p>
            </div>
        </article>
    @endforeach
    <script>
        (() => {
            const form = document.getElementById('settings');
            const fields = form.elements;
            const preset = document.getElementById('preset');
            const apply = () => {
                let width = Number(fields.width.value), height = Number(fields.height.value);
                if (fields.orientation.value === 'landscape' && height > width) [width, height] = [height, width];
                if (fields.orientation.value === 'portrait' && width > height) [width, height] = [height, width];
                const margin = Number(fields.margin.value), font = Number(fields.font.value);
                const offsetX = Number(fields.offsetX.value), offsetY = Number(fields.offsetY.value);
                if (![width, height, margin, font, offsetX, offsetY].every(Number.isFinite) || width < 30 || height < 20 || margin < 0 || font < 6) return;
                document.getElementById('page-size').textContent = `@page { size: ${width}mm ${height}mm; margin: 0; }`;
                const root = document.documentElement.style;
                root.setProperty('--label-width', `${width}mm`); root.setProperty('--label-height', `${height}mm`);
                root.setProperty('--label-margin', `${margin}mm`); root.setProperty('--label-font', `${font}pt`);
                root.setProperty('--offset-x', `${offsetX}mm`); root.setProperty('--offset-y', `${offsetY}mm`);
                const tooSmall = [...document.querySelectorAll('.label')].some(label => {
                    const box = label.querySelector('.label-inner');
                    return box.scrollHeight > box.clientHeight + 1 || box.scrollWidth > box.clientWidth + 1;
                });
                document.getElementById('warning').textContent = tooSmall ? 'تحذير: محتوى أحد الملصقات لا يتسع لهذا المقاس. اختر مقاساً أو خطاً مناسباً قبل الطباعة.' : '';
                localStorage.setItem('kokilo-label-settings', JSON.stringify(Object.fromEntries(new FormData(form))));
            };
            preset.addEventListener('change', () => {
                if (preset.value !== 'custom') {
                    [fields.width.value, fields.height.value] = preset.value.split('x');
                    fields.orientation.value = Number(fields.width.value) >= Number(fields.height.value) ? 'landscape' : 'portrait';
                }
                apply();
            });
            form.addEventListener('input', event => { if (event.target !== preset) preset.value = 'custom'; apply(); });
            document.getElementById('print').addEventListener('click', () => { apply(); if (!document.getElementById('warning').textContent) window.print(); });
            try { const saved = JSON.parse(localStorage.getItem('kokilo-label-settings') || 'null'); if (saved) for (const [key, value] of Object.entries(saved)) if (fields[key]) fields[key].value = value; } catch (_) {}
            apply();
        })();
    </script>
</body>
</html>
