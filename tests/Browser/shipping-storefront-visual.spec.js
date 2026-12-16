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
            const productImage = page.locator('.store-product-media > .store-product-image:not(.store-product-image-secondary)').first();
            if (await productImage.count() > 0) {
                await productImage.scrollIntoViewIfNeeded();
                await expect.poll(() => productImage.evaluate(image => image.naturalWidth)).toBeGreaterThan(0);
                const imageFrame = await productImage.evaluate(image => ({
                    sourceRatio: image.naturalWidth / image.naturalHeight,
                    frameRatio: image.clientWidth / image.clientHeight,
                }));
                expect(Math.abs(imageFrame.frameRatio - imageFrame.sourceRatio)).toBeLessThan(0.03);
            }
            await page.screenshot({ path: `storage/app/playwright/shipping-home-${theme}-${width}.png`, fullPage: true });
        }
    }
});

test('product gallery remains readable in all themes at mobile and desktop widths', async ({ page }) => {
    await page.goto('/');
    const productUrl = await page.locator('.store-product-card a[href*="/products/"]').first().getAttribute('href');
    test.skip(!productUrl, 'Requires a published product image in the isolated browser fixture database.');

    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto(productUrl);
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            const image = page.locator('.store-gallery-main .store-gallery-current').first();
            await expect(image).toBeVisible();
            await expect.poll(() => image.evaluate(element => element.naturalWidth)).toBeGreaterThan(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
            await page.screenshot({ path: `storage/app/playwright/shipping-product-${theme}-${width}.png`, fullPage: true });
        }
    }
});
