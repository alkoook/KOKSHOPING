import { copyFile, mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { expect, test } from '@playwright/test';

const proofDirectory = path.resolve('storage/app/browser-proof/alive');

test.use({ video: 'on' });

test.afterEach(async ({ page }) => {
    const video = page.video();

    if (! video) {
        return;
    }

    await page.close();
    await mkdir(proofDirectory, { recursive: true });
    await copyFile(await video.path(), path.join(proofDirectory, 'storefront-motion.webm'));
});

async function styleSnapshot(locator) {
    return locator.evaluate(element => {
        const computed = getComputedStyle(element);

        return {
            transform: computed.transform,
            boxShadow: computed.boxShadow,
            opacity: computed.opacity,
            transitionProperty: computed.transitionProperty,
            transitionDuration: computed.transitionDuration,
            animationName: computed.animationName,
            animationDuration: computed.animationDuration,
        };
    });
}

async function expectNoHorizontalOverflow(page) {
    const width = await page.evaluate(() => ({
        client: document.documentElement.clientWidth,
        scroll: document.documentElement.scrollWidth,
    }));

    expect(width.scroll).toBeLessThanOrEqual(width.client + 1);
}

async function clickAndWaitForLivewire(page, locator) {
    await Promise.all([
        page.waitForResponse(response => response.url().includes('/update') && response.request().method() === 'POST' && response.ok()),
        locator.click(),
    ]);
}

async function loadAllImages(page) {
    await page.evaluate(async () => {
        const images = [...document.images];
        images.forEach(image => { image.loading = 'eager'; });

        for (let offset = 0; offset < document.documentElement.scrollHeight; offset += window.innerHeight * 0.75) {
            window.scrollTo({ top: offset, behavior: 'instant' });
            await new Promise(resolve => setTimeout(resolve, 80));
        }

        await Promise.all(images.map(image => image.complete
            ? Promise.resolve()
            : new Promise(resolve => {
                image.addEventListener('load', resolve, { once: true });
                image.addEventListener('error', resolve, { once: true });
            })));
        await Promise.all(images.map(image => image.decode?.().catch(() => {}) ?? Promise.resolve()));
        window.scrollTo({ top: 0, behavior: 'instant' });
    });
}

test('storefront motion, depth, local media, drawers, and reduced motion are browser-visible', async ({ page }) => {
    test.setTimeout(120_000);

    const consoleErrors = [];
    const pageErrors = [];
    page.on('console', message => {
        if (message.type() === 'error') {
            consoleErrors.push(message.text());
        }
    });
    page.on('pageerror', error => pageErrors.push(error.message));

    await mkdir(proofDirectory, { recursive: true });
    await page.route('**/_boost/browser-logs', route => route.fulfill({ status: 204, body: '' }));
    await page.addInitScript(() => localStorage.setItem('kokshopping-theme', 'light'));
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    await expect(page.locator('.store-product-image').first()).toBeVisible();

    const heroCopy = await styleSnapshot(page.locator('.store-hero-copy'));
    const heroProduct = await styleSnapshot(page.locator('.store-hero-product'));
    expect(heroCopy.animationName).toContain('storeHeroCopyIn');
    expect(heroProduct.animationName).toContain('storeHeroMediaIn');
    expect(Number.parseFloat(heroCopy.animationDuration)).toBeGreaterThanOrEqual(0.5);

    const card = page.locator('.store-product-card').first();
    const cardImage = card.locator('.store-product-image').first();
    const cardBefore = await styleSnapshot(card);
    const imageBefore = await styleSnapshot(cardImage);
    await card.hover();
    await page.waitForTimeout(380);
    const cardHover = await styleSnapshot(card);
    const imageHover = await styleSnapshot(cardImage);
    expect(cardBefore.transitionProperty).toBe('transform, box-shadow');
    expect(cardHover.transform).not.toBe(cardBefore.transform);
    expect(cardHover.boxShadow).not.toBe(cardBefore.boxShadow);
    expect(imageHover.transform).not.toBe(imageBefore.transform);

    const primaryButton = page.locator('.store-btn-primary').first();
    const buttonBefore = await styleSnapshot(primaryButton);
    await primaryButton.hover();
    await page.waitForTimeout(240);
    const buttonHover = await styleSnapshot(primaryButton);
    await page.mouse.down();
    await page.waitForTimeout(80);
    const buttonPressed = await styleSnapshot(primaryButton);
    await page.mouse.move(0, 0);
    await page.mouse.up();
    expect(buttonHover.transform).not.toBe(buttonBefore.transform);
    expect(buttonHover.boxShadow).not.toBe(buttonBefore.boxShadow);
    expect(buttonPressed.transform).not.toBe(buttonHover.transform);

    const search = page.locator('#desktop-store-search');
    const searchBefore = await styleSnapshot(search);
    await search.focus();
    await page.waitForTimeout(240);
    const searchFocused = await styleSnapshot(search);
    expect(searchFocused.transform).not.toBe(searchBefore.transform);
    expect(searchFocused.boxShadow).not.toBe(searchBefore.boxShadow);
    await page.keyboard.press('Escape');
    await search.blur();
    await loadAllImages(page);
    await page.screenshot({ path: path.join(proofDirectory, 'home-desktop-light.png'), fullPage: true });

    await page.goto('/products/samsung-galaxy-s24-256');
    await expect(page.locator('.store-gallery-thumb')).toHaveCount(2);
    const galleryImage = page.locator('.store-gallery-main img');
    const firstSource = await galleryImage.getAttribute('src');
    await clickAndWaitForLivewire(page, page.locator('.store-gallery-thumb').nth(1));
    await expect(galleryImage).not.toHaveAttribute('src', firstSource);
    expect((await styleSnapshot(galleryImage)).animationName).toContain('storeGallerySettle');

    const nextOption = page.locator('.store-option:not(.is-selected):not([disabled])').last();
    const nextOptionLabel = (await nextOption.textContent()).trim();
    await clickAndWaitForLivewire(page, nextOption);
    await expect(page.locator('.store-option.is-selected').filter({ hasText: nextOptionLabel })).toHaveAttribute('aria-pressed', 'true');
    await clickAndWaitForLivewire(page, page.getByRole('button', { name: 'أضف إلى السلة' }));
    await expect(page.locator('.store-toast')).toBeVisible();
    await expect(page.locator('.store-cart-count')).toContainText('1');
    await loadAllImages(page);
    await page.screenshot({ path: path.join(proofDirectory, 'product-gallery-and-toast.png'), fullPage: true });

    await page.goto('/checkout');
    const paymentStep = await styleSnapshot(page.locator('.store-payment-steps li').first());
    expect(paymentStep.animationName).toContain('storeRevealUp');
    await page.screenshot({ path: path.join(proofDirectory, 'checkout-sham-cash.png'), fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    await page.getByRole('button', { name: 'فتح قائمة الأقسام' }).click();
    const drawer = page.locator('#store-mobile-menu aside');
    const drawerStart = await styleSnapshot(drawer);
    await page.waitForTimeout(340);
    const drawerEnd = await styleSnapshot(drawer);
    expect(drawerStart.transitionProperty).toContain('transform');
    expect(Number.parseFloat(drawerStart.transitionDuration)).toBeGreaterThanOrEqual(0.2);
    expect(drawerEnd.transform).not.toContain('390');
    await loadAllImages(page);
    await page.screenshot({ path: path.join(proofDirectory, 'mobile-drawer.png'), fullPage: true });

    for (const width of [320, 390, 768, 1440]) {
        await page.setViewportSize({ width, height: width < 600 ? 844 : 900 });
        await page.goto('/');
        await expectNoHorizontalOverflow(page);
    }

    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto('/');
    const reducedHero = await styleSnapshot(page.locator('.store-hero-copy'));
    const reducedButton = await styleSnapshot(page.locator('.store-btn').first());
    expect(reducedHero.animationName).toBe('none');
    expect(Number.parseFloat(reducedButton.transitionDuration)).toBeLessThanOrEqual(0.001);

    await page.emulateMedia({ reducedMotion: 'no-preference', colorScheme: 'dark' });
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto('/');
    await page.evaluate(() => window.KokTheme.setMode('dark', { transition: false }));
    await expect(page.locator('html')).toHaveClass(/dark/);
    await loadAllImages(page);
    await page.screenshot({ path: path.join(proofDirectory, 'home-desktop-dark.png'), fullPage: true });

    await writeFile(path.join(proofDirectory, 'motion-computed-styles.json'), JSON.stringify({
        heroCopy,
        heroProduct,
        cardBefore,
        cardHover,
        imageBefore,
        imageHover,
        buttonBefore,
        buttonHover,
        buttonPressed,
        searchBefore,
        searchFocused,
        drawerStart,
        drawerEnd,
        reducedHero,
        reducedButton,
    }, null, 2));

    expect(consoleErrors).toEqual([]);
    expect(pageErrors).toEqual([]);
});
