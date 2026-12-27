import { expect, test } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';

const isolated = process.env.KOKILO_GALLERY_FIXTURES === '1';
const database = 'kokilo_stabilization_browser_test_20261226';
const screenshotRoot = 'storage/app/gallery-review/after';

test.beforeAll(() => {
    if (!isolated) return;
    execFileSync('php', [], {
        env: { ...process.env, APP_ENV: 'testing', DB_CONNECTION: 'mysql', DB_DATABASE: database, DB_URL: `mysql://root:@127.0.0.1:3306/${database}`, QUEUE_CONNECTION: 'database' },
        input: `<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
if (!app()->environment('testing') || Illuminate\\Support\\Facades\\DB::connection()->getDatabaseName() !== '${database}') { throw new RuntimeException('Isolated browser database required'); }
$art = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(storage_path('app/public/products'), FilesystemIterator::SKIP_DOTS)) as $file) {
    if (!in_array(strtolower($file->getExtension()), ['png', 'jpg', 'jpeg', 'webp'])) { continue; }
    $size = getimagesize($file->getPathname());
    $shape = $size[0] === $size[1] ? 'square' : ($size[0] > $size[1] ? 'landscape' : 'portrait');
    $art[$shape] ??= str_replace('\\\\', '/', substr($file->getPathname(), strlen(storage_path('app/public')) + 1));
    if (count($art) === 3) { break; }
}
if (count($art) !== 3) { throw new RuntimeException('Real portrait, landscape and square product images are required'); }
$products = App\\Models\\Product::query()->whereIn('slug', ['quick-demo-lamp', 'quick-demo-mug', 'quick-demo-tray'])->orderBy('id')->get();
if ($products->count() !== 3) { throw new RuntimeException('Existing isolated demo products required; no database reset is allowed'); }
foreach ($products as $index => $product) {
    $product->update(['name' => ['طق حنك — الخضراء', 'طق حنك — تعليمات اللعب', 'طق حنك — الزرقاء'][$index]]);
    $paths = $index === 1 ? [$art['square']] : ($index === 2 ? [$art['landscape'], $art['portrait'], $art['square']] : array_values($art));
    foreach ($paths as $position => $path) {
        $product->images()->updateOrCreate(['path' => $path], ['disk' => 'public', 'alt_text' => 'صورة منتج أصلية — تحقق محلي', 'sort_order' => $position, 'is_primary' => $position === 0]);
    }
}
if (!App\\Models\\Product::query()->where('slug', 'gallery-review-unavailable')->exists()) {
    App\\Models\\Product::factory()->create(['slug' => 'gallery-review-unavailable', 'name' => 'منتج غير متوفر — اختبار الواجهة', 'category_id' => $products->first()->category_id])->images()->create(['disk' => 'public', 'path' => $art['landscape'], 'is_primary' => true]);
}
App\\Models\\Bundle::query()->whereKey(1)->update(['image_path' => $art['landscape']]);
if (!App\\Models\\Promotion::query()->where('title', 'عرض التحقق المحلي')->exists()) {
    App\\Models\\Promotion::factory()->create(['title' => 'عرض التحقق المحلي', 'product_id' => $products->last()->id, 'created_by' => App\\Models\\User::query()->value('id')]);
}
`,
    });
    fs.mkdirSync(screenshotRoot, { recursive: true });
});

test.beforeEach(async ({ page }) => {
    test.skip(!isolated, 'Requires the explicitly isolated browser database and local original product images');
    await page.addInitScript(() => sessionStorage.setItem('kokilo-intro-seen', '1'));
});

test('real artwork remains contained across storefront surfaces, themes and screen sizes', async ({ page }) => {
    test.setTimeout(300_000);
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    for (const width of [320, 390, 768, 1440, 1920]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            for (const path of ['/', '/categories/fashion', '/offers', '/bundles', '/products/quick-demo-lamp', '/bundles/1']) {
                const response = await page.goto(path);
                expect(response.status(), path).toBeLessThan(400);
                await page.evaluate(mode => window.KokStoreTheme.setMode(mode), theme);
                const gallery = page.locator('.store-image-gallery').first();
                if (await gallery.count()) {
                    await gallery.scrollIntoViewIfNeeded();
                    const image = gallery.locator('img.store-gallery-artwork').first();
                    await expect(image).toBeVisible();
                    await expect.poll(() => image.evaluate(img => img.complete && img.naturalWidth > 0)).toBe(true);
                    expect(await image.evaluate(img => getComputedStyle(img).objectFit)).toBe('contain');
                    expect(await image.evaluate(img => getComputedStyle(img).transform)).toBe('none');
                }
                expect(await page.evaluate(() => document.documentElement.scrollWidth - innerWidth), `${theme} ${width} ${path}`).toBeLessThanOrEqual(1);
                const grid = page.locator('.store-product-grid').first();
                if (await grid.count()) {
                    const columns = await grid.evaluate(el => getComputedStyle(el).gridTemplateColumns.split(' ').length);
                    expect(columns).toBe(width >= 1024 ? 4 : width >= 768 ? 3 : 2);
                    const heights = await grid.locator('.store-product-card').evaluateAll(cards => cards.slice(0, 2).map(card => card.getBoundingClientRect().height));
                    if (heights.length === 2) expect(Math.abs(heights[0] - heights[1])).toBeLessThan(1);
                    await grid.evaluate(el => window.scrollTo(0, el.getBoundingClientRect().top + scrollY - 80));
                }
                await page.screenshot({ path: `${screenshotRoot}/${theme}-${width}-${path.replaceAll('/', '_') || 'home'}.png` });
            }
        }
    }
    expect(errors).toEqual([]);
});

test('desktop crossfade, gallery buttons and keyboard retain one stable frame', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/');
    const gallery = page.locator('[data-product-id="1"] .store-image-gallery');
    const stage = gallery.locator('.store-image-stage');
    await stage.scrollIntoViewIfNeeded();
    await page.locator('[data-product-id="1"]').evaluate(async card => {
        await Promise.all(card.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {})));
    });
    const frame = await stage.boundingBox();
    const position = gallery.locator('.store-gallery-position');
    await expect(position).toHaveText('1 / 3');
    await stage.hover();
    await expect(position).toHaveText('2 / 3');
    await expect.poll(() => gallery.locator('img').nth(1).evaluate(img => getComputedStyle(img).opacity)).toBe('1');
    expect(await stage.boundingBox()).toEqual(frame);
    await position.hover();
    await expect(position).toHaveText('1 / 3');
    await gallery.getByRole('button', { name: 'الصورة التالية' }).click();
    await expect(position).toHaveText('2 / 3');
    await gallery.getByRole('button', { name: 'الصورة التالية' }).press('ArrowLeft');
    await expect(position).toHaveText('3 / 3');
    const single = page.locator('[data-product-id="2"] .store-image-gallery');
    await expect(single.locator('.store-gallery-navigation')).toHaveCount(0);
    await single.hover();
    await expect(single.locator('img')).toHaveClass(/is-selected/);
    await page.goto('/products/quick-demo-lamp');
    const detail = page.locator('.is-detail');
    const dimensions = el => ({ width: el.clientWidth, height: el.clientHeight, top: el.getBoundingClientRect().top + scrollY });
    const before = await detail.locator('.store-image-stage').evaluate(dimensions);
    for (let index = 0; index < 3; index++) {
        await detail.locator('.store-gallery-thumbnails button').nth(index).click();
        await expect(detail.locator('.store-gallery-thumbnails button').nth(index)).toHaveAttribute('aria-pressed', 'true');
        expect(await detail.locator('.store-image-stage').evaluate(dimensions)).toEqual(before);
    }
});

test.describe('mobile touch', () => {
test.use({ hasTouch: true, isMobile: true });
test('touch swipe does not navigate and quick add retains quantities and cart behavior', async ({ page, context }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/');
    const card = page.locator('[data-product-id="1"]');
    const stage = card.locator('.store-image-stage');
    await stage.scrollIntoViewIfNeeded();
    const box = await stage.boundingBox();
    const input = await context.newCDPSession(page);
    const x = box.x + box.width * .2;
    const y = box.y + box.height * .5;
    await input.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
    await input.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: x + 70, y: y + 2 }] });
    await input.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
    await expect(card.locator('.store-gallery-position')).toHaveText('2 / 3');
    await card.locator('.store-image-link').dispatchEvent('click');
    await expect(page).toHaveURL(/\/$/);
    await card.getByRole('button', { name: 'زيادة الكمية' }).click();
    await expect(card.getByLabel('الكمية المحددة')).toHaveText('2');
    await expect(card.locator('.store-quick-add-total')).toContainText('40.00');
    await card.getByRole('button', { name: /أضف .* إلى السلة/ }).click();
    await expect(page.locator('.store-cart-confirmation')).toBeVisible();
    await page.getByRole('link', { name: 'الذهاب إلى السلة' }).click();
    await expect(page.locator('.store-cart-item')).toHaveCount(1);
    await page.reload();
    await expect(page.locator('.store-cart-item')).toHaveCount(1);
});
});
