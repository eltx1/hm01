#!/usr/bin/env node
/*
 * Field decomposition of ad startup on real publisher pages.
 *
 * Opens each URL in a fresh Chromium context (desktop, and a throttled mobile
 * profile), reads the Loader's own local startup trace and the timing of the
 * resources on the critical path, and writes a JSON report plus a Markdown
 * summary.
 *
 * Safety: the browser never sends an ad or bid request. Every ad-serving,
 * bidding, impression and viewability endpoint is aborted before it leaves the
 * browser (libraries such as gpt.js may still download). The time each aborted
 * request was attempted is recorded as "ad request". The Traffic Gate, Turnstile
 * and server verification run exactly as for a normal visitor and are not
 * modified, bypassed or retried by this tool.
 *
 * Usage: node ops/audit/ad-startup-field-trace.mjs <out-dir> <url> [url...]
 */
import { chromium, devices } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

const RUNS = Math.max(1, Math.min(5, Number(process.env.TRACE_RUNS || 3)));
const WAIT_MS = 30000;
const [outDir, ...urls] = process.argv.slice(2);
if (!outDir || urls.length === 0) {
    console.error('usage: ad-startup-field-trace.mjs <out-dir> <url> [url...]');
    process.exit(2);
}
for (const url of urls) {
    const parsed = new URL(url.replace(/^article:/, ''));
    if (parsed.protocol !== 'https:' || parsed.username || parsed.password) throw new Error(`Refusing non-https or credentialed URL: ${url}`);
}

import { classify, isHorus } from './ad-request-classifier.mjs';

// Resources on the critical path, by label.
const KEY_RESOURCES = [
    ['loader', (u) => isHorus(u.hostname) && /hm-loader/.test(u.pathname)],
    ['config', (u) => isHorus(u.hostname) && /\.json$/.test(u.pathname)],
    ['core', (u) => isHorus(u.hostname) && /\/loader\/.*\.js$/.test(u.pathname)],
    ['gate-document', (u) => u.hostname === 'verify.horusmedia.net' && /traffic-gate/.test(u.pathname) && !/\.js$/.test(u.pathname)],
    ['gate-script', (u) => isHorus(u.hostname) && /traffic-gate.*\.js$/.test(u.pathname)],
    ['turnstile-api', (u) => u.hostname === 'challenges.cloudflare.com' && /\/turnstile\/v0\/api\.js/.test(u.pathname)],
    ['turnstile-challenge', (u) => u.hostname === 'challenges.cloudflare.com' && /\/cdn-cgi\/challenge-platform\//.test(u.pathname)],
    ['siteverify', (u) => u.hostname === 'siteverify.horusmedia.net'],
    ['gpt', (u) => /\/tag\/js\/gpt\.js$/.test(u.pathname)],
    ['pubads-impl', (u) => /pubads_impl/.test(u.pathname)],
    ['prebid', (u) => isHorus(u.hostname) && /prebid/.test(u.pathname)],
];

const PROFILES = [
    { name: 'desktop', options: { viewport: { width: 1366, height: 900 } }, network: null, cpu: 1 },
    { name: 'mobile-4g', options: { ...devices['Pixel 5'] }, network: { latency: 150, downloadThroughput: 1_600_000 / 8, uploadThroughput: 750_000 / 8 }, cpu: 4 },
];

async function traceOnce(browser, url, profile, run) {
    const context = await browser.newContext({ ...profile.options, serviceWorkers: 'block', locale: 'en-US' });
    const page = await context.newPage();
    if (profile.network || profile.cpu > 1) {
        const cdp = await context.newCDPSession(page);
        if (profile.network) await cdp.send('Network.emulateNetworkConditions', { offline: false, ...profile.network });
        if (profile.cpu > 1) await cdp.send('Emulation.setCPUThrottlingRate', { rate: profile.cpu });
    }
    const origin = Date.now();
    const at = () => Date.now() - origin;
    const blocked = [];
    const resources = [];
    const hmConsole = [];

    await context.route('**/*', (route) => {
        const requestUrl = route.request().url();
        if (classify(requestUrl) === 'block') {
            const u = new URL(requestUrl);
            blocked.push({ ms: at(), host: u.hostname, path: u.pathname.slice(0, 60) });
            return route.abort('blockedbyclient');
        }
        return route.continue();
    });
    context.on('requestfinished', async (request) => {
        let u;
        try { u = new URL(request.url()); } catch { return; }
        const key = KEY_RESOURCES.find(([, test]) => test(u));
        if (!key) return;
        const end = at();
        const timing = request.timing();
        const duration = timing.responseEnd > 0 ? Math.round(timing.responseEnd) : null;
        resources.push({ resource: key[0], method: request.method(), startMs: duration === null ? null : Math.max(0, end - duration), endMs: end, durationMs: duration });
    });
    const failed = [];
    context.on('requestfailed', (request) => {
        try {
            const u = new URL(request.url());
            if (isHorus(u.hostname) || u.hostname === 'challenges.cloudflare.com') failed.push({ ms: at(), host: u.hostname, path: u.pathname.slice(0, 60), error: String(request.failure()?.errorText || '').slice(0, 60) });
        } catch {}
    });
    const horusRequests = [];
    context.on('request', (request) => {
        try {
            const u = new URL(request.url());
            if (isHorus(u.hostname)) horusRequests.push({ ms: at(), path: u.pathname.slice(0, 60) });
        } catch {}
    });
    page.on('console', (message) => {
        const text = message.text();
        if (text.startsWith('[HM] ')) hmConsole.push({ ms: at(), text: text.slice(0, 120) });
    });

    let status = null;
    let error = null;
    let result_interacted = null;
    try {
        const response = await page.goto(url, { waitUntil: 'commit', timeout: WAIT_MS });
        status = response ? response.status() : null;
        const deadline = Date.now() + WAIT_MS;
        let interacted = null;
        while (Date.now() < deadline) {
            if (interacted === null && at() > 6000 && horusRequests.length === 0) {
                interacted = at();
                await page.mouse.move(200, 300).catch(() => {});
                await page.mouse.wheel(0, 400).catch(() => {});
                await page.mouse.move(260, 360).catch(() => {});
            }
            const done = blocked.some((b) => /\/gampad\/ads|\/pagead\/ads/.test(b.path)) && blocked.length > 0;
            if (done) { await page.waitForTimeout(2500); break; }
            await page.waitForTimeout(250);
        }
        result_interacted = interacted;
    } catch (caught) {
        error = String(caught && caught.message || caught).slice(0, 160);
    }

    let trace = null;
    let navigation = null;
    let page_ = null;
    try {
        page_ = await page.evaluate(() => ({
            title: String(document.title || '').slice(0, 80),
            loaderTags: [...document.querySelectorAll('script[src]')].map((s) => s.src).filter((src) => /horus|hm-loader/i.test(src)).map((src) => src.replace(/\?.*$/, '')).slice(0, 5),
            loaderMarkup: [...document.querySelectorAll('script')].filter((s) => /horus|hm-loader/i.test(s.outerHTML)).map((s) => s.outerHTML.replace(/>[\s\S]*$/, '>').slice(0, 260)).slice(0, 4),
            delayedScripts: document.querySelectorAll('script[type="rocketlazyloadscript"], script[data-rocket-src], script[type="text/plain"][data-src], script[data-cfasync="false"][type="text/plain"], script[type="litespeed/javascript"], script[data-litespeed-src], script[type="pmdelayedscript"], script[data-wpmeteor-src], script[type="delay"]').length,
            loaderGlobal: typeof window.HorusMediaLoader,
            traceApi: typeof (window.HorusMediaLoader && window.HorusMediaLoader.getStartupTrace),
            containers: document.querySelectorAll('[data-hm-placement], [data-horus-placement], .hm-ad, [id^="hm-"]').length,
            gateFrames: document.querySelectorAll('iframe[src*="traffic-gate"]').length,
        }));
    } catch (caught) { page_ = { error: String(caught && caught.message || caught).slice(0, 120) }; }
    try {
        trace = await page.evaluate(() => {
            const loader = window.HorusMediaLoader;
            return loader && typeof loader.getStartupTrace === 'function' ? loader.getStartupTrace() : null;
        });
        navigation = await page.evaluate(() => {
            const entry = performance.getEntriesByType('navigation')[0];
            return entry ? { responseStart: Math.round(entry.responseStart), domInteractive: Math.round(entry.domInteractive), domContentLoaded: Math.round(entry.domContentLoadedEventEnd), load: Math.round(entry.loadEventEnd) } : null;
        });
    } catch (caught) {
        error = error || String(caught && caught.message || caught).slice(0, 160);
    }
    await context.close();
    return { url, profile: profile.name, run, status, error, navigation, page: page_, interactedAtMs: result_interacted, firstHorusRequestMs: horusRequests.length ? horusRequests[0].ms : null, horusRequests: horusRequests.slice(0, 12), failed, trace, resources, blocked: blocked.slice(0, 40), console: hmConsole.slice(0, 80) };
}

// Phase boundaries reported for each run (first occurrence of each Loader phase).
const PHASES = ['Horus init', 'CFG ready', 'CF start', 'CF ready', 'CF token', 'CF verify', 'CF pass', 'Privacy ready', 'Core ready', 'Horus start', 'GPT load', 'GPT fetched', 'GPT ready', 'GPT call', 'GPT request'];

function firstPhase(trace, phase) {
    const event = (trace?.events || []).find((e) => e.phase === phase);
    return event ? event.ms : null;
}

function summarize(results) {
    const rows = results.map((r) => {
        const row = { url: r.url, profile: r.profile, run: r.run, status: r.status, error: r.error };
        for (const phase of PHASES) row[phase] = firstPhase(r.trace, phase);
        const adRequest = r.blocked.find((b) => /\/gampad\/ads|\/pagead\/ads/.test(b.path));
        row['ad request'] = adRequest ? adRequest.ms : null;
        row.rejected = (r.trace?.events || []).some((e) => ['CF reject', 'CF error', 'CF timeout'].includes(e.phase));
        return row;
    });
    const median = (values) => {
        const list = values.filter((v) => typeof v === 'number').sort((a, b) => a - b);
        return list.length ? list[Math.floor((list.length - 1) / 2)] : null;
    };
    const groups = {};
    for (const row of rows) (groups[`${row.url} · ${row.profile}`] ||= []).push(row);
    const segments = [
        ['Page → Loader start', null, 'Horus init'],
        ['Loader → gate frame', 'Horus init', 'CF start'],
        ['Turnstile solve (start → token)', 'CF start', 'CF token'],
        ['Server verification (token → PASS)', 'CF token', 'CF pass'],
        ['PASS → ad scan', 'CF pass', 'Horus start'],
        ['Ad scan → GPT ready', 'Horus start', 'GPT ready'],
        ['GPT ready → ad request', 'GPT ready', 'ad request'],
        ['Total to first ad request', null, 'ad request'],
    ];
    let md = '# Ad startup field trace\n\nAd and bid requests were aborted in the browser; no ad was served. Times are milliseconds from navigation.\n\n';
    for (const [name, list] of Object.entries(groups)) {
        md += `## ${name}\n\n| Segment | Median ms | Runs |\n| --- | ---: | --- |\n`;
        for (const [label, from, to] of segments) {
            const values = list.map((row) => (row[to] === null || (from && row[from] === null)) ? null : row[to] - (from ? row[from] : 0));
            md += `| ${label} | ${median(values) ?? '—'} | ${values.map((v) => v ?? '—').join(', ')} |\n`;
        }
        const notes = list.filter((row) => row.error || row.rejected || row.status !== 200).map((row) => `run ${row.run}: status ${row.status}${row.rejected ? ', gate did not pass' : ''}${row.error ? `, ${row.error}` : ''}`);
        if (notes.length) md += `\nNotes: ${notes.join('; ')}\n`;
        md += '\n';
    }
    return { rows, markdown: md };
}

function logRun(result) {
    const names = [...new Set(result.resources.map((r) => r.resource))].join(',') || 'none';
    const phases = (result.trace?.events || []).map((e) => `${e.phase}@${e.ms}`).slice(0, 30).join(' | ') || 'no trace';
    process.stdout.write(`RUN ${result.profile}#${result.run} status=${result.status} interactedAt=${result.interactedAtMs} firstHorusRequest=${result.firstHorusRequestMs} page=${JSON.stringify(result.page)} resources=${names} blocked=${result.blocked.length} hmConsole=${result.console.length}\n  phases: ${phases}\n  horus: ${result.horusRequests.map((r) => `${r.path}@${r.ms}`).join(' ; ') || 'none'}\n`);
    if (result.failed.length) process.stdout.write(`  failed: ${result.failed.map((f) => `${f.host}${f.path} ${f.error}@${f.ms}`).join(' ; ')}\n`);
    if (result.blocked.length) process.stdout.write(`  blocked: ${result.blocked.slice(0, 6).map((b) => `${b.host}${b.path}@${b.ms}`).join(' ; ')}\n`);
    if (!result.trace && result.console.length) process.stdout.write(`  console: ${result.console.slice(0, 12).map((c) => c.text).join(' | ')}\n`);
}

// "article:<home>" means: open the home page once (ads aborted) and trace the
// first same-site link that looks like an article, since articles carry the
// in-content placements publishers complain about.
async function resolveArticle(browser, home) {
    const context = await browser.newContext({ viewport: { width: 1366, height: 900 }, serviceWorkers: 'block' });
    await context.route('**/*', (route) => (classify(route.request().url()) === 'block' ? route.abort('blockedbyclient') : route.continue()));
    const page = await context.newPage();
    try {
        await page.goto(home, { waitUntil: 'domcontentloaded', timeout: 30000 });
        const host = new URL(home).hostname;
        const links = await page.evaluate((origin) => [...document.querySelectorAll('a[href]')]
            .map((a) => a.href).filter((href) => href.startsWith(origin)), new URL(home).origin);
        const skip = /\/(category|tag|tags|author|page|search|wp-admin|wp-login|feed|about|contact|privacy|terms)(\/|$)|#/i;
        // Static files are never articles; game/detail pages often use ?id=N.
        const asset = /\.(css|js|mjs|json|xml|txt|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|mp4|webm|pdf|zip)$/i;
        const candidates = [...new Set(links)].filter((href) => {
            const path = new URL(href).pathname;
            const u = new URL(href);
            return u.hostname === host && !skip.test(href) && !asset.test(path)
                && ((path.length > 12 && /[-\d]/.test(path)) || /^\?[a-z_]*id=\d+$/i.test(u.search));
        }).sort((a, b) => new URL(b).pathname.length - new URL(a).pathname.length);
        return candidates[0] || null;
    } finally {
        await context.close();
    }
}

const browser = await chromium.launch();
const results = [];
try {
    for (let i = 0; i < urls.length; i += 1) {
        if (!urls[i].startsWith('article:')) continue;
        const home = urls[i].slice('article:'.length);
        const article = await resolveArticle(browser, home);
        process.stdout.write(`ARTICLE ${home} -> ${article || 'none found, using home'}\n`);
        urls[i] = article || home;
    }
    for (const url of urls) {
        for (const profile of PROFILES) {
            for (let run = 1; run <= RUNS; run += 1) {
                const result = await traceOnce(browser, url, profile, run);
                logRun(result);
                results.push(result);
            }
        }
    }
} finally {
    await browser.close();
}
mkdirSync(outDir, { recursive: true });
const summary = summarize(results);
writeFileSync(join(outDir, 'ad-startup-trace.json'), JSON.stringify({ generatedAt: new Date().toISOString(), runs: RUNS, results, rows: summary.rows }, null, 2));
writeFileSync(join(outDir, 'ad-startup-summary.md'), summary.markdown);
process.stdout.write(summary.markdown);
