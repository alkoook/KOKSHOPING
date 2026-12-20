import { expect, test } from '@playwright/test';

test('feedback page renders and submits on desktop and mobile', async ({ page }) => {
    test.setTimeout(60_000);

    // Desktop
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/feedback');

    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('heading', { name: 'آراؤكم واقتراحاتكم' })).toBeVisible();
    await expect(page.locator('form[aria-label="نموذج الآراء والاقتراحات"]')).toBeVisible();
    await expect(page.locator('input[placeholder="اسمك الكريم"]')).toBeVisible();
    await expect(page.locator('textarea[placeholder*="اكتب رأيك"]')).toBeVisible();
    await expect(page.locator('input[type="file"]')).toBeVisible();

    // Footer link is present
    await expect(page.locator('footer').getByRole('link', { name: 'آراؤكم واقتراحاتكم' })).toBeVisible();

    // Mobile
    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await expect(page.getByRole('heading', { name: 'آراؤكم واقتراحاتكم' })).toBeVisible();
    await expect(page.locator('textarea[placeholder*="اكتب رأيك"]')).toBeVisible();

    // Submit an anonymous suggestion and see the confirmation
    await page.locator('textarea[placeholder*="اكتب رأيك"]').fill('اقتراح آلي للتحقق من واجهة الإرسال.');
    await page.getByRole('button', { name: 'إرسال الملاحظة' }).click();
    await expect(page.getByRole('heading', { name: 'وصلتنا ملاحظتك، شكراً لك' })).toBeVisible({ timeout: 15_000 });
});
