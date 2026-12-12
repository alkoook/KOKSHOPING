import { expect, test } from '@playwright/test';

const email = process.env.KOKSHOPING_ADMIN_EMAIL;
const password = process.env.KOKSHOPING_ADMIN_PASSWORD;

test.skip(!email || !password, 'يتطلب حساب مدير في قاعدة اختبار متصفح معزولة');

test('merchant debt, order export, and payment settings render on desktop and mobile', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const mode of ['light', 'dark']) {
            await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
            for (const path of ['/admin/customers/debts', '/admin/suppliers/debts', '/admin/orders', '/admin/settings']) {
                const response = await page.goto(path);
                expect(response?.ok(), path).toBeTruthy();
                await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
                expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${path} overflows at ${width}px in ${mode}`).toBeTruthy();
            }
        }
        await page.goto('/admin/orders');
        await expect(page.getByText('طباعة وتصدير الطلبات')).toBeVisible();
    }
});
