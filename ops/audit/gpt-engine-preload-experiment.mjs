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
 *   engine-at-token  - gpt.js read and engine preloaded when Turnstile
 *                      produced its token (only server verification remains)
 *   read-early-insert-at-token - engine version read from cache as soon as
 *                      GPT's preload finished; engine preload added at token
 * Every ad/bid request is aborted and no slot is ever defined.
 */
import http from 'node:http';
import { chromium } from '@playwright/test';
import { classify } from './ad-request-classifier.mjs';
import { gptEngineParserSource } from '../../scripts/transform-loader-ad-path-preparation.mjs';

// The exact parser shipped in the Loader, so the lab measures production behavior.
const PARSER = gptEngineParserSource();

const RUNS = Number(process.env.EXPERIMENT_RUNS || 4);
const HELLO_MS = 600;
const VERIFY_MS = 300;
const GPT = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';
const TURNSTILE = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
const TEST_SITE_KEY = '1x00000000000000000000AA';
const VARIANTS = ['current', 'engine-early', 'engine-at-token', 'read-early-insert-at-token'];

const page = (variant) => `<!doctype html><html><head><meta charset="utf-8">
<link rel="preload" as="script" href="${GPT}" crossorigin="anonymous">
<script>
window.__lab = { start: performance.now() };
window.googletag = window.googletag || { cmd: [] };
${PARSER}
var engineHref = null, insertWanted = false;
function insertEngine() {
  insertWanted = true;
  if (!engineHref || window.__lab.engineHref) return;
  var l = document.createElement('link');
  l.rel = 'preload'; l.as = 'script'; l.crossOrigin = 'anonymous'; l.href = engineHref;
  document.head.appendChild(l);
  window.__lab.engineHref = engineHref; window.__lab.engineInserted = performance.now();
}
function readEngine(insertNow) {
  if (!window.PerformanceObserver || !window.fetch) return;
  var done = false;
  function read() {
    if (done) return; done = true;
    // Same options as the shipped Loader.
    fetch('${GPT}', { mode: 'cors', credentials: 'same-origin', cache: 'force-cache' }).then(function (r) { return r.ok ? r.text() : ''; }).then(function (text) {
      var href = gptEngineUrlFromSource(text);
      window.__lab.engineVersion = href ? href.split('/').slice(-2)[0] : null;
      if (!href) return;
      engineHref = href;
      if (insertNow || insertWanted) insertEngine();
    }).catch(function (e) { window.__lab.engineError = String(e); });
  }
  // Read only after GPT's own preload finished, so the read is served from cache.
  new PerformanceObserver(function (list) {
    if (list.getEntries().some(function (e) { return e.name === '${GPT}'; })) read();
  }).observe({ type: 'resource', buffered: true });
}
${variant === 'engine-early' ? 'readEngine(true);' : variant === 'read-early-insert-at-token' ? 'readEngine(false);' : ''}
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
      callback: function () { window.__lab.token = performance.now(); ${variant === 'engine-at-token' ? 'readEngine(true);' : variant === 'read-early-insert-at-token' ? 'insertEngine();' : ''} setTimeout(pass, ${VERIFY_MS}); } });
  };
  document.head.appendChild(s);
}, ${HELLO_MS});
</script></head><body><div id="ts"></div><p>lab</p></body></html>`;

// Ad, bid, impression and viewability paths, blocked natively by Chrome. Request
// interception (page.route) is not used: it disables the HTTP cache, which the
// engine read depends on. No slot is defined either, so GPT has nothing to request.
const BLOCKED = ['*/gampad/ads*', '*/pagead/ads*', '*/pagead/adview*', '*/pcs/view*', '*activeview*', '*/openrtb2/*', '*/openrtb/*',
    '*adnxs.com*', '*rubiconproject.com*', '*pubmatic.com*', '*criteo.*', '*amazon-adsystem.com*', '*googleadservices.com*', '*adservice.google.*'];

async function once(browser, variant, origin) {
    const context = await browser.newContext({ serviceWorkers: 'block' });
    const tab = await context.newPage();
    const cdp = await context.newCDPSession(tab);
    await cdp.send('Network.enable');
    await cdp.send('Network.setBlockedURLs', { urls: BLOCKED });
    await cdp.send('Network.emulateNetworkConditions', { offline: false, latency: 150, downloadThroughput: 1_600_000 / 8, uploadThroughput: 750_000 / 8 });
    await cdp.send('Emulation.setCPUThrottlingRate', { rate: 4 });
    const fetched = { engine: 0, gpt: 0, api: 0 }, adRequests = [];
    cdp.on('Network.responseReceived', (e) => {
        const r = e.response;
        if (r.fromDiskCache || r.fromPrefetchCache || r.fromServiceWorker) return;
        if (/pubads_impl/.test(r.url)) fetched.engine += 1;
        else if (/\/tag\/js\/gpt\.js/.test(r.url)) fetched.gpt += 1;
        else if (/turnstile\/v0\/api\.js/.test(r.url)) fetched.api += 1;
    });
    cdp.on('Network.requestWillBeSent', (e) => { if (classify(e.request.url) === 'block') adRequests.push(e.request.url); });
    await tab.goto(`${origin}/${variant}`, { waitUntil: 'domcontentloaded' });
    await tab.waitForFunction(() => window.__lab && window.__lab.ready, null, { timeout: 45000 }).catch(() => {});
    const lab = await tab.evaluate(() => window.__lab);
    const engineUsed = await tab.evaluate(() => { const s = [...document.scripts].find((x) => /pubads_impl/.test(x.src)); return s ? s.src : null; });
    await context.close();
    const ms = (a, b) => (lab && lab[a] && lab[b] ? Math.round(lab[a] - lab[b]) : null);
    return { variant, helloToLibrary: ms('library', 'hello'), helloToToken: ms('token', 'hello'), passToReady: ms('ready', 'pass'), startToReady: ms('ready', 'start'),
        engineDownloads: fetched.engine, gptDownloads: fetched.gpt, turnstileDownloads: fetched.api, adRequests: adRequests.length,
        engineMatch: lab && lab.engineHref ? lab.engineHref === engineUsed : null, engineVersion: lab && lab.engineVersion || null, engineError: lab && lab.engineError || null };
}

const server = http.createServer((req, res) => {
    const variant = String(req.url || '').slice(1);
    if (!VARIANTS.includes(variant)) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' });
    res.end(page(variant));
});
await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
const LAB_ORIGIN = `http://127.0.0.1:${server.address().port}`;
const browser = await chromium.launch();
const results = [];
try {
    for (let i = 0; i < RUNS; i += 1) for (const variant of VARIANTS) results.push(await once(browser, variant, LAB_ORIGIN));
} finally {
    await browser.close();
    server.close();
}
const median = (list) => { const v = list.filter((x) => typeof x === 'number').sort((a, b) => a - b); return v.length ? v[Math.floor((v.length - 1) / 2)] : null; };
const cell = (list, key) => `${median(list.map((r) => r[key])) ?? '—'} (${list.map((r) => r[key] ?? '—').join(', ')})`;
let md = `# Ad startup preparation experiment\n\nThrottled mobile (150 ms RTT, 1.6 Mbps, 4x CPU). Config fetch simulated as ${HELLO_MS} ms, server verification as ${VERIFY_MS} ms. Real Turnstile with the public test key. No slots, no ad requests.\n\n| Variant | HELLO → library | HELLO → token | PASS → GPT ready | Start → GPT ready | Network downloads engine / gpt.js / api.js | Ad requests |\n| --- | --- | --- | --- | --- | --- | --- |\n`;
for (const variant of VARIANTS) {
    const list = results.filter((r) => r.variant === variant);
    md += `| ${variant} | ${cell(list, 'helloToLibrary')} | ${cell(list, 'helloToToken')} | ${cell(list, 'passToReady')} | ${cell(list, 'startToReady')} | ${list.map((r) => `${r.engineDownloads}/${r.gptDownloads}/${r.turnstileDownloads}`).join(', ')} | ${list.map((r) => r.adRequests).join(', ')} |\n`;
}
const engine = results.filter((r) => r.variant !== 'current');
md += `\nEngine version read: ${[...new Set(engine.map((r) => r.engineVersion))].join(', ')}; preloaded URL equals GPT's engine URL: ${engine.map((r) => r.engineMatch).join(', ')}; errors: ${[...new Set(results.map((r) => r.engineError).filter(Boolean))].join(' | ') || 'none'}\n`;
process.stdout.write(md);
