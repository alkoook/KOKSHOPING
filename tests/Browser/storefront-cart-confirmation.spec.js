import { expect, test } from '@playwright/test';

test('real product imagery and add-to-cart choices work across three themes and two widths', async ({ page }) => {
    test.setTimeout(120_000);

    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: width === 390 ? 844 : 900 });

        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto('/');
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            await expect(page.locator('html')).toHaveAttribute('data-store-theme', theme);

            const heroImage = page.locator('.store-hero-media img').first();
            await expect(heroImage).toBeVisible();
            expect(await heroImage.evaluate(image => {
                const bounds = image.getBoundingClientRect();
                return image.complete && image.naturalWidth > 0 && Math.abs(bounds.width / bounds.height - image.naturalWidth / image.naturalHeight) < 0.02;
            })).toBe(true);

            const productImage = page.locator('.store-product-card .store-product-image:not(.store-product-image-secondary)').first();
            await expect(productImage).toBeVisible();
            expect(await productImage.evaluate(image => {
                const bounds = image.getBoundingClientRect();
                return image.complete && image.naturalWidth > 0 && Math.abs(bounds.width / bounds.height - image.naturalWidth / image.naturalHeight) < 0.02;
            })).toBe(true);

            expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
            await page.screenshot({ path: `storage/app/playwright/isolated-product-${theme}-${width}.png`, fullPage: true });

            await heroImage.locator('..').locator('..').click();
            await expect(page).toHaveURL(/\/products\//);
            await page.locator('button[wire\\:click="addToCart"]').first().click();
            const dialog = page.getByRole('dialog', { name: 'تمت إضافة المنتج إلى السلة' });
            await expect(dialog).toBeVisible();
            await expect(dialog.getByRole('link', { name: 'الذهاب إلى السلة' })).toBeVisible();
            await dialog.getByRole('button', { name: 'متابعة التسوق' }).click();
            await expect(dialog).toBeHidden();
        }
    }
});

test('quick add from product cards opens Arabic cart feedback in every theme', async ({ page }) => {
    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto('/');
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            const quickAdd = page.locator('.store-product-card button').filter({ hasText: 'أضف إلى السلة' }).first();
            await expect(quickAdd).toBeVisible();
            await quickAdd.click();
            const dialog = page.getByRole('dialog', { name: 'تمت إضافة المنتج إلى السلة' });
            await expect(dialog).toBeVisible();
            await dialog.getByRole('button', { name: 'متابعة التسوق' }).click();
            await expect(dialog).toBeHidden();
        }
    }
});
