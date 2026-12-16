import { expect, test } from '@playwright/test';

const orderId = process.env.BROWSER_LABEL_ORDER_ID;
const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL;
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD;

test('one confirmed order prints as one unclipped RTL thermal label on desktop and mobile', async ({ page }) => {
    test.skip(!orderId || !adminEmail || !adminPassword, 'Requires a confirmed order and test administrator in an isolated browser fixture database.');

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto(`/admin/orders/labels?selected_ids%5B0%5D=${orderId}`);
        await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
        await expect(page.locator('.label')).toHaveCount(1);
        await expect(page.locator('.label img')).toHaveJSProperty('complete', true);
        await page.locator('#preset').selectOption('80x50');
        await page.emulateMedia({ media: 'print' });
        const layout = await page.locator('.label').evaluate(label => ({
            width: label.getBoundingClientRect().width,
            height: label.getBoundingClientRect().height,
            contentHeight: label.querySelector('.label-inner').scrollHeight,
            availableHeight: label.querySelector('.label-inner').clientHeight,
        }));
        expect(layout.width).toBeGreaterThan(300);
        expect(layout.height).toBeGreaterThan(180);
        expect(layout.contentHeight).toBeLessThanOrEqual(layout.availableHeight);
        await page.screenshot({ path: `storage/app/playwright/thermal-label-${width}.png` });
        const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true });
        expect(pdf.subarray(0, 4).toString()).toBe('%PDF');
        expect((pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) ?? []).length).toBe(1);
        await page.emulateMedia({ media: 'screen' });

        await page.locator('#preset').selectOption('58x40');
        await page.emulateMedia({ media: 'print' });
        const narrowLabel = await page.locator('.label').evaluate(label => ({
            width: label.getBoundingClientRect().width,
            height: label.getBoundingClientRect().height,
            contentHeight: label.querySelector('.label-inner').scrollHeight,
            availableHeight: label.querySelector('.label-inner').clientHeight,
        }));
        expect(narrowLabel.width).toBeGreaterThan(215);
        expect(narrowLabel.height).toBeGreaterThan(150);
        if (narrowLabel.contentHeight > narrowLabel.availableHeight) {
            await page.emulateMedia({ media: 'screen' });
            await expect(page.locator('#warning')).not.toBeEmpty();
        } else {
            await page.screenshot({ path: `storage/app/playwright/thermal-label-58x40-${width}.png` });
        }
        await page.emulateMedia({ media: 'screen' });
    }
});
