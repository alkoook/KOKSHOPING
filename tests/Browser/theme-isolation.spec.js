import { expect, test } from '@playwright/test';

const proofDirectory = 'storage/app/browser-proof/theme-isolation';

async function adminVars(page, sel) {
    return page.evaluate((s) => {
        const el = document.querySelector(s);
        if (!el) return null;
        const cs = getComputedStyle(el);
        return ['--kok-bg', '--kok-surface', '--kok-accent', '--bg', '--pri', '--acc', '--link'].reduce((o, v) => {
            o[v] = cs.getPropertyValue(v).trim();
            return o;
        }, {});
    }, sel);
}

test('admin stays black/gold in dark mode and storefront keeps purple across repeated navigation', async ({ page }) => {
    test.setTimeout(180_000);
    const adminEmail = process.env.KOKSHOPING_ADMIN_EMAIL ?? 'admin@kokilo.com';
    const adminPassword = process.env.KOKSHOPING_ADMIN_PASSWORD ?? 'Kokilo@2026Admin';

    // Login
    await page.goto('/login');
    await page.locator('input[type="email"]').fill(adminEmail);
    await page.locator('input[type="password"]').fill(adminPassword);
    await page.locator('button[type="submit"]').click();
    await page.waitForURL('**/admin/**', { timeout: 10000 }).catch(() => {});
    await page.goto('/admin/dashboard');

    // Force dark
    await page.evaluate(() => {
        localStorage.setItem('kokshopping-theme', 'dark');
        window.KokTheme?.setMode?.('dark');
        document.documentElement.classList.add('dark');
    });

    for (let round = 1; round <= 3; round++) {
        // Admin dark — must be black/gold, never purple.
        await page.goto('/admin/dashboard');
        await page.evaluate(() => {
            localStorage.setItem('kokshopping-theme', 'dark');
            document.documentElement.classList.add('dark');
        });
        const admin = await adminVars(page, '.admin-shell');
        expect(admin['--kok-bg']).toBe('#0c0c0e');
        expect(admin['--kok-accent']).toBe('#e5bd65');
        expect(admin['--bg']).toBe('#0c0c0e');
        expect(admin['--pri']).toBe('#c9a45c');
        expect(admin['--acc']).toBe('#c9a45c');
        expect(admin['--link']).toBe('#e5bd65');
        if (round === 1) await page.screenshot({ path: `${proofDirectory}/admin-dark-${round}.png`, fullPage: true });

        // Storefront — must keep purple KOKILO identity.
        await page.goto('/');
        const store = await adminVars(page, '.storefront-body');
        expect(store['--kok-accent']).toBe('#ded5f6'); // midnight accent (light purple)
        expect(store['--kok-bg']).toBe('#130926'); // dark purple
        if (round === 1) await page.screenshot({ path: `${proofDirectory}/storefront-dark-${round}.png`, fullPage: true });

        // Back to admin light — must be cream/gold.
        await page.goto('/admin/dashboard');
        await page.evaluate(() => {
            localStorage.setItem('kokshopping-theme', 'light');
            document.documentElement.classList.remove('dark');
        });
        const adminLight = await adminVars(page, '.admin-shell');
        expect(adminLight['--kok-bg']).toBe('#f6f3eb');
        expect(adminLight['--pri']).toBe('#866321');
        if (round === 1) await page.screenshot({ path: `${proofDirectory}/admin-light-${round}.png`, fullPage: true });
    }
});
