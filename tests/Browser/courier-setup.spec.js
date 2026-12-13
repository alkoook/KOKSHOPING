import { expect, test } from '@playwright/test';

const email = process.env.KOKSHOPING_ADMIN_EMAIL;
const password = process.env.KOKSHOPING_ADMIN_PASSWORD;

test.skip(!email || !password, 'يتطلب الاختبار حساب مدير في قاعدة بيانات متصفح معزولة.');

test('courier setup remains logistical in both Liquid Gold modes and mobile widths', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });

        for (const mode of ['light', 'dark']) {
            await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
            const response = await page.goto('/admin/couriers');

            expect(response?.ok()).toBeTruthy();
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
            await expect(page.getByText('لا يُنشأ له حساب خزينة أو عهدة جديدة.')).toBeVisible();
            await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
        }
    }
});
