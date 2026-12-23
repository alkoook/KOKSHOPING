import { expect, test } from '@playwright/test';

test('operator corrects a direct-sale draft and atomically posts a paid cash sale', async ({ page, context }) => {
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'Requires isolated browser credentials.');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 30000 });

    await page.goto('/admin/sales/create');
    const search = page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="variantSearch"]');
    await search.fill('QD-LAMP-STD');
    await search.press('Enter');
    await expect(page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="lines.0.unit_price"]')).toHaveValue('20.0000');
    await page.getByRole('button', { name: 'حفظ المسودة' }).click();
    await expect(page).toHaveURL(/\/admin\/sales\/\d+$/);
    const invoiceUrl = page.url();

    await page.getByRole('link', { name: 'تصحيح المسودة' }).click();
    await expect(page).toHaveURL(/\/edit$/);
    await page.getByRole('button', { name: 'حفظ التصحيح' }).click();
    await expect(page).toHaveURL(invoiceUrl);

    await page.locator('input[wire\\:model\\.live="controlTransferredConfirmed"]').check();
    await page.locator('select[wire\\:model="treasuryAccountId"]').first().selectOption({ index: 1 });
    await page.getByRole('button', { name: /اعتماد البيع وقبض/ }).click();
    await expect(page.getByText('تم اعتماد البيع المباشر وقبض قيمته كاملة في الخزينة المحددة.')).toBeVisible();
    await expect(page.getByText('عميل البيع المباشر').last()).toBeVisible();

    await context.addInitScript(() => { window.print = () => { window.printInvoked = true; }; });
    const printPagePromise = context.waitForEvent('page');
    await page.getByRole('link', { name: 'طباعة حرارية' }).click();
    const printPage = await printPagePromise;
    await printPage.waitForLoadState();
    await expect(printPage.locator('.thermal-receipt')).toBeVisible();
    await expect.poll(() => printPage.evaluate(() => window.printInvoked)).toBe(true);
});

test('named SYP sale keeps configured SYP price and can remain partially unpaid', async ({ page }) => {
    test.setTimeout(90_000);
    test.skip(!process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'Requires isolated browser credentials.');
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 30000 });

    await page.goto('/admin/sales/create');
    const customer = page.locator('select[wire\\:model="customerId"]');
    const customerId = await customer.locator('option:not([value=""])').first().getAttribute('value');
    await customer.selectOption(customerId);
    await page.locator('select[wire\\:model\\.live="currency"]').selectOption('SYP');
    await page.locator('select[wire\\:model="sypDenomination"]').selectOption('new');
    const search = page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="variantSearch"]');
    await search.fill('QD-LAMP-STD');
    await search.press('Enter');
    await expect(page.locator('input[wire\\:model\\.live\\.debounce\\.250ms="lines.0.unit_price"]')).toHaveValue('1000.0000');
    await page.getByRole('button', { name: 'حفظ المسودة' }).click();
    await expect(page).toHaveURL(/\/admin\/sales\/\d+$/);
    await page.locator('input[wire\\:model\\.live="controlTransferredConfirmed"]').check();
    await page.getByRole('button', { name: 'اعتماد الفاتورة' }).click();
    await expect(page.getByText('تم اعتماد الفاتورة وخصم المخزون.')).toBeVisible();
    await page.locator('#sales-payment-action summary').click();
    const treasurySelect = page.locator('#sales-payment-action select[wire\\:model\\.live="treasuryAccountId"]');
    const sypCashId = await treasurySelect.locator('option').filter({ hasText: 'صندوق المتجر SYP' }).getAttribute('value');
    await treasurySelect.selectOption(sypCashId);
    await page.locator('#sales-payment-action input[wire\\:model="paymentAmount"]').fill('400');
    await page.locator('#sales-payment-action button.kok-btn-primary').click();
    await expect(page.getByText('تم تسجيل الدفعة وتحديث رصيد الفاتورة.')).toBeVisible();
    await expect(page.locator('body')).toContainText('600.00');
});
