import { expect, test } from '@playwright/test';

const themeKey = 'kokshopping-store-theme';

test('storefront exposes three visible theme controls and persists explicit choices', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');

    const controls = page.locator('.store-header-actions .store-theme-control .store-theme-option');
    await expect(controls).toHaveCount(3);
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'moonlight');

    for (const [label, mode] of [['سحر الليل', 'midnight'], ['كسوف اللافندر', 'eclipse'], ['ضوء القمر', 'moonlight']]) {
        const control = page.locator('.store-header-actions .store-theme-control').getByRole('button', { name: label });
        await control.click();
        await expect(control).toHaveAttribute('aria-pressed', 'true');
        await expect(page.locator('html')).toHaveAttribute('data-store-theme', mode);
        expect(await control.locator('svg').evaluate(icon => {
            const style = getComputedStyle(icon);
            return style.visibility !== 'hidden' && style.opacity !== '0' && style.color !== getComputedStyle(icon.parentElement).backgroundColor;
        })).toBe(true);
        await page.reload();
        await expect(page.locator('html')).toHaveAttribute('data-store-theme', mode);
        expect(await page.evaluate(key => localStorage.getItem(key), themeKey)).toBe(mode);
    }

    await page.evaluate(() => { localStorage.removeItem('kokshopping-store-theme'); localStorage.setItem('kokshopping-theme', 'dark'); });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'midnight');
    await page.evaluate(() => { localStorage.setItem('kokshopping-store-theme', 'royal'); });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'eclipse');
    expect(await page.evaluate(key => localStorage.getItem(key), themeKey)).toBe('eclipse');
    await page.evaluate(() => { localStorage.removeItem('kokshopping-store-theme'); localStorage.setItem('kokshopping-theme', 'system'); });
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'moonlight');

    await page.setViewportSize({ width: 390, height: 844 });
    await page.locator('[aria-controls="store-mobile-menu"]').first().click();
    await page.locator('.store-drawer-footer .store-theme-control').getByRole('button', { name: 'كسوف اللافندر' }).click();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'eclipse');
    await page.keyboard.press('Escape');
    await page.locator('.store-bottom-nav a[href$="/track"]').click();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'eclipse');
    await page.goto('/');
    await page.goto('/track');
    await page.goBack();
    await expect(page.locator('html')).toHaveAttribute('data-store-theme', 'eclipse');
});

test('category navigation identifies the current category after direct visits and navigation', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const categoryHref = await page.locator('.store-category-nav .store-category-link[href*="/categories/"]').first().getAttribute('href');
    await page.goto(categoryHref);
    const activeCategory = page.locator('.store-category-nav .store-category-link[aria-current]');
    await expect(activeCategory).toHaveCount(1);
    await expect(activeCategory).toHaveAttribute('href', categoryHref);
    await page.reload();
    await expect(page.locator('.store-category-nav .store-category-link[aria-current]')).toHaveCount(1);
    await page.locator('.store-category-nav .store-category-link').first().click();
    await expect(page.locator('.store-category-nav .store-category-link[aria-current]')).toHaveText('الرئيسية');
});

test('all categories menu stays above content and navigates cleanly in each storefront theme', async ({ page }) => {
    test.setTimeout(120_000);

    for (const theme of ['moonlight', 'midnight', 'eclipse']) {
        await page.setViewportSize({ width: 1440, height: 900 });
        await page.goto('/');
        await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
        const trigger = page.locator('.store-all-categories');
        await trigger.click();
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');
        const menu = page.locator('#store-categories-popover');
        await expect(menu).toBeVisible();
        await expect(page.locator('.store-intro')).toBeHidden();
        await page.screenshot({ path: `storage/app/playwright/categories-menu-${theme}-1440.png` });
        expect(await menu.evaluate(element => {
            const bounds = element.getBoundingClientRect();
            return element.contains(document.elementFromPoint(bounds.left + bounds.width / 2, bounds.top + 16));
        })).toBe(true);

        const destination = await menu.locator('a').first().getAttribute('href');
        await menu.locator('a').first().click();
        await expect(page).toHaveURL(new URL(destination, page.url()).href);
        await expect(menu).toBeHidden();
        const activeLink = page.locator('.store-category-nav .store-category-link[aria-current="page"]');
        await expect(activeLink).toHaveCount(1);
        expect(await activeLink.evaluate(element => getComputedStyle(element).textDecorationLine)).toBe('none');
        expect(await page.locator('.store-catalog-toolbar').evaluate(element => parseFloat(getComputedStyle(element).paddingInlineStart))).toBeGreaterThan(0);
        expect(await page.locator('.store-filter-panel').evaluate(element => parseFloat(getComputedStyle(element).paddingInlineStart))).toBeGreaterThan(0);

        await page.setViewportSize({ width: 390, height: 844 });
        await page.locator('[aria-controls="store-mobile-menu"]').first().click();
        const drawerCategories = page.locator('.store-drawer-category-list');
        if (await page.locator('.store-drawer-accordion-trigger').getAttribute('aria-expanded') === 'false') {
            await page.locator('.store-drawer-accordion-trigger').click();
        }
        await expect(drawerCategories.locator('a').first()).toBeVisible();
        await expect(page.locator('.store-intro')).toBeHidden();
        await page.screenshot({ path: `storage/app/playwright/categories-menu-${theme}-390.png` });
        await drawerCategories.locator('a').first().click();
        await expect(page.locator('#store-mobile-menu')).toBeHidden();
    }
});

test('all storefront themes avoid horizontal overflow at intermediate breakpoints', async ({ page }) => {
    test.setTimeout(120_000);
    for (const width of [360, 768, 1024]) {
        await page.setViewportSize({ width, height: 900 });
        for (const mode of ['moonlight', 'midnight', 'eclipse']) {
            await page.goto('/');
            await page.evaluate(selected => window.KokStoreTheme.setMode(selected), mode);
            for (const route of ['/', '/categories/home', '/cart']) {
                await page.goto(route);
                const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
                expect(overflow, `${mode} at ${width}px on ${route}`).toBeLessThanOrEqual(1);
            }
        }
    }
});

test('admin settings tabs remain below the topbar while scrolling', async ({ page }) => {
    const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
    const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await page.goto('/admin/settings');
    test.skip(new URL(page.url()).pathname === '/login', 'Existing admin credentials are unavailable in this environment');
    const tabs = page.locator('.admin-settings-tabs');
    await expect(tabs).toBeVisible();
    await page.evaluate(() => window.scrollTo(0, 900));
    await expect.poll(() => tabs.evaluate(element => Math.round(element.getBoundingClientRect().top))).toBe(72);
    await tabs.getByRole('button', { name: 'المدفوعات' }).click();
    await expect(tabs.getByRole('button', { name: 'المدفوعات' })).toHaveAttribute('aria-current', 'location');
    await expect.poll(() => tabs.evaluate(element => Math.round(element.getBoundingClientRect().top))).toBe(72);
});
