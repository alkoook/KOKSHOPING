import { expect, test } from '@playwright/test';

test('operator posts and collects a direct sale from the entry form, then records a partial supplier payment', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'تتطلب قاعدة متصفح اختبارية معزولة');
    test.setTimeout(90_000);

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    await page.goto('/admin/sales/create');
    const saleSearch = page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="variantSearch"]');
    await saleSearch.fill('QD-LAMP-STD');
    await saleSearch.press('Enter');
    await page.locator('select[wire\\:model\\.live="completionAction"]').selectOption('post_pay');
    await page.locator('input[wire\\:model="controlTransferredConfirmed"]').check();
    await page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="paymentAmount"]').fill('20');
    await expect(page.getByRole('status')).toContainText('مدفوعة بالكامل');
    const saleTreasury = page.locator('select[wire\\:model="treasuryAccountId"]');
    await saleTreasury.selectOption({ label: 'صندوق المتجر USD — USD' });
    await page.getByRole('button', { name: 'تنفيذ الاعتماد' }).click();
    await expect(page).toHaveURL(/\/admin\/sales\/\d+$/);
    await expect(page.getByText('تم اعتماد فاتورة البيع').first()).toBeVisible();
    await expect(page.getByText('عميل البيع المباشر').last()).toBeVisible();

    await page.goto('/admin/purchases/create');
    await page.locator('select[wire\\:model="supplierId"]').selectOption({ index: 1 });
    const purchaseSearch = page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="variantSearch"]');
    await purchaseSearch.fill('QD-LAMP-STD');
    await purchaseSearch.press('Enter');
    await page.locator('select[wire\\:model\\.live="completionAction"]').selectOption('post_pay');
    await page.locator('input[wire\\:model="goodsReceivedAndControlTransferred"]').check();
    await page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="paymentAmount"]').fill('5');
    await expect(page.getByRole('status')).toContainText('مدفوعة جزئياً');
    await expect(page.getByRole('status')).toContainText('4.0000 USD');
    await page.locator('select[wire\\:model="treasuryAccountId"]').selectOption({ label: 'صندوق المتجر USD — USD' });
    await page.getByRole('button', { name: 'تنفيذ الاعتماد' }).click();
    await expect(page).toHaveURL(/\/admin\/purchases\/\d+$/);
    await expect(page.getByText('تم اعتماد فاتورة الشراء').first()).toBeVisible();
    await expect(page.locator('body')).toContainText('5.0000 USD');
});

test('sales and purchase entry actions remain usable in both Liquid Gold modes on phone and desktop', async ({ page }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'تتطلب قاعدة متصفح اختبارية معزولة');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [390, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        for (const mode of ['light', 'dark']) {
            await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
            for (const route of ['/admin/sales/create', '/admin/purchases/create']) {
                await page.goto(route);
                await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
                await expect(page.locator('select[wire\\:model\\.live="completionAction"]')).toBeVisible();
                await page.locator('select[wire\\:model\\.live="completionAction"]').selectOption('post_pay');
                await expect(page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="paymentAmount"]')).toBeVisible();
                expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(1);
            }
        }
    }
});

test('confirming delivery in Admin exposes exactly one linked posted invoice without recording cash', async ({ page }) => {
    test.skip(!process.env.KOK_BROWSER_SHIPPED_ORDER_ID || !process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'تتطلب طلباً مشحوناً في قاعدة متصفح معزولة');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    await page.goto(`/admin/orders/${process.env.KOK_BROWSER_SHIPPED_ORDER_ID}`);
    if (await page.getByRole('region', { name: 'مسار الطلب' }).getByText('مرحلة الطلب: مؤكد').count()) {
        await page.getByRole('button', { name: 'قيد التجهيز', exact: true }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
        await expect(page.getByRole('region', { name: 'مسار الطلب' })).toContainText('مرحلة الطلب: قيد التجهيز');
    }
    if (await page.getByRole('region', { name: 'مسار الطلب' }).getByText('مرحلة الطلب: قيد التجهيز').count()) {
        await page.getByRole('button', { name: 'خرج للتوصيل', exact: true }).click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
        await expect(page.getByRole('region', { name: 'مسار الطلب' })).toContainText('مرحلة الطلب: خرج للتوصيل');
    }
    await expect(page.getByRole('region', { name: 'مسار الطلب' })).toContainText('مرحلة الطلب: خرج للتوصيل');
    await page.getByRole('button', { name: 'تم التسليم', exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
    await expect(page.getByRole('region', { name: 'مسار الطلب' })).toContainText('مرحلة الطلب: تم التسليم');
    const invoiceLink = page.getByRole('link', { name: /عرض فاتورة البيع/ });
    await expect(invoiceLink).toBeVisible();
    const invoiceUrl = await invoiceLink.getAttribute('href');
    await page.reload();
    await expect(page.getByRole('link', { name: /عرض فاتورة البيع/ })).toHaveAttribute('href', invoiceUrl);
    await invoiceLink.click();
    await expect(page).toHaveURL(/\/admin\/sales\/\d+$/);
    await expect(page.getByText('مرحّلة', { exact: true }).last()).toBeVisible();
});
