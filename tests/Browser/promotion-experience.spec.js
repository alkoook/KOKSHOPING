import { expect, test } from '@playwright/test';

const email = process.env.KOKSHOPING_ADMIN_EMAIL;
const password = process.env.KOKSHOPING_ADMIN_PASSWORD;

test('active campaign and offer pricing remain usable in all storefront themes and screen sizes', async ({ page }) => {
    test.setTimeout(120_000);

    for (const width of [360, 390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto('/');
            await page.evaluate(selected => window.KokStoreTheme.setMode(selected), theme);
            await expect(page.locator('.store-campaign-feature')).toContainText('عرض المعاينة البصرية');
            await expect(page.locator('.store-campaign-feature img')).toBeVisible();
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `storage/app/playwright/promotion-home-${theme}-${width}.png`, fullPage: true });
            }

            await page.goto('/offers');
            await expect(page.locator('.store-campaign-tile')).toContainText('عرض المعاينة البصرية');
            await expect(page.locator('.store-product-card')).not.toHaveCount(0);
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
        }
    }
});

test('promotion management stays responsive in both Liquid Gold modes', async ({ page }) => {
    test.setTimeout(120_000);
    test.skip(!email || !password, 'Isolated browser admin credentials are required.');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [360, 390, 768, 1024, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const mode of ['light', 'dark']) {
            await page.goto('/admin/promotions');
            await page.evaluate(selected => window.KokTheme.setMode(selected, { transition: false }), mode);
            await expect(page.locator('main')).toContainText('عرض المعاينة البصرية');
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
            await page.getByRole('button', { name: 'إنشاء عرض' }).click();
            await expect(page.getByText('عنوان العرض *')).toBeVisible();
            await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBeLessThanOrEqual(1);
            if ([390, 1440].includes(width)) {
                await page.screenshot({ path: `storage/app/playwright/promotion-admin-${mode}-${width}.png`, fullPage: true });
            }
        }
    }
});
