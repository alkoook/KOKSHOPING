import { expect, test } from '@playwright/test';

test('mobile header keeps four controls in one row and search opens with autofocus and clear', async ({ page }) => {
    test.setTimeout(120_000);
    await page.addInitScript(() => { try { sessionStorage.setItem('kokilo-intro-seen', '1'); } catch {} });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');

    const headerMain = page.locator('.store-header-main');
    const menu = headerMain.locator('button[aria-controls="store-mobile-menu"]');
    const brand = headerMain.locator('.store-brand');
    const search = headerMain.locator('.store-header-search');
    const cart = headerMain.locator('.store-cart-trigger');

    await expect(menu).toBeVisible();
    await expect(brand).toBeVisible();
    await expect(search).toBeVisible();
    await expect(cart).toBeVisible();

    // All four must share a single row (same vertical band).
    const boxes = await Promise.all([menu, search, cart].map(loc => loc.boundingBox()));
    const top = boxes[0].y;
    for (const box of boxes) {
        expect(Math.abs(box.y - top)).toBeLessThanOrEqual(2);
        expect(box.height).toBeGreaterThanOrEqual(40);
        expect(box.width).toBeGreaterThanOrEqual(40);
    }

    // No separate search row should exist.
    await expect(page.locator('.store-mobile-search-trigger')).toHaveCount(0);

    // Search opens with autofocus, a clear control, and a close control.
    await search.click();
    const overlay = page.locator('#store-search-overlay');
    await expect(overlay).toBeVisible();
    const input = page.locator('#store-mobile-search-input');
    await expect(input).toBeFocused();
    await input.fill('قميص');
    await expect(page.locator('.store-search-overlay-clear')).toBeVisible();
    await page.locator('.store-search-overlay-clear').click();
    await expect(input).toHaveValue('');
    await expect(input).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(overlay).toBeHidden();

    await page.screenshot({ path: 'storage/app/playwright/header-mobile-390.png' });
});

test('desktop header stays compact and aligned', async ({ page }) => {
    test.setTimeout(120_000);
    await page.addInitScript(() => { try { sessionStorage.setItem('kokilo-intro-seen', '1'); } catch {} });
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const headerMain = page.locator('.store-header-main');
    const box = await headerMain.boundingBox();
    expect(box.height).toBeLessThanOrEqual(72);
    await expect(headerMain.locator('.store-search-wrap')).toBeVisible();
    await expect(headerMain.locator('.store-primary-nav')).toBeVisible();
    await page.screenshot({ path: 'storage/app/playwright/header-desktop-1440.png' });
});
