import { expect, test } from '@playwright/test';

const proofDirectory = 'storage/app/browser-proof/final';
const requiredViewports = [320, 360, 390, 430, 768, 1024, 1280, 1440];

async function expectNoHorizontalOverflow(page) {
    const dimensions = await page.evaluate(() => ({
        viewport: window.innerWidth,
        document: document.documentElement.scrollWidth,
    }));

    expect(dimensions.document).toBeLessThanOrEqual(dimensions.viewport + 1);
}

async function expectHiddenWorkingScrollbar(page) {
    const scrollbarWidth = await page.evaluate(() => ({
        html: getComputedStyle(document.documentElement).scrollbarWidth,
        body: getComputedStyle(document.body).scrollbarWidth,
    }));

    expect(scrollbarWidth.html).toBe('none');
    expect(scrollbarWidth.body).toBe('none');

    await page.evaluate(() => window.scrollTo(0, 0));
    await page.mouse.wheel(0, 700);
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await page.keyboard.press('Control+Home');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(0);
}

test('storefront visual system holds across pages and required viewports', async ({ page, browser }) => {
    test.setTimeout(120_000);

    const consoleErrors = [];
    const pageErrors = [];

    page.on('console', message => {
        if (message.type() === 'error') {
            consoleErrors.push(message.text());
        }
    });
    page.on('pageerror', error => pageErrors.push(error.message));

    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    const categoryUrl = await page.locator('.store-category-chips a').first().getAttribute('href');
    const productUrl = await page.locator('.store-product-card a[href*="/products/"]').first().getAttribute('href');
    test.skip(! categoryUrl || ! productUrl, 'Visual QA requires a published category and product in the test environment.');
    await page.evaluate(() => window.KokStoreTheme.setMode('light'));
    await page.reload();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expectNoHorizontalOverflow(page);
    await expectHiddenWorkingScrollbar(page);
    await page.screenshot({ path: `${proofDirectory}/homepage-desktop-1440.png`, fullPage: true });
    await page.locator('#desktop-store-search').focus();
    await expect(page.locator('.store-search-discovery')).toBeVisible();
    await page.screenshot({ path: `${proofDirectory}/search-open-desktop-1440.png`, fullPage: true });

    await page.goto(categoryUrl);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/category-desktop-1440.png`, fullPage: true });

    await page.goto('/search?q=%D9%82%D9%85%D9%8A%D8%B5');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/search-desktop-1440.png`, fullPage: true });

    await page.goto(productUrl);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/product-desktop-1440.png`, fullPage: true });
    const availableOption = page.locator('.store-option:not(.is-selected):not([disabled])').last();
    if (await availableOption.count()) {
        await availableOption.click();
        await expect(page.locator('.store-option.is-selected').last()).toBeVisible();
        await page.screenshot({ path: `${proofDirectory}/product-variant-selected-1440.png`, fullPage: true });
    }
    if (await page.locator('[wire\\:click="addToCart"]:not([disabled])').count()) {
        await page.locator('[wire\\:click="addToCart"]:not([disabled])').first().click();
    }

    if (process.env.KOKSHOPING_E2E_NO_IMAGE_PRODUCT_URL) {
        await page.goto(process.env.KOKSHOPING_E2E_NO_IMAGE_PRODUCT_URL);
        await expect(page.locator('.store-image-fallback-large')).toBeVisible();
        await page.screenshot({ path: `${proofDirectory}/product-missing-image-1440.png`, fullPage: true });
    }

    await page.goto('/cart');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/cart-desktop-1440.png`, fullPage: true });

    await page.goto('/checkout');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/checkout-desktop-1440.png`, fullPage: true });
    if (await page.locator('[wire\\:model="paymentReference"]').count()) {
        await page.locator('[wire\\:model="paymentReference"]').fill('VISUAL-QA-REFERENCE');
    }
    await page.screenshot({ path: `${proofDirectory}/sham-cash-desktop-1440.png`, fullPage: true });

    await page.goto('/track');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/tracking-desktop-1440.png`, fullPage: true });

    for (const width of requiredViewports) {
        await page.setViewportSize({ width, height: width < 600 ? 844 : 900 });
        await page.goto('/');
        await expectNoHorizontalOverflow(page);

        await page.screenshot({ path: `${proofDirectory}/homepage-viewport-${width}.png`, fullPage: true });

        if (width === 320 || width === 390) {
            await page.screenshot({ path: `${proofDirectory}/homepage-mobile-${width}.png`, fullPage: true });
        }
    }

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto(categoryUrl);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/category-mobile-390.png`, fullPage: true });

    await page.goto(productUrl);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/product-mobile-390.png`, fullPage: true });

    await page.goto('/cart');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/cart-mobile-390.png`, fullPage: true });

    await page.goto('/checkout');
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/checkout-mobile-390.png`, fullPage: true });

    await page.goto('/');
    await page.getByRole('button', { name: 'فتح قائمة الأقسام' }).click();
    const drawer = page.locator('#store-mobile-menu aside');
    await expect(drawer).toBeVisible();
    await expect(drawer).toHaveCSS('scrollbar-width', 'none');
    await expect(drawer).toHaveCSS('overflow-y', 'auto');
    const drawerCanScroll = await drawer.evaluate(element => element.scrollHeight > element.clientHeight);
    if (drawerCanScroll) {
        await drawer.evaluate(element => { element.scrollTop = element.scrollHeight; });
        await expect.poll(() => drawer.evaluate(element => element.scrollTop)).toBeGreaterThan(0);
    }
    await page.screenshot({ path: `${proofDirectory}/mobile-navigation-390.png`, fullPage: true });

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/');
    const transitionDuration = await page.locator('.store-btn').first().evaluate(element => getComputedStyle(element).transitionDuration);
    expect(Number.parseFloat(transitionDuration)).toBeLessThanOrEqual(0.001);

    await page.emulateMedia({ reducedMotion: 'no-preference', colorScheme: 'dark' });
    await page.evaluate(() => window.KokStoreTheme.setMode('crimson'));
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    await expect(page.locator('html')).toHaveClass(/dark/);
    await expectNoHorizontalOverflow(page);
    await page.screenshot({ path: `${proofDirectory}/homepage-dark-desktop-1440.png`, fullPage: true });

    const touchContext = await browser.newContext({
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000',
        hasTouch: true,
        isMobile: true,
        locale: 'ar-SY',
        viewport: { width: 390, height: 844 },
    });
    const touchPage = await touchContext.newPage();
    await touchPage.goto('/');
    const touchClient = await touchContext.newCDPSession(touchPage);
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: 195, y: 700 }] });
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: 195, y: 350 }] });
    await touchClient.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await expect.poll(() => touchPage.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await touchContext.close();

    expect(consoleErrors).toEqual([]);
    expect(pageErrors).toEqual([]);
});
