import fs from 'node:fs';
import { expect, test } from '@playwright/test';

const widths = [320, 360, 375, 390, 430, 768, 1440, 1920];
const themes = ['moonlight', 'midnight', 'eclipse'];
const routes = ['/', '/products/quick-demo-lamp', '/search?q=Quick', '/categories/fashion', '/cart', '/checkout'];

test('mobile commerce routes keep one compact header and coherent navigation in every theme', async ({ page }) => {
    test.setTimeout(300_000);
    fs.mkdirSync('storage/app/playwright/critical-mobile', { recursive: true });
    await page.addInitScript(() => { sessionStorage.setItem('kokilo-intro-seen', '1'); });

    for (const width of widths) {
        await page.setViewportSize({ width, height: 844 });
        for (const theme of themes) {
            for (const route of routes) {
                await page.goto(route);
                await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
                await expect(page.locator('html')).toHaveAttribute('data-store-theme', theme);
                const overflow = await page.evaluate(() => ({
                    excess: document.documentElement.scrollWidth - document.documentElement.clientWidth,
                    elements: [...document.querySelectorAll('body *')].filter(element => element.getBoundingClientRect().right > innerWidth + 1).slice(0, 5).map(element => `${element.tagName}.${element.className}=${Math.round(element.getBoundingClientRect().right)}`),
                }));
                expect(overflow.excess, `${theme} ${width} ${route}: ${overflow.elements.join(', ')}`).toBeLessThanOrEqual(1);
                await expect(page.locator('.store-header-main .store-brand-wordmark')).toHaveCount(1);
                await expect(page.locator('.store-intro')).toBeHidden();
                if (width < 768 && route !== '/checkout') {
                    await expect(page.locator('.store-bottom-nav > *')).toHaveCount(4);
                    await expect(page.locator('.store-header-main .store-header-search')).toBeVisible();
                    await expect(page.locator('.store-header-main .store-cart-trigger')).toBeVisible();
                }
                if (width === 390 || (width >= 1440 && ['/', '/products/quick-demo-lamp'].includes(route))) {
                    const name = route.replaceAll(/[/?=]/g, '-') || 'home';
                    await page.screenshot({ path: `storage/app/playwright/critical-mobile/${theme}-${width}-${name}.png` });
                }
            }
            if (width === 390) {
                await page.goto('/');
                await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
                await page.locator('[aria-controls="store-mobile-menu"]').first().click();
                await expect(page.locator('#store-mobile-menu')).toBeVisible();
                await page.screenshot({ path: `storage/app/playwright/critical-mobile/${theme}-390-drawer.png` });
                await page.locator('.store-drawer-search-trigger').click();
                await expect(page.locator('#store-mobile-search-input')).toBeFocused();
                await page.screenshot({ path: `storage/app/playwright/critical-mobile/${theme}-390-search-panel.png` });
            }
        }
    }
});
