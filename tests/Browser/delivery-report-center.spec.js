import { expect, test } from '@playwright/test';

const isolated = process.env.KOK_BROWSER_ISOLATED === '1';
const adminEmail = process.env.KOK_BROWSER_ADMIN_EMAIL;
const courierEmail = process.env.KOK_BROWSER_COURIER_EMAIL;
const password = process.env.KOK_BROWSER_PASSWORD;

test.skip(!isolated || !adminEmail || !courierEmail || !password, 'يتطلب قاعدة متصفح محلية معزولة');

async function login(page, email) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
}

test('delivery and report administration render in Liquid Gold modes and mobile widths', async ({ page }) => {
    await login(page, adminEmail);
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const [mode, width] of [['light', 1440], ['dark', 390]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
        for (const path of ['/admin/couriers', '/admin/delivery', '/admin/delivery/batches/1', '/admin/reports/center', '/admin/reports/center/couriers']) {
            const response = await page.goto(path);
            expect(response?.ok(), path).toBeTruthy();
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${path} must not overflow`).toBeTruthy();
        }
        await expect(page.locator('html')).toHaveClass(mode === 'dark' ? /dark/ : /^(?!.*dark)/);
        await page.goto('/admin/delivery/batches/1');
        await expect(page.getByRole('heading', { name: 'أجور المندوب وفروقات التحصيل' })).toBeVisible();
        await page.goto('/admin/reports/center');
        expect(await page.locator('a[href*="/admin/reports/center/"]').count()).toBe(20);
    }

    const label = await page.goto('/admin/delivery/batches/1/labels?width=58');
    expect(label?.ok()).toBeTruthy();
    await expect(page.locator('.barcode svg')).toBeVisible();
    await expect(page.locator('.logo')).toBeVisible();
    const manifest = await page.request.get('/admin/delivery/batches/1/manifest');
    expect(manifest.ok()).toBeTruthy();
    expect(manifest.headers()['content-type']).toContain('application/pdf');
    expect((await manifest.body()).subarray(0, 4).toString()).toBe('%PDF');
});

test('mobile financial discrepancy review uses Livewire validation without creating a transaction', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page, adminEmail);
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
    await page.goto('/admin/delivery/batches/1');
    await page.getByLabel('النوع').selectOption('shortage');
    await page.getByLabel('المبلغ', { exact: true }).fill('3.0000');
    await page.locator('select[wire\\:model="adjustmentCurrency"]').selectOption('USD');
    await page.getByLabel('السبب الموثق').fill('فارق تحصيل يحتاج مراجعة إدارية');
    await page.getByRole('button', { name: 'تسجيل للمراجعة' }).click();
    await expect(page.getByRole('alert')).toContainText('حساب عهدة العملة');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
});

test('courier login reaches only personal mobile portal, not administration', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page, courierEmail);
    await expect(page).toHaveURL(/\/courier$/);
    await expect(page.locator('body')).toContainText('DLV-BROWSER-2026');
    await expect(page.getByRole('button', { name: 'تسجيل النتيجة' })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
    const adminResponse = await page.goto('/admin/delivery');
    expect(adminResponse?.status()).toBe(403);
});
