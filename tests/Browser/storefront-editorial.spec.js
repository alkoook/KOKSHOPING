import path from 'node:path';
import { expect, test } from '@playwright/test';

const fixtureImage = path.resolve('tests/Fixtures/Images/editorial-sneakers.png');

async function applyVisualFixture(page) {
    await page.route('**/__visual_fixture__/editorial-sneakers.png', route => route.fulfill({ path: fixtureImage, contentType: 'image/png' }));
    await page.evaluate(() => {
        const fixtureUrl = '/__visual_fixture__/editorial-sneakers.png';

        for (const media of document.querySelectorAll('.store-hero-media, .store-product-media, .store-gallery-main, .store-cart-media')) {
            const image = media.querySelector('img') ?? document.createElement('img');
            image.src = fixtureUrl;
            image.alt = 'صورة منتج اختبارية للمعاينة البصرية';
            image.className = media.classList.contains('store-product-media') ? 'store-product-image' : media.classList.contains('store-gallery-main') ? 'store-gallery-current' : '';
            image.style.display = 'block';
            image.style.width = '100%';
            image.style.height = '100%';
            image.style.objectFit = 'cover';
            media.querySelectorAll('img').forEach(existing => { if (existing !== image) existing.remove(); });
            media.querySelector('.store-image-fallback, .store-product-placeholder')?.remove();
            if (! image.isConnected) media.prepend(image);
        }
    });
}

async function expectNoOverflow(page) {
    const sizes = await page.evaluate(() => ({ viewport: document.documentElement.clientWidth, document: document.documentElement.scrollWidth }));
    expect(sizes.document).toBeLessThanOrEqual(sizes.viewport + 1);
}

test('storefront routes retain RTL and fit three themes and viewport sizes with isolated product imagery', async ({ page }) => {
    test.setTimeout(180_000);

    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: width < 600 ? 844 : 900 });
        await page.goto('/');
        await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');

        const productUrl = await page.locator('.store-product-card a[href*="/products/"]').first().getAttribute('href');
        expect(productUrl, 'Published product fixture is needed for visual QA').toBeTruthy();
        await page.goto(productUrl);
        const categoryUrl = await page.locator('.store-product-page .store-breadcrumbs a[href*="/categories/"]').first().getAttribute('href');
        expect(categoryUrl, 'Published category fixture is needed for visual QA').toBeTruthy();

        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto('/');
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            await applyVisualFixture(page);
            await expect(page.locator('.store-hero-media img')).toBeVisible();
            await expectNoOverflow(page);
            await page.screenshot({ path: `storage/app/playwright/editorial-home-${theme}-${width}.png` });

            for (const route of [categoryUrl, '/search?q=%D8%B7%D9%82', '/offers', productUrl, '/cart', '/track']) {
                await page.goto(route);
                if (route === categoryUrl) {
                    await expect(page.locator('.store-category-nav .store-category-link[aria-current]')).toHaveCount(1);
                }
                await applyVisualFixture(page);
                await expectNoOverflow(page);
                await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
                const pageName = new URL(route, page.url()).pathname.split('/').filter(Boolean)[0] ?? 'home';
                await page.screenshot({ path: `storage/app/playwright/editorial-${pageName}-${theme}-${width}.png` });
            }

            await page.goto(productUrl);
            const addToCart = page.locator('.store-purchase-area button[wire\\:click="addToCart"]');
            if (await addToCart.isEnabled()) {
                await addToCart.click();
                await page.goto('/cart');
                await applyVisualFixture(page);
                await expect(page.locator('.store-cart-item')).toBeVisible();
                await page.screenshot({ path: `storage/app/playwright/editorial-cart-populated-${theme}-${width}.png` });
                await page.goto('/checkout');
                await applyVisualFixture(page);
                await expect(page.locator('.store-checkout-page')).toBeVisible();
                await expectNoOverflow(page);
                await page.screenshot({ path: `storage/app/playwright/editorial-checkout-${theme}-${width}.png` });
            }
        }

        if (width < 600) {
            await page.goto('/');
            await page.locator('[aria-controls="store-mobile-menu"]').first().click();
            await expect(page.locator('#store-mobile-menu')).toBeVisible();
            await expectNoOverflow(page);
            await page.keyboard.press('Escape');
            await expect(page.locator('#store-mobile-menu')).toBeHidden();
        }
    }
});
