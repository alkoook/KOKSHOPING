import { expect, test } from '@playwright/test';

test('authenticated bulk order transition persists and reports Arabic success and failure', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD || !process.env.KOK_BROWSER_ORDER_NUMBER, 'تتطلب قاعدة MariaDB تجريبية مستقلة');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    await page.goto('/admin/orders');
    const row = page.locator('tr').filter({ hasText: process.env.KOK_BROWSER_ORDER_NUMBER });
    await expect(row).toBeVisible();
    await expect(row).toContainText('قيد المراجعة');
    await row.getByRole('checkbox').check();
    await page.getByLabel('المرحلة التالية').selectOption('confirmed');
    await page.getByRole('button', { name: 'تحديث حالة المحدد' }).click();
    await expect(page.getByRole('region', { name: 'إدارة الطلبات المحددة' }).getByRole('status')).toContainText('تم تنفيذ الإجراء لـ 1 من أصل 1 طلب');
    await expect(row).toContainText('مؤكد');

    await page.reload();
    const persistedRow = page.locator('tr').filter({ hasText: process.env.KOK_BROWSER_ORDER_NUMBER });
    await expect(persistedRow).toContainText('مؤكد');
    await persistedRow.getByRole('checkbox').check();
    await page.getByLabel('المرحلة التالية').selectOption('confirmed');
    await page.getByRole('button', { name: 'تحديث حالة المحدد' }).click();
    await expect(page.getByRole('region', { name: 'إدارة الطلبات المحددة' }).getByRole('status')).toContainText('تم تنفيذ الإجراء لـ 0 من أصل 1 طلب');
    await expect(page.getByRole('region', { name: 'إدارة الطلبات المحددة' }).getByRole('status')).toContainText(process.env.KOK_BROWSER_ORDER_NUMBER);
    await expect(persistedRow).toContainText('مؤكد');
});

test('product free-shipping selection survives saving and browser reload', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD || !process.env.KOK_BROWSER_PRODUCT_ID, 'تتطلب قاعدة MariaDB تجريبية مستقلة');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    await page.goto(`/admin/products/${process.env.KOK_BROWSER_PRODUCT_ID}/edit`);
    const freeShipping = page.getByRole('group', { name: 'الشحن المجاني لهذا المنتج' }).getByRole('checkbox');
    await expect(freeShipping).toBeVisible();
    await Promise.all([
        page.waitForResponse(response => response.url().includes('/update') && response.request().postData()?.includes('freeShippingMethodIds') && response.status() === 200),
        freeShipping.check(),
    ]);
    const [saveResponse] = await Promise.all([
        page.waitForResponse(response => response.url().includes('/update') && response.request().postData()?.includes('"method":"save"') && response.status() === 200),
        page.getByRole('button', { name: 'حفظ المنتج' }).click(),
    ]);
    await page.reload();
    await expect(page.getByRole('group', { name: 'الشحن المجاني لهذا المنتج' }).getByRole('checkbox')).toBeChecked();
});
