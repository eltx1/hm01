#!/usr/bin/env node
/*
 * Does the token-gated GPT engine read cost a second gpt.js download?
 *
 * Real browsers, no request interception (interception disables the HTTP cache
 * and caused false "double download" readings in WebKit). A local origin serves
 * a stand-in gpt.js and engine with Google's real response headers (probed
 * 2026-12-05) and counts every request that actually reaches the network.
 *
 * The page follows the Loader order exactly: anonymous-CORS preload of gpt.js,
 * then (variant "read") the engine read fetch() once the preload finished and
 * an engine preload, then the GPT <script crossorigin=anonymous> after "PASS".
 * Nothing is fetched from Google and no ad request exists.
 *
 * "Loader allows read" is the shipped gate (navigator.userAgentData present):
 * it must be "yes" only where the read adds no gpt.js request.
 *
 * Usage: node ops/audit/gpt-read-cache-lab.mjs   (prints a Markdown table)
 */
import http from 'node:http';
import { chromium, webkit, firefox } from '@playwright/test';
import { gptEngineParserSource } from '../../scripts/transform-loader-ad-path-preparation.mjs';

const RUNS = Number(process.env.LAB_RUNS || 3);
const VERSION = 'm202612020101';
const ENGINE_PATH = `/pagead/managed/js/gpt/${VERSION}/pubads_impl.js`;
// Same shape as the live gpt.js, so the shipped parser is exercised as well.
const gptBody = (origin) => 'var C=function(a){return a},ie=function(){};var Kk=C(["' + origin + '/pagead/managed/js/gpt/","/pubads_impl.js"]);'
    + `function Pk(){return ie(Kk,"${VERSION}")}window.__gptRuns=(window.__gptRuns||0)+1;`
    + 'var s=document.createElement("script");s.async=true;s.crossOrigin="anonymous";s.src=window.__engineUrl;document.head.appendChild(s);'
    + '/*' + 'x'.repeat(60000) + '*/';
const ENGINE_BODY = 'window.__engineRuns=(window.__engineRuns||0)+1;/*' + 'y'.repeat(200000) + '*/';
const PARSER = gptEngineParserSource();

let hits = { gpt: 0, engine: 0 };
const assets = http.createServer((req, res) => {
    const path = String(req.url || '').split('?')[0];
    const common = { 'access-control-allow-origin': '*', 'timing-allow-origin': '*', vary: 'Accept-Encoding', 'content-type': 'text/javascript; charset=ISO-8859-1' };
    if (path === '/tag/js/gpt.js') {
        hits.gpt += 1;
        res.writeHead(200, { ...common, 'cache-control': 'private, max-age=900, stale-while-revalidate=3600' });
        return res.end(gptBody(ASSET_ORIGIN));
    }
    if (path === ENGINE_PATH) {
        hits.engine += 1;
        res.writeHead(200, { ...common, 'cache-control': 'public, immutable, max-age=31536000' });
        return res.end(ENGINE_BODY);
    }
    res.writeHead(404); res.end();
});
await new Promise((resolve) => assets.listen(0, '127.0.0.1', resolve));
// "localhost" vs "127.0.0.1": a real cross-origin pair, as on a publisher page.
const ASSET_ORIGIN = `http://localhost:${assets.address().port}`;
const GPT = `${ASSET_ORIGIN}/tag/js/gpt.js`;

const page = (variant) => `<!doctype html><html><head><meta charset="utf-8">
<link rel="preload" as="script" href="${GPT}" crossorigin="anonymous">
<script>
${PARSER.replaceAll('https://securepubads.g.doubleclick.net', ASSET_ORIGIN)}
window.__engineUrl = '${ASSET_ORIGIN}${ENGINE_PATH}';
window.__lab = { read: null, hint: null };
function pass() {
  var s = document.createElement('script');
  s.async = true; s.crossOrigin = 'anonymous'; s.src = '${GPT}';
  s.onload = function () { window.__lab.loaded = true; };
  document.head.appendChild(s);
}
function token() {
  ${variant === 'read' ? `fetch('${GPT}', { mode: 'cors', credentials: 'same-origin', cache: 'force-cache' })
    .then(function (r) { return r.ok ? r.text() : ''; })
    .then(function (text) {
      var href = gptEngineUrlFromSource(text);
      window.__lab.read = true; window.__lab.hint = href;
      if (href) { var l = document.createElement('link'); l.rel = 'preload'; l.as = 'script'; l.crossOrigin = 'anonymous'; l.href = href; document.head.appendChild(l); }
      setTimeout(pass, 300);
    }, function () { window.__lab.read = false; setTimeout(pass, 300); });` : 'setTimeout(pass, 300);'}
}
new PerformanceObserver(function (list) {
  if (!window.__lab.armed && list.getEntries().some(function (e) { return e.name === '${GPT}'; })) { window.__lab.armed = true; setTimeout(token, 200); }
}).observe({ type: 'resource', buffered: true });
</script></head><body>lab</body></html>`;

const pages = http.createServer((req, res) => {
    const variant = String(req.url || '').slice(1);
    if (!['baseline', 'read'].includes(variant)) { res.writeHead(404); res.end(); return; }
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' });
    res.end(page(variant));
});
await new Promise((resolve) => pages.listen(0, '127.0.0.1', resolve));
const PAGE_ORIGIN = `http://127.0.0.1:${pages.address().port}`;

const rows = [];
try {
    for (const [name, engine] of [['chromium', chromium], ['webkit', webkit], ['firefox', firefox]]) {
        let browser;
        try { browser = await engine.launch(); } catch (error) { rows.push({ name, error: String(error.message).split('\n')[0] }); continue; }
        for (const variant of ['baseline', 'read']) {
            for (let run = 0; run < RUNS; run += 1) {
                const context = await browser.newContext();
                const tab = await context.newPage();
                hits = { gpt: 0, engine: 0 };
                await tab.goto(`${PAGE_ORIGIN}/${variant}`);
                await tab.waitForFunction(() => window.__engineRuns === 1, null, { timeout: 15000 }).catch(() => {});
                await tab.waitForTimeout(500);
                const lab = await tab.evaluate(() => ({ ...window.__lab, gptRuns: window.__gptRuns || 0, engineRuns: window.__engineRuns || 0, uaData: !!(navigator.userAgentData && typeof navigator.userAgentData === 'object') }));
                rows.push({ name, variant, run, gptRequests: hits.gpt, engineRequests: hits.engine, gptRuns: lab.gptRuns, engineRuns: lab.engineRuns, hint: lab.hint ? 'yes' : 'no', readAllowed: lab.uaData ? 'yes' : 'no' });
                await context.close();
            }
        }
        await browser.close();
    }
} finally {
    assets.close(); pages.close();
}

let md = '# GPT engine read: real-browser cache lab\n\nRequests that reached the network (stand-in server with Google\'s headers). Expected: 1 gpt.js and 1 engine in both variants.\n\n| Browser | Variant | gpt.js requests | engine requests | GPT executed | engine executed | engine hint | Loader allows read |\n| --- | --- | --- | --- | --- | --- | --- | --- |\n';
for (const r of rows) md += r.error ? `| ${r.name} | — | ${r.error} | | | | | |\n` : `| ${r.name} | ${r.variant} | ${r.gptRequests} | ${r.engineRequests} | ${r.gptRuns} | ${r.engineRuns} | ${r.hint} | ${r.readAllowed} |\n`;
process.stdout.write(md);
