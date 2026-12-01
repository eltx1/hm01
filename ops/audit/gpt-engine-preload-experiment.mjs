#!/usr/bin/env node
/*
 * Lab experiment: does downloading GPT's engine (pubads_impl) during
 * verification shorten the time from verified PASS to "GPT ready"?
 *
 * A synthetic page (served locally, no publisher, no ad slots) reproduces the
 * Loader's order: GPT is preloaded at start, a fixed "verification" wait
 * follows, then GPT runs. Variant "engine" also downloads pubads_impl during
 * the wait. Nothing defines a slot or calls display, and every ad/bid request
 * is aborted, so no ad request is possible.
 *
 * Reports per variant: ms from PASS to googletag.apiReady, pubads_impl request
 * count (a value above 1 means the preload was not reused), and the request
 * mode GPT uses for its engine.
 */
import { chromium } from '@playwright/test';
import { classify } from './ad-request-classifier.mjs';

const RUNS = Number(process.env.EXPERIMENT_RUNS || 3);
const VERIFY_MS = 2000;
const GPT = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';
const ORIGIN = 'https://horus-lab.example';

const page = (variant) => `<!doctype html><html><head><meta charset="utf-8">
<link rel="preload" as="script" href="${GPT}" crossorigin="anonymous">
<script>
window.__lab = { start: performance.now() };
window.googletag = window.googletag || { cmd: [] };
async function prepareEngine() {
  // Read GPT's bytes (already preloaded) to find the engine URL, then download it without running it.
  const text = await (await fetch('${GPT}', { mode: 'cors', credentials: 'omit' })).text();
  const match = text.match(/https:\\/\\/securepubads\\.g\\.doubleclick\\.net\\/pagead\\/managed\\/js\\/gpt\\/[^"'\\s\\\\]+\\/pubads_impl[^"'\\s\\\\]*\\.js[^"'\\s\\\\]*/);
  window.__lab.engineUrl = match ? match[0] : null;
  if (!match) return;
  for (const mode of ${JSON.stringify(variant === 'engine-cors' ? ['anonymous'] : variant === 'engine-nocors' ? [''] : [])}) {
    const link = document.createElement('link');
    link.rel = 'preload'; link.as = 'script'; link.href = match[0];
    if (mode) link.crossOrigin = mode;
    document.head.appendChild(link);
  }
}
${variant.startsWith('engine') ? 'prepareEngine().catch((e) => { window.__lab.engineError = String(e); });' : ''}
setTimeout(() => {
  window.__lab.pass = performance.now();
  googletag.cmd.push(() => { window.__lab.ready = performance.now(); });
  const s = document.createElement('script');
  s.async = true; s.src = '${GPT}'; s.crossOrigin = 'anonymous';
  document.head.appendChild(s);
}, ${VERIFY_MS});
</script></head><body><p>lab</p></body></html>`;

async function once(browser, variant) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const tab = await context.newPage();
    const cdp = await context.newCDPSession(tab);
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1_600_000 / 8, uploadThroughput: 750_000 / 8 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    const engineRequests = [];
    await context.route('**/*', (route) => {
        const url = route.request().url();
        if (url.startsWith(ORIGIN)) return route.fulfill({ contentType: 'text/html', body: page(variant) });
        if (classify(url) === 'block') return route.abort('blockedbyclient');
        return route.continue();
    });
    // Real request headers and timing of GPT's engine (route headers omit sec-fetch-*).
    tab.on('request', async (request) => {
        if (!/pubads_impl/.test(request.url())) return;
        const headers = await request.allHeaders().catch(() => ({}));
        engineRequests.push({ url: request.url(), mode: headers['sec-fetch-mode'] || null, dest: headers['sec-fetch-dest'] || null, request });
    });
    await tab.goto(`${ORIGIN}/`, { waitUntil: 'domcontentloaded' });
    await tab.waitForFunction(() => window.__lab && window.__lab.ready, null, { timeout: 30000 }).catch(() => {});
    const lab = await tab.evaluate(() => window.__lab);
    // Split PASS -> ready into: engine request start, engine download end, then execution.
    const phases = await tab.evaluate(() => {
        const entry = performance.getEntriesByType('resource').find((e) => /pubads_impl/.test(e.name));
        const gpt = performance.getEntriesByType('resource').filter((e) => /\/tag\/js\/gpt\.js/.test(e.name));
        const lab = window.__lab;
        if (!entry || !lab || !lab.pass) return null;
        return { engineStart: Math.round(entry.startTime - lab.pass), engineEnd: Math.round(entry.responseEnd - lab.pass), engineKb: Math.round((entry.encodedBodySize || entry.transferSize || 0) / 1024), gptFetches: gpt.length, ready: lab.ready ? Math.round(lab.ready - lab.pass) : null };
    });
    if (variant === 'current' && !globalThis.__gptContextShown) {
        globalThis.__gptContextShown = true;
        const text = await tab.evaluate(async (u) => (await fetch(u, { mode: 'cors', credentials: 'omit' })).text(), GPT).catch(() => '');
        const near = (needle) => { const i = text.indexOf(needle); return i < 0 ? null : text.slice(Math.max(0, i - 220), i + 160); };
        process.stderr.write(`GPT_BYTES=${text.length}\nNEAR_pubads_impl=${JSON.stringify(near('pubads_impl'))}\nNEAR_managed=${JSON.stringify(near('managed/js/gpt'))}\nVERSION_TOKENS=${JSON.stringify([...new Set(text.match(/m20\d{10}/g) || [])])}\n`);
    }
    const engineScript = await tab.evaluate(() => {
        const s = [...document.scripts].find((x) => /pubads_impl/.test(x.src));
        return s ? { crossOrigin: s.crossOrigin, nonce: Boolean(s.nonce), async: s.async } : null;
    });
    await context.close();
    const engineUrls = engineRequests.map((r) => r.url);
    engineRequests.forEach((r) => delete r.request);
    return { variant, phases, engineUrls, passToReadyMs: lab && lab.ready ? Math.round(lab.ready - lab.pass) : null, engineRequests, engineScript, engineUrlFound: Boolean(lab && lab.engineUrl), engineError: lab && lab.engineError || null };
}

const browser = await chromium.launch();
const results = [];
try {
    for (let i = 0; i < RUNS; i += 1) {
        for (const variant of ['current', 'engine-cors', 'engine-nocors']) results.push(await once(browser, variant));
    }
} finally {
    await browser.close();
}
const median = (list) => { const v = list.filter((x) => typeof x === 'number').sort((a, b) => a - b); return v.length ? v[Math.floor((v.length - 1) / 2)] : null; };
let md = `# GPT engine preload experiment\n\nThrottled mobile (150 ms RTT, 1.6 Mbps, 4x CPU). Verification simulated as ${VERIFY_MS} ms. No slots, no ad requests.\n\n| Variant | Median PASS → GPT ready (ms) | Runs | Engine downloads per run | Engine request mode |\n| --- | ---: | --- | --- | --- |\n`;
for (const variant of ['current', 'engine-cors', 'engine-nocors']) {
    const list = results.filter((r) => r.variant === variant);
    md += `| ${variant} | ${median(list.map((r) => r.passToReadyMs)) ?? '—'} | ${list.map((r) => r.passToReadyMs ?? '—').join(', ')} | ${list.map((r) => r.engineRequests.length).join(', ')} | ${[...new Set(list.flatMap((r) => r.engineRequests.map((q) => `${q.mode}/${q.dest}`)))].join(' ')} |\n`;
}
md += `\nPhases after PASS (ms, current): ${JSON.stringify(results.filter((r) => r.variant === 'current').map((r) => r.phases))}\n`;
md += `\nEngine URLs seen: ${JSON.stringify([...new Set(results.flatMap((r) => r.engineUrls || []))].slice(0, 4))}\n`;
const sample = results.find((r) => r.engineScript);
md += `\nGPT engine script element: ${JSON.stringify(sample ? sample.engineScript : null)}; engine URL found in gpt.js: ${results.some((r) => r.engineUrlFound)}; errors: ${[...new Set(results.map((r) => r.engineError).filter(Boolean))].join(' | ') || 'none'}\n`;
process.stdout.write(md);
