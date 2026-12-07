import { expect, test } from '@playwright/test';

test('homepage imagery and layout remain readable in all themes at mobile and desktop widths', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 900 });
        await page.goto('/');

        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            await expect(page.locator('html')).toHaveAttribute('data-store-theme', theme);
            await expect(page.locator('.store-home-hero')).toBeVisible();
            const dimensions = await page.evaluate(() => ({
                viewport: document.documentElement.clientWidth,
                page: document.documentElement.scrollWidth,
                image: document.querySelector('.store-hero-media img')?.getBoundingClientRect().toJSON() ?? null,
            }));
            expect(dimensions.page).toBeLessThanOrEqual(dimensions.viewport + 1);
            if (dimensions.image) {
                expect(dimensions.image.width).toBeGreaterThan(0);
                expect(dimensions.image.width).toBeLessThanOrEqual(dimensions.viewport);
            }
            await page.screenshot({ path: `storage/app/playwright/shipping-home-${theme}-${width}.png`, fullPage: true });
        }
    }
});
