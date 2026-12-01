#!/usr/bin/env node
/*
 * Lab experiment for the ad startup path (no publisher, no Horus gate, no ads).
 *
 * A synthetic page reproduces the production order: the gate document is open
 * early, GPT is preloaded, the parent fetches its config (HELLO_MS), the gate
 * then loads Turnstile and renders it, server verification follows (VERIFY_MS),
 * and only after PASS does GPT run. Turnstile is real, using Cloudflare's public
 * always-pass TEST site key on this lab page only.
 *
 * Variants (download-only preparation, nothing executes earlier):
 *   current          - production before this change
 *   engine-early     - engine preloaded as soon as GPT's preload finished
 *                      (competes with Turnstile for bandwidth)
 *   engine-at-token  - engine preloaded when Turnstile produced its token, the
 *                      shipped design: only server verification remains
 * Every ad/bid request is aborted and no slot is ever defined.
 */
import { chromium } from '@playwright/test';
import { classify } from './ad-request-classifier.mjs';

const RUNS = Number(process.env.EXPERIMENT_RUNS || 4);
const HELLO_MS = 600;
const VERIFY_MS = 300;
const GPT = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';
const TURNSTILE = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
const ORIGIN = 'https://horus-lab.example';
const TEST_SITE_KEY = '1x00000000000000000000AA';
const VARIANTS = ['current', 'engine-early', 'engine-at-token'];

const page = (variant) => `<!doctype html><html><head><meta charset="utf-8">
<link rel="preload" as="script" href="${GPT}" crossorigin="anonymous">
<script>
window.__lab = { start: performance.now() };
window.googletag = window.googletag || { cmd: [] };
function prepareEngine() {
  if (!window.PerformanceObserver || !window.fetch) return;
  var done = false;
  function read() {
    if (done) return; done = true;
    fetch('${GPT}', { mode: 'cors', credentials: 'same-origin' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (text) {
      var at = text.indexOf('/pubads_impl.js"');
      var match = at < 0 || text.lastIndexOf('/pagead/managed/js/gpt/', at) < 0 ? null : text.slice(at, at + 300).match(/"(m20\\d{10})"/);
      window.__lab.engineVersion = match ? match[1] : null;
      if (!match) return;
      var l = document.createElement('link');
      l.rel = 'preload'; l.as = 'script'; l.crossOrigin = 'anonymous'; l.setAttribute('fetchpriority', 'low');
      l.href = 'https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/' + match[1] + '/pubads_impl.js';
      document.head.appendChild(l);
      window.__lab.engineHref = l.href;
    }).catch(function (e) { window.__lab.engineError = String(e); });
  }
  // Read only after GPT's own preload finished, so the read is served from cache.
  new PerformanceObserver(function (list) {
    if (list.getEntries().some(function (e) { return e.name === '${GPT}'; })) read();
  }).observe({ type: 'resource', buffered: true });
}
${variant === 'engine-early' ? 'prepareEngine();' : ''}
function pass() {
  window.__lab.pass = performance.now();
  googletag.cmd.push(function () { window.__lab.ready = performance.now(); });
  var s = document.createElement('script');
  s.async = true; s.src = '${GPT}'; s.crossOrigin = 'anonymous';
  document.head.appendChild(s);
}
setTimeout(function () {
  window.__lab.hello = performance.now();
  var s = document.createElement('script');
  s.src = '${TURNSTILE}'; s.async = true; s.defer = true;
  s.onload = function () {
    window.__lab.library = performance.now();
    turnstile.render('#ts', { sitekey: '${TEST_SITE_KEY}', execution: 'render', 'response-field': false,
      callback: function () { window.__lab.token = performance.now(); ${variant === 'engine-at-token' ? 'prepareEngine();' : ''} setTimeout(pass, ${VERIFY_MS}); } });
  };
  document.head.appendChild(s);
}, ${HELLO_MS});
</script></head><body><div id="ts"></div><p>lab</p></body></html>`;

async function once(browser, variant) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const tab = await context.newPage();
    const cdp = await context.newCDPSession(tab);
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1_600_000 / 8, uploadThroughput: 750_000 / 8 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    await context.route('**/*', (route) => {
        const url = route.request().url();
        if (url.startsWith(ORIGIN)) return route.fulfill({ contentType: 'text/html', body: page(variant) });
        if (classify(url) === 'block') return route.abort('blockedbyclient');
        return route.continue();
    });
    const network = [];
    tab.on('requestfinished', (r) => { if (/pubads_impl|\/tag\/js\/gpt\.js|turnstile\/v0\/api\.js/.test(r.url())) network.push(r.url().replace(/\?.*$/, '').split('/').slice(-2).join('/')); });
    await tab.goto(`${ORIGIN}/`, { waitUntil: 'domcontentloaded' });
    await tab.waitForFunction(() => window.__lab && window.__lab.ready, null, { timeout: 45000 }).catch(() => {});
    const lab = await tab.evaluate(() => window.__lab);
    const engineUsed = await tab.evaluate(() => { const s = [...document.scripts].find((x) => /pubads_impl/.test(x.src)); return s ? s.src : null; });
    await context.close();
    const ms = (a, b) => (lab && lab[a] && lab[b] ? Math.round(lab[a] - lab[b]) : null);
    const count = (re) => network.filter((n) => re.test(n)).length;
    return { variant, helloToLibrary: ms('library', 'hello'), helloToToken: ms('token', 'hello'), passToReady: ms('ready', 'pass'), startToReady: ms('ready', 'start'),
        engineDownloads: count(/pubads_impl/), gptDownloads: count(/gpt\.js/), turnstileDownloads: count(/api\.js/),
        engineMatch: lab && lab.engineHref ? lab.engineHref === engineUsed : null, engineVersion: lab && lab.engineVersion || null, engineError: lab && lab.engineError || null };
}

const browser = await chromium.launch();
const results = [];
try {
    for (let i = 0; i < RUNS; i += 1) for (const variant of VARIANTS) results.push(await once(browser, variant));
} finally {
    await browser.close();
}
const median = (list) => { const v = list.filter((x) => typeof x === 'number').sort((a, b) => a - b); return v.length ? v[Math.floor((v.length - 1) / 2)] : null; };
const cell = (list, key) => `${median(list.map((r) => r[key])) ?? '—'} (${list.map((r) => r[key] ?? '—').join(', ')})`;
let md = `# Ad startup preparation experiment\n\nThrottled mobile (150 ms RTT, 1.6 Mbps, 4x CPU). Config fetch simulated as ${HELLO_MS} ms, server verification as ${VERIFY_MS} ms. Real Turnstile with the public test key. No slots, no ad requests.\n\n| Variant | HELLO → library | HELLO → token | PASS → GPT ready | Start → GPT ready | Downloads engine / gpt.js / api.js |\n| --- | --- | --- | --- | --- | --- |\n`;
for (const variant of VARIANTS) {
    const list = results.filter((r) => r.variant === variant);
    md += `| ${variant} | ${cell(list, 'helloToLibrary')} | ${cell(list, 'helloToToken')} | ${cell(list, 'passToReady')} | ${cell(list, 'startToReady')} | ${list.map((r) => `${r.engineDownloads}/${r.gptDownloads}/${r.turnstileDownloads}`).join(', ')} |\n`;
}
const engine = results.filter((r) => r.variant !== 'current');
md += `\nEngine version read: ${[...new Set(engine.map((r) => r.engineVersion))].join(', ')}; preloaded URL equals GPT's engine URL: ${engine.map((r) => r.engineMatch).join(', ')}; errors: ${[...new Set(results.map((r) => r.engineError).filter(Boolean))].join(' | ') || 'none'}\n`;
process.stdout.write(md);
