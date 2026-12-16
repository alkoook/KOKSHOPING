import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';

test('administrator can use the RTL interface across desktop and mobile', async ({ page, browser }) => {
    test.setTimeout(120_000);

    const consoleErrors = [];
    const pageErrors = [];

    page.on('console', message => {
        if (message.type() === 'error') {
            consoleErrors.push(message.text());
        }
    });
    page.on('pageerror', error => pageErrors.push(error.message));

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();

    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');

    const routes = [
        '/admin/dashboard',
        '/admin/products',
        '/admin/products/create',
        '/admin/categories',
        '/admin/catalog/master-data',
        '/admin/inventory',
        '/admin/orders',
        '/admin/sales',
        '/admin/sales/create',
        '/admin/purchases',
        '/admin/purchases/create',
        '/admin/expenses',
        '/admin/customers',
        '/admin/suppliers',
        '/admin/reports',
        '/admin/audit-logs',
        '/admin/users',
        '/admin/settings',
    ];

    for (const route of routes) {
        const response = await page.goto(route);

        expect(response?.ok(), `${route} should return a successful response`).toBeTruthy();
        await expect(page.locator('main')).toBeVisible();
        await expect(page.locator('body')).not.toContainText('Server Error');
    }

    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/admin/dashboard');
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    await expect(page.locator('html')).toHaveCSS('scrollbar-width', 'none');
    await expect(page.locator('body')).toHaveCSS('scrollbar-width', 'none');

    const sidebarNavigation = page.locator('aside nav');
    await expect(sidebarNavigation).toHaveCSS('overflow-y', 'auto');
    await expect(sidebarNavigation).toHaveCSS('scrollbar-width', 'none');

    const scrollableContainersWithVisibleScrollbars = await page.locator('body *').evaluateAll(elements => elements
        .filter(element => {
            const style = getComputedStyle(element);
            const scrollsVertically = ['auto', 'scroll'].includes(style.overflowY) && element.scrollHeight > element.clientHeight;
            const scrollsHorizontally = ['auto', 'scroll'].includes(style.overflowX) && element.scrollWidth > element.clientWidth;

            return (scrollsVertically || scrollsHorizontally) && style.scrollbarWidth !== 'none';
        })
        .map(element => `${element.tagName.toLowerCase()}.${element.className}`));

    expect(scrollableContainersWithVisibleScrollbars).toEqual([]);

    await page.setViewportSize({ width: 1440, height: 600 });
    await sidebarNavigation.evaluate(element => { element.scrollTop = 0; });
    await sidebarNavigation.hover();
    await page.mouse.wheel(0, 500);
    await expect.poll(() => sidebarNavigation.evaluate(element => element.scrollTop)).toBeGreaterThan(0);
    await page.setViewportSize({ width: 1440, height: 1000 });

    await page.evaluate(() => window.scrollTo(0, 0));
    await page.locator('main').click({ position: { x: 10, y: 10 } });
    await page.keyboard.press('PageDown');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await page.keyboard.press('Control+Home');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
    await sidebarNavigation.evaluate(element => { element.scrollTop = 0; });

    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/dashboard-light-expanded-1440.png', fullPage: true });
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-dashboard-scrollbar-hidden.png' });

    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await page.goto('/admin/dashboard');
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/dashboard-dark-expanded-1440.png', fullPage: true });

    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await page.locator('.admin-collapse-control').click();
    await expect(page.locator('.admin-shell')).toHaveClass(/is-collapsed/);
    await expect.poll(() => page.locator('.admin-sidebar').evaluate(element => element.clientWidth)).toBeLessThan(100);
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/dashboard-light-collapsed-1440.png', fullPage: true });
    await page.locator('.admin-collapse-control').click();
    await expect.poll(() => page.locator('.admin-sidebar').evaluate(element => element.clientWidth)).toBeGreaterThan(200);

    await page.locator('#global-search').fill('قميص');
    await expect(page.locator('.admin-search-results')).toBeVisible();
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/search-open-1440.png' });
    await page.locator('#global-search').fill('');
    await expect(page.locator('.admin-search-results')).toHaveCount(0);

    await expect(page.locator('.admin-theme-switch')).toBeVisible();
    await page.getByRole('button', { name: 'المظهر الداكن' }).click();
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.getByRole('button', { name: 'المظهر الفاتح' }).click();

    await page.locator('button[aria-label="قائمة الحساب"]').click();
    await expect(page.locator('.admin-account-popover')).toBeVisible();
    await expect.poll(() => page.locator('.admin-account-popover').evaluate(element => getComputedStyle(element).opacity)).toBe('1');
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/account-menu-open-1440.png' });
    await page.keyboard.press('Escape');

    await page.goto('/admin/inventory');
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/inventory-data-page-1440.png', fullPage: true });
    await page.goto('/admin/sales/create');
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/sales-form-1440.png', fullPage: true });

    for (const width of [1280, 1024, 768]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/admin/dashboard');
        const dimensions = await page.evaluate(() => ({ viewport: window.innerWidth, document: document.documentElement.scrollWidth }));
        expect(dimensions.document).toBeLessThanOrEqual(dimensions.viewport + 1);
        await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
        await expect(page.locator('html')).toHaveClass(/dark/);
        await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
        await expect(page.locator('html')).not.toHaveClass(/dark/);
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/inventory');
    await page.locator('button[aria-label="فتح القائمة"]').click();
    await expect(page.locator('aside')).toBeVisible();
    await expect.poll(() => page.locator('aside').evaluate(element => Math.round(element.getBoundingClientRect().right))).toBe(390);
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/mobile-drawer-390.png' });
    await page.keyboard.press('Tab');
    expect(await page.locator('aside').evaluate(element => element.contains(document.activeElement))).toBeTruthy();
    await page.keyboard.press('Escape');
    await expect(page.locator('aside')).not.toBeInViewport();
    await expect(page.locator('button[aria-label="فتح القائمة"]')).toBeFocused();

    const pageWidth = await page.evaluate(() => ({
        client: document.documentElement.clientWidth,
        scroll: document.documentElement.scrollWidth,
    }));

    expect(pageWidth.scroll).toBeLessThanOrEqual(pageWidth.client + 1);

    for (const route of ['/admin/orders', '/admin/products/create']) {
        await page.goto(route);
        const width = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
        expect(width.scroll, `${route} should not overflow at 390px`).toBeLessThanOrEqual(width.client + 1);
        await page.locator('button[aria-label="فتح القائمة"]').click();
        await expect(page.locator('#admin-sidebar')).toHaveClass(/is-open/);
        await page.locator('.admin-sidebar-backdrop').click({ position: { x: 10, y: 200 } });
        await expect(page.locator('#admin-sidebar')).not.toHaveClass(/is-open/);
    }

    await page.setViewportSize({ width: 320, height: 844 });
    await page.goto('/admin/dashboard');
    const narrowPageWidth = await page.evaluate(() => ({ client: document.documentElement.clientWidth, scroll: document.documentElement.scrollWidth }));
    expect(narrowPageWidth.scroll).toBeLessThanOrEqual(narrowPageWidth.client + 1);
    await page.screenshot({ path: 'storage/app/browser-proof/final/admin-shell/dashboard-mobile-320.png', fullPage: true });

    const touchContext = await browser.newContext({
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000',
        hasTouch: true,
        isMobile: true,
        locale: 'ar-SY',
        viewport: { width: 390, height: 844 },
    });
    const touchPage = await touchContext.newPage();
    await touchPage.goto('/login');
    await touchPage.locator('input[type="email"]').fill(adminEmail);
    await touchPage.locator('input[type="password"]').fill(adminPassword);
    await touchPage.locator('button[type="submit"]').click();
    await expect(touchPage).toHaveURL(/\/admin\/dashboard$/);
    await expect(touchPage.locator('html')).toHaveCSS('scrollbar-width', 'none');

    const touchClient = await touchContext.newCDPSession(touchPage);
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: 195, y: 700 }] });
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: 195, y: 350 }] });
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await expect.poll(() => touchPage.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await touchContext.close();

    expect(consoleErrors).toEqual([]);
    expect(pageErrors).toEqual([]);
});
