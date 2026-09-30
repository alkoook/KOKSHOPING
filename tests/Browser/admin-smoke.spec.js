import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';

test('administrator can use the RTL interface across desktop and mobile', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();

    await expect(page).toHaveURL(/\/admin\/dashboard$/);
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

    await page.evaluate(() => localStorage.setItem('kok-theme', 'light'));
    await page.goto('/admin/dashboard');
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    await page.screenshot({ path: 'storage/app/browser-proof/dashboard-desktop-light.png', fullPage: true });

    await page.evaluate(() => localStorage.setItem('kok-theme', 'dark'));
    await page.goto('/admin/dashboard');
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.screenshot({ path: 'storage/app/browser-proof/dashboard-desktop-dark.png', fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/inventory');
    await page.locator('header button[aria-label]').first().click();
    await expect(page.locator('aside')).toBeVisible();
    await page.screenshot({ path: 'storage/app/browser-proof/inventory-mobile-menu.png', fullPage: true });

    const pageWidth = await page.evaluate(() => ({
        client: document.documentElement.clientWidth,
        scroll: document.documentElement.scrollWidth,
    }));

    expect(pageWidth.scroll).toBeLessThanOrEqual(pageWidth.client + 1);
});
