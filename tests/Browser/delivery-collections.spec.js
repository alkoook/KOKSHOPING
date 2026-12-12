import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL;
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD;

test('courier collections remain readable in both admin themes and mobile layout', async ({ page }) => {
    test.skip(!adminEmail || !adminPassword, 'An isolated browser fixture account is required.');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['light', 'dark']) {
            await page.goto('/admin/delivery#courier-collections');
            await page.evaluate(mode => window.KokTheme.setMode(mode, { transition: false }), theme);
            await expect(page.locator('#courier-collections')).toBeVisible();
            await expect(page.locator('#courier-collections')).toContainText('تحصيلات المندوبين');
            await expect(page.locator('#courier-collections')).toContainText('قبض العميل منفصل عن استلام المتجر');
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
            await expect(page.locator('html')).toHaveClass(theme === 'dark' ? /dark/ : /^(?!.*dark)/);
        }
    }
});
