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
function harness() {
    const hints = [], scripts = [];
    const parent = { appendChild(n) { (n.tagName === 'LINK' ? hints : scripts).push(n); } };
    const document = { readyState: 'complete', head: parent, documentElement: parent, querySelectorAll: () => [], addEventListener() {},
        createElement(tag) { return { tagName: tag.toUpperCase(), attributes: {}, setAttribute(k, v) { this.attributes[k] = String(v); } }; } };
    const context = { URL, console, document, location: { hostname: 'reader.example', href: 'https://reader.example/article' },
        __HM_DISABLE_AUTOBOOT__: true, setTimeout() { return 1; }, clearTimeout() {}, addEventListener() {}, removeEventListener() {} };
    context.window = context;
    vm.runInNewContext(source.replace('    window.HorusMediaLoader = {', '    window.prep = prepareStaticConnections;\n    window.HorusMediaLoader = {'), context);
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
