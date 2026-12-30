import { expect, test } from '@playwright/test';

test('master preview protects the dashboard and renders isolated Arabic states', async ({ page, context }) => {
    test.setTimeout(90_000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/dashboard');
    await expect(page).toHaveURL(/\/login$/);
    await page.locator('input[name="email"]').fill(process.env.KOKILO_MASTER_EMAIL);
    await page.locator('input[name="password"]').fill(process.env.KOKILO_MASTER_PASSWORD);
    await page.getByRole('button', { name: 'تسجيل الدخول' }).click();
    await expect(page).toHaveURL(/\/dashboard$/, { timeout: 20_000 });
    await expect(page.getByRole('heading', { name: 'الإدارة المركزية' })).toBeVisible();
    await expect(page.getByRole('status')).toContainText('لم تكتمل مزامنة الفروع');
    expect((await context.cookies()).some(cookie => cookie.name === 'kokilo_master_session')).toBe(true);
    for (const [mode, width] of [['light', 1440], ['dark', 1440], ['light', 390], ['dark', 390], ['light', 320]]) {
        await page.emulateMedia({ colorScheme: mode });
        await page.setViewportSize({ width, height: 900 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        await page.screenshot({ path: `storage/app/browser-proof/master/${mode}-${width}.png`, fullPage: true });
    }
    expect((await page.request.get('/admin/dashboard')).status()).toBe(404);
    expect((await page.request.get('/checkout')).status()).toBe(404);
    await page.getByRole('button', { name: 'تسجيل الخروج' }).click();
    await expect(page).toHaveURL(/\/login$/);
    expect(errors).toEqual([]);
});
