import { expect, test } from '@playwright/test';
import fs from 'node:fs';

const cairo = fs.readFileSync('resources/css/fonts/cairo-arabic.woff2').toString('base64');
const logo = fs.readFileSync('public/images/branding/KOKILO-Brand-Assets/kokilo-logo-black.png').toString('base64');
const styles = fs.readFileSync('resources/views/admin/invoices/thermal-styles.blade.php', 'utf8')
    .replace("@vite('resources/css/app.css')", `<style>@font-face { font-family: 'Store Cairo'; src: url(data:font/woff2;base64,${cairo}) format('woff2'); font-weight: 400 800; }</style>`);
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
