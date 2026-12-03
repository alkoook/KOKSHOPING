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

test('storefront dark mode uses the Kok Aurora v2 palette across commerce pages', async ({ page }) => {
    test.setTimeout(90_000);
    const consoleErrors = [];
    page.on('console', message => {
        if (message.type() === 'error') consoleErrors.push(message.text());
    });
    await page.addInitScript(() => {
        if (! localStorage.getItem('kokshopping-theme')) localStorage.setItem('kokshopping-theme', 'dark');
    });
    await page.setViewportSize({ width: 1440, height: 1000 });

    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(12, 10, 36)');
    await expect(page.locator('.store-btn-primary').first()).toHaveCSS('color', 'rgb(12, 10, 36)');
    if (await page.locator('.store-product-badge').count() > 0) {
        await expect(page.locator('.store-hero-product')).toBeVisible();
    }
    await page.getByRole('button', { name: 'فاتح' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(255, 248, 240)');
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');
    await page.getByRole('button', { name: 'حسب الجهاز' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme-mode', 'system');
    await page.getByRole('button', { name: 'داكن' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.evaluate(async () => {
        for (let offset = 0; offset < document.documentElement.scrollHeight; offset += window.innerHeight * 0.8) {
            window.scrollTo({ top: offset, behavior: 'instant' });
            await new Promise(resolve => setTimeout(resolve, 80));
        }
        window.scrollTo({ top: 0, behavior: 'instant' });
    });
    await page.waitForTimeout(900);
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-home-1440.png` });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    await page.evaluate(async () => {
        for (let offset = 0; offset < document.documentElement.scrollHeight; offset += window.innerHeight * 0.8) {
            window.scrollTo({ top: offset, behavior: 'instant' });
            await new Promise(resolve => setTimeout(resolve, 80));
        }
        window.scrollTo({ top: 0, behavior: 'instant' });
    });
    await page.waitForTimeout(650);
    const homeMobileWidth = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(homeMobileWidth.scroll).toBeLessThanOrEqual(homeMobileWidth.client + 1);
    await expect(page.locator('.store-hero-copy h1')).toBeVisible();
    await expect(page.locator('.store-hero-visual')).toBeHidden();
    await expect(page.locator('.store-theme-option .store-icon').first()).toHaveCSS('opacity', '1');
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-home-mobile-390.png` });

    const productHref = await page.locator('a[href*="/products/"]').first().getAttribute('href');
    expect(productHref).toBeTruthy();
    await page.goto(productHref);
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(12, 10, 36)');
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-product-1440.png`, fullPage: true });

    for (const [route, name] of [['/cart', 'cart'], ['/checkout', 'checkout']]) {
        await page.goto(route);
        await expect(page.locator('html')).toHaveAttribute('data-theme-mode', 'dark');
        const width = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
        expect(width.scroll).toBeLessThanOrEqual(width.client + 1);
        await page.screenshot({ path: `${proofDirectory}/storefront-dark-${name}-1440.png`, fullPage: true });
    }

    await page.goto(productHref);
    const mobileWidth = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(mobileWidth.scroll).toBeLessThanOrEqual(mobileWidth.client + 1);
    await page.screenshot({ path: `${proofDirectory}/storefront-dark-product-mobile-390.png` });

    for (const route of ['/cart', '/checkout']) {
        await page.goto(route);
        const width = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
        expect(width.scroll).toBeLessThanOrEqual(width.client + 1);
    }

    expect(consoleErrors).toEqual([]);
});
