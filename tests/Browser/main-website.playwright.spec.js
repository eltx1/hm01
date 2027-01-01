import { test, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

const site = new URL('../../website/', import.meta.url);
const policy = (await readFile(new URL('_headers', site), 'utf8')).match(/Content-Security-Policy: (.*)/)[1];
const mime = { html: 'text/html', js: 'text/javascript', css: 'text/css', png: 'image/png', webmanifest: 'application/manifest+json' };
const origin = 'https://horusmedia.net';

test.beforeEach(async ({ page }) => {
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        expect(url.origin).toBe(origin);
        const path = url.pathname.slice(1) + (url.pathname.endsWith('/') ? 'index.html' : '');
        const body = await readFile(new URL(path, site));
        await route.fulfill({
            body,
            contentType: mime[path.split('.').pop()],
            headers: { 'Content-Security-Policy': policy },
        });
    });
});

test('canonical pages render under the production policy without third-party requests or overflow', async ({ page }) => {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', event => { if (event.type() === 'error') errors.push(event.text()); });
    await page.emulateMedia({ reducedMotion: 'reduce' });
    for (const path of ['/', '/ar/', '/publishers/', '/lord-ai/', '/terms/', '/privacy/', '/publisher-terms/']) {
        await page.goto(origin + path);
        await expect(page.locator('link[rel=canonical]')).toHaveAttribute('href', origin + path);
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await expect(page.locator('.sign-in')).toHaveAttribute('href', 'https://app.horusmedia.net/login');
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
    }
    expect(errors).toEqual([]);
});

test('motion starts still with reduced motion, can be resumed, and remains controllable in Arabic', async ({ page }) => {
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await page.goto(origin + '/');
    await expect(page.locator('.orbit-fallback')).toBeHidden();
    const play = page.getByRole('button', { name: 'Play animation' });
    await play.click();
    await page.getByRole('button', { name: 'Pause animation' }).click();
    await expect(play).toBeVisible();
    await page.locator('.language').click();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await expect(page.getByRole('button', { name: 'تشغيل الحركة' })).toBeVisible();
    await expect(page.locator('#lord-ai a[href="https://lordai.net/"]')).toBeVisible();
    await page.locator('.language').click();
    await expect(page).toHaveURL(origin + '/');
});

test('calculator distinguishes zero revenue from missing or invalid impressions', async ({ page }) => {
    await page.goto(origin + '/publishers/');
    const result = page.locator('output');
    await page.locator('#revenue').fill('250');
    await expect(result).toHaveText(/Enter both/);
    await page.locator('#impressions').fill('100000');
    await expect(result).toHaveText('Your eCPM is $2.50.');
    await page.locator('#revenue').fill('0');
    await expect(result).toHaveText('Your eCPM is $0.00.');
    for (const input of ['0', '-3', '0.5']) {
        await page.locator('#impressions').fill(input);
        await expect(result).toHaveText(/Check the amounts/);
    }
});

test('copy uses only the selected public example and handles a denied clipboard', async ({ page }) => {
    await page.addInitScript(() => {
        Object.defineProperty(navigator, 'clipboard', {
            value: { writeText: async text => {
                if (window.lastCopy) throw new DOMException('Blocked', 'NotAllowedError');
                window.lastCopy = text;
            } },
        });
    });
    await page.goto(origin + '/lord-ai/');
    const prompt = page.locator('.prompt').nth(1);
    await prompt.getByRole('button').click();
    await expect(prompt.getByRole('status')).toHaveText('Prompt copied.');
    expect(await page.evaluate(() => window.lastCopy)).toBe(await prompt.locator('blockquote').textContent());
    await prompt.getByRole('button').click();
    await expect(prompt.getByRole('status')).toContainText('copy it manually');
});

test.describe('with scripts blocked', () => {
    test.use({ javaScriptEnabled: false });
    test('public content, ad preview, destinations and guidance stay usable', async ({ page }) => {
        await page.goto(origin + '/');
        await expect(page.locator('.orbit-fallback')).toBeVisible();
        await expect(page.locator('[data-motion]')).toBeHidden();
        await page.locator('label[for=native]').click();
        await expect(page.locator('.placement p.sponsored')).toBeVisible();
        await expect(page.locator('.placement p.banner')).toBeHidden();
        await page.locator('#main-menu a[href="/lord-ai/"]').click();
        await expect(page.locator('.prompt blockquote')).toHaveCount(3);
        await expect(page.locator('[data-copy]').first()).toBeHidden();
        await page.locator('#main-menu a[href="/publishers/"]').click();
        await expect(page.locator('[data-calculator]')).toBeHidden();
        await expect(page.locator('.equation')).toBeVisible();
        await page.locator('summary').first().click();
        await expect(page.locator('details p').first()).toBeVisible();
    });
});
