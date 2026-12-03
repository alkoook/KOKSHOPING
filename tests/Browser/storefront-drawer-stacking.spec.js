import { expect, test } from '@playwright/test';

test('mobile storefront drawer is teleported above page content and locks scrolling', async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    const trigger = page.locator('.store-header-main button[aria-controls="store-mobile-menu"]');
    const drawer = page.locator('#store-mobile-menu');

    await expect(drawer).toBeHidden();
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(390);
    await trigger.click();

    const panel = drawer.locator('.store-drawer-panel');
    const backdrop = drawer.locator('.store-drawer-backdrop');
    await expect(drawer).toBeVisible();
    await expect(panel).toBeVisible();
    await expect(backdrop).toBeVisible();
    await page.screenshot({ path: 'storage/app/playwright/storefront-drawer-390.png', fullPage: true });

    const state = await page.evaluate(() => {
        const drawerElement = document.querySelector('#store-mobile-menu');
        const panelElement = drawerElement.querySelector('.store-drawer-panel');
        const backdropElement = drawerElement.querySelector('.store-drawer-backdrop');

        return {
            parentIsBody: drawerElement.parentElement === document.body,
            drawerPosition: getComputedStyle(drawerElement).position,
            drawerZIndex: Number.parseInt(getComputedStyle(drawerElement).zIndex, 10),
            panelBackground: getComputedStyle(panelElement).backgroundColor,
            backdropRect: backdropElement.getBoundingClientRect().toJSON(),
            bodyOverflow: getComputedStyle(document.body).overflow,
        };
    });

    expect(state.parentIsBody).toBe(true);
    expect(state.drawerPosition).toBe('fixed');
    expect(state.drawerZIndex).toBeGreaterThan(1000);
    expect(state.panelBackground).not.toContain('rgba');
    expect(state.backdropRect.width).toBe(390);
    expect(state.backdropRect.height).toBe(844);
    expect(state.bodyOverflow).toBe('hidden');

    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden();
    await expect(trigger).toBeFocused();
    await expect.poll(() => page.evaluate(() => getComputedStyle(document.body).overflow)).not.toBe('hidden');

    await trigger.click();
    await drawer.locator('.store-drawer-backdrop').click({ position: { x: 8, y: 8 } });
    await expect(drawer).toBeHidden();
    await expect(trigger).toBeFocused();

    await trigger.click();
    await drawer.locator('.store-drawer-head button').click();
    await expect(drawer).toBeHidden();
    await expect(trigger).toBeFocused();

    await trigger.click();
    await drawer.locator('a[href*="/offers"]').click();
    await expect(drawer).toBeHidden();
    await expect(trigger).toBeFocused();

    for (const width of [360, 390, 430, 620, 768, 1280]) {
        await page.setViewportSize({ width, height: 844 });
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    }

    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('.store-header-main button[aria-controls="store-mobile-menu"]').click();
    await expect(panel).toBeVisible();
    await expect(panel).toHaveCSS('background-color', 'rgb(23, 19, 58)');
    expect(pageErrors).toEqual([]);
});

test('storefront product layout remains ordered and inside the viewport from mobile through desktop', async ({ page }) => {
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    const productLink = page.locator('a[href*="/products/"]').first();
    const productUrl = await productLink.getAttribute('href').catch(() => null);

    test.skip(!productUrl, 'No published product is available in the local catalog.');

    for (const width of [360, 390, 430, 620, 768, 1280, 1440]) {
        await page.setViewportSize({ width, height: width === 1440 ? 1000 : 844 });
        await page.goto(productUrl);
        await expect(page.locator('.store-product-page')).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);

        const layout = await page.evaluate(() => {
            const rect = selector => {
                const element = document.querySelector(selector);
                const { top, right, bottom, left } = element.getBoundingClientRect();

                return { top, right, bottom, left, visible: getComputedStyle(element).display !== 'none' };
            };

            return {
                breadcrumb: rect('.store-breadcrumbs'),
                identity: rect('.store-product-identity-mobile'),
                gallery: rect('.store-gallery'),
                info: rect('.store-product-info'),
                purchase: rect('.store-purchase-area'),
            };
        });

        expect(layout.purchase.visible).toBe(true);
        if (width < 1024) {
            expect(layout.identity.bottom).toBeLessThanOrEqual(layout.gallery.top);
            expect(layout.gallery.bottom).toBeLessThanOrEqual(layout.info.top);
        } else {
            expect(layout.identity.visible).toBe(false);
            expect(layout.gallery.right).toBeLessThanOrEqual(layout.info.left);
        }

        if (width === 390) {
            await page.screenshot({ path: 'storage/app/playwright/storefront-product-390.png', fullPage: true });
        }
        if (width === 1440) {
            await page.screenshot({ path: 'storage/app/playwright/storefront-product-1440.png', fullPage: true });
        }
    }

    expect(pageErrors).toEqual([]);
});
