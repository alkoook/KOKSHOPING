import { expect, test } from '@playwright/test';

const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';

async function expectNoHorizontalOverflow(page) {
    const width = await page.evaluate(() => ({
        client: document.documentElement.clientWidth,
        scroll: document.documentElement.scrollWidth,
    }));

    expect(width.scroll).toBeLessThanOrEqual(width.client + 1);
}

test('guest storefront journey reaches the same order in Admin and verifies Sham Cash', async ({ page }) => {
    test.setTimeout(120_000);

    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByText('شقة عائلية ثلاث غرف مع شرفة').first()).toBeVisible();
    await expectNoHorizontalOverflow(page);

    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await page.reload();
    await expect(page.locator('html')).not.toHaveClass(/dark/);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-home-desktop-light.png', fullPage: true });

    await page.locator('.store-category-nav a[href*="/categories/electronics"]').click();
    await expect(page).toHaveURL(/\/categories\/electronics$/);
    await expect(page.getByText('هاتف Samsung Galaxy S24 سعة 256GB').first()).toBeVisible();
    await expectNoHorizontalOverflow(page);

    await page.goto('/');
    await page.locator('#desktop-store-search').fill('Samsung Galaxy S24');
    await page.locator('#desktop-store-search').press('Enter');
    await expect(page).toHaveURL(/\/search\?q=/);
    await expect(page.getByText('هاتف Samsung Galaxy S24 سعة 256GB').first()).toBeVisible();
    await page.getByText('هاتف Samsung Galaxy S24 سعة 256GB').first().click();
    await expect(page).toHaveURL(/\/products\/samsung-galaxy-s24-256$/);
    await expect(page.getByRole('heading', { name: 'هاتف Samsung Galaxy S24 سعة 256GB' })).toBeVisible();

    const availableOption = page.locator('.store-variant-groups button:not([disabled])').last();
    await expect(availableOption).toBeEnabled();
    await availableOption.click();
    await page.getByRole('button', { name: 'أضف إلى السلة' }).click();
    await expect(page.locator('header a[href$="/cart"]')).toContainText('1');
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-product-variant.png', fullPage: true });

    await page.goto('/cart');
    const quantity = page.locator('input[type="number"]').first();
    await quantity.fill('2');
    await quantity.press('Tab');
    await expect.poll(async () => quantity.inputValue()).toBe('2');
    await expectNoHorizontalOverflow(page);
    await page.getByRole('link', { name: 'المتابعة لإتمام الطلب' }).click();
    await expect(page).toHaveURL(/\/checkout$/);

    await page.locator('[wire\\:model="name"]').fill('عميل قبول المتجر');
    await page.locator('[wire\\:model="phone"]').fill('+963944555777');
    await page.locator('[wire\\:model="alternativePhone"]').fill('+963933555777');
    await page.locator('[wire\\:model="region"]').fill('دمشق');
    await page.locator('[wire\\:model="city"]').fill('دمشق');
    await page.locator('[wire\\:model="area"]').fill('المزة');
    await page.locator('[wire\\:model="address"]').fill('شارع القبول، بناء 24، الطابق الثاني');
    await page.locator('[wire\\:model="landmark"]').fill('قرب ساحة عامة');
    await page.locator('[wire\\:model="notes"]').fill('اتصل قبل الوصول');
    await page.locator('[wire\\:model="paymentReference"]').fill(`E2E-SC-${Date.now()}`);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-checkout-desktop.png', fullPage: true });
    await page.getByRole('button', { name: 'تأكيد وإنشاء الطلب' }).click();

    await expect(page).toHaveURL(/\/orders\/[0-9a-f-]+\/success$/);
    const orderNumber = (await page.locator('h1[dir="ltr"]').textContent()).trim();
    expect(orderNumber).toMatch(/^ORD-/);
    await expect(page.getByText('هاتف Samsung Galaxy S24 سعة 256GB')).toBeVisible();
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-order-tracking.png', fullPage: true });
    await page.screenshot({ path: 'storage/app/browser-proof/final/order-success.png', fullPage: true });

    const trackingToken = new URL(page.url()).pathname.split('/')[2];
    await page.goto(`/orders/${trackingToken}/track`);
    await expect(page.getByText('الحالة الحالية')).toBeVisible();
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/final/order-tracking.png', fullPage: true });

    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });

    await page.goto('/admin/orders');
    await page.locator('input[placeholder*="رقم الطلب"]').fill(orderNumber);
    await expect(page.getByRole('link', { name: orderNumber }).first()).toBeVisible();
    await page.getByRole('link', { name: orderNumber }).first().click();
    await expect(page).toHaveURL(/\/admin\/orders\/\d+$/);
    await expect(page.getByText('عميل قبول المتجر')).toBeVisible();
    await expect(page.getByText('هاتف Samsung Galaxy S24 سعة 256GB')).toBeVisible();
    await expect(page.getByText('Sham Cash').first()).toBeVisible();
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/admin-storefront-order-pending.png', fullPage: true });

    page.once('dialog', dialog => dialog.accept());
    await page.getByRole('button', { name: 'تأكيد الدفعة' }).click();
    await expect(page.getByText('مدفوع').first()).toBeVisible();
    await page.screenshot({ path: 'storage/app/browser-proof/admin-storefront-order-paid.png', fullPage: true });

    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await page.goto('/');
    await expect(page.locator('html')).toHaveClass(/dark/);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-home-desktop-dark.png', fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/products/samsung-galaxy-s24-256');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-product-mobile-390.png', fullPage: true });

    await page.goto('/');
    await page.locator('header button[aria-label*="قائمة الأقسام"]').click();
    const mobileDrawer = page.locator('[role="dialog"] aside');
    await expect(mobileDrawer).toBeVisible();
    await expect.poll(async () => (await mobileDrawer.boundingBox())?.x ?? 390).toBeLessThan(55);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: 'storage/app/browser-proof/storefront-mobile-menu-390.png', fullPage: true });
    await mobileDrawer.getByRole('link', { name: 'أزياء وملابس' }).click();
    await expect(page).toHaveURL(/\/categories\/fashion$/);
});
