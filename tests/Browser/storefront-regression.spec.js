import { expect, test } from '@playwright/test';

const viewports = [375, 768, 1440, 1920];
const themes = ['moonlight', 'midnight', 'eclipse'];
const proofDirectory = 'storage/app/browser-proof/regression';

async function expectNoHorizontalOverflow(page) {
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, `horizontal overflow at ${await page.evaluate(() => window.innerWidth)}px on ${await page.evaluate(() => location.pathname)}`).toBeLessThanOrEqual(1);
}

async function dismissIntro(page) {
    await page.addInitScript(() => {
        try { sessionStorage.setItem('kokilo-intro-seen', '1'); } catch {}
    });
}

test('storefront renders without horizontal overflow across required viewports and themes', async ({ page }) => {
    test.setTimeout(300_000);
    const consoleErrors = [];
    page.on('console', message => { if (message.type() === 'error') consoleErrors.push(message.text()); });
    page.on('pageerror', error => consoleErrors.push(error.message));

    for (const width of viewports) {
        await page.setViewportSize({ width, height: width < 600 ? 844 : 900 });
        for (const theme of themes) {
            await page.goto('/');
            await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
            await dismissIntro(page);
            await page.reload();
            await expect(page.locator('html')).toHaveAttribute('data-store-theme', theme);

            for (const route of ['/', '/categories/fashion', '/offers', '/bundles', '/checkout']) {
                await page.goto(route);
                await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
                await expectNoHorizontalOverflow(page);
                await page.screenshot({ path: `${proofDirectory}/${route.replace(/\//g, '_') || 'home'}-${theme}-${width}.png`, fullPage: true });
            }
        }
    }

    expect(consoleErrors).toEqual([]);
});

test('admin pagination renders with theme-consistent controls', async ({ page }) => {
    const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@admin.com';
    const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'ChangeMe123!';
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    test.skip(new URL(page.url()).pathname === '/login', 'Admin credentials unavailable in this environment');
    await page.goto('/admin/users');
    await expect(page.locator('.kok-pagination')).toBeVisible();
    await page.screenshot({ path: `${proofDirectory}/admin-pagination-1440.png`, fullPage: true });
});
