import { expect, test } from '@playwright/test';
import fs from 'node:fs';

const cairo = fs.readFileSync('resources/css/fonts/cairo-arabic.woff2').toString('base64');
const logo = fs.readFileSync('public/images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png').toString('base64');
const styles = fs.readFileSync('resources/views/admin/invoices/thermal-styles.blade.php', 'utf8')
    .replaceAll(/\{\{ Vite::asset\('resources\/css\/fonts\/cairo-(?:arabic|latin)\.woff2'\) \}\}/g, `data:font/woff2;base64,${cairo}`);
const printScript = fs.readFileSync('resources/views/admin/invoices/thermal-autoprint.blade.php', 'utf8');

function receipt(kind, currency, long) {
    const name = long ? 'منتج عربي طويل الاسم مع وصف ومواصفات تحتاج إلى التفاف واضح على ورق حراري ضيق' : 'منتج تجريبي';
    const items = Array.from({ length: long ? 12 : 1 }, (_, index) => `<div class="thermal-item"><strong>${name} ${index + 1}</strong><small>SKU-${index + 1}</small><div class="thermal-line"><span>2 × 1,250</span><bdi dir="ltr">2,500 ${currency}</bdi></div></div>`).join('');
    return `<main class="thermal-sheet"><article class="thermal-receipt" dir="rtl"><header class="thermal-head"><img class="thermal-logo" src="data:image/png;base64,${logo}" alt="KOKILO"><h1>${kind}</h1><div class="thermal-reference" dir="ltr">KOK-12345</div></header><dl class="thermal-meta"><div><dt>العميل</dt><dd>أحمد محمد علي</dd></div><div><dt>العنوان</dt><dd>${long ? name.repeat(3) : 'دمشق، المزة'}</dd></div></dl><section class="thermal-items"><h2>المنتجات</h2>${items}</section><section class="thermal-totals"><div class="thermal-grand"><strong>الإجمالي</strong><strong dir="ltr">30,000 ${currency}</strong></div><div class="thermal-paid"><strong>المدفوع</strong><strong dir="ltr">15,000 ${currency}</strong></div><div class="thermal-balance"><strong>الرصيد المتبقي</strong><strong dir="ltr">15,000 ${currency}</strong></div></section></article></main>`;
}

test('browser lays out short, long, and bulk receipts without a 100 mm leading gap', async ({ page }) => {
    for (const [kind, currency, width, count, long] of [
        ['فاتورة مبيعات', 'USD', 80, 1, false],
        ['فاتورة مشتريات', 'SYP', 72, 1, true],
        ['فاتورة مبيعات', 'USD', 58, 1, true],
        ['إيصال طلب', 'SYP', 58, 3, false],
    ]) {
        await page.setContent(`<html dir="rtl" style="--thermal-paper: ${width}mm; --thermal-content: ${width - 8}mm; --thermal-font: 9pt"><head>${styles}</head><body>${receipt(kind, currency, long).repeat(count)}</body></html>`);
        await page.evaluate(() => { window.print = () => { window.printInvoked = true; }; });
        await page.addScriptTag({ content: printScript.replace(/^<script>|<\/script>\s*$/g, '') });
        await page.evaluate(() => window.kokiloThermalPrint());
        await expect.poll(() => page.evaluate(() => window.printInvoked)).toBe(true);
        await expect(page.locator('.thermal-logo').first()).toHaveJSProperty('complete', true);
        await page.emulateMedia({ media: 'print' });
        const layout = await page.locator('.thermal-sheet').first().evaluate(sheet => {
            const receipt = sheet.querySelector('.thermal-receipt');
            return { top: receipt.getBoundingClientRect().top - sheet.getBoundingClientRect().top, overflow: receipt.scrollWidth > receipt.clientWidth };
        });
        expect(layout.top).toBeGreaterThan(35);
        expect(layout.top).toBeLessThan(42);
        expect(layout.overflow).toBe(false);
        await page.screenshot({ path: `storage/app/playwright/thermal-preview-${kind === 'فاتورة مبيعات' ? 'sale' : kind === 'فاتورة مشتريات' ? 'purchase' : 'orders'}-${width}.png`, fullPage: true });
        const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
        expect((pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length).toBe(count);
        await page.emulateMedia({ media: 'screen' });
    }
});

test('mixed-length bulk receipts each use their own content-sized print page', async ({ page }) => {
    const html = [receipt('إيصال طلب', 'SYP', false), receipt('إيصال طلب', 'SYP', true), receipt('إيصال طلب', 'SYP', false)].join('');
    await page.setContent(`<html dir="rtl" style="--thermal-paper: 80mm; --thermal-content: 72mm; --thermal-font: 9pt"><head>${styles}</head><body>${html}</body></html>`);
    await page.evaluate(() => { window.print = () => {}; });
    await page.addScriptTag({ content: printScript.replace(/^<script>|<\/script>\s*$/g, '') });
    await page.evaluate(() => window.kokiloThermalPrint());
    await page.emulateMedia({ media: 'print' });

    const sheetHeights = await page.locator('.thermal-sheet').evaluateAll(sheets => sheets.map(sheet => sheet.getBoundingClientRect().height * 72 / 96));
    const padding = await page.locator('.thermal-sheet').first().evaluate(sheet => {
        const style = getComputedStyle(sheet);
        return { top: Number.parseFloat(style.paddingTop) * 72 / 96, bottom: Number.parseFloat(style.paddingBottom) * 72 / 96 };
    });
    const pdf = (await page.pdf({ preferCSSPageSize: true, printBackground: true })).toString('latin1');
    const pageHeights = [...pdf.matchAll(/\/MediaBox\s*\[\s*0\s+0\s+[\d.]+\s+([\d.]+)\s*\]/g)].map(match => Number(match[1]));

    expect(pageHeights).toHaveLength(3);
    expect(pageHeights[1]).toBeGreaterThan(pageHeights[0] + 50);
    for (let index = 0; index < 3; index++) {
        expect(Math.abs(pageHeights[index] - sheetHeights[index])).toBeLessThan(5);
    }
    expect(padding.top).toBeGreaterThan(27);
    expect(padding.top).toBeLessThan(30);
    expect(padding.bottom).toBeGreaterThan(10);
    expect(padding.bottom).toBeLessThan(13);
});

test('real authorized sales, purchase, and bulk order HTML receipts use one page per document', async ({ page, context }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'تتطلب بيانات عرض محلية معزولة');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
    await context.addInitScript(() => { window.print = () => { window.printInvoked = true; }; });

    for (const [index, kind] of [['sales', 'sale'], ['purchases', 'purchase']]) {
        await page.goto(`/admin/${index}`);
        const href = await page.locator(`a[href*="/${index}/"][href$="/thermal-print"]`).first().getAttribute('href');
        expect(href).toBeTruthy();
        await page.goto(href);
        await expect(page.locator('.thermal-sheet')).toHaveCount(1);
        await expect.poll(() => page.evaluate(() => window.printInvoked)).toBe(true);
        await page.emulateMedia({ media: 'print' });
        const spacing = await page.locator('.thermal-sheet').evaluate(sheet => {
            const content = sheet.querySelector('.thermal-receipt');
            const sheetBox = sheet.getBoundingClientRect();
            const contentBox = content.getBoundingClientRect();
            return { top: (contentBox.top - sheetBox.top) * 25.4 / 96, bottom: (sheetBox.bottom - contentBox.bottom) * 25.4 / 96, overflow: content.scrollWidth > content.clientWidth };
        });
        expect(spacing.top).toBeGreaterThanOrEqual(9.5);
        expect(spacing.top).toBeLessThanOrEqual(10.5);
        expect(spacing.bottom).toBeGreaterThanOrEqual(3);
        expect(spacing.bottom).toBeLessThanOrEqual(5);
        expect(spacing.overflow).toBe(false);
        await page.screenshot({ path: `storage/app/playwright/actual-thermal-${kind}.png`, fullPage: true });
        const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
        expect((pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length).toBe(1);
        const pdfWidth = Number(pdf.toString('latin1').match(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)/)?.[1]);
        expect(pdfWidth).toBeGreaterThan(225);
        expect(pdfWidth).toBeLessThan(228);
        await page.emulateMedia({ media: 'screen' });
    }

    await page.goto('/admin/orders');
    const links = await page.locator('a[href*="/admin/orders/labels?"]').evaluateAll(elements => elements.slice(0, 3).map(element => element.getAttribute('href')));
    expect(links).toHaveLength(3);
    const ids = links.map(link => new URL(link, page.url()).searchParams.get('selected_ids[0]'));
    await page.goto(`/admin/orders/labels?${ids.map((id, index) => `selected_ids[${index}]=${id}`).join('&')}`);
    await expect(page.locator('.thermal-sheet')).toHaveCount(3);
    await expect.poll(() => page.evaluate(() => window.printInvoked)).toBe(true);
    await page.emulateMedia({ media: 'print' });
    await page.screenshot({ path: 'storage/app/playwright/actual-thermal-bulk-orders.png', fullPage: true });
    const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
    expect((pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length).toBe(3);
});
