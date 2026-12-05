#!/usr/bin/env node
/*
 * Ad startup waterfall from Google PageSpeed Insights (Lighthouse run by Google).
 *
 * Google's own lab browser opens the page (mobile throttling, and desktop) and
 * reports every network request with its start and end time. This script keeps
 * only the requests on the ad startup path (Horus Loader, config, Traffic Gate,
 * Turnstile, server verification, GPT, Prebid, the first ad request and the
 * first creative) so the delay can be split into phases without touching the
 * gate or any Horus setting.
 *
 * Usage: node ops/audit/pagespeed-ad-waterfall.mjs <url|article:home> [...]
 */

const API = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
const inputs = process.argv.slice(2);
if (inputs.length === 0) {
    console.error('usage: pagespeed-ad-waterfall.mjs <url|article:home> [...]');
    process.exit(2);
}

async function firstArticle(home) {
    const response = await fetch(home, { headers: { 'user-agent': 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36' } });
    const html = await response.text();
    const origin = new URL(home).origin;
    const skip = /\/(category|tag|tags|author|page|search|wp-admin|wp-login|feed|about|contact|privacy|terms)(\/|$)|#/i;
        // Static files are never articles; game/detail pages often use ?id=N.
        const asset = /\.(css|js|mjs|json|xml|txt|png|jpe?g|gif|webp|avif|svg|ico|woff2?|ttf|mp4|webm|pdf|zip)$/i;
    const links = [...html.matchAll(/href="([^"]+)"/g)].map((m) => { try { return new URL(m[1], origin).href; } catch { return null; } })
        .filter((href) => { if (!href || !href.startsWith(origin) || skip.test(href)) return false; const u = new URL(href); if (asset.test(u.pathname)) return false;
            return (u.pathname.length > 12 && /[-\d]/.test(u.pathname)) || /^\?[a-z_]*id=\d+$/i.test(u.search); });
    return [...new Set(links)].sort((a, b) => new URL(b).pathname.length - new URL(a).pathname.length)[0] || home;
}

const LABELS = [
    ['page', (u, page) => u.href.split('#')[0] === page],
    ['hm-loader', (u) => /horusmedia\.net$/.test(u.hostname) && /hm-loader/.test(u.pathname)],
    ['horus-config', (u) => /horusmedia\.net$/.test(u.hostname) && /\.json$/.test(u.pathname)],
    ['horus-core', (u) => /horusmedia\.net$/.test(u.hostname) && /\/loader\/.*\.js$/.test(u.pathname)],
    ['gate-document', (u) => u.hostname === 'verify.horusmedia.net' && !/\.js$/.test(u.pathname)],
    ['gate-script', (u) => /horusmedia\.net$/.test(u.hostname) && /traffic-gate.*\.js$/.test(u.pathname)],
    ['turnstile-api', (u) => u.hostname === 'challenges.cloudflare.com' && /api\.js/.test(u.pathname)],
    ['turnstile-challenge', (u) => u.hostname === 'challenges.cloudflare.com' && /challenge-platform/.test(u.pathname)],
    ['siteverify', (u) => u.hostname === 'siteverify.horusmedia.net'],
    ['prebid', (u) => /horusmedia\.net$/.test(u.hostname) && /prebid/.test(u.pathname)],
    ['gpt.js', (u) => /\/tag\/js\/gpt\.js$/.test(u.pathname)],
    ['pubads_impl', (u) => /pubads_impl/.test(u.pathname)],
    ['AD REQUEST', (u) => /\/gampad\/ads/.test(u.pathname)],
    ['adsense-request', (u) => /\/pagead\/ads/.test(u.pathname)],
    ['creative', (u) => /tpc\.googlesyndication\.com$|googlesyndication\.com$/.test(u.hostname) && /simgad|sadbundle|safeframe|\/pagead\/imgad/.test(u.pathname)],
];

async function run(url, strategy) {
    const query = new URLSearchParams({ url, strategy, category: 'performance' });
    if (process.env.PSI_API_KEY) query.set('key', process.env.PSI_API_KEY);
    const response = await fetch(`${API}?${query}`);
    const body = await response.json();
    if (!response.ok) return { url, strategy, error: `${response.status} ${body?.error?.message || ''}`.slice(0, 200) };
    const lh = body.lighthouseResult || {};
    const items = lh.audits?.['network-requests']?.details?.items || [];
    const page = lh.finalDisplayedUrl || lh.finalUrl || url;
    const rows = [];
    const seen = {};
    for (const item of items) {
        let u;
        try { u = new URL(item.url); } catch { continue; }
        const label = LABELS.find(([, test]) => test(u, page));
        if (!label) continue;
        const name = label[0];
        seen[name] = (seen[name] || 0) + 1;
        if (seen[name] > (name === 'turnstile-challenge' ? 3 : 2)) continue;
        const start = item.networkRequestTime ?? item.startTime ?? null;
        const end = item.networkEndTime ?? item.endTime ?? null;
        rows.push({ name, start: start === null ? null : Math.round(start), end: end === null ? null : Math.round(end), status: item.statusCode, kb: Math.round((item.transferSize || 0) / 1024), host: u.hostname });
    }
    rows.sort((a, b) => (a.start ?? 0) - (b.start ?? 0));
    const metrics = lh.audits?.metrics?.details?.items?.[0] || {};
    return { url: page, strategy, rows, fcp: Math.round(metrics.firstContentfulPaint || 0), lcp: Math.round(metrics.largestContentfulPaint || 0), runWarnings: (lh.runWarnings || []).slice(0, 3) };
}

let markdown = '# PageSpeed ad startup waterfall\n\nGoogle Lighthouse lab run. Times are ms from navigation start.\n\n';
for (const input of inputs) {
    const url = input.startsWith('article:') ? await firstArticle(input.slice(8)) : input;
    for (const strategy of ['mobile', 'desktop']) {
        let result;
        try { result = await run(url, strategy); } catch (error) { result = { url, strategy, error: String(error.message || error).slice(0, 200) }; }
        markdown += `## ${result.url} · ${strategy}\n\n`;
        if (result.error) { markdown += `Error: ${result.error}\n\n`; continue; }
        markdown += `FCP ${result.fcp} ms · LCP ${result.lcp} ms${result.runWarnings.length ? ` · warnings: ${result.runWarnings.join(' | ')}` : ''}\n\n| Request | Start | End | Status | KB | Host |\n| --- | ---: | ---: | ---: | ---: | --- |\n`;
        for (const row of result.rows) markdown += `| ${row.name} | ${row.start ?? '—'} | ${row.end ?? '—'} | ${row.status ?? '—'} | ${row.kb} | ${row.host} |\n`;
        markdown += '\n';
    }
}
process.stdout.write(markdown);
