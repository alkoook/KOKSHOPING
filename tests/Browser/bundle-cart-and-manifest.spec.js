import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const isolated = process.env.KOKSHOPING_E2E_WRITABLE_DATABASE === '1';

async function login(page) {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);
}

test('bundle cart persists, stays one line, mixes with products, and checks out', async ({ page }) => {
    test.skip(!isolated || !process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'Requires isolated MariaDB browser fixtures');
    test.setTimeout(120_000);

    const name = `باقة متصفح ${Date.now()}`;
    await login(page);
    await page.goto('/admin/bundles');
    await page.getByRole('button', { name: 'إنشاء باقة' }).click();
    await page.getByLabel('اسم الباقة *').fill(name);
    await page.getByLabel('السعر النهائي للباقة (USD) *').fill('25');
    await page.getByLabel('خيار المنتج').first().selectOption('1');
    await page.getByRole('button', { name: 'إضافة مكوّن' }).click();
    await page.getByLabel('خيار المنتج').nth(1).selectOption('2');
    await page.getByRole('checkbox', { name: 'نشطة', exact: true }).check();
    await page.getByRole('button', { name: 'حفظ الباقة' }).click();
    await expect(page.getByRole('heading', { name })).toBeVisible();

    await page.goto('/bundles');
    await page.getByRole('link', { name: name }).first().click();
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await expect(page.locator('.store-cart-count').first()).toHaveText('1');
    await page.goto('/cart');
    await expect(page.locator('.store-cart-item')).toHaveCount(1);
    await expect(page.locator('.store-cart-item')).toContainText(name);
    await expect(page.locator('.store-cart-item')).toContainText('25.00');
    await page.reload();
    await expect(page.locator('.store-cart-item')).toHaveCount(1);

    const bundleLine = page.locator('.store-cart-item').filter({ hasText: name });
    await bundleLine.getByRole('button', { name: `زيادة كمية ${name}` }).click();
    await expect(bundleLine).toContainText('50.00');
    await bundleLine.getByRole('button', { name: `تقليل كمية ${name}` }).click();
    await expect(bundleLine).toContainText('25.00');

    await page.goto('/products/quick-demo-tray');
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await page.goto('/cart');
    await expect(page.locator('.store-cart-item')).toHaveCount(2);
    await expect(page.locator('.store-cart-count').first()).toHaveText('2');
    await page.reload();
    await expect(page.locator('.store-cart-item')).toHaveCount(2);
    await page.locator('.store-cart-item').filter({ hasText: 'صينية تقديم خشبية' }).getByRole('button', { name: 'إزالة' }).click();
    await expect(page.locator('.store-cart-item')).toHaveCount(1);

    await page.getByRole('link', { name: /المتابعة لإتمام الطلب/ }).click();
    await expect(page).toHaveURL(/\/checkout$/);
    await expect(page.locator('.store-checkout-item')).toContainText(name);
    await page.getByLabel('اسم المستلم *').fill('عميل باقة');
    await page.getByLabel('رقم الموبايل *').fill('0944123456');
    await page.getByLabel('عنوان التوصيل التفصيلي *').fill('دمشق، شارع الاختبار، بناء 12');
    await page.getByLabel('طريقة الشحن *').selectOption({ index: 1 });
    await page.getByLabel('منطقة التوصيل *').selectOption({ index: 1 });
    const cod = page.getByRole('radio', { name: 'الدفع عند التسليم' });
    if (await cod.count()) {
        await cod.check();
    } else {
        await page.getByLabel('رقم العملية أو مرجع التحويل *').fill(`BUNDLE-TEST-${Date.now()}`);
    }
    await page.getByRole('button', { name: 'تأكيد الطلب' }).first().click();
    await expect(page).toHaveURL(/\/orders\/[^/]+\/success$/);
    await page.goto('/cart');
    await expect(page.getByText('سلتك فارغة')).toBeVisible();
    await page.goto('/bundles');
    await page.getByRole('link', { name }).first().click();
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await page.goto('/products/quick-demo-tray');
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await page.goto('/cart');
    await expect(page.locator('.store-cart-item')).toHaveCount(2);
    await page.getByRole('link', { name: /المتابعة لإتمام الطلب/ }).click();
    await expect(page.locator('.store-checkout-item')).toHaveCount(2);
    await page.getByLabel('اسم المستلم *').fill('عميل باقة مختلطة');
    await page.getByLabel('رقم الموبايل *').fill('0944123457');
    await page.getByLabel('عنوان التوصيل التفصيلي *').fill('دمشق، شارع الاختبار، بناء 13');
    await page.getByLabel('طريقة الشحن *').selectOption({ index: 1 });
    await page.getByLabel('منطقة التوصيل *').selectOption({ index: 1 });
    if (await page.getByRole('radio', { name: 'الدفع عند التسليم' }).count()) {
        await page.getByRole('radio', { name: 'الدفع عند التسليم' }).check();
    } else {
        await page.getByLabel('رقم العملية أو مرجع التحويل *').fill(`BUNDLE-MIXED-${Date.now()}`);
    }
    await page.getByRole('button', { name: 'تأكيد الطلب' }).first().click();
    await expect(page).toHaveURL(/\/orders\/[^/]+\/success$/);
    await page.goto('/cart');
    await expect(page.getByText('سلتك فارغة')).toBeVisible();
    await page.goto('/bundles');
    await page.getByRole('link', { name }).first().click();
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await page.goto('/cart');
    await page.locator('.store-cart-item').filter({ hasText: name }).getByRole('button', { name: 'إزالة' }).click();
    await expect(page.getByText('سلتك فارغة')).toBeVisible();
    await expect(page.locator('.store-cart-count')).toHaveCount(0);
});

test('the actual orders XLSX button downloads the corrected manifest', async ({ page }) => {
    test.skip(!isolated || !process.env.KOKSHOPING_ADMIN_EMAIL || !process.env.KOKSHOPING_ADMIN_PASSWORD, 'Requires isolated MariaDB browser fixtures');
    test.setTimeout(120_000);

    await login(page);
    await page.goto('/admin/orders');
    await page.locator('input[placeholder*="رقم الطلب"]').fill('ORD-2026-000001');
    const row = page.locator('tr').filter({ hasText: 'ORD-2026-000001' });
    await expect(row).toBeVisible();
    await expect(page.locator('tbody tr')).toHaveCount(1);
    await row.getByRole('checkbox').check();
    await expect(page.getByRole('region', { name: 'إدارة الطلبات المحددة' })).toContainText('الطلبات المحددة: 1');
    await expect(page.getByRole('button', { name: 'XLSX للمحدد' })).toBeVisible();
    await page.getByRole('button', { name: 'XLSX للمحدد' }).click();
    execFileSync('php', ['artisan', 'queue:work', 'database', '--queue=exports', '--stop-when-empty', '--sleep=0', '--no-interaction'], { env: process.env, timeout: 60000 });
    await page.goto('/admin/background-tasks');
    const task = page.locator('tr').filter({ hasText: 'كشف شحن الطلبات' }).filter({ has: page.getByRole('link', { name: 'تنزيل' }) }).first();
    await expect(task.getByRole('link', { name: 'تنزيل' })).toBeVisible();
    const [download] = await Promise.all([page.waitForEvent('download'), task.getByRole('link', { name: 'تنزيل' }).click()]);
    const path = join(mkdtempSync(join(tmpdir(), 'kokilo-manifest-')), download.suggestedFilename());
    await download.saveAs(path);
    const php = 'require "vendor/autoload.php"; $s=PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1])->getActiveSheet(); echo json_encode(["headers"=>$s->rangeToArray("A2:R2")[0],"row"=>$s->rangeToArray("A3:R3")[0],"callType"=>$s->getCell("D3")->getDataType(),"longitude"=>$s->getCell("H3")->getValue(),"latitude"=>$s->getCell("I3")->getValue()], JSON_UNESCAPED_UNICODE);';
    const workbook = JSON.parse(execFileSync('php', ['-r', php, path], { encoding: 'utf8' }));
    expect(workbook.headers).not.toContain('المنطقة');
    expect(workbook.headers[3]).toBe('رمز النداء');
    expect(workbook.headers[5]).toBe('المحافظة');
    expect(workbook.headers[7]).toBe('خطوط الطول');
    expect(workbook.headers[8]).toBe('خطوط العرض');
    expect(workbook.row[3]).toBe('+963');
    expect(workbook.callType).toBe('s');
    expect(workbook.row[5]).toBe('دمشق - المركز');
    expect(workbook.longitude).toBeNull();
    expect(workbook.latitude).toBeNull();
});
