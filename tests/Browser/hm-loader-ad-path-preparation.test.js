import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFile } from 'node:fs/promises';
import { applyTrafficGateTransform } from '../../scripts/transform-loader-traffic-gate.mjs';
import { applyShadowClickGuardTransform } from '../../scripts/transform-loader-shadow-click-guard.mjs';
import { applyPlacementPresetTransform } from '../../scripts/transform-loader-placement-presets.mjs';
import { applyDirectPreparationTransform } from '../../scripts/transform-loader-direct-preparation.mjs';
import { applyVideoPreparationTransform } from '../../scripts/transform-loader-video-preparation.mjs';
import { applyAdPathPreparationTransform } from '../../scripts/transform-loader-ad-path-preparation.mjs';

const base = await readFile(new URL('../../public/assets/hm-loader.js', import.meta.url), 'utf8');
const source = [applyTrafficGateTransform, applyShadowClickGuardTransform, applyPlacementPresetTransform,
    applyDirectPreparationTransform, applyVideoPreparationTransform, applyAdPathPreparationTransform].reduce((s, f) => f(s), base);

const GPT = 'https://securepubads.g.doubleclick.net/tag/js/gpt.js';
const AD_PATH = [
    ['preconnect', 'https://tpc.googlesyndication.com'],
    ['preconnect', 'https://pagead2.googlesyndication.com'],
    ['dns-prefetch', 'https://googleads.g.doubleclick.net'],
    ['dns-prefetch', 'https://s0.2mdn.net'],
];

function gate() {
    return { enabled: true, readiness: 'READY', provider: 'CLOUDFLARE_TURNSTILE_SERVER_VERIFIED', gateOrigin: 'https://verify.horusmedia.net',
        siteKey: '1x00000000000000000000AA', policy: 'STRICT', timings: { initialWaitMs: 500, maxWaitMs: 2000, retryIntervalMs: 500 } };
}
function config(type = 'DISPLAY') {
    return { siteKey: 'ADPATH', status: 'active', allowedHostnames: ['reader.example'], controls: {}, trafficGate: gate(),
        placements: [{ code: 'top', type, enabled: true, status: 'active', adUnitPath: '/123/top', renderer: 'GPT' }] };
}
function harness(extra = {}) {
    const hints = [], scripts = [];
    const parent = { appendChild(n) { (n.tagName === 'LINK' ? hints : scripts).push(n); } };
    const document = { readyState: 'complete', head: parent, documentElement: parent, querySelectorAll: () => [], addEventListener() {},
        createElement(tag) { return { tagName: tag.toUpperCase(), attributes: {}, setAttribute(k, v) { this.attributes[k] = String(v); } }; } };
    const context = { URL, console, document, location: { hostname: 'reader.example', href: 'https://reader.example/article' },
        __HM_DISABLE_AUTOBOOT__: true, setTimeout() { return 1; }, clearTimeout() {}, addEventListener() {}, removeEventListener() {}, ...extra };
    context.window = context;
    vm.runInNewContext(source.replace('    window.HorusMediaLoader = {', '    window.prep = prepareStaticConnections; window.engineUrl = gptEngineUrlFromSource; window.gateToken = startGptEnginePreparation;\n    window.HorusMediaLoader = {'), context);
    return { context, hints, scripts, list: () => hints.map(n => [n.attributes.rel, n.attributes.href]) };
}
const adPathHints = h => h.list().filter(([, href]) => /googlesyndication|googleads|2mdn|\/\/pubads\.g\.doubleclick/.test(href));

test('ad and creative connections open alongside verification, after the gate and GPT hints', () => {
    const h = harness();
    h.context.prep(config());
    const list = h.list();
    assert.deepEqual(list.slice(0, 3).map(([rel]) => rel), ['preconnect', 'preconnect', 'preconnect']);
    assert.ok(list.findIndex(([, href]) => href === GPT) < list.findIndex(([, href]) => href === AD_PATH[0][1]));
    assert.deepEqual(adPathHints(h), AD_PATH);
    // Connections only: no credentials mode, no "as", nothing downloaded or executed.
    for (const n of h.hints.filter(n => AD_PATH.some(([, href]) => href === n.attributes.href))) {
        assert.equal(n.attributes.as, undefined); assert.equal(n.attributes.crossorigin, undefined);
    }
    assert.equal(h.scripts.length, 0);
    const state = h.context.__HORUS_MEDIA_LOADER_STATE__;
    assert.equal(state.adInitializationStarted, false);
    assert.equal(h.context.googletag, undefined);
});

test('video placements also warm the video ad server; repeated preparation adds nothing', () => {
    const h = harness();
    h.context.prep(config('VIDEO')); h.context.prep(config('VIDEO'));
    assert.deepEqual(adPathHints(h), [...AD_PATH, ['preconnect', 'https://pubads.g.doubleclick.net']]);
});

for (const variant of ['host', 'paused', 'immediate-pause', 'global-stop', 'gam-stop', 'invalid-gate', 'no-gam', 'placement-off', 'prebid-standalone', 'gpt-already-running']) {
    test(`no ad path connection when ${variant}`, () => {
        const c = config(), h = harness();
        if (variant === 'host') c.allowedHostnames = ['other.example'];
        if (variant === 'paused') c.status = 'paused';
        if (variant === 'immediate-pause') c.immediatePause = true;
        if (variant === 'global-stop') c.controls.adServingDisabled = true;
        if (variant === 'gam-stop') c.controls.gamDisabled = true;
        if (variant === 'invalid-gate') c.trafficGate.readiness = 'PENDING';
        if (variant === 'no-gam') delete c.placements[0].adUnitPath;
        if (variant === 'placement-off') c.placements[0].enabled = false;
        if (variant === 'prebid-standalone') c.placements[0].renderer = 'PREBID_STANDALONE';
        if (variant === 'gpt-already-running') h.context.googletag = { apiReady: true };
        h.context.prep(c);
        assert.deepEqual(adPathHints(h), []);
        assert.equal(h.scripts.length, 0);
    });
}

// GPT engine bytes: the shape gpt.js uses today, and every way Google could change it.
const ENGINE = 'https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/m202611120201/pubads_impl.js';
const GPT_SOURCE = 'function Bk(a){return!0};var Ck=qa(["https://pagead2.googlesyndication.com/pagead/managed/js/gpt/","/pubads_impl.js"]),'
    + 'Dk=qa(["https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/","/pubads_impl.js"]);function Ek(a){a=Bk(a)?ke(Ck,"m202611120201"):ke(Dk,"m202611120201")}';

test('the engine URL is read only from the exact reviewed gpt.js shape', () => {
    const parse = harness().context.engineUrl;
    assert.equal(parse(GPT_SOURCE), ENGINE);
    for (const [name, text] of Object.entries({
        'version format changed': GPT_SOURCE.replaceAll('m202611120201', 'v3-20261112'),
        'engine renamed': GPT_SOURCE.replaceAll('/pubads_impl.js', '/gpt_engine.js'),
        'path changed': GPT_SOURCE.replaceAll('/pagead/managed/js/gpt/', '/pagead/js/gpt/'),
        'host moved': GPT_SOURCE.replace('https://securepubads.g.doubleclick.net', 'https://example.g.doubleclick.net'),
        'ambiguous host literal': GPT_SOURCE + ';var Zz=["https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/","/pubads_impl.js","m209999999999"]',
        'version far away': GPT_SOURCE.replace('function Ek(a){', 'function Ek(a){' + ' '.repeat(400)),
        'empty': '', 'not text': null,
    })) assert.equal(parse(text), null, name);
});

function engineHarness({ fetchResult = GPT_SOURCE, fetchFails = false } = {}) {
    const fetches = [], observers = [];
    const extra = {
        fetch(url, options) { fetches.push({ url, options }); return fetchFails ? Promise.reject(new Error('offline')) : Promise.resolve({ ok: true, text: async () => fetchResult }); },
        PerformanceObserver: class { constructor(fn) { this.fn = fn; observers.push(this); } observe(o) { this.options = o; } disconnect() { this.off = true; } },
    };
    const h = harness(extra);
    h.fetches = fetches;
    h.finish = (name = GPT) => observers.filter(o => !o.off).forEach(o => o.fn({ getEntries: () => [{ name }] }));
    h.settle = async () => { for (let i = 0; i < 10; i += 1) await Promise.resolve(); };
    h.engine = () => h.hints.filter(n => n.attributes.href === ENGINE);
    return h;
}

test('engine bytes start only at the Turnstile token signal, read from the finished GPT preload, never executed', async () => {
    const h = engineHarness();
    h.context.prep(config());
    h.finish(); await h.settle();
    assert.equal(h.fetches.length, 0, 'nothing is read while Turnstile is still running');
    h.context.gateToken();
    h.finish('https://other.example/x.js'); await h.settle();
    assert.equal(h.fetches.length, 0, 'GPT preload not finished yet');
    h.finish(); await h.settle();
    assert.deepEqual(h.fetches.map(f => [f.url, f.options.mode, f.options.credentials, f.options.cache]), [[GPT, 'cors', 'same-origin', 'force-cache']]);
    const [link] = h.engine();
    assert.deepEqual({ ...link.attributes }, { rel: 'preload', as: 'script', href: ENGINE, crossorigin: 'anonymous', 'data-hm-preparation': '1' });
    assert.equal(h.scripts.length, 0);
    assert.equal(h.context.googletag, undefined);
    assert.equal(h.context.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, false);
    h.context.prep(config()); h.context.gateToken(); h.finish(); await h.settle();
    assert.equal(h.fetches.length, 1); assert.equal(h.engine().length, 1);
});

test('a visitor without a token (denied, timed out, gate off) downloads no engine bytes', async () => {
    const h = engineHarness();
    h.context.prep(config()); h.finish(); await h.settle();
    assert.equal(h.fetches.length, 0); assert.equal(h.engine().length, 0);
    const unarmed = engineHarness();
    unarmed.context.gateToken(); unarmed.finish(); await unarmed.settle();
    assert.equal(unarmed.fetches.length, 0, 'a token without approved preparation starts nothing');
});

test('only the verified token progress message can start engine preparation', () => {
    const branch = source.slice(source.indexOf("if (type === 'HORUS_TRAFFIC_GATE_PROGRESS') {"));
    const verified = source.slice(source.indexOf('if (event.origin !== gate.settings.origin) return;'), source.indexOf("if (type === 'HORUS_TRAFFIC_GATE_PROGRESS') {"));
    for (const check of ['event.source !== gate.iframe.contentWindow', 'message.protocolVersion !== TRAFFIC_GATE_PROTOCOL_VERSION', 'message.pageNonce !== gate.pageNonce']) assert.ok(verified.includes(check), check);
    assert.match(branch.slice(0, branch.indexOf('return;')), /if \(message\.phase === 'token'\) startGptEnginePreparation\(\);/);
    assert.equal(source.split('startGptEnginePreparation();').length, 2, 'no other caller');
});

for (const [name, setup] of Object.entries({
    'gpt.js changed shape': () => engineHarness({ fetchResult: 'var x = 1;' }),
    'gpt.js read fails': () => engineHarness({ fetchFails: true }),
    'GPT already started after PASS': () => { const h = engineHarness(); h.beforeRead = () => { h.context.__HORUS_MEDIA_LOADER_STATE__.gptPromise = Promise.resolve(); }; return h; },
})) {
    test(`no engine hint and no error when ${name}`, async () => {
        const h = setup();
        h.context.prep(config());
        if (h.beforeRead) h.beforeRead();
        h.context.gateToken(); h.finish(); await h.settle();
        assert.equal(h.engine().length, 0);
        assert.equal(h.scripts.length, 0);
        assert.deepEqual(adPathHints(h), AD_PATH, 'connections are unaffected');
    });
}

test('no engine preparation without browser support, for non-standard GPT, or when GAM is off', async () => {
    const plain = harness();
    plain.context.prep(config());
    assert.equal(plain.hints.filter(n => /pubads_impl/.test(n.attributes.href)).length, 0);
    const limited = engineHarness(), c = config();
    c.gpt = { url: 'https://pagead2.googlesyndication.com/tag/js/gpt.js' };
    limited.context.prep(c); limited.context.gateToken(); limited.finish('https://pagead2.googlesyndication.com/tag/js/gpt.js'); await limited.settle();
    assert.equal(limited.fetches.length, 0);
    const off = engineHarness(), stopped = config();
    stopped.controls.gamDisabled = true;
    off.context.prep(stopped); off.context.gateToken(); off.finish(); await off.settle();
    assert.equal(off.fetches.length, 0);
});

// HORUS_DIRECT sites: Google demand rendered by the trusted Direct GPT adapter.
const DIRECT_GPT_ASSET = 'https://cdn.horusmedia.net/runtime/gpt/hm-gpt-direct.0123456789abcdef.js';
function directConfig(kind = 'gpt') {
    return { siteKey: 'ADPATH', status: 'active', allowedHostnames: ['reader.example'], controls: {}, trafficGate: gate(),
        placements: [{ code: 'test', type: kind === 'video' ? 'VIDEO' : 'DISPLAY', enabled: true, status: 'active', renderer: 'DIRECT_JS' }],
        directDemand: { enabled: true, placements: { test: { enabled: true, candidates: [{
            tag: { executionMode: 'STRUCTURED', scripts: [{ url: `https://cdn.horusmedia.net/runtime/${kind}/hm-${kind}-direct.0123456789abcdef.js` }],
                container: { attributes: { [`data-hm-${kind}-direct`]: '1' } } },
        }] } } } };
}

test('Direct GPT sites get the same ad path connections, after the adapter and gpt.js preloads', () => {
    const h = harness();
    h.context.prep(directConfig());
    const list = h.list();
    const at = href => list.findIndex(([, value]) => value === href);
    assert.ok(at(DIRECT_GPT_ASSET) >= 0 && at(DIRECT_GPT_ASSET) < at(GPT) && at(GPT) < at(AD_PATH[0][1]));
    assert.deepEqual(adPathHints(h), AD_PATH);
    assert.equal(h.scripts.length, 0);
    assert.equal(h.context.googletag, undefined);
    assert.equal(h.context.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, false);
});

test('Direct GPT engine bytes also wait for the Turnstile token and are never executed', async () => {
    const h = engineHarness();
    h.context.prep(directConfig());
    h.finish(); await h.settle();
    assert.equal(h.fetches.length, 0, 'nothing is read while Turnstile is still running');
    h.context.gateToken(); h.finish(); await h.settle();
    assert.deepEqual(h.fetches.map(f => [f.url, f.options.cache]), [[GPT, 'force-cache']]);
    assert.equal(h.engine().length, 1);
    assert.equal(h.scripts.length, 0);
    assert.equal(h.context.googletag, undefined);
});

test('no Direct engine hint once the adapter has inserted gpt.js itself (GPT owns that request)', async () => {
    const h = engineHarness();
    h.context.document.getElementsByTagName = tag => tag === 'script' ? [{ src: GPT }] : [];
    h.context.prep(directConfig()); h.context.gateToken(); h.finish(); await h.settle();
    assert.equal(h.engine().length, 0);
    assert.deepEqual(adPathHints(h), AD_PATH, 'connections are unaffected');
});

for (const variant of ['direct-js-stop', 'video-only', 'host', 'global-stop', 'invalid-gate', 'gpt-already-running']) {
    test(`no Direct ad path preparation when ${variant}`, async () => {
        const c = directConfig(variant === 'video-only' ? 'video' : 'gpt'), h = engineHarness();
        if (variant === 'direct-js-stop') c.controls.directJsDisabled = true;
        if (variant === 'host') c.allowedHostnames = ['other.example'];
        if (variant === 'global-stop') c.controls.adServingDisabled = true;
        if (variant === 'invalid-gate') c.trafficGate.readiness = 'PENDING';
        if (variant === 'gpt-already-running') h.context.googletag = { apiReady: true };
        h.context.prep(c); h.context.gateToken(); h.finish(); await h.settle();
        assert.deepEqual(adPathHints(h), []);
        assert.equal(h.fetches.length, 0);
        assert.equal(h.scripts.length, 0);
    });
}
