import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';

const manifest = JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
const css = readFileSync(`public/build/${manifest['resources/css/app.css'].file}`, 'utf8');

function image(width, height, color) {
    const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}"><rect width="100%" height="100%" fill="#f2eee8"/><rect x="8" y="8" width="${width - 16}" height="${height - 16}" rx="12" fill="${color}"/><circle cx="${width / 2}" cy="${height / 2}" r="${Math.min(width, height) / 4}" fill="#f7f4ec"/></svg>`;
    return `data:image/svg+xml,${encodeURIComponent(svg)}`;
}

test('portrait, landscape, and square product images stay uncropped on mobile and desktop', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const ratios = [
        { name: 'portrait', width: 600, height: 900, color: '#3b1877' },
        { name: 'landscape', width: 900, height: 600, color: '#8261ad' },
        { name: 'square', width: 700, height: 700, color: '#a48860' },
    ];
    const cards = ratios.map(item => `<article class="store-product-card"><a class="store-product-media"><img class="store-product-image" src="${image(item.width, item.height, item.color)}" alt="${item.name}"></a></article>`).join('');
    const galleryImages = ratios.map((item, index) => `<img class="store-gallery-current" src="${image(item.width, item.height, item.color)}" alt="${item.name}" ${index ? 'style="display:none"' : ''}>`).join('');

    for (const viewportWidth of [375, 768, 1440, 1920]) {
        await page.setViewportSize({ width: viewportWidth, height: 900 });
        for (const theme of ['moonlight', 'midnight', 'eclipse']) {
            await page.setContent(`<html data-store-theme="${theme}" dir="rtl"><head><style>${css}</style></head><body class="storefront-body"><main style="max-width:1100px;margin:auto;padding:16px"><div class="store-gallery"><div class="store-gallery-main">${galleryImages}</div><div class="store-gallery-thumbs">${ratios.map(item => `<button class="store-gallery-thumb"><img src="${image(item.width, item.height, item.color)}" alt="${item.name}"></button>`).join('')}</div></div><div class="store-product-grid">${cards}</div></main></body></html>`);

            for (const [index, item] of ratios.entries()) {
                await page.locator('.store-gallery-current').evaluateAll((images, active) => images.forEach((element, imageIndex) => { element.style.display = imageIndex === active ? 'block' : 'none'; }), index);
                const gallery = page.locator('.store-gallery-current').nth(index);
                await expect(gallery).toBeVisible();
                await gallery.evaluate(element => { element.style.setProperty('--image-ratio', element.naturalWidth / element.naturalHeight); });
                const result = await gallery.evaluate(element => ({
                    naturalRatio: element.naturalWidth / element.naturalHeight,
                    renderedRatio: element.getBoundingClientRect().width / element.getBoundingClientRect().height,
                    fit: getComputedStyle(element).objectFit,
                    height: element.getBoundingClientRect().height,
                }));
                expect(Math.abs(result.renderedRatio - result.naturalRatio), `${theme}/${viewportWidth}/${item.name}: ${JSON.stringify(result)}`).toBeLessThan(0.02);
                expect(result.fit).toBe('contain');
                expect(result.height).toBeLessThanOrEqual(630);

                const card = page.locator('.store-product-card .store-product-image').nth(index);
                const cardResult = await card.evaluate(element => ({ fit: getComputedStyle(element).objectFit, mediaRatio: element.parentElement.getBoundingClientRect().width / element.parentElement.getBoundingClientRect().height, imageHeight: element.getBoundingClientRect().height }));
                expect(cardResult.fit).toBe('contain');
                expect(Math.abs(cardResult.mediaRatio - 1)).toBeLessThan(0.02);
                expect(cardResult.imageHeight).toBeGreaterThan(0);
            }
            const columns = await page.locator('.store-product-grid').evaluate(element => getComputedStyle(element).gridTemplateColumns.split(' ').length);
            expect(columns).toBe(viewportWidth < 768 ? 2 : viewportWidth < 1200 ? 3 : 4);
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewportWidth + 1);
            await page.screenshot({ path: `storage/app/playwright/image-ratios-${theme}-${viewportWidth}.png`, fullPage: true });
        }
    }
});
