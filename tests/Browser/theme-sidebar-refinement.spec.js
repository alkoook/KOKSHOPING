import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? '123456';
const proofDirectory = 'storage/app/browser-proof/theme-sidebar-refinement';

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
}

test('sidebar groups, collapsed state, and RTL drawer remain usable and persistent', async ({ page }) => {
    test.setTimeout(90_000);
    const consoleErrors = [];
    page.on('console', message => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });

    await page.addInitScript(() => localStorage.setItem('kokshopping-theme', 'dark'));
    await login(page);
    await page.evaluate(() => {
        localStorage.removeItem('kok-sidebar');
        localStorage.removeItem('kok-admin-nav-groups');
    });
    await page.reload();
    await page.setViewportSize({ width: 1440, height: 1000 });

    const catalogGroup = page.locator('[data-nav-group="catalog"]');
    await catalogGroup.locator('.admin-nav-group-trigger').click();
    await expect(catalogGroup.locator('.admin-nav-group-trigger')).toHaveAttribute('aria-expanded', 'false');
    await page.reload();
    await expect(catalogGroup.locator('.admin-nav-group-trigger')).toHaveAttribute('aria-expanded', 'false');

    await page.goto('/admin/products');
    await expect(catalogGroup).toHaveClass(/is-active/);
    await expect(catalogGroup.locator('.admin-nav-group-trigger')).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('.admin-nav-link.is-active')).toHaveAttribute('aria-current', 'page');
    await page.screenshot({ path: `${proofDirectory}/admin-sidebar-dark-expanded-1440.png`, fullPage: true });

    await page.locator('.admin-collapse-control').click();
    await expect(page.locator('.admin-shell')).toHaveClass(/is-collapsed/);
    await page.reload();
    await expect(page.locator('.admin-shell')).toHaveClass(/is-collapsed/);
    await page.screenshot({ path: `${proofDirectory}/admin-sidebar-dark-collapsed-1440.png`, fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/products');
    await page.locator('button[aria-controls="admin-sidebar"]').click();
    await expect(page.locator('#admin-sidebar')).toHaveClass(/is-open/);
    await expect.poll(() => page.locator('#admin-sidebar').evaluate(element => Math.round(element.getBoundingClientRect().right))).toBe(390);
    await page.screenshot({ path: `${proofDirectory}/admin-sidebar-mobile-drawer-390.png` });
    await page.keyboard.press('Escape');
    await expect(page.locator('button[aria-controls="admin-sidebar"]')).toBeFocused();

    expect(consoleErrors).toEqual([]);
});

test('storefront dark mode uses the mineral palette across commerce pages', async ({ page }) => {
    test.setTimeout(90_000);
    const consoleErrors = [];
    page.on('console', message => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });
    await page.addInitScript(() => localStorage.setItem('kokshopping-theme', 'dark'));
    await page.setViewportSize({ width: 1440, height: 1000 });

    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(11, 16, 21)');
    await expect(page.locator('.store-btn-primary').first()).toHaveCSS('color', 'rgb(255, 255, 255)');
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-home-1440.png`, fullPage: true });

    const productHref = await page.locator('a[href*="/products/"]').first().getAttribute('href');
    expect(productHref).toBeTruthy();
    await page.goto(productHref);
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(11, 16, 21)');
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-product-1440.png`, fullPage: true });

    for (const [route, name] of [['/cart', 'cart'], ['/checkout', 'checkout']]) {
        await page.goto(route);
        await expect(page.locator('html')).toHaveAttribute('data-theme-mode', 'dark');
        const width = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
        expect(width.scroll).toBeLessThanOrEqual(width.client + 1);
        await page.screenshot({ path: `${proofDirectory}/storefront-dark-${name}-1440.png`, fullPage: true });
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(productHref);
    const mobileWidth = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(mobileWidth.scroll).toBeLessThanOrEqual(mobileWidth.client + 1);
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-product-mobile-390.png`, fullPage: true });

    expect(consoleErrors).toEqual([]);
});
