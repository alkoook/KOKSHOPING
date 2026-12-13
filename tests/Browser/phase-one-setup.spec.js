import { expect, test } from '@playwright/test';

const email = process.env.KOKSHOPING_ADMIN_EMAIL;
const password = process.env.KOKSHOPING_ADMIN_PASSWORD;

test.skip(!email || !password, 'يتطلب الاختبار قاعدة متصفح معزولة وحساب مدير تجريبي.');

test('wizard and readiness work in both Liquid Gold themes at desktop and mobile widths', async ({ page }, testInfo) => {
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(email);
    await page.locator('input[type="password"]').fill(password);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });

        for (const mode of ['light', 'dark']) {
            await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
            const wizard = await page.goto('/admin/setup');
            expect(wizard?.ok()).toBeTruthy();
            await expect(page.getByRole('heading', { name: 'معالج التهيئة الأولى' })).toBeVisible();
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
            await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
            await page.screenshot({ path: testInfo.outputPath(`wizard-${mode}-${width}.png`), fullPage: true });

            const dashboard = await page.goto('/admin/setup/readiness');
            expect(dashboard?.ok()).toBeTruthy();
            await expect(page.getByRole('heading', { name: 'جاهزية التشغيل' })).toBeVisible();
            await expect(page.getByText('العملة الوظيفية وتفعيل المحاسبة')).toBeVisible();
            await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBeTruthy();
            await page.screenshot({ path: testInfo.outputPath(`readiness-${mode}-${width}.png`), fullPage: true });
        }
    }

    await page.goto('/admin/setup');
    await page.getByLabel('أؤكد إضافة البيانات القياسية الناقصة دون تغيير أرصدة أو معاملات قائمة.').check();
    await page.getByRole('button', { name: 'تجهيز البيانات القياسية' }).click();
    await expect(page.getByRole('heading', { name: 'العملة الوظيفية' })).toBeVisible();
});
