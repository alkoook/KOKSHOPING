import { expect, test } from '@playwright/test';

const proofDirectory = 'storage/app/browser-proof/branch-two-theme';

test('branch two applies its palette to login, admin and storefront at supported sizes', async ({ page }) => {
    test.setTimeout(180_000);
    const errors = [];
    page.on('pageerror', error => errors.push({ message: error.message, stack: error.stack, url: page.url() }));

    await page.goto('/login');
    await expect(page.locator('html')).toHaveAttribute('data-installation', 'branch2');
    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await expect(page.locator('.admin-login')).toHaveCSS('background-color', 'rgb(245, 246, 249)');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });

    for (const width of [320, 375, 390, 430, 768, 1440, 1920]) {
        await page.setViewportSize({ width, height: 900 });
        await expect(page.locator('.admin-shell')).toHaveCSS('background-color', 'rgb(245, 246, 249)');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        if (width === 390) await page.screenshot({ path: `${proofDirectory}/admin-mobile-light.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.screenshot({ path: `${proofDirectory}/admin-light.png`, fullPage: true });
    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await expect(page.locator('.admin-shell')).toHaveCSS('background-color', 'rgb(5, 6, 8)');
    await page.screenshot({ path: `${proofDirectory}/admin-dark.png`, fullPage: true });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    await page.evaluate(() => window.Livewire.navigate('/admin/products'));
    await expect(page).toHaveURL(/\/admin\/products$/);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');
    for (const route of ['/admin/products', '/admin/categories', '/admin/orders', '/admin/sales', '/admin/purchases', '/admin/inventory', '/admin/customers', '/admin/suppliers', '/admin/expenses', '/admin/accounting/configuration', '/admin/accounting/treasury', '/admin/reports', '/admin/settings']) {
        const response = await page.goto(route);
        expect(response.status(), route).toBeLessThan(400);
        await expect(page.locator('.admin-shell')).toHaveCSS('background-color', 'rgb(5, 6, 8)');
    }

    await page.evaluate(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('data-installation', 'branch2');
    await expect(page.locator('.store-intro')).toBeHidden();
    await page.evaluate(() => window.KokStoreTheme.setMode('moonlight'));
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(245, 246, 249)');
    await page.screenshot({ path: `${proofDirectory}/store-light.png`, fullPage: true });
    for (const width of [320, 375, 390, 430, 768, 1440, 1920]) {
        await page.setViewportSize({ width, height: 900 });
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        if (width === 390) await page.screenshot({ path: `${proofDirectory}/store-mobile-light.png`, fullPage: true });
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.evaluate(() => window.KokStoreTheme.setMode('midnight'));
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(5, 6, 8)');
    await page.screenshot({ path: `${proofDirectory}/store-dark.png`, fullPage: true });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'midnight');
    await page.evaluate(() => window.KokStoreTheme.setMode('eclipse'));
    await expect(page.locator('.store-home-hero')).toHaveCSS('background-color', 'rgb(5, 6, 8)');
    await page.goto('/products/quick-demo-lamp');
    await expect(page.getByRole('heading', { name: 'مصباح مكتب عملي' })).toBeVisible();
    const gallery = page.locator('.store-image-gallery.is-detail');
    await expect(gallery.locator('.store-gallery-artwork')).toHaveCount(2);
    await expect(gallery.locator('.store-gallery-artwork').first()).toHaveCSS('object-fit', 'contain');
    await gallery.getByRole('button', { name: 'الصورة التالية' }).click();
    await expect(gallery.locator('.store-gallery-position')).toHaveText('2 / 2');
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await expect(page.locator('.store-cart-count').first()).toHaveText('1');
    await page.goto('/bundles/1');
    await expect(page.getByRole('heading', { name: 'باقة اختبار محلية' })).toBeVisible();
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await expect(page.locator('.store-cart-count').first()).toHaveText('2');
    await page.goto('/cart');
    await expect(page.locator('input[type="number"]').first()).toBeVisible();
    await expect(page.locator('.store-cart-item')).toHaveCount(2);
    await page.getByRole('link', { name: /المتابعة لإتمام الطلب/ }).click();
    await expect(page).toHaveURL(/\/checkout$/);
    await expect(page.locator('.store-checkout-item')).toHaveCount(2);
    await page.getByLabel('اسم المستلم *').fill('عميل اختبار محلي');
    await page.getByLabel('رقم الموبايل *').fill('0944123456');
    await page.getByLabel('عنوان التوصيل التفصيلي *').fill('عنوان اختباري محلي');
    await page.getByLabel('طريقة الشحن *').selectOption({ index: 1 });
    await page.getByLabel('منطقة التوصيل *').selectOption({ index: 1 });
    const cod = page.getByRole('radio', { name: 'الدفع عند التسليم' });
    if (await cod.count()) {
        await cod.check();
    } else {
        await page.getByLabel('رقم العملية أو مرجع التحويل *').fill('LOCAL-BRANCH-TWO-TEST');
    }
    await page.getByRole('button', { name: 'تأكيد الطلب' }).first().click();
    await expect(page).toHaveURL(/\/orders\/[^/]+\/success$/);
    await page.goto('/');
    await page.locator('#desktop-store-search').fill('مصباح');
    await page.locator('#desktop-store-search').press('Enter');
    await expect(page).toHaveURL(/\/search\?q=/);
    await expect(page.getByText('مصباح مكتب عملي').first()).toBeVisible();
    for (const route of ['/offers', '/bundles', '/categories/home', '/track']) {
        const response = await page.goto(route);
        expect(response.status(), route).toBeLessThan(400);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    }
    const home = page.getByRole('link', { name: 'الرئيسية', exact: true }).first();
    await home.focus();
    await expect(home).toBeFocused();
    expect(await home.evaluate(element => getComputedStyle(element).outlineStyle)).not.toBe('none');
    expect(errors).toEqual([]);
});

test('branch one retains its existing admin and storefront palette', async ({ page }) => {
    test.skip(!process.env.KOKILO_BRANCH1_TEST_URL || !process.env.KOKILO_BRANCH1_TEST_PASSWORD, 'Requires a separate local Branch 1 test installation.');
    const root = process.env.KOKILO_BRANCH1_TEST_URL;

    await page.goto(`${root}/login`);
    await expect(page.locator('html')).not.toHaveAttribute('data-installation', 'branch2');
    await expect(page.locator('link[href*="branch2-navy-champagne-"]')).toHaveCount(0);
    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await page.locator('input[type="email"]').fill('branch1-admin@example.test');
    await page.locator('input[type="password"]').fill(process.env.KOKILO_BRANCH1_TEST_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });
    await expect(page.locator('.admin-shell')).toHaveCSS('background-color', 'rgb(246, 243, 235)');
    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await expect(page.locator('.admin-shell')).toHaveCSS('background-color', 'rgb(12, 12, 14)');
    await page.evaluate(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
    await page.goto(root);
    await page.evaluate(() => window.KokStoreTheme.setMode('midnight'));
    await expect(page.locator('.storefront-body')).toHaveCSS('background-color', 'rgb(19, 9, 38)');
});
