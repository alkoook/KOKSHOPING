import { expect, test } from '@playwright/test';

test('authenticated bulk order transition persists and reports Arabic success and failure', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD || !process.env.KOK_BROWSER_ORDER_NUMBER, 'تتطلب قاعدة MariaDB تجريبية مستقلة');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20000 });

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
    const wasChecked = await freeShipping.isChecked();
    await Promise.all([
        page.waitForResponse(response => response.url().includes('/update') && response.request().postData()?.includes('freeShippingMethodIds') && response.status() === 200),
        wasChecked ? freeShipping.uncheck() : freeShipping.check(),
    ]);
    await Promise.all([
        page.waitForResponse(response => response.url().includes('/update') && response.request().postData()?.includes('"method":"save"') && response.status() === 200),
        page.getByRole('button', { name: 'حفظ المنتج' }).click(),
    ]);
    await page.reload();
    await expect(page.getByRole('group', { name: 'الشحن المجاني لهذا المنتج' }).getByRole('checkbox')).toHaveJSProperty('checked', !wasChecked);
});

test('manual order accepts a one-word recipient through the authenticated browser', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'تتطلب قاعدة MariaDB تجريبية مستقلة');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20000 });

    await page.goto('/admin/orders/create');
    await page.getByLabel('اسم المستلم *').fill('ليلى');
    await page.getByLabel('رقم الموبايل *').fill('0944000099');
    await page.getByLabel('العنوان التفصيلي *').fill('شارع الاختبار بناء 5 الطابق الأول');
    await page.getByLabel('طريقة التوصيل *').selectOption({ index: 1 });
    await page.getByLabel('منطقة التوصيل *').selectOption({ index: 1 });
    await page.getByLabel('البحث بالاسم أو SKU أو الباركود').fill('مصباح');
    await page.getByRole('button', { name: /مصباح مكتب عملي/ }).first().click();
    await page.getByRole('button', { name: 'حفظ الطلب وحجز المنتجات' }).click();
    await expect(page).toHaveURL(/\/admin\/orders\/\d+$/);
    await expect(page.getByText('ليلى', { exact: true })).toBeVisible();
});

test('authorized order discount updates the visible total and keeps the audit reason', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD || !process.env.KOK_BROWSER_DISCOUNT_ORDER_ID, 'يتطلب طلباً تجريبياً غير مدفوع في MariaDB');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20000 });
    await page.goto(`/admin/orders/${process.env.KOK_BROWSER_DISCOUNT_ORDER_ID}`);

    const adjustment = page.getByRole('region', { name: 'تعديل خصم الطلب' });
    await expect(adjustment).toBeVisible();
    await adjustment.getByLabel('طريقة الخصم').selectOption('fixed');
    await adjustment.getByLabel(/القيمة/).fill('2');
    await adjustment.getByLabel('سبب التعديل *').fill('اتفاق موثق مع العميل');
    await adjustment.getByRole('button', { name: 'حفظ الخصم المعدّل' }).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
    await expect(page.getByText('تم تعديل خصم الطلب وتحديث الإجمالي مع حفظ سبب التعديل.')).toBeVisible();
    await expect(page.getByText('الإجمالي', { exact: true }).last().locator('..')).toContainText('18.00 USD');
    await page.reload();
    await expect(page.getByText('الإجمالي', { exact: true }).last().locator('..')).toContainText('18.00 USD');
});

test('storefront checkout accepts a one-word recipient on mobile', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_E2E_WRITABLE_DATABASE, 'تتطلب قاعدة MariaDB تجريبية مستقلة قابلة للكتابة');
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    const productUrl = await page.locator('.store-product-card a[href*="/products/"]').first().getAttribute('href');
    expect(productUrl).toBeTruthy();
    await page.goto(productUrl);
    const variant = page.locator('.store-variant-groups button:not([disabled])').last();
    if (await variant.count()) {
        await variant.click();
    }
    await page.getByRole('button', { name: 'أضف إلى السلة' }).first().click();
    await page.goto('/checkout');
    await page.getByLabel('اسم المستلم *').fill('سارة');
    await page.getByLabel('رقم الموبايل *').fill('0944000088');
    await page.getByLabel('عنوان التوصيل التفصيلي *').fill('شارع الاختبار بناء 6 الطابق الثاني');
    await page.getByLabel('طريقة الشحن *').selectOption({ index: 1 });
    await page.getByLabel('منطقة التوصيل *').selectOption({ index: 1 });
    if (await page.getByRole('radio', { name: 'الدفع عند التسليم' }).count()) {
        await page.getByRole('radio', { name: 'الدفع عند التسليم' }).check();
    } else {
        await page.getByRole('radio', { name: 'شام كاش' }).check();
        await page.getByLabel('رقم العملية أو مرجع التحويل *').fill(`TEST-${Date.now()}`);
    }
    await page.locator('#store-checkout-form').getByRole('button', { name: 'تأكيد الطلب' }).click();
    await expect(page).toHaveURL(/\/orders\/[0-9a-f-]+\/success$/, { timeout: 20000 });
    await expect(page.getByText('سارة', { exact: true })).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
});
