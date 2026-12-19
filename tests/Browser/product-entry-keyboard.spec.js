import { expect, test } from '@playwright/test';

const email = process.env.KOKSHOPING_ADMIN_EMAIL;
const password = process.env.KOKSHOPING_ADMIN_PASSWORD;

test.skip(!email || !password, 'يتطلب اختبار المتصفح حساب مدير تجريبي في قاعدة معزولة.');

test('invoice entry keeps keyboard focus and unsaved lines', async ({ page }) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const path of ['/admin/sales/create', '/admin/purchases/create']) {
        await page.goto(path);
        const search = page.getByPlaceholder('ابحث ثم استخدم الأسهم وEnter للإضافة');
        await expect(search).toBeFocused();
        await search.fill('QD-');
        const results = page.locator('[data-product-result]');
        await expect(results.first()).toBeVisible();
        await search.press('ArrowDown');
        await expect(results.nth(1)).toHaveAttribute('aria-selected', 'true');
        await search.press('Enter');
        await expect(search).toBeFocused();
        await expect(search).toHaveValue('');
        await expect(page.locator('main')).toContainText('QD-');
        await search.fill('QD-');
        await search.press('Escape');
        await expect(page.locator('#invoice-product-results')).toBeHidden();
    }
});
