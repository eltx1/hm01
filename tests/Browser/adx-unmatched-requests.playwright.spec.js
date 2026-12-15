import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

// These are actual Blade renders from AdExchangeUnmatchedRequestsTest, generated
// with HORUS_UI_FIXTURES=1. All data is synthetic and all browser requests stay local.
const root = process.cwd();
const manifest = JSON.parse(readFileSync(path.join(root, 'public/build/manifest.json'), 'utf8'));
const styles = [...new Set([manifest['resources/css/app.css'].file, ...(manifest['resources/js/app.js'].css || [])])];
const types = { '.css': 'text/css', '.js': 'application/javascript', '.svg': 'image/svg+xml', '.png': 'image/png', '.webp': 'image/webp', '.woff2': 'font/woff2' };

async function open(page, name) {
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/preview') return route.fulfill({
            contentType: 'text/html',
            body: readFileSync(path.join(root, `storage/framework/testing/adx-unmatched/${name}.html`), 'utf8'),
        });
        if (url.pathname === '/fixture.css') return route.fulfill({ contentType: 'text/css', body: styles.map(file => `@import url("/build/${file}");`).join('\n') });
        if (url.pathname === '/fixture.js') return route.fulfill({ contentType: 'application/javascript', body: `import '/build/${manifest['resources/js/app.js'].file}';` });
        if (/^\/(assets|build)\//.test(url.pathname) && !url.pathname.includes('..')) {
            let body;
            try {
                body = readFileSync(path.join(root, 'public', url.pathname));
            } catch {
                return route.fulfill({ status: 204 });
            }
            return route.fulfill({ contentType: types[path.extname(url.pathname)] || 'application/octet-stream', body });
        }
        return route.fulfill({ status: 204 });
    });
    // Both themes are checked starting from dark; client workspaces otherwise open in light.
    await page.addInitScript(() => { try { if (!localStorage.getItem('hm:dashboard:theme')) localStorage.setItem('hm:dashboard:theme', 'dark'); } catch { /* storage may be blocked */ } });
    await page.goto('http://localhost/preview');
    await expect(page.locator('#main-content')).toBeVisible();
}

const unfilled = 'Unfilled impressions';
const scopedUnfilled = 'Unfilled impressions (ad unit, all sites)';
const unmatched = 'Ad Exchange unmatched requests';
const requests = 'Ad Exchange total requests';
const fill = 'Ad Exchange fill rate';
const defaultLabels = ['Impressions', 'Clicks', 'CTR', 'CPM (eCPM)', 'Active View', unmatched, scopedUnfilled];
for (const name of ['publisher', 'publisher-legacy', 'admin', 'website']) {
    test(`${name}: true unfilled impressions remain visible with truthful missing values in both themes`, async ({ page }, info) => {
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await open(page, name);
        const publisher = name.startsWith('publisher');
        const cards = page.locator(publisher ? '.publisher-ad-metrics' : '.report-quality-metrics');
        const card = cards.locator('article').filter({ has: page.getByText(scopedUnfilled, { exact: true }) });
        await expect(card).toHaveCount(1);
        await expect(card.locator('strong')).toHaveText(publisher ? 'Unavailable' : '—');
        await expect(cards.getByText(unmatched, { exact: true })).toBeVisible();
        const unmatchedCard = cards.locator('article').filter({ has: page.getByText(unmatched, { exact: true }) });
        await expect(unmatchedCard.locator('strong')).toHaveText(name === 'publisher-legacy' ? 'Unavailable' : '20');
        await expect(page.locator('.report-unmatched-help')).toContainText('Unfilled impressions are a source-reported metric');
        await expect(page.locator('.report-unmatched-help')).toContainText('Missing dates remain unavailable, never estimated from requests');
        const caption = publisher ? 'Daily publisher performance' : name === 'website' ? 'Website daily performance' : 'Daily admin performance';
        const details = page.locator(`[aria-label="${caption}"]`);
        for (const metric of [requests, fill]) {
            await expect(cards.getByText(metric, { exact: true })).toHaveCount(0);
        }
        if (page.viewportSize().width >= 1280) {
            const table = details.locator('table');
            expect(await table.evaluate(t => t.offsetWidth - t.parentElement.clientWidth)).toBeLessThanOrEqual(1);
        }
        const mobile = name !== 'admin' && page.viewportSize().width <= 600;
        const dailyRows = details.locator(mobile ? '.publisher-report-mobile-row' : 'tbody tr');
        const cells = mobile ? 'dd' : 'td';
        const first = dailyRows.nth(name === 'admin' ? 0 : 1).locator(cells);
        const second = dailyRows.nth(name === 'admin' ? 1 : 0).locator(cells);
        await expect(first.nth(7)).toHaveText('120');
        await expect(first.nth(8)).toHaveText('58.33%');
        await expect(second.nth(7)).toHaveText(name === 'publisher-legacy' ? 'Unavailable' : '100');
        await expect(second.nth(8)).toHaveText(name === 'publisher-legacy' ? 'Unavailable' : '70.00%');
        if (mobile) {
            for (const row of await details.locator('.publisher-report-mobile-row').all()) {
                await expect(row.locator('dt')).toHaveText([...defaultLabels, requests, fill]);
                await expect(row.locator('dd').nth(6)).toHaveText('Unavailable');
            }
        } else {
            await expect(details.getByRole('columnheader', { name: requests, exact: true })).toBeVisible();
            await expect(details.getByRole('columnheader', { name: fill, exact: true })).toBeVisible();
            await expect(details.getByRole('columnheader', { name: scopedUnfilled, exact: true })).toBeVisible();
            await expect(details.getByRole('columnheader', { name: unmatched, exact: true })).toBeVisible();
            for (const row of await details.locator('tbody tr').all()) {
                await expect(row.locator('td').nth(6)).toHaveText(name === 'admin' ? '—' : 'Unavailable');
            }
        }
        for (const theme of ['dark', 'light']) {
            await expect(page.locator('html')).toHaveAttribute('data-hm-theme', theme);
            await expect(card).toBeVisible();
            const overflow = await page.evaluate(() => ({ width: document.documentElement.scrollWidth, viewport: innerWidth }));
            expect(overflow.width).toBeLessThanOrEqual(overflow.viewport + 1);
            const bounds = await card.boundingBox();
            expect(bounds.x).toBeGreaterThanOrEqual(-1);
            expect(bounds.x + bounds.width).toBeLessThanOrEqual(page.viewportSize().width + 1);
            await page.screenshot({ path: info.outputPath(`reports-unfilled-${name}-${theme}.png`), fullPage: true });
            if (theme === 'dark') await page.getByRole('button', { name: 'Switch to White Mode' }).click();
        }
        await page.getByText('Customize columns', { exact: false }).click();
        await expect(page.getByLabel(unmatched, { exact: true })).toBeChecked();
        await expect(page.getByLabel(unfilled, { exact: true })).toBeChecked();
        const [download] = await Promise.all([
            page.waitForRequest(request => new URL(request.url()).searchParams.get('export') === 'csv'),
            page.getByRole('button', { name: 'Download CSV' }).click(),
        ]);
        const query = new URL(download.url()).searchParams;
        expect(query.getAll('metrics[]')).toContain('ad_exchange_unmatched_requests');
        expect(query.getAll('metrics[]')).toContain('unfilled_impressions');
        expect(query.getAll('metrics[]')).toContain('ad_exchange_total_requests');
        expect(query.getAll('metrics[]')).toContain('ad_exchange_fill_rate_bp');
        expect(errors).toEqual([]);
    });
}

for (const name of ['publisher', 'admin', 'website']) {
    test(`${name}: explicit detail selection preserves both distinct default KPIs`, async ({ page }) => {
        await open(page, `${name}-unmatched`);
        const publisher = name === 'publisher';
        const cards = page.locator(publisher ? '.publisher-ad-metrics' : '.report-quality-metrics');
        await expect(cards.getByText(scopedUnfilled, { exact: true })).toBeVisible();
        await expect(cards.getByText(unmatched, { exact: true })).toBeVisible();
        const caption = publisher ? 'Daily publisher performance' : name === 'website' ? 'Website daily performance' : 'Daily admin performance';
        const details = page.locator(`[aria-label="${caption}"]`);
        if (name !== 'admin' && page.viewportSize().width <= 600) {
            await expect(details.locator('.publisher-report-mobile-row dt')).toHaveText([unmatched, unmatched]);
            await expect(details.locator('.publisher-report-mobile-row dd')).toHaveText(['0', '20']);
        } else {
            await expect(details.getByRole('columnheader', { name: unmatched, exact: true })).toBeVisible();
            await expect(details.getByRole('columnheader', { name: scopedUnfilled, exact: true })).toHaveCount(0);
            const values = await details.locator('tbody tr td:first-of-type').allTextContents();
            expect(values.sort()).toEqual(['0', '20']);
        }
        await page.getByText('Customize columns', { exact: false }).click();
        await expect(page.getByLabel(unmatched, { exact: true })).toBeChecked();
        await expect(page.getByLabel(unfilled, { exact: true })).not.toBeChecked();
        await expect(page.getByLabel(requests, { exact: true })).not.toBeChecked();
        await expect(page.getByLabel(fill, { exact: true })).not.toBeChecked();
    });
}

for (const name of ['directory', 'directory-mixed', 'directory-mixed-selected']) {
    test(`${name}: website directory preserves unfilled and all distinct source values`, async ({ page }, info) => {
        await open(page, name);
        const cards = page.locator('.admin-website-card');
        const adx = cards.filter({ has: page.getByRole('heading', { name: 'Synthetic request website', exact: true }) });
        const unfilledValue = adx.locator('dl > div').filter({ has: page.getByText(scopedUnfilled, { exact: true }) }).locator('dd');
        await expect(unfilledValue).toHaveText('Unavailable');
        const selected = name.endsWith('-selected');
        await expect(adx.locator('dt')).toHaveText(selected ? [unmatched, scopedUnfilled] : defaultLabels);
        if (selected) {
            await expect(adx.locator('dd')).toHaveText(['20', 'Unavailable']);
        }
        if (name.includes('mixed')) {
            const other = cards.filter({ has: page.getByRole('heading', { name: 'Synthetic other-source website', exact: true }) });
            await expect(other.locator('dl > div').filter({ has: page.getByText(unfilled, { exact: true }) }).locator('dd')).toHaveText('9');
            if (selected) await expect(other.locator('dd')).toHaveText(['Unavailable', '9']);
        }
        for (const theme of ['dark', 'light']) {
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
            await page.screenshot({ path: info.outputPath(`reports-unfilled-${name}-${theme}.png`), fullPage: true });
            if (theme === 'dark') await page.getByRole('button', { name: 'Switch to White Mode' }).click();
        }
    });
}

for (const name of ['publisher', 'admin']) {
    test(`${name}: Website splits daily rows only after Apply`, async ({ page }) => {
        const publisher = name === 'publisher';
        await open(page, name);
        await page.getByText('Customize columns', { exact: false }).click();
        const website = page.getByRole('checkbox', { name: 'Website', exact: true });
        await expect(website).not.toBeChecked();
        await website.check();
        const [apply] = await Promise.all([
            page.waitForRequest(request => new URL(request.url()).searchParams.getAll('metrics[]').includes('website')),
            page.getByRole('button', { name: publisher ? 'Apply columns' : 'Update report', exact: true }).click(),
        ]);
        expect(new URL(apply.url()).searchParams.getAll('metrics[]')).toHaveLength(10);
    });

    test(`${name}: Website splits daily rows only and survives shortcuts and CSV`, async ({ page }, info) => {
        const publisher = name === 'publisher';
        await open(page, name + '-sites');
        const website = page.getByRole('checkbox', { name: 'Website', exact: true });
        const caption = publisher ? 'Daily publisher performance' : 'Daily admin performance';
        const daily = page.locator(`[aria-label="${caption}"]`);
        const labels = publisher
            ? ['request-fixture.example', 'request-fixture.example', 'second-publisher-site.example']
            : ['another-organization.example', 'request-fixture.example', 'second-publisher-site.example', 'request-fixture.example'];
        if (publisher && page.viewportSize().width <= 600) {
            const items = daily.locator('.publisher-report-mobile-row .report-website');
            await expect(items.locator('dt')).toHaveText(['Website', 'Website', 'Website']);
            await expect(items.locator('dd')).toHaveText(labels);
        } else {
            await expect(daily.locator('thead th').nth(1)).toHaveText('Website');
            await expect(daily.locator('tbody td:first-of-type')).toHaveText(labels);
            await expect(daily.locator('thead th').nth(2)).toHaveText('Impressions');
        }
        await expect(page.locator('.report-performance-table:not(.report-performance-table--date) .report-website')).toHaveCount(0);
        await expect(page.locator('.report-quality-metrics, .publisher-ad-metrics').getByText('Website', { exact: true })).toHaveCount(0);
        const shortcut = page.getByRole('navigation', { name: 'Quick reporting periods' }).getByRole('link', { name: 'Yesterday', exact: true });
        expect(new URL(await shortcut.getAttribute('href')).searchParams.get('metrics[0]')).toBe('website');
        for (const theme of ['dark', 'light']) {
            await expect(page.locator('html')).toHaveAttribute('data-hm-theme', theme);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1)).toBe(true);
            await page.screenshot({ path: info.outputPath(`reports-daily-sites-${name}-${theme}.png`), fullPage: true });
            if (theme === 'dark') await page.getByRole('button', { name: 'Switch to White Mode' }).click();
        }
        await page.getByText('Customize columns', { exact: false }).click();
        await expect(website).toBeChecked();
        const [download] = await Promise.all([
            page.waitForRequest(request => new URL(request.url()).searchParams.get('export') === 'csv'),
            page.getByRole('button', { name: 'Download CSV' }).click(),
        ]);
        expect(new URL(download.url()).searchParams.getAll('metrics[]')).toContain('website');
    });
}
