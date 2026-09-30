import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: './tests/Browser',
    outputDir: './storage/app/playwright',
    fullyParallel: false,
    reporter: 'line',
    use: {
        baseURL: process.env.PLAYWRIGHT_BASE_URL ?? 'http://127.0.0.1:8000',
        channel: 'msedge',
        locale: 'ar-SY',
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
});
