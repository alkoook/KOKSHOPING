import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdirSync } from 'node:fs';

test('operator creates orders and confirms individual and bulk collection with posted invoices and company custody', async ({ page }) => {
    test.setTimeout(180_000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('response', response => {
        if (response.url().includes('/livewire/') && response.status() >= 400) errors.push(`Livewire HTTP ${response.status()}`);
    });
    const snapshot = ids => JSON.parse(execFileSync('php', ['tests/Support/browser-financial-snapshot.php', JSON.stringify(ids)], { encoding: 'utf8' }));
    const before = snapshot([]);
    await page.goto('/login');
    await page.locator('input[type=email]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type=password]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type=submit]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
    if (before.open_periods === 0) {
        await page.goto('/admin/accounting/configuration');
        await page.locator(String.raw`[wire\:model="periodName"]`).fill(`فترة اختبار المتصفح ${before.year}`);
        await page.locator(String.raw`[wire\:model="periodStartsOn"]`).fill(`${before.year}-01-01`);
        await page.locator(String.raw`[wire\:model="periodEndsOn"]`).fill(`${before.year}-12-31`);
        await page.getByRole('button', { name: 'إنشاء الفترة', exact: true }).click();
        await expect.poll(() => snapshot([]).open_periods).toBe(1);
    }
    const ids = [];
    for (let index = 0; index < 3; index++) {
        await page.goto('/admin/orders/create');
        await page.locator(String.raw`[wire\:model="name"]`).fill(`عميل اختبار المرحلة ${Date.now()}-${index}`);
        await page.locator(String.raw`[wire\:model="phone"]`).fill(`09448888${10 + index}`);
        await page.locator(String.raw`[wire\:model="address"]`).fill('عنوان اصطناعي لاختبار التسليم والتحصيل');
        await page.locator(String.raw`[wire\:model\.live="currency"]`).selectOption('USD');
        await page.locator(String.raw`[wire\:model\.live="shippingMethodId"]`).selectOption({ index: 1 });
        const area = page.locator(String.raw`[wire\:model\.live="shippingAreaId"]`);
        await expect(area.locator('option')).not.toHaveCount(1);
        await area.selectOption({ index: 1 });
        await page.locator(String.raw`[wire\:model\.live\.debounce\.250ms="productSearch"]`).fill('QD-LAMP-STD');
        await page.locator(String.raw`[wire\:click^="addProduct("]`).first().click();
        await page.getByRole('button', { name: 'حفظ الطلب وحجز المنتجات' }).click();
        await expect(page).toHaveURL(/\/admin\/orders\/\d+$/);
        const id = Number(page.url().match(/\/(\d+)$/)[1]);
        ids.push(id);
        for (const stage of ['مؤكد', 'قيد التجهيز', 'خرج للتوصيل']) {
            await page.getByRole('button', { name: stage, exact: true }).click();
            await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد', exact: true }).click();
            await expect(page.getByRole('region', { name: 'مسار الطلب' })).toContainText(`مرحلة الطلب: ${stage}`);
        }
        if (index === 0) {
            await page.getByRole('button', { name: 'تم التسليم', exact: true }).click();
            await expect(page.getByRole('alertdialog')).toContainText('تحصيل');
            await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد', exact: true }).click();
            await expect(page.getByRole('link', { name: /عرض فاتورة البيع/ })).toBeVisible();
        }
    }
    await page.goto('/admin/orders');
    for (const id of ids.slice(1)) await page.locator(`input[type=checkbox][value="${id}"]`).check();
    await page.locator(String.raw`[wire\:model\.live\.change="bulkStatus"]`).selectOption('delivered');
    await expect(page.getByRole('button', { name: 'تحديث حالة المحدد', exact: true })).toHaveAttribute('data-kok-confirm', /تحصيل/);
    await page.getByRole('button', { name: 'تحديث حالة المحدد', exact: true }).click();
    await expect(page.getByRole('alertdialog')).toContainText('تحصيل');
    await page.getByRole('alertdialog').getByRole('button', { name: 'تأكيد', exact: true }).click();
    await expect(page.locator('body')).toContainText('تم تنفيذ الإجراء لـ 2 من أصل 2 طلب.');
    const after = snapshot(ids);
    for (const order of after.orders) {
        expect(order).toMatchObject({ status: 'delivered', payment_status: 'paid', invoice_status: 'posted', invoice_payment_status: 'paid', invoice_count: 1, outstanding: '0.0000', collection_count: 1 });
    }
    expect(after.unbalanced_journals).toBe(0);
    expect(after.cash).toBe(before.cash);
    expect(Number(before.stock) - Number(after.stock)).toBe(3);
    await page.goto(`/admin/orders/${ids[0]}`);
    await page.setViewportSize({ width: 1440, height: 1000 });
    mkdirSync('storage/app/browser-proof/phase1', { recursive: true });
    await page.screenshot({ path: 'storage/app/browser-proof/phase1/delivered-desktop.png', fullPage: true });
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({ path: 'storage/app/browser-proof/phase1/delivered-mobile.png', fullPage: true });
    for (const route of ['/admin/sales/create', '/admin/purchases/create', '/admin/treasury']) {
        await page.goto(route);
        await expect(page.locator('select').filter({ has: page.locator('option[value="old"]') })).toHaveCount(0);
    }
    expect(errors).toEqual([]);
});
