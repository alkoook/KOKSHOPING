import { expect, test } from '@playwright/test';

const widths = [320, 375, 390, 430, 768, 1440, 1920];

test('approved branch two palette is rendered in the browser', async ({ page }) => {
    test.setTimeout(60_000);
    await page.goto('/login');
    await page.evaluate(() => window.KokTheme.setMode('light', { transition: false }));
    await expect(page.locator('.admin-login')).toHaveCSS('background-color', 'rgb(245, 246, 249)');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/, { timeout: 20_000 });
    for (const [mode, background, primary] of [['light', 'rgb(245, 246, 249)', '#1B365D'], ['dark', 'rgb(5, 6, 8)', '#24487A']]) {
        await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
        await expect(page.locator('.admin-shell')).toHaveCSS('background-color', background);
        expect((await page.locator('html').evaluate(node => getComputedStyle(node).getPropertyValue('--b2-primary').trim())).toLowerCase()).toBe(primary.toLowerCase());
        const states = await page.locator('.admin-shell').evaluate(shell => {
            const form = document.createElement('form');
            form.innerHTML = '<input><input disabled><input readonly><button disabled>Disabled</button>';
            shell.append(form);
            const controls = [...form.querySelectorAll('input, button')].map(element => ({
                background: getComputedStyle(element).backgroundColor,
                border: getComputedStyle(element).borderColor,
            }));
            form.remove();
            return controls;
        });
        expect(states[0].border).toBe(mode === 'light' ? 'rgb(102, 115, 133)' : 'rgb(139, 149, 165)');
        expect(states[1].background).toBe(mode === 'light' ? 'rgb(232, 236, 241)' : 'rgb(26, 29, 36)');
        expect(states[2].background).toBe(mode === 'light' ? 'rgb(240, 243, 247)' : 'rgb(21, 24, 30)');
        expect(states[3].background).toBe(states[1].background);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.screenshot({ path: `storage/app/browser-proof/branch-two-theme/admin-${mode}.png`, fullPage: true });
        await page.setViewportSize({ width: 390, height: 844 });
        await page.screenshot({ path: `storage/app/browser-proof/branch-two-theme/admin-mobile-${mode}.png`, fullPage: true });
    }
    await page.addInitScript(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
    await page.goto('/');
    for (const [mode, background] of [['moonlight', 'rgb(245, 246, 249)'], ['midnight', 'rgb(5, 6, 8)']]) {
        await page.evaluate(value => window.KokStoreTheme.setMode(value), mode);
        await expect(page.locator('.storefront-body')).toHaveCSS('background-color', background);
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.screenshot({ path: `storage/app/browser-proof/branch-two-theme/store-${mode}.png`, fullPage: true });
        await page.setViewportSize({ width: 390, height: 844 });
        await page.screenshot({ path: `storage/app/browser-proof/branch-two-theme/store-mobile-${mode}.png`, fullPage: true });
    }
});

async function expectNoOverflow(page, context) {
    const excess = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(excess, context).toBeLessThanOrEqual(1);
}

test('admin pages retain readable theme surfaces across desktop and mobile widths', async ({ page }) => {
    test.setTimeout(300_000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(process.env.KOKSHOPING_ADMIN_EMAIL);
    await page.locator('input[type="password"]').fill(process.env.KOKSHOPING_ADMIN_PASSWORD);
    await page.locator('button[type="submit"]').click();
    await expect(page).toHaveURL(/\/admin\/dashboard$/);

    for (const mode of ['light', 'dark']) {
        await page.evaluate(value => window.KokTheme.setMode(value, { transition: false }), mode);
        for (const route of ['/admin/dashboard', '/admin/products', '/admin/categories', '/admin/orders', '/admin/sales', '/admin/purchases', '/admin/inventory', '/admin/customers', '/admin/suppliers', '/admin/expenses', '/admin/accounting/configuration', '/admin/accounting/treasury', '/admin/reports', '/admin/settings']) {
            const response = await page.goto(route);
            expect(response.status(), route).toBeLessThan(400);
            await expect(page.locator('html')).toHaveAttribute('data-theme', mode);
            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 });
                await expectNoOverflow(page, `${mode} ${width} ${route}`);
            }
        }
    }
    expect(errors).toEqual([]);
});

test('storefront mobile menu and search work in the branch theme', async ({ page }) => {
    test.setTimeout(90_000);
    await page.addInitScript(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
    for (const mode of ['moonlight', 'midnight', 'eclipse']) {
        await page.setViewportSize({ width: 390, height: 844 });
        await page.goto('/');
        await page.evaluate(value => window.KokStoreTheme.setMode(value), mode);
        await page.locator('[aria-controls="store-mobile-menu"]').first().click();
        await expect(page.locator('#store-mobile-menu')).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(page.locator('[aria-controls="store-mobile-menu"]').first()).toBeFocused();
        await page.locator('[aria-controls="store-mobile-menu"]').first().click();
        await expect(page.locator('#store-mobile-menu')).toBeVisible();
        await page.locator('.store-drawer-search-trigger').click();
        await expect(page.locator('#store-mobile-search-input')).toBeFocused();
        await page.locator('#store-mobile-search-input').fill('مصباح');
        await page.locator('#store-mobile-search-input').press('Enter');
        await expect(page).toHaveURL(/\/search\?q=/);
        await expect(page.getByText('مصباح مكتب عملي').first()).toBeVisible();
        await expectNoOverflow(page, `${mode} mobile search`);
    }
});

test('storefront routes retain their theme and fit every required viewport', async ({ page }) => {
    test.setTimeout(180_000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
    await page.goto('/');

    for (const mode of ['moonlight', 'midnight', 'eclipse']) {
        await page.evaluate(value => window.KokStoreTheme.setMode(value), mode);
        for (const route of ['/', '/products/quick-demo-lamp', '/bundles/1', '/categories/home', '/offers', '/cart', '/checkout', '/track']) {
            const response = await page.goto(route);
            expect(response.status(), route).toBeLessThan(400);
            await expect(page.locator('html')).toHaveAttribute('data-store-theme', mode);
            for (const width of widths) {
                await page.setViewportSize({ width, height: 900 });
                await expectNoOverflow(page, `${mode} ${width} ${route}`);
            }
        }
    }
    expect(errors).toEqual([]);
});
