import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';
const themeKey = 'kokshopping-theme';

async function expectTheme(page, mode, theme) {
    await expect(page.locator('html')).toHaveAttribute('data-theme-mode', mode);
    await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
    await expect(page.locator('html')).toHaveCSS('color-scheme', theme);
    expect(await page.evaluate(key => localStorage.getItem(key), themeKey)).toBe(mode);
}

test('Admin theme remains deterministic through navigation, tabs, Livewire, and system changes', async ({ page, context }) => {
    test.setTimeout(120_000);

    await page.goto('/login');
    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });

    for (const route of ['/admin/dashboard', '/admin/products', '/admin/orders', '/admin/inventory', '/admin/reports']) {
        await page.goto(route);
        await expectTheme(page, 'light', 'light');
    }

    await page.reload();
    await expectTheme(page, 'light', 'light');
    await page.goBack();
    await expectTheme(page, 'light', 'light');
    await page.goForward();
    await expectTheme(page, 'light', 'light');

    const secondTab = await context.newPage();
    await secondTab.goto('/admin/dashboard');
    await expect(secondTab).toHaveURL(/\/admin\/dashboard$/);
    await expectTheme(secondTab, 'light', 'light');
    await page.bringToFront();
    await expectTheme(page, 'light', 'light');
    await page.goto('/admin/dashboard');
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    await page.locator('button[aria-label="تفضيلات المظهر"]').click();
    await page.getByRole('menuitemradio', { name: 'داكن' }).click();
    await expectTheme(page, 'dark', 'dark');
    await expectTheme(secondTab, 'dark', 'dark');

    for (const route of ['/admin/dashboard', '/admin/customers', '/admin/sales', '/admin/purchases', '/admin/settings']) {
        await page.goto(route);
        await expectTheme(page, 'dark', 'dark');
    }

    await page.reload();
    await page.locator('#global-search').fill('قميص');
    await expect(page.locator('.admin-search-results')).toBeVisible();
    await expectTheme(page, 'dark', 'dark');
    await secondTab.bringToFront();
    await expectTheme(secondTab, 'dark', 'dark');

    await page.bringToFront();
    await page.evaluate(() => window.KokTheme.setMode('system', { transition: false }));
    await page.emulateMedia({ colorScheme: 'dark' });
    await expectTheme(page, 'system', 'dark');
    await page.emulateMedia({ colorScheme: 'light' });
    await expectTheme(page, 'system', 'light');

    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await page.emulateMedia({ colorScheme: 'light' });
    await expectTheme(page, 'dark', 'dark');

    await secondTab.close();
});
