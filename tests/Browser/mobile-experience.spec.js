import fs from 'node:fs';
import path from 'node:path';
import { expect, test } from '@playwright/test';

const proofDirectory = path.resolve('storage/app/playwright');

async function expectNoHorizontalScroll(page, width) {
    await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width + 1);
}

async function expectTapTarget(page, locator) {
    const box = await locator.boundingBox();
    expect(box).not.toBeNull();
    expect(box.width).toBeGreaterThanOrEqual(44);
    expect(box.height).toBeGreaterThanOrEqual(44);
}

test('mobile storefront stays usable and admin sidebar is checked when local credentials allow', async ({ page }) => {
    test.setTimeout(120_000);
    fs.mkdirSync(proofDirectory, { recursive: true });
    const pageErrors = [];
    page.on('pageerror', error => pageErrors.push(error.message));

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    await expect(page.locator('.store-intro')).toBeHidden();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expectNoHorizontalScroll(page, 390);
    const firstProductImage = page.locator('.store-product-card img').first();
    if (await firstProductImage.count()) {
        await firstProductImage.scrollIntoViewIfNeeded();
        await expect.poll(() => firstProductImage.evaluate(image => image.complete && image.naturalWidth > 0)).toBe(true);
        await page.evaluate(() => window.scrollTo(0, 0));
    }
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-home-390.png'), fullPage: true });
    const categoryUrl = await page.locator('.store-category-chips a').first().getAttribute('href');
    const productUrl = await page.locator('.store-product-card a[href*="/products/"]').first().getAttribute('href');
    await page.setViewportSize({ width: 1440, height: 1000 });
    await expectNoHorizontalScroll(page, 1440);
    await page.screenshot({ path: path.join(proofDirectory, 'desktop-home-1440.png'), fullPage: true });
    if (productUrl) {
        await page.goto(productUrl);
        await expect(page.locator('.store-product-page')).toBeVisible();
        await expectNoHorizontalScroll(page, 1440);
        await page.screenshot({ path: path.join(proofDirectory, 'desktop-product-1440.png'), fullPage: true });
    }
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');

    const menuTrigger = page.locator('.store-header-main [aria-controls="store-mobile-menu"]');
    await expectTapTarget(page, menuTrigger);
    await expect(page.locator('#store-mobile-menu')).toBeHidden();
    await menuTrigger.click();
    const drawer = page.locator('#store-mobile-menu');
    await expect(drawer).toBeVisible();
    await expect(drawer.locator('.store-drawer-panel')).toBeVisible();
    await expect(drawer.locator('.store-drawer-footer .store-theme-control button')).toHaveCount(3);
    await page.waitForTimeout(300);
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-drawer-open-390.png') });
    await drawer.locator('.store-drawer-footer .store-theme-control').getByRole('button', { name: 'سحر الليل' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'midnight');
    await drawer.locator('.store-drawer-footer .store-theme-control').getByRole('button', { name: 'ضوء القمر' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'moonlight');
    await page.keyboard.press('Escape');
    await expect(drawer).toBeHidden();
    await expect(menuTrigger).toBeFocused();

    const searchTrigger = page.locator('.store-mobile-search-trigger');
    await expectTapTarget(page, searchTrigger);
    await searchTrigger.click();
    await expect(page.locator('#store-search-overlay')).toBeVisible();
    await expect(page.locator('#store-mobile-search-input')).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(searchTrigger).toBeFocused();

    test.skip(!categoryUrl, 'No public category exists in the local catalog.');
    await page.goto(categoryUrl);
    await expectNoHorizontalScroll(page, 390);
    await expect(page.locator('.store-catalog-toolbar')).toBeVisible();
    const filterTrigger = page.locator('.store-catalog-toolbar button[aria-controls="store-filter-sheet"]');
    await expectTapTarget(page, filterTrigger);
    await filterTrigger.click();
    const filterSheet = page.locator('#store-filter-sheet');
    await expect(filterSheet).toBeVisible();
    await expect(filterSheet.locator('.store-filter-sheet-panel')).toBeVisible();
    await page.waitForTimeout(300);
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-listing-filter-sheet-390.png') });
    await page.keyboard.press('Escape');
    await expect(filterSheet).toBeHidden();
    await expect(filterTrigger).toBeFocused();

    test.skip(!productUrl, 'No published product exists in the local catalog.');
    await page.goto(productUrl);
    await expect(page.locator('.store-product-page')).toBeVisible();
    await expectNoHorizontalScroll(page, 390);
    await expect(page.locator('.store-gallery-main')).toBeVisible();
    await expect(page.locator('.store-product-price-row')).toBeVisible();
    await expectTapTarget(page, page.locator('.store-purchase-area .store-btn'));
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-product-390.png'), fullPage: true });

    const purchaseArea = page.locator('.store-purchase-area');
    const purchaseTop = await purchaseArea.evaluate(element => element.getBoundingClientRect().top + window.scrollY);
    await page.evaluate(top => window.scrollTo(0, top + 120), purchaseTop);
    const stickyPurchase = page.locator('.store-sticky-purchase');
    await expect(stickyPurchase).toBeVisible();
    await expectTapTarget(page, stickyPurchase.locator('button'));
    await expectNoHorizontalScroll(page, 390);

    const purchaseButton = page.locator('.store-purchase-area .store-btn');
    if (await purchaseButton.isEnabled()) {
        await page.evaluate(() => window.scrollTo(0, 0));
        await purchaseButton.click();
        await expect(page.locator('.store-cart-trigger').first()).toContainText('1');
        await page.goto('/cart');
        await expect(page.locator('.store-cart-item')).toBeVisible();
        await expect(page.locator('.store-cart-bottom-bar')).toBeVisible();
        await page.screenshot({ path: path.join(proofDirectory, 'mobile-cart-390.png'), fullPage: true });
        await expectNoHorizontalScroll(page, 390);

        const cartBar = page.locator('.store-cart-bottom-bar');
        const navBounds = await page.locator('.store-bottom-nav').boundingBox();
        const cartBounds = await cartBar.boundingBox();
        expect(cartBounds.y + cartBounds.height).toBeLessThanOrEqual(navBounds.y + 1);
        await cartBar.getByRole('link').click();
        await expect(page).toHaveURL(/\/checkout$/);
        await expect(page.locator('.store-bottom-nav')).toHaveCount(0);
        await expect(page.locator('.store-checkout-mobile-bar')).toBeVisible();
        await expectTapTarget(page, page.locator('.store-checkout-mobile-bar button'));
        await page.screenshot({ path: path.join(proofDirectory, 'mobile-checkout-390.png'), fullPage: true });
    } else {
        await page.goto('/cart');
        await expect(page.locator('.store-cart-page h1')).toBeVisible();
        await expect(page.locator('.store-cart-item')).toHaveCount(0);
        await page.screenshot({ path: path.join(proofDirectory, 'mobile-cart-390.png'), fullPage: true });
        await page.goto('/checkout');
        await expect(page).toHaveURL(/\/cart$/);
    }

    for (const width of [360, 390, 430, 768]) {
        await page.setViewportSize({ width, height: 844 });
        for (const url of ['/', categoryUrl, productUrl, '/cart', '/checkout']) {
            await page.goto(url);
            await expectNoHorizontalScroll(page, width);
            if (width < 768 && page.url().endsWith('/checkout')) {
                await expect(page.locator('.store-bottom-nav')).toHaveCount(0);
                await expect(page.locator('.store-checkout-mobile-bar')).toBeVisible();
            } else if (width < 768) {
                await expect(page.locator('.store-bottom-nav')).toBeVisible();
            } else {
                await expect(page.locator('.store-bottom-nav')).toBeHidden();
            }
        }
    }

    const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
    const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await page.waitForTimeout(500);
    if (!page.url().match(/\/admin\/dashboard$/)) {
        await page.screenshot({ path: path.join(proofDirectory, 'mobile-admin-login-390.png'), fullPage: true });
        expect(pageErrors).toEqual([]);
        return;
    }
    const adminMenuTrigger = page.locator('button[aria-controls="admin-sidebar"]');
    await expectTapTarget(page, adminMenuTrigger);
    await adminMenuTrigger.click();
    const adminSidebar = page.locator('#admin-sidebar');
    await expect(adminSidebar).toHaveClass(/is-open/);
    await expect(adminSidebar).toBeVisible();
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-admin-sidebar-open-390.png') });
    await page.keyboard.press('Escape');
    await expect(adminSidebar).not.toBeInViewport();
    await expect(adminMenuTrigger).toBeFocused();

    expect(pageErrors).toEqual([]);
});
