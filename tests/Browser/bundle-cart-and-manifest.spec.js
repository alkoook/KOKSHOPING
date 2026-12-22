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

test('the actual orders XLSX button downloads the original carrier workbook', async ({ page }) => {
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
    const php = 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); $source=PhpOffice\\PhpSpreadsheet\\IOFactory::load(resource_path("templates/CustomerShipmentsImportTemplate.xlsx")); $result=PhpOffice\\PhpSpreadsheet\\IOFactory::load($argv[1]); $template=$source->getSheetByName("الشحنات"); $sheet=$result->getSheetByName("الشحنات"); $order=App\\Models\\Order::with(["shippingArea","salesInvoice"])->where("order_number","ORD-2026-000001")->firstOrFail(); $phone=ltrim(app(App\\Services\\PhoneNormalizer::class)->normalize($order->customer_phone),"+"); $due=bcsub(bcsub((string)$order->grand_total,(string)$order->shipping_total,4),(string)($order->salesInvoice?->paid_total ?? "0.0000"),4); $checks=["sheets"=>$result->getSheetNames()===$source->getSheetNames(),"rtl"=>$sheet->getRightToLeft()===$template->getRightToLeft(),"headers"=>$sheet->rangeToArray("A1:K1")===$template->rangeToArray("A1:K1"),"row2blank"=>count(array_filter($sheet->rangeToArray("A2:K2")[0],fn($v)=>$v!==null))===0,"name"=>$sheet->getCell("A3")->getValue()===$order->customer_name,"code"=>$sheet->getCell("B3")->getValue()==="+963" && $sheet->getCell("B3")->getDataType()==="s","phone"=>$sheet->getCell("C3")->getValue()===substr($phone,3) && $sheet->getCell("C3")->getDataType()==="s","coordinates"=>$sheet->getCell("D3")->getValue()===null && $sheet->getCell("E3")->getValue()===null,"address"=>$sheet->getCell("F3")->getValue()===trim($order->shippingArea->name)."، ".trim($order->shipping_address),"package"=>$sheet->getCell("G3")->getValue()==="S Box","amount"=>bccomp((string)$sheet->getCell("H3")->getValue(),$due,4)===0 && $sheet->getCell("H3")->getDataType()==="n","currency"=>$sheet->getCell("I3")->getValue()===$order->currency,"notes"=>str_contains((string)$sheet->getCell("J3")->getValue(),$order->order_number) && (!$order->notes || str_contains((string)$sheet->getCell("J3")->getValue(),$order->notes)),"payer"=>$sheet->getCell("K3")->getValue()==="مسبق الدفع","widths"=>array_reduce(range("A","K"),fn($ok,$c)=>$ok && $sheet->getColumnDimension($c)->getWidth()===$template->getColumnDimension($c)->getWidth(),true),"heights"=>array_reduce([1,2,3],fn($ok,$r)=>$ok && $sheet->getRowDimension($r)->getRowHeight()===$template->getRowDimension($r)->getRowHeight(),true),"styles"=>array_reduce(["A1","B1","F1","A3","H3"],fn($ok,$c)=>$ok && $sheet->getStyle($c)->getHashCode()===$template->getStyle($c)->getHashCode(),true),"validations"=>array_reduce(["G","I","K"],fn($ok,$c)=>$ok && $sheet->getDataValidation($c."3:".$c."20")->getFormula1()===$template->getDataValidation($c."21:".$c."502")->getFormula1(),true),"instructions"=>$result->getSheetByName("التعليمات")->rangeToArray("A1:D26")===$source->getSheetByName("التعليمات")->rangeToArray("A1:D26")]; echo json_encode($checks);';
    const checks = JSON.parse(execFileSync('php', ['-r', php, path], { encoding: 'utf8', env: process.env }));
    expect(checks).toEqual(Object.fromEntries(Object.keys(checks).map((key) => [key, true])));
});
