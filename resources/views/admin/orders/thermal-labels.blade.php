<!doctype html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ملصقات شحن KOKILO</title>
    <style id="page-size">@page { size: 40mm 30mm; margin: 0; }</style>
    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; }
        body { background: #e8e8e8; color: #111; font-family: Tahoma, 'DejaVu Sans', sans-serif; }
        .controls { max-width: 900px; margin: 1rem auto; padding: 1rem; background: #fff; display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; border-radius: .5rem; }
        .controls label { display: grid; gap: .25rem; font-size: .85rem; }
        .controls input, .controls select, .controls button { min-height: 2.5rem; padding: .3rem .6rem; font: inherit; }
        .controls input[type=number] { width: 5.5rem; }
        .controls button { cursor: pointer; border: 0; border-radius: .3rem; background: #111; color: #fff; }
        .controls button:disabled { cursor: not-allowed; opacity: .45; }
        .warning { width: 100%; margin: 0; color: #8b2700; font-weight: 700; }
        .preview { padding: 1rem; }
        .label { width: var(--label-width, 40mm); height: var(--label-height, 30mm); margin: 0 auto 1rem; padding: var(--safe-y, 1mm) var(--safe-x, 1mm); overflow: visible; background: #fff; color: #111; font-size: var(--label-font, 6.5pt); line-height: 1.13; direction: rtl; }
        .label-inner { position: relative; left: var(--offset-x, 0mm); top: var(--offset-y, 0mm); overflow-wrap: anywhere; }
        .label img { display: block; width: auto; height: 3mm; max-width: 18mm; object-fit: contain; margin: 0 auto .4mm; }
        .label h1 { margin: 0 0 .6mm; text-align: center; font-size: 7pt; line-height: 1.1; }
        .label p { margin: 0 0 .45mm; }
        .label .address { border-top: .2mm solid #111; padding-top: .45mm; }
        .label strong { font-weight: 700; }
        @media print {
            html, body { width: var(--label-width, 40mm); margin: 0; padding: 0; background: #fff; }
            .controls { display: none; }
            .preview { margin: 0; padding: 0; }
            .label { margin: 0; break-after: page; page-break-after: always; }
            .label:last-child { break-after: auto; page-break-after: auto; }
        }
    </style>
</head>
<body>
    <form class="controls" id="settings" aria-label="إعدادات طباعة ملصقات الشحن">
        <label>المقاس
            <select name="preset" id="preset">
                @foreach(['102x152', '100x150', '100x100', '100x75', '80x60', '80x50', '70x50', '60x40', '58x40', '50x40', '50x30', '40x30', '40x20', '30x20'] as $size)
                    <option value="{{ $size }}" @selected($size === '40x30')>{{ str_replace('x', ' × ', $size) }} مم</option>
                @endforeach
                <option value="custom">مقاس مخصص</option>
            </select>
        </label>
        <label>العرض مم<input name="width" type="number" min="30" max="200" step="1" value="{{ $settings['width'] }}"></label>
        <label>الارتفاع مم<input name="height" type="number" min="20" max="300" step="1" value="{{ $settings['height'] }}"></label>
        <label>الخط pt<input name="font" type="number" min="6" max="12" step=".5" value="{{ $settings['font'] }}"></label>
        <label>الإزاحة الأفقية مم<input name="offset_x" type="number" min="-2" max="2" step=".5" value="{{ $settings['offset_x'] }}"></label>
        <label>الإزاحة العمودية مم<input name="offset_y" type="number" min="-2" max="2" step=".5" value="{{ $settings['offset_y'] }}"></label>
        <button type="button" id="pdf">معاينة PDF وطباعته بالمقاس الفعلي</button>
        <p class="warning" id="warning" role="alert" aria-live="polite"></p>
        <small>عرض الورق هو البعد عبر رأس الطابعة، والارتفاع هو مسافة التغذية. لا تدوير تلقائياً. في نافذة الطباعة اختر 100٪، هوامش صفر، وأوقف الرؤوس والتذييلات والملاءمة للصفحة.</small>
    </form>
    <main class="preview" aria-label="معاينة ملصقات الشحن">
        @foreach($orders as $order)
            <article class="label">
                <div class="label-inner">
                    <img src="{{ asset('images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png') }}" alt="KOKILO">
                    <h1 dir="ltr">{{ $order->order_number }}</h1>
                    <p><strong>الاسم:</strong> {{ $order->customer_name }}</p>
                    <p><strong>الهاتف:</strong> <bdi>{{ $order->customer_phone }}</bdi></p>
                    <p class="address"><strong>العنوان:</strong> {{ $order->shipping_address }}</p>
                </div>
            </article>
        @endforeach
    </main>
    <script>
        (() => {
            const form = document.getElementById('settings');
            const fields = form.elements;
            const preset = document.getElementById('preset');
            const warning = document.getElementById('warning');
            const pdfButton = document.getElementById('pdf');
            const apply = () => {
                const width = Number(fields.width.value), height = Number(fields.height.value);
                const font = Number(fields.font.value), offsetX = Number(fields.offset_x.value), offsetY = Number(fields.offset_y.value);
                if (![width, height, font, offsetX, offsetY].every(Number.isFinite) || width < 30 || width > 200 || height < 20 || height > 300 || font < 6 || font > 12 || Math.abs(offsetX) > 2 || Math.abs(offsetY) > 2) {
                    warning.textContent = 'أدخل مقاساً وخطاً وإزاحة ضمن الحدود الموضحة قبل إنشاء PDF.';
                    pdfButton.disabled = true;
                    return;
                }
                document.getElementById('page-size').textContent = `@page { size: ${width}mm ${height}mm; margin: 0; }`;
                const root = document.documentElement.style;
                root.setProperty('--label-width', `${width}mm`);
                root.setProperty('--label-height', `${height}mm`);
                root.setProperty('--label-font', `${font}pt`);
                root.setProperty('--offset-x', `${offsetX}mm`);
                root.setProperty('--offset-y', `${offsetY}mm`);
                root.setProperty('--safe-x', `${1 + Math.abs(offsetX)}mm`);
                root.setProperty('--safe-y', `${1 + Math.abs(offsetY)}mm`);
                const safe = 96 / 25.4;
                const tooSmall = [...document.querySelectorAll('.label')].some(label => {
                    const bounds = label.getBoundingClientRect();
                    return [...label.querySelectorAll('.label-inner > *')].some(item => {
                        const content = item.getBoundingClientRect();
                        return content.left < bounds.left + safe - 1 || content.right > bounds.right - safe + 1 || content.top < bounds.top + safe - 1 || content.bottom > bounds.bottom - safe + 1;
                    });
                });
                warning.textContent = tooSmall ? 'تحذير: محتوى أحد الملصقات يتجاوز المساحة الآمنة. استخدم مقاساً أكبر أو خطاً أصغر أو عدّل الإزاحة قبل الطباعة.' : '';
                pdfButton.disabled = tooSmall;
                try { localStorage.setItem('kokilo-label-settings', JSON.stringify(Object.fromEntries(new FormData(form)))); } catch (_) {}
            };
            preset.addEventListener('change', () => {
                if (preset.value !== 'custom') [fields.width.value, fields.height.value] = preset.value.split('x');
                apply();
            });
            form.addEventListener('input', event => { if (event.target !== preset) preset.value = 'custom'; apply(); });
            pdfButton.addEventListener('click', () => {
                apply();
                if (pdfButton.disabled) return;
                const url = new URL(window.location.href);
                url.searchParams.set('format', 'pdf');
                for (const name of ['width', 'height', 'font', 'offset_x', 'offset_y']) url.searchParams.set(name, fields[name].value);
                window.open(url.toString(), '_blank', 'noopener');
            });
            try {
                const saved = JSON.parse(localStorage.getItem('kokilo-label-settings') || 'null');
                if (saved && !('orientation' in saved || 'margin' in saved || 'offsetX' in saved)) {
                    for (const [key, value] of Object.entries(saved)) if (fields[key]) fields[key].value = value;
                }
            } catch (_) {}
            window.addEventListener('load', apply);
            apply();
        })();
    </script>
</body>
</html>
