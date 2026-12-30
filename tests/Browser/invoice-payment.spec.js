import { expect, test } from '@playwright/test';

test('records an actual receipt for the outstanding amount after a posted discount', async ({ page }) => {
    test.skip(!process.env.PAYMENT_TEST_INVOICE_ID || !process.env.PAYMENT_TEST_TREASURY_ID, 'Requires a separately seeded isolated MariaDB fixture.');
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.PAYMENT_TEST_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.PAYMENT_TEST_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
    await page.goto(`/admin/sales/${process.env.PAYMENT_TEST_INVOICE_ID}?action=payment`);

    const form = page.locator('#sales-payment-action');
    await expect(form).toContainText('2,000.0000');
    await expect(form).toContainText('1,800.0000');
    await form.getByLabel('حساب الخزينة').selectOption(process.env.PAYMENT_TEST_TREASURY_ID);
    await expect(form.getByLabel('تسمية الليرة المقبوضة')).toBeVisible();
    await form.getByLabel('تسمية الليرة المقبوضة').selectOption('new');
    await form.getByLabel('المبلغ المقبوض بعملة الحساب').fill('1800');
    await form.getByLabel('طريقة القبض').selectOption('cash');
    const [response] = await Promise.all([
        page.waitForResponse(response => response.url().includes('livewire') && response.request().method() === 'POST'),
        form.getByRole('button', { name: 'تسجيل القبض والقيد والتخصيص' }).click(),
    ]);
    expect(response.ok()).toBe(true);
    await expect(page.getByText('تم تسجيل الدفعة وتحديث رصيد الفاتورة.').first()).toBeVisible();
    await expect(form).toContainText('تمت تسوية الذمم المحاسبية لهذه الفاتورة.');
    expect(errors).toEqual([]);
});
