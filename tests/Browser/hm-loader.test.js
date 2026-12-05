import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';
import {createHash} from 'node:crypto';

const loaderSource = await readFile(new URL('../../public/assets/hm-loader.js', import.meta.url), 'utf8');
const builtLoaderSource = await readFile(new URL('../../public/assets/hm-loader.min.js', import.meta.url), 'utf8');

function activeConfig(overrides = {}) {
    return {
        siteKey: 'HM_TEST',
        servingMode: 'HORUS_GAM',
        gamNetworkCode: '123456789',
        configVersion: 5,
        status: 'active',
        immediatePause: false,
        debug: false,
        allowedHostnames: ['publisher.example'],
        loader: { version: '1.0.0', cacheBust: 5 },
        privacyDiagnostics: {
            endpoint: 'https://app.horusmedia.net/privacy-diagnostics/report',
            controlPlaneOrigin: 'https://app.horusmedia.net',
            explicitOnly: true,
        },
        gpt: { url: 'https://securepubads.g.doubleclick.net/tag/js/gpt.js', tagVersion: '1.0.0', singleRequest: true },
        pageTargeting: { site: ['test'] },
        placements: [{
            code: 'article_top',
            name: 'Article Top',
            type: 'DISPLAY',
            status: 'active',
            enabled: true,
            adUnitPath: '/123456789/article_top',
            sizes: [[300, 250], [728, 90]],
            responsiveMappings: [{ viewport: [768, 0], device: 'DESKTOP', sizes: [[728, 90]] }],
            targeting: { position: ['article_top'] },
            lazyLoad: { enabled: true, fetchMarginPercent: 500, renderMarginPercent: 200, mobileScaling: 2 },
            refresh: { enabled: false, intervalSeconds: null, limit: null },
            collapseEmptyDiv: true,
            safeFrame: false,
            outOfPageFormat: null,
        }],
        ...overrides,
    };
}

function element(code) {
    const attributes = { 'data-placement': code };
    return {
        id: '',
        attributes,
        getAttribute(name) { return this.attributes[name] ?? null; },
        setAttribute(name, value) { this.attributes[name] = String(value); },
    };
}

function createHarness(config, {
    hostname = 'publisher.example',
    placementCodes = ['article_top'],
    manifestMode = 'valid',
    manifestVersion = config.configVersion,
    immutableConfig = config,
    aliasConfig = config,
    unifiedConfig = false,
    deferredTcf = false,
    gppResponse = null,
    gpc = false,
    diagnosticToken = null,
    deferredGpt = false,
    delegatedLoader = false,
    delegatedSource = null,
    deferredDelegatedLoader = false,
    manualDelegatedTimeout = false,
    runtimeSource = loaderSource,
} = {}) {
    const metrics = {
        fetches: [], gptLoads: 0, defined: [], displayed: [], services: 0,
        pageTargeting: {}, slotTargeting: {}, lazy: null, singleRequest: 0,
        pageConfigs: [], privacySettings: [], tcfCallback: null, diagnosticPosts: [], cleanedUrls: [], delegatedLoads: 0,
    };
    const elements = placementCodes.map(element);
    const scriptAttributes = {
        'data-site-key': config.siteKey,
        'data-config-base': 'https://cdn.horusmedia.net/configs',
        'data-environment': 'production',
    };
    const script = {
        src: 'https://cdn.horusmedia.net/hm-loader.js',
        dataset: { siteKey: config.siteKey, configBase: 'https://cdn.horusmedia.net/configs', environment: 'production' },
        getAttribute(name) { return scriptAttributes[name] ?? null; },
        setAttribute(name, value) { scriptAttributes[name] = String(value); },
        hasAttribute(name) { return Object.hasOwn(scriptAttributes, name); },
    };

    const pubads = {
        setTargeting(key, values) { metrics.pageTargeting[key] = values; return this; },
        enableLazyLoad(value) { metrics.lazy = value; },
        enableSingleRequest() { metrics.singleRequest += 1; },
        setPrivacySettings(value) { metrics.privacySettings.push(value); return this; },
        refresh() {},
    };
    const immediateQueue = { push(callback) { callback(); return 1; } };
    const googletag = {
        cmd: immediateQueue,
        apiReady: false,
        pubadsReady: false,
        pubads() { return pubads; },
        sizeMapping() {
            const mappings = [];
            return { addSize(viewport, sizes) { mappings.push({ viewport, sizes }); return this; }, build() { return mappings; } };
        },
        defineSlot(path, sizes, id) {
            metrics.defined.push({ path, sizes, id });
            const slot = {
                setTargeting(key, values) { metrics.slotTargeting[key] = values; return slot; },
                defineSizeMapping(value) { slot.mapping = value; return slot; },
                setForceSafeFrame(value) { slot.safeFrame = value; return slot; },
                setCollapseEmptyDiv(value) { slot.collapse = value; return slot; },
                addService() { return slot; },
            };
            return slot;
        },
        defineOutOfPageSlot() { return null; },
        enableServices() { metrics.services += 1; googletag.apiReady = true; },
        display(value) { metrics.displayed.push(typeof value === 'string' ? value : 'out-of-page'); },
        enums: { OutOfPageFormat: { INTERSTITIAL: 'INTERSTITIAL', REWARDED: 'REWARDED' } },
    };
    if (unifiedConfig) googletag.setConfig = (value) => { metrics.pageConfigs.push(value); };

    const document = {
        currentScript: script,
        readyState: 'complete',
        visibilityState: 'visible',
        documentElement: {},
        head: {
            appendChild(node) {
                if (node.getAttribute && node.getAttribute('data-hm-gpt') === '1') {
                    metrics.gptLoads += 1;
                    if (deferredGpt) metrics.releaseGpt = () => node.onload?.();
                    else queueMicrotask(() => node.onload?.());
                    return;
                }
                if (delegatedLoader && /(?:\/assets\/(?:loader\/)?|\/runtime\/loader\/)hm-loader(?:\.[a-f0-9]{16})?\.min\.js(?:\?|$)/.test(String(node.src || ''))) {
                    metrics.delegatedLoads += 1;
                    metrics.delegatedScript = node;
                    const installDelegatedLoader = () => {
                        const previousScript = document.currentScript;
                        document.currentScript = node;
                        vm.runInNewContext(delegatedSource || runtimeSource, sandbox, { filename: 'hm-loader.delegated.js' });
                        document.currentScript = previousScript;
                        node.onload?.();
                    };
                    if (deferredDelegatedLoader) metrics.releaseDelegatedLoader = installDelegatedLoader;
                    else queueMicrotask(installDelegatedLoader);
                }
            },
        },
        createElement() {
            const attributes = {};
            return {
                attributes, async: false, src: '', onload: null, onerror: null,
                setAttribute(name, value) { attributes[name] = String(value); },
                getAttribute(name) { return attributes[name] ?? null; },
                addEventListener(name, callback) { if (name === 'load') this.onload = callback; if (name === 'error') this.onerror = callback; },
            };
        },
        querySelector(selector) { return selector === 'script[data-hm-gpt="1"]' ? null : null; },
        querySelectorAll(selector) {
            if (selector === '.hm-ad[data-placement]') return elements;
            if (selector === 'script[data-site-key]') return [script];
            return [];
        },
        addEventListener() {},
    };

    class MutationObserver { observe() {} disconnect() {} }
    class Event { constructor(type) { this.type = type; } }
    const listeners = {};
    const history = { state: null, pushState() {}, replaceState(state, title, url) { metrics.cleanedUrls.push(String(url)); } };
    const sandboxSetTimeout = (callback, delay, ...args) => {
        if (manualDelegatedTimeout && delay === 15000) {
            const handle = { delegatedHandoffTimeout: true };
            metrics.expireDelegatedHandoff = () => callback(...args);
            return handle;
        }
        return setTimeout(callback, delay, ...args);
    };
    const sandboxClearTimeout = (handle) => {
        if (handle && handle.delegatedHandoffTimeout) return;
        clearTimeout(handle);
    };
    const sandbox = {
        console,
        URL,
        Promise,
        setTimeout: sandboxSetTimeout,
        clearTimeout: sandboxClearTimeout,
        setInterval,
        clearInterval,
        queueMicrotask,
        MutationObserver,
        Event,
        googletag,
        document,
        location: { hostname, href: `https://${hostname}/article${diagnosticToken ? `?hm_privacy_diagnostic=${diagnosticToken}` : ''}` },
        navigator: { globalPrivacyControl: gpc },
        history,
        fetch: async (url, options = {}) => {
            metrics.fetches.push(String(url));
            if (String(url) === 'https://app.horusmedia.net/privacy-diagnostics/report') {
                metrics.diagnosticPosts.push({ url: String(url), options, payload: JSON.parse(options.body) });
                return { ok: true, status: 202, json: async () => ({ accepted: true }) };
            }
            if (String(url).includes('/_global/control.json')) return { ok: true, json: async () => ({ controls: {} }) };
            if (String(url).includes('/manifest.json')) {
                if (manifestMode === 'missing') return { ok: false, status: 404, json: async () => ({}) };
                if (manifestMode === 'invalid') return { ok: true, json: async () => ({ siteKey: config.siteKey, environments: {} }) };
                return { ok: true, json: async () => ({
                    siteKey: config.siteKey,
                    environments: { production: {
                        version: manifestVersion,
                        path: `/configs/${config.siteKey}/production.v${manifestVersion}.${'a'.repeat(16)}.json`,
                        sha256: 'a'.repeat(64),
                    } },
                }) };
            }
            if (/production\.v\d+\.[a-f0-9]+\.json/.test(String(url))) {
                return immutableConfig ? { ok: true, json: async () => structuredClone(immutableConfig) } : { ok: false, status: 404, json: async () => ({}) };
            }
            return aliasConfig ? { ok: true, json: async () => structuredClone(aliasConfig) } : { ok: false, status: 404, json: async () => ({}) };
        },
        addEventListener(name, callback) { (listeners[name] ||= []).push(callback); },
        dispatchEvent(event) { (listeners[event.type] || []).forEach((callback) => callback(event)); },
        __HM_DISABLE_AUTOBOOT__: true,
    };
    if (deferredTcf) {
        sandbox.__tcfapi = (command, version, callback) => {
            assert.equal(command, 'addEventListener');
            assert.equal(version, 2);
            metrics.tcfCallback = callback;
        };
    }
    if (gppResponse) {
        sandbox.__gpp = (command, callback) => {
            assert.equal(command, 'ping');
            callback(structuredClone(gppResponse), true);
        };
    }
    sandbox.window = sandbox;
    vm.runInNewContext(runtimeSource, sandbox, { filename: 'hm-loader.js' });

    return { sandbox, metrics, elements };
}

test('loads GPT once, defines the slot, applies mappings and targeting', async () => {
    const { sandbox, metrics } = createHarness(activeConfig());
    await sandbox.HorusMediaLoader.boot();
    await sandbox.HorusMediaLoader.scan();

    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.defined.length, 1);
    assert.equal(metrics.defined[0].path, '/123456789/article_top');
    assert.deepEqual(metrics.pageTargeting.site, ['test']);
    assert.deepEqual(metrics.slotTargeting.position, ['article_top']);
    assert.equal(metrics.singleRequest, 1);
    assert.equal(metrics.services, 1);
    assert.equal(metrics.displayed.length, 1);
    assert.equal(metrics.lazy, null, 'GPT lazy loading is never enabled, even for a legacy lazyLoad flag');
    assert.equal(metrics.fetches.length, 3);
    assert.match(metrics.fetches[1], /\/manifest\.json$/);
    assert.match(metrics.fetches[2], /production\.v5\.[a-f0-9]+\.json$/);
});

test('one live interstitial serves repeated scans; a rejected or destroyed slot remains replaceable', async () => {
    const config = activeConfig();
    config.placements.push({ ...config.placements[0], code: 'inter', type: 'INTERSTITIAL', outOfPageFormat: 'INTERSTITIAL' });
    const { sandbox, metrics } = createHarness(config, { placementCodes: ['inter', 'inter', 'article_top'] });
    const live = [];
    let attempts = 0;
    sandbox.googletag.pubads().getSlots = () => live.slice();
    sandbox.googletag.defineOutOfPageSlot = () => {
        attempts++;
        if (attempts === 1 || live.length) return null;
        const slot = { addService() { live.push(slot); } };
        return slot;
    };
    await sandbox.HorusMediaLoader.boot();
    assert.equal(attempts, 2);
    for (let i = 0; i < 10; i++) await sandbox.HorusMediaLoader.scan();
    assert.equal(attempts, 2);
    assert.equal(metrics.displayed.filter(id => id === 'out-of-page').length, 1);
    assert.equal(metrics.defined.length, 1);
    live.length = 0;
    await sandbox.HorusMediaLoader.scan();
    assert.equal(attempts, 3);
    assert.equal(metrics.displayed.filter(id => id === 'out-of-page').length, 2);
});

test('built release mismatch hands boot to the delegated Loader without sharing runtime Promises', async () => {
    const selected = activeConfig({
        loader: {
            version: '1.3.0',
            assetUrl: 'https://cdn.horusmedia.net/assets/hm-loader.min.js',
            cacheBust: 5,
        },
    });
    const { sandbox, metrics } = createHarness(selected, {
        delegatedLoader: true,
        runtimeSource: builtLoaderSource,
    });

    const firstBoot = sandbox.HorusMediaLoader.boot();
    const concurrentBoot = sandbox.HorusMediaLoader.boot();
    assert.equal(concurrentBoot, firstBoot);
    await Promise.all([firstBoot, concurrentBoot]);

    assert.equal(metrics.fetches.length, 3, 'fresh handoff reuses the exact static snapshot');
    assert.equal(metrics.delegatedLoads, 1);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, true);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.booting, null);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.monetizationStartPromise, null);
    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.defined.length, 1);
    assert.equal(metrics.displayed.length, 1);
    assert.equal(sandbox.__HM_DISABLE_AUTOBOOT__, true);

    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.delegatedLoads, 1);
    assert.equal(metrics.gptLoads, 1);
});

test('built forced refresh joins an in-flight delegated release handoff', async () => {
    const selected = activeConfig({
        loader: {
            version: '1.3.0',
            assetUrl: 'https://cdn.horusmedia.net/assets/hm-loader.min.js',
            cacheBust: 5,
        },
    });
    const { sandbox, metrics } = createHarness(selected, {
        delegatedLoader: true,
        deferredDelegatedLoader: true,
        runtimeSource: builtLoaderSource,
    });

    const firstBoot = sandbox.HorusMediaLoader.boot();
    for (let attempt = 0; attempt < 10 && !metrics.releaseDelegatedLoader; attempt += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }

    assert.equal(metrics.delegatedLoads, 1);
    assert.equal(typeof metrics.releaseDelegatedLoader, 'function');
    assert.equal(metrics.gptLoads, 0);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, false);

    const refreshDuringHandoff = sandbox.HorusMediaLoader.refresh();
    assert.equal(refreshDuringHandoff, sandbox.__HM_RELEASE_HANDOFF_PROMISE__);
    assert.equal(metrics.delegatedLoads, 1);
    assert.equal(metrics.gptLoads, 0);

    metrics.releaseDelegatedLoader();
    await Promise.all([firstBoot, refreshDuringHandoff]);

    assert.equal(metrics.delegatedLoads, 1);
    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.defined.length, 1);
    assert.equal(metrics.displayed.length, 1);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, true);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.booting, null);
    assert.equal(sandbox.__HM_RELEASE_HANDOFF_PROMISE__, null);
});

test('built delegated script load completion disarms the handoff timeout before delegated boot settles', async () => {
    const selected = activeConfig({
        loader: {
            version: '1.3.0',
            assetUrl: 'https://cdn.horusmedia.net/assets/hm-loader.min.js',
            cacheBust: 5,
        },
    });
    const { sandbox, metrics } = createHarness(selected, {
        delegatedLoader: true,
        deferredDelegatedLoader: true,
        manualDelegatedTimeout: true,
        runtimeSource: builtLoaderSource,
    });

    const firstBoot = sandbox.HorusMediaLoader.boot();
    for (let attempt = 0; attempt < 10 && (!metrics.expireDelegatedHandoff || !metrics.releaseDelegatedLoader); attempt += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
    assert.equal(typeof metrics.expireDelegatedHandoff, 'function');
    assert.equal(typeof metrics.releaseDelegatedLoader, 'function');

    metrics.releaseDelegatedLoader();

    // Simulate the stale 15s callback firing after the replacement script loaded
    // but while its delegated boot is still settling. The load timeout must be
    // inert now so the delegated runtime can reach its own bounded gate decision.
    metrics.expireDelegatedHandoff();
    await firstBoot;

    assert.equal(sandbox.__HM_RELEASE_HANDOFF_FAILED__, undefined);
    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.defined.length, 1);
    assert.equal(metrics.displayed.length, 1);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, true);
    assert.equal(sandbox.__HM_RELEASE_HANDOFF_PROMISE__, null);
});

test('built failed handoff stays closed across late arrival and forced refresh', async () => {
    const selected = activeConfig({
        loader: {
            version: '1.3.0',
            assetUrl: 'https://cdn.horusmedia.net/assets/hm-loader.min.js',
            cacheBust: 5,
        },
    });
    const { sandbox, metrics } = createHarness(selected, {
        delegatedLoader: true,
        deferredDelegatedLoader: true,
        manualDelegatedTimeout: true,
        runtimeSource: builtLoaderSource,
    });

    const firstBoot = sandbox.HorusMediaLoader.boot();
    for (let attempt = 0; attempt < 10 && !metrics.expireDelegatedHandoff; attempt += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
    assert.equal(typeof metrics.expireDelegatedHandoff, 'function');
    assert.equal(typeof metrics.releaseDelegatedLoader, 'function');

    metrics.expireDelegatedHandoff();
    await firstBoot;

    assert.equal(sandbox.__HM_RELEASE_HANDOFF_FAILED__, true);
    assert.equal(sandbox.__HM_DISABLE_AUTOBOOT__, true);
    assert.equal(metrics.gptLoads, 0);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, false);

    await sandbox.HorusMediaLoader.refresh();
    assert.equal(metrics.gptLoads, 0);

    metrics.releaseDelegatedLoader();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(metrics.gptLoads, 0);
    assert.equal(sandbox.__HORUS_MEDIA_LOADER_STATE__.adInitializationStarted, false);

    await sandbox.HorusMediaLoader.refresh();
    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
    assert.equal(metrics.displayed.length, 0);
});

test('concurrent scans while GPT loads reserve one GAM slot owner', async () => {
    const { sandbox, metrics } = createHarness(activeConfig(), { deferredGpt: true });
    const boot = sandbox.HorusMediaLoader.boot();
    for (let attempt = 0; attempt < 10 && !metrics.releaseGpt; attempt += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }

    assert.equal(metrics.gptLoads, 1);
    const concurrentScan = sandbox.HorusMediaLoader.scan();
    metrics.releaseGpt();
    await Promise.all([boot, concurrentScan]);

    assert.equal(metrics.defined.length, 1);
    assert.equal(metrics.displayed.length, 1);
});

test('legacy privacy settings and an unresolved CMP do not delay or override GPT', async () => {
    const selected = activeConfig({privacy: {mode:'STRICT', requireConsentBeforeAds:true,
        cmp:{timeoutMs:10000,actionOnTimeout:'BLOCK_ADS'}}});
    const {sandbox,metrics} = createHarness(selected,{unifiedConfig:true,deferredTcf:true,gpc:true});
    const cmp = sandbox.__tcfapi;
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.gptLoads,1);
    assert.equal(metrics.defined.length,1);
    assert.equal(metrics.tcfCallback,null);
    assert.equal(sandbox.__tcfapi,cmp);
    assert.deepEqual(metrics.privacySettings,[]);
    assert.equal(metrics.pageConfigs[0].privacyTreatments,undefined);
    assert.equal(metrics.pageConfigs[0].disableInitialLoad,true);
});

test('paused sites never load GPT or define an advertising slot', async () => {
    const { sandbox, metrics } = createHarness(activeConfig({ status: 'paused', immediatePause: true }));
    await sandbox.HorusMediaLoader.boot();

    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
    assert.equal(metrics.displayed.length, 0);
});

test('disabled placements generate no Google advertising calls', async () => {
    const config = activeConfig();
    config.placements[0].enabled = false;
    config.placements[0].status = 'disabled';
    const { sandbox, metrics } = createHarness(config);
    await sandbox.HorusMediaLoader.boot();

    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
});

test('unauthorized hostnames cannot load valid placements', async () => {
    const { sandbox, metrics } = createHarness(activeConfig(), { hostname: 'attacker.example' });
    await sandbox.HorusMediaLoader.boot();

    assert.equal(metrics.fetches.length, 3);
    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
});

test('force refresh cache-busts the static configuration without a Laravel request', async () => {
    const { sandbox, metrics } = createHarness(activeConfig());
    await sandbox.HorusMediaLoader.boot();
    await sandbox.HorusMediaLoader.refresh();

    assert.equal(metrics.fetches.length, 6);
    assert.match(metrics.fetches[1], /\/configs\/HM_TEST\/manifest\.json$/);
    assert.match(metrics.fetches[4], /manifest\.json\?v=\d+$/);
    assert.ok(metrics.fetches.every((url) => url.startsWith('https://cdn.horusmedia.net/configs/')));
    assert.equal(metrics.gptLoads, 1);
});

test('global ad-serving kill switch prevents GPT and slot activation', async () => {
    const { sandbox, metrics } = createHarness(activeConfig({ controls: { adServingDisabled: true } }));
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
    assert.equal(metrics.displayed.length, 0);
});

test('global CDN control stops before fetching site configuration', async () => {
    const { sandbox, metrics } = createHarness(activeConfig());
    const originalFetch = sandbox.fetch;
    sandbox.fetch = async (url) => {
        metrics.fetches.push(String(url));
        if (String(url).includes('/_global/control.json')) return { ok: true, json: async () => ({ controls: { adServingDisabled: true } }) };
        return originalFetch(url);
    };
    metrics.fetches.length = 0;
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.fetches.length, 1);
    assert.equal(metrics.gptLoads, 0);
});

test('falls back to the compatibility production alias when manifest propagation is incomplete', async () => {
    const { sandbox, metrics } = createHarness(activeConfig(), { manifestMode: 'missing' });
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.fetches.length, 3);
    assert.match(metrics.fetches[2], /\/production\.json$/);
});

test('a freshly revalidated newer alias handles a stale manifest', async () => {
    const { sandbox, metrics } = createHarness(activeConfig(), { manifestVersion: 4, immutableConfig: activeConfig({ configVersion: 5 }) });
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.gptLoads, 1);
    assert.equal(metrics.fetches.length, 4);
    assert.match(metrics.fetches[3], /\/production\.json$/);
});

test('missing or corrupted configuration stops safely without ad calls', async () => {
    const corrupted = activeConfig({ siteKey: 'WRONG_SITE' });
    const { sandbox, metrics } = createHarness(activeConfig(), { manifestMode: 'missing', aliasConfig: corrupted });
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.gptLoads, 0);
    assert.equal(metrics.defined.length, 0);
});

test('all Horus runtime requests stay on the loader static origin with no telemetry or app request', async () => {
    const { sandbox, metrics } = createHarness(activeConfig());
    await sandbox.HorusMediaLoader.boot();
    await sandbox.HorusMediaLoader.scan();
    assert.ok(metrics.fetches.every((url) => url.startsWith('https://cdn.horusmedia.net/configs/')));
    assert.ok(metrics.fetches.every((url) => !url.includes('app.horusmedia.net')));
    assert.ok(metrics.fetches.every((url) => !/telemetry|impression|event/i.test(url)));
});

test('normal Loader boot sends no privacy diagnostic request', async () => {
    const { sandbox, metrics } = createHarness(activeConfig());
    await sandbox.HorusMediaLoader.boot();

    assert.equal(metrics.diagnosticPosts.length, 0);
    assert.ok(metrics.fetches.every((url) => !url.includes('/privacy-diagnostics/report')));
});

test('retired privacy diagnostic never sends requests or delays advertising', async () => {
    const {sandbox,metrics} = createHarness(activeConfig(),{diagnosticToken:'d'.repeat(64),deferredTcf:true});
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.diagnosticPosts.length,0);
    assert.equal(metrics.tcfCallback,null);
    assert.equal(metrics.gptLoads,1);
});

for (const [label, runtimeSource] of [['source', loaderSource], ['built', builtLoaderSource]]) {
    test(`rejected hostname stays blocked after public scan (${label})`, async () => {
        const { sandbox, metrics } = createHarness(activeConfig(), { hostname: 'foreign.example', runtimeSource });
        await sandbox.HorusMediaLoader.boot();
        await sandbox.HorusMediaLoader.scan();
        sandbox.HorusMediaLoader._resetForTests();
        assert.equal(metrics.gptLoads, 0);
        assert.equal(metrics.defined.length, 0);
        assert.equal(metrics.displayed.length, 0);
    });
}

for (const changed of ['hostname', 'siteKey', 'configVersion', 'same-version']) {
    test(`deferred GPT rechecks serving context: ${changed}`, async () => {
        const { sandbox, metrics } = createHarness(activeConfig(), { deferredGpt: true });
        const pending = sandbox.HorusMediaLoader.boot();
        for (let i = 0; i < 20 && !metrics.releaseGpt; i++) await new Promise(resolve => setImmediate(resolve));
        assert.equal(typeof metrics.releaseGpt, 'function');
        if (changed === 'hostname') sandbox.location.hostname = 'foreign.example';
        else {
            const state = sandbox.__HORUS_MEDIA_LOADER_STATE__;
            state.config = { ...state.config };
            if (changed === 'siteKey') state.config.siteKey = 'OTHER_SITE';
            if (changed === 'configVersion') state.config.configVersion++;
        }
        metrics.releaseGpt();
        await pending;
        sandbox.HorusMediaLoader._resetForTests();
        assert.equal(metrics.defined.length, changed === 'same-version' ? 1 : 0);
        assert.equal(metrics.displayed.length, changed === 'same-version' ? 1 : 0);
    });
}


test('slow delegated handoff revalidates configuration instead of adopting an old snapshot',async()=>{
    const selected=activeConfig({loader:{version:'1.3.0',assetUrl:'https://cdn.horusmedia.net/assets/hm-loader.min.js'}});
    const {sandbox,metrics}=createHarness(selected,{delegatedLoader:true,deferredDelegatedLoader:true,runtimeSource:builtLoaderSource});
    const boot=sandbox.HorusMediaLoader.boot();
    for(let n=0;n<20&&!metrics.releaseDelegatedLoader;n++)await new Promise(r=>setImmediate(r));
    assert.equal(metrics.fetches.length,3);
    sandbox.Date=class extends Date {static now(){return Date.now()+6000;}};
    metrics.releaseDelegatedLoader();await boot;
    assert.equal(metrics.fetches.length,6);
    assert.equal(metrics.gptLoads,1);
});

test('build pin delegates across equal semantic versions to an immutable SRI protected archive',async()=>{
    const digest='1bdbd462baebd358afce12cc4278a34fd90054b3ec8076d9f344a4e90a444751';
    const registry=JSON.parse(await readFile(new URL('../../public/assets/loader/releases.json',import.meta.url),'utf8'));
    const record=registry[digest];
    const archived=await readFile(new URL('../../public/assets/loader/'+record.file,import.meta.url),'utf8');
    assert.equal(createHash('sha256').update(archived).digest('hex'),digest);
    const selected=activeConfig({loader:{version:record.version,assetUrl:'https://cdn.horusmedia.net/runtime/loader/'+record.file,
        runtimeBuild:record.runtimeBuild,integrity:'sha256-'+Buffer.from(digest,'hex').toString('base64'),cacheBust:7}});
    const {sandbox,metrics}=createHarness(selected,{delegatedLoader:true,delegatedSource:archived,runtimeSource:builtLoaderSource});
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.delegatedLoads,1);
    assert.equal(metrics.gptLoads,1);
    assert.equal(metrics.defined.length,1);
    assert.equal(metrics.delegatedScript.integrity,selected.loader.integrity);
    assert.equal(metrics.delegatedScript.crossOrigin,'anonymous');
    assert.equal(sandbox.HorusMediaLoader.getStartupTrace().runtimeBuild,record.runtimeBuild);
});

test('build pin rejects a wrong archive runtime before monetization',async()=>{
    const selected=activeConfig({loader:{version:'2.0.0',assetUrl:'https://cdn.horusmedia.net/runtime/loader/hm-loader.1234567890abcdef.min.js',
        runtimeBuild:'sha256:'+'a'.repeat(64),integrity:'sha256-'+Buffer.alloc(32).toString('base64'),cacheBust:7}});
    const {sandbox,metrics}=createHarness(selected,{delegatedLoader:true,runtimeSource:builtLoaderSource});
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.delegatedLoads,1);
    assert.equal(metrics.gptLoads,0);
    assert.equal(metrics.defined.length,0);
    assert.equal(sandbox.__HM_RELEASE_HANDOFF_FAILED__,true);
});

test('matching current build pin avoids handoff and default boot retains the same request order',async()=>{
    const h=createHarness(activeConfig(),{runtimeSource:builtLoaderSource});
    const build=h.sandbox.HorusMediaLoader.getRuntimeBuild();
    const digest=createHash('sha256').update(builtLoaderSource).digest('hex');
    const selected=activeConfig({loader:{version:'2.0.0',assetUrl:'https://cdn.horusmedia.net/runtime/loader/hm-loader.'+digest.slice(0,16)+'.min.js',
        runtimeBuild:build,integrity:'sha256-'+Buffer.from(digest,'hex').toString('base64'),cacheBust:7}});
    const {sandbox,metrics}=createHarness(selected,{delegatedLoader:true,runtimeSource:builtLoaderSource});
    await sandbox.HorusMediaLoader.boot();
    assert.equal(metrics.delegatedLoads,0);
    assert.equal(metrics.gptLoads,1);
    assert.equal(metrics.fetches.length,3);
});
