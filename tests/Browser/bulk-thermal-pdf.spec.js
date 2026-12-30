import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import { inflateSync } from 'node:zlib';

function pdfPageTextCandidates(pdf) {
    const raw = pdf.toString('latin1');
    const streams = [...raw.matchAll(/stream\r?\n([\s\S]*?)\r?\nendstream/g)].flatMap(match => {
        try { return [inflateSync(Buffer.from(match[1], 'latin1')).toString('latin1')]; } catch { return []; }
    });
    const maps = streams.filter(stream => stream.includes('begincmap')).map(stream => {
        const map = new Map();
        for (const section of stream.matchAll(/beginbfchar([\s\S]*?)endbfchar/g)) {
            for (const [, source, target] of section[1].matchAll(/<([\da-f]+)>\s*<([\da-f]+)>/gi)) map.set(parseInt(source, 16), String.fromCodePoint(parseInt(target, 16)));
        }
        for (const section of stream.matchAll(/beginbfrange([\s\S]*?)endbfrange/g)) {
            for (const [, first, last, target] of section[1].matchAll(/<([\da-f]+)>\s*<([\da-f]+)>\s*<([\da-f]+)>/gi)) {
                for (let code = parseInt(first, 16); code <= parseInt(last, 16); code++) map.set(code, String.fromCodePoint(parseInt(target, 16) + code - parseInt(first, 16)));
            }
        }
        return map;
    });
    return streams.filter(stream => stream.includes('BT\n') && stream.includes(' Tj')).map(stream =>
        [...stream.matchAll(/BT\s([\s\S]*?)\sET/g)].flatMap(block => {
            const glyphs = [...block[1].matchAll(/<([\da-f]+)>\s*Tj/gi)].flatMap(match => [...Buffer.from(match[1], 'hex')]);
            return maps.map(map => glyphs.map(glyph => map.get(glyph) ?? '').join(''));
        }),
    );
}

test('selected orders open a single 80 mm thermal print document with one PDF page per order', async ({ page, context }) => {
    test.setTimeout(120_000);
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'Requires an isolated seeded preview.');
    await context.addInitScript(() => { window.print = () => { window.printCount = (window.printCount || 0) + 1; }; });
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });
    console.log('Authenticated in isolated preview');
    await page.goto('/admin/orders');

    const orders = await page.locator('tbody tr:has(a[href*="/admin/orders/labels?"])').evaluateAll(rows => rows.map(row => ({
        id: row.querySelector('input[type=checkbox]').value,
        number: row.querySelector('a[href*="/admin/orders/"]').textContent.trim(),
    })));
    expect(orders.length, 'At least ten printable synthetic orders are required').toBeGreaterThanOrEqual(10);
    console.log(`Found ${orders.length} printable orders`);
    for (const order of orders.slice(0, 2)) await page.locator(`input[type="checkbox"][value="${order.id}"]`).check();
    const manifestLink = page.getByRole('link', { name: /كشف الشحن A4 للمحدد/ });
    await expect(manifestLink).toHaveAttribute('href', /\/orders\/print\?/);
    const manifest = await context.newPage();
    await manifest.goto(await manifestLink.getAttribute('href'));
    const manifestPdf = (await manifest.pdf({ preferCSSPageSize: true })).toString('latin1');
    const manifestSize = manifestPdf.match(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/);
    expect(Number(manifestSize[1]) * 25.4 / 72).toBeCloseTo(297, 0);
    expect(Number(manifestSize[2]) * 25.4 / 72).toBeCloseTo(210, 0);
    await manifest.close();
    const [popup] = await Promise.all([
        context.waitForEvent('page', { timeout: 15_000 }),
        page.getByRole('button', { name: /طباعة حرارية 80 مم لإيصالات المحدد/ }).click(),
    ]);
    await expect(popup).toHaveURL(/\/orders\/labels\?/);
    expect(new URL(popup.url()).searchParams.get('paper')).toBe('80');
    await expect.poll(() => popup.evaluate(() => window.printCount)).toBe(1);
    console.log('Bulk button opened one print request');
    await popup.close();

    fs.mkdirSync('storage/app/playwright/bulk-thermal', { recursive: true });
    for (const count of [1, 2, 5, 10]) {
        console.log(`Rendering ${count} receipts`);
        const query = new URLSearchParams({ paper: '80' });
        orders.slice(0, count).forEach((order, index) => query.append(`selected_ids[${index}]`, order.id));
        await page.goto(`/admin/orders/labels?${query}`);
        await expect.poll(() => page.evaluate(() => window.printCount)).toBe(1);
        await expect(page.locator('.thermal-sheet')).toHaveCount(count);
        await expect(page.locator('.thermal-head h1').first()).toContainText('إيصال طلب');
        expect(await page.evaluate(() => document.fonts.check('700 10pt "Store Cairo"'))).toBe(true);
        for (const order of orders.slice(0, count)) await expect(page.locator('.thermal-reference', { hasText: order.number })).toHaveCount(1);
        const references = (await page.locator('.thermal-reference').allTextContents()).map(text => text.trim());
        await page.emulateMedia({ media: 'print' });
        const dimensions = await page.locator('.thermal-sheet').evaluateAll(sheets => sheets.map(sheet => {
            const content = sheet.querySelector('.thermal-receipt');
            const bounds = sheet.getBoundingClientRect();
            const inner = content.getBoundingClientRect();
            const computed = getComputedStyle(content);
            return { width: bounds.width * 25.4 / 96, height: bounds.height * 25.4 / 96, top: (inner.top - bounds.top) * 25.4 / 96,
                bottom: (bounds.bottom - inner.bottom) * 25.4 / 96, overflow: content.scrollWidth > content.clientWidth,
                color: computed.color, background: getComputedStyle(sheet).backgroundColor, fontSize: parseFloat(computed.fontSize) };
        }));
        for (const dimension of dimensions) {
            expect(dimension.width).toBeCloseTo(80, 0);
            expect(dimension.top).toBeCloseTo(10, 0);
            expect(dimension.bottom).toBeCloseTo(4, 0);
            expect(dimension.overflow).toBe(false);
            expect(dimension.color).toBe('rgb(0, 0, 0)');
            expect(dimension.background).toBe('rgb(255, 255, 255)');
            expect(dimension.fontSize).toBeGreaterThanOrEqual(10);
        }
        const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true, scale: 1, path: `storage/app/playwright/bulk-thermal/orders-${count}.pdf` });
        if (count === 1) await page.screenshot({ path: 'storage/app/playwright/bulk-thermal/receipt.png', fullPage: true });
        const raw = pdf.toString('latin1');
        expect((raw.match(/\/Type\s*\/Page\b/g) ?? []).length).toBe(count);
        const pdfSizes = [...raw.matchAll(/\/MediaBox\s*\[\s*0\s+0\s+([\d.]+)\s+([\d.]+)\s*\]/g)]
            .map(match => ({ width: Number(match[1]) * 25.4 / 72, height: Number(match[2]) * 25.4 / 72 }));
        expect(pdfSizes).toHaveLength(count);
        pdfSizes.forEach((size, index) => {
            expect(size.width).toBeCloseTo(80, 0);
            expect(Math.abs(size.height - dimensions[index].height)).toBeLessThan(1.5);
        });
        const pageTexts = pdfPageTextCandidates(pdf);
        expect(pageTexts).toHaveLength(count);
        references.forEach((reference, index) => expect(pageTexts[index]).toContain(reference));
        await page.emulateMedia({ media: 'screen' });
    }
});
