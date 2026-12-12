import { expect, test } from '@playwright/test';

test('guided order workflow uses an Arabic confirmation layer in both admin themes and mobile', async ({ page }) => {
    test.skip(!process.env.KOK_BROWSER_ORDER_ID, 'يتطلب طلباً جديداً في قاعدة اختبار معزولة');
    test.setTimeout(60_000);
    const orderId = process.env.KOK_BROWSER_ORDER_ID;
    const nativeDialogs = [];
    page.on('dialog', async dialog => { nativeDialogs.push(dialog.type()); await dialog.dismiss(); });
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const [mode, width] of [['light', 1440], ['dark', 390]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
        await page.goto(`/admin/orders/${orderId}`);
        await expect(page.getByRole('region', { name: 'مسار الطلب' })).toBeVisible();
        await expect(page.getByText('التسوية المالية', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'مؤكد', exact: true }).click();
        await expect(page.getByRole('alertdialog')).toBeVisible();
        await expect(page.getByRole('alertdialog')).toContainText('تأكيد نقل الطلب');
        await page.getByRole('button', { name: 'إلغاء', exact: true }).click();
        await expect(page.getByRole('alertdialog')).toBeHidden();
        await expect(page.getByText('مرحلة الطلب: قيد المراجعة')).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
    }

    await page.getByRole('button', { name: 'مؤكد', exact: true }).click();
    await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
    await expect(page.getByText('مرحلة الطلب: مؤكد')).toBeVisible();

    await page.evaluate(() => {
        const form = document.createElement('form');
        form.innerHTML = '<button type="submit" data-kok-confirm="تأكيد إجراء النموذج؟">اختبار النموذج</button>';
        form.addEventListener('submit', event => { event.preventDefault(); window.__kokSubmitCount = (window.__kokSubmitCount ?? 0) + 1; });
        document.querySelector('.admin-content').append(form);
    });
    await page.getByRole('button', { name: 'اختبار النموذج' }).click();
    await expect(page.getByRole('alertdialog')).toBeVisible();
    expect(await page.evaluate(() => window.__kokSubmitCount ?? 0)).toBe(0);
    await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد' }).click();
    expect(await page.evaluate(() => window.__kokSubmitCount)).toBe(1);
    expect(nativeDialogs).toEqual([]);
});
