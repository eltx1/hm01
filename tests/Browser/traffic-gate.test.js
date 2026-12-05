import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';

const gateSource = await readFile(new URL('../../public/assets/traffic-gate/horus-traffic-gate.js', import.meta.url), 'utf8');
const ALWAYS_PASS_INVISIBLE = '1x00000000000000000000BB';
const ALWAYS_FAIL_INVISIBLE = '2x00000000000000000000BB';
const NONCE = 'Task49Nonce_0123456789abcdef';
const SITE_KEY = 'HM_TASK49_SITE';
const GATE_ORIGIN = 'https://verify.horusmedia.net';
const ADMIN_ORIGIN = 'https://app.horusmedia.net';

function configFor(hostname, turnstileSiteKey = '0x4AAAAA_task49_public_key') {
    return {
        siteKey: SITE_KEY,
        allowedHostnames: [hostname],
        trafficGate: {
            enabled: true,
            provider: 'CLOUDFLARE_TURNSTILE_SERVER_VERIFIED',
            gateOrigin: GATE_ORIGIN,
            siteKey: turnstileSiteKey,
            policy: 'BALANCED',
            readiness: 'READY',
            timings: {
                initialWaitMs: 1500,
                maxWaitMs: 6000,
                retryIntervalMs: 1500,
            },
            activityRecoveryEnabled: true,
        },
    };
}

const VERIFY_CONNECTION = { rel: 'preconnect', as: undefined, href: 'https://siteverify.horusmedia.net', crossOrigin: 'anonymous' };

function createHarness({
    parentOrigin = 'https://publisher.example',
    allowedHostname = 'publisher.example',
    behavior = 'pass',
    verificationReplies = null,
    configReplies = null,
    cryptoOverride = null,
    config = configFor(allowedHostname),
    deferConfig = false,
    deferLibrary = false,
    libraryError = false,
    documentPreparation = false,
    hideReferrer = false,
    ancestorOrigins,
    deferVerification = false,
    missingGateView = false,
    configUrls = [],
    storage = undefined,
} = {}) {
    const messages = [];
    const verificationCalls = [];
    const verificationRequests = [];
    const timers = [];
    const elements = new Map();
    let messageHandler = null;
    let renderOptions = null;
    let renderCount = 0;
    let resetCount = 0;
    const scriptRequests = [];
    const preloads = [];
    let releaseConfig;
    let releaseLibrary;
    let releaseVerification;
    let clock = 1000;

    const parent = {
        postMessage(payload, targetOrigin) {
            messages.push({ payload, targetOrigin });
        },
    };

    const turnstile = {
        render(_container, options) {
            renderCount += 1;
            renderOptions = options;
            queueMicrotask(() => {
                if (behavior === 'pass') options.callback('TOKEN_MUST_NOT_LEAVE_FRAME');
                if (behavior === 'fail') options['error-callback']('300001');
                if (behavior === 'timeout') options['timeout-callback']();
                if (behavior === 'unsupported') options['unsupported-callback']();
            });
            return 'task49-widget';
        },
        reset() {
            resetCount += 1;
            queueMicrotask(() => {
                if (behavior === 'fail') renderOptions['error-callback']('300001');
            });
        },
        remove() {},
    };

    const document = {
        referrer: hideReferrer ? '' : parentOrigin + '/',
        documentElement: { dataset: {} },
        head: {
            appendChild(script) {
                if (script.tag === 'link') { preloads.push({ rel: script.rel, as: script.as, href: script.href, ...(script.crossOrigin ? { crossOrigin: script.crossOrigin } : {}) }); return script; }
                elements.set(script.id, script);
                scriptRequests.push(script.src);
                releaseLibrary = () => {
                    if (libraryError) script.listeners.error?.();
                    else {
                        context.window.turnstile = turnstile;
                        script.listeners.load?.();
                    }
                };
                if (!deferLibrary) releaseLibrary();
                return script;
            },
        },
        getElementById(id) {
            if (id === 'horus-turnstile') return { id };
            return elements.get(id) ?? null;
        },
        createElement(tag) {
            if (tag === 'link') return { tag };
            assert.equal(tag, 'script');
            return {
                listeners: {},
                addEventListener(type, callback) { this.listeners[type] = callback; },
            };
        },
    };

    function fakeSetTimeout(callback, delay) {
        const timer = { callback, delay, active: true };
        timers.push(timer);
        return timer;
    }

    function fakeClearTimeout(timer) {
        if (timer) timer.active = false;
    }

    const context = vm.createContext({
        console,
        AbortController,
        Date: class extends Date { static now() { return clock; } },
        document,
        URL,
        encodeURIComponent,
        Number,
        String,
        Promise,
        queueMicrotask,
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        fetch: async (url, options) => {
            if (url.startsWith('https://siteverify.')) {
                verificationCalls.push(JSON.parse(options.body));
                verificationRequests.push({ method: options.method, credentials: options.credentials, headers: { ...options.headers } });
                const next = verificationReplies?.shift() ?? { status: 200, body: { success: true, pageNonce: NONCE } };
                const response = { ok: next.status === 200, status: next.status, json: async () => next.body };
                if (deferVerification) return new Promise(resolve => { releaseVerification = () => resolve(response); });
                return response;
            }
            configUrls.push(url);
            if (missingGateView === 'unreachable' && url.endsWith('/gate.json')) throw new TypeError('network');
            if (missingGateView && url.endsWith('/gate.json')) return { ok: false, status: 404, json: async () => ({}) };
            const status = configReplies?.shift() ?? (config !== null ? 200 : 404);
            const response = { ok: status === 200, status, json: async () => config };
            if (deferConfig) return new Promise(resolve => { releaseConfig = () => resolve(response); });
            return response;
        },
    });
    context.window = {
        crypto: cryptoOverride ?? { randomUUID: () => 'd4b420a9-217b-413b-bf1d-8bf0a1825a7d' },
        location: { origin: GATE_ORIGIN, ancestorOrigins, hash: documentPreparation ? '#prepare' : '' },
        parent,
        turnstile: undefined,
        ...(storage !== undefined ? { localStorage: storage } : {}),
        addEventListener(type, callback) {
            if (type === 'message') messageHandler = callback;
        },
    };

    vm.runInContext(gateSource, context, { filename: 'horus-traffic-gate.js' });

    async function flush() {
        for (let index = 0; index < 12; index++) await Promise.resolve();
    }

    async function hello(overrides = {}) {
        assert.ok(messageHandler, 'gate must install a message listener');
        await messageHandler({
            source: parent,
            origin: parentOrigin,
            data: {
                type: 'HORUS_TRAFFIC_GATE_HELLO',
                protocolVersion: 2,
                pageNonce: NONCE,
                sitePublicKey: SITE_KEY,
                ...overrides,
            },
        });
        await flush();
    }

    async function prepare(overrides = {}, { origin = parentOrigin, source = parent } = {}) {
        assert.ok(messageHandler, 'gate must install a message listener');
        await messageHandler({
            source,
            origin,
            data: { type: 'HORUS_TRAFFIC_GATE_PREPARE', protocolVersion: 2, sitePublicKey: SITE_KEY, ...overrides },
        });
        await flush();
    }

    async function runTimer(delay) {
        const timer = timers.find((candidate) => candidate.active && candidate.delay === delay);
        assert.ok(timer, `expected active ${delay}ms timer`);
        timer.active = false;
        timer.callback();
        await flush();
    }

    return {
        messages,
        verificationCalls,
        verificationRequests,
        timers,
        hello,
        prepare,
        runTimer,
        flush,
        scriptRequests,
        preloads,
        releaseConfig: () => releaseConfig(),
        releaseLibrary: () => releaseLibrary(),
        releaseVerification: () => releaseVerification(),
        elapse: ms => { clock += ms; },
        get renderCount() { return renderCount; },
        get resetCount() { return resetCount; },
        get renderOptions() { return renderOptions; },
    };
}

test('authorized Site origin receives READY then PASS with the exact nonce and no token exposed to parent', async () => {
    const harness = createHarness({ behavior: 'pass' });
    await harness.hello();

    assert.equal(harness.renderCount, 1);
    assert.deepEqual(harness.messages.map(({ payload }) => payload.type), [
        'HORUS_TRAFFIC_GATE_READY',
        'HORUS_TRAFFIC_GATE_PROGRESS',
        'HORUS_TRAFFIC_GATE_PROGRESS',
        'HORUS_TRAFFIC_GATE_PASS',
    ]);
    for (const { payload, targetOrigin } of harness.messages) {
        assert.equal(payload.protocolVersion, 2);
        assert.equal(payload.pageNonce, NONCE);
        assert.equal(targetOrigin, 'https://publisher.example');
        assert.equal(JSON.stringify(payload).includes('TOKEN_MUST_NOT_LEAVE_FRAME'), false);
    }
    assert.equal(harness.renderOptions['response-field'], false);
    assert.equal(harness.renderOptions.retry, 'never');
});

test('unauthorized parent origin cannot render a challenge or verify despite a prepared library', async () => {
    const harness = createHarness({
        parentOrigin: 'https://attacker.example',
        allowedHostname: 'publisher.example',
        behavior: 'pass',
    });
    await harness.hello();

    assert.equal(harness.renderCount, 0);
    assert.equal(harness.verificationCalls.length, 0);
    assert.equal(harness.messages.length, 1);
    assert.equal(harness.messages[0].payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
    assert.equal(harness.messages[0].payload.state, 'DENIED');
    assert.equal(harness.messages[0].targetOrigin, 'https://attacker.example');
});

test('Turnstile library loads while config is pending but no challenge starts before authorization', async () => {
    const harness = createHarness({ deferConfig: true });
    const boot = harness.hello();
    await harness.flush();
    assert.deepEqual(harness.scriptRequests, ['https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit']);
    assert.equal(harness.renderCount, 0);
    assert.equal(harness.verificationCalls.length, 0);
    assert.equal(harness.messages.length, 0);
    harness.releaseConfig();
    await boot;
    assert.equal(harness.renderCount, 1);
    assert.equal(harness.verificationCalls.length, 1);
    assert.equal(harness.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('authorized config still waits for the parallel library before rendering', async () => {
    const harness = createHarness({ deferLibrary: true });
    const boot = harness.hello();
    await harness.flush();
    assert.equal(harness.renderCount, 0);
    assert.equal(harness.verificationCalls.length, 0);
    harness.releaseLibrary();
    await boot;
    assert.equal(harness.renderCount, 1);
    assert.equal(harness.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('parallel library rejection is handled while config is pending and never authorizes a challenge', async () => {
    for (const allowedHostname of ['publisher.example', 'other.example']) {
        const harness = createHarness({ deferConfig: true, libraryError: true, allowedHostname });
        const boot = harness.hello();
        await harness.flush();
        harness.releaseConfig();
        await boot;
        assert.equal(harness.renderCount, 0);
        assert.equal(harness.verificationCalls.length, 0);
        assert.equal(harness.messages.at(-1).payload.type,
            allowedHostname === 'publisher.example' ? 'HORUS_TRAFFIC_GATE_ERROR' : 'HORUS_TRAFFIC_GATE_DENIED');
    }
});

test('late config or library completion cannot revive an expired parallel boot', async () => {
    for (const pending of ['config', 'library']) {
        const harness = createHarness({ deferConfig: pending === 'config', deferLibrary: pending === 'library' });
        const boot = harness.hello();
        await harness.flush();
        const deadline = harness.timers.find(timer => timer.active && timer.delay > 4000);
        await harness.runTimer(deadline.delay);
        if (pending === 'config') harness.releaseConfig();
        else harness.releaseLibrary();
        await boot;
        assert.equal(harness.renderCount, 0);
        assert.equal(harness.verificationCalls.length, 0);
        assert.deepEqual(harness.messages.map(({ payload }) => payload.type), ['HORUS_TRAFFIC_GATE_TIMEOUT']);
    }
});

test('malformed HELLO never starts parallel preparation', async () => {
    const harness = createHarness();
    await harness.hello({ pageNonce: 'bad' });
    assert.equal(harness.scriptRequests.length, 0);
    assert.equal(harness.renderCount, 0);
    assert.equal(harness.verificationCalls.length, 0);
});

test('Cloudflare Invisible always-fail test key exercises one bounded retry then ERROR', async () => {
    const harness = createHarness({ parentOrigin: ADMIN_ORIGIN, behavior: 'fail' });
    await harness.hello({
        testMode: true,
        candidateSiteKey: ALWAYS_FAIL_INVISIBLE,
    });

    assert.equal(harness.renderOptions.sitekey, ALWAYS_FAIL_INVISIBLE);
    assert.equal(harness.messages[0].payload.type, 'HORUS_TRAFFIC_GATE_READY');
    assert.equal(harness.messages.some(({ payload }) => payload.type === 'HORUS_TRAFFIC_GATE_ERROR'), false);

    await harness.runTimer(1500);

    assert.equal(harness.resetCount, 1);
    const error = harness.messages.at(-1);
    assert.equal(error.payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
    assert.equal(error.payload.state, 'ERROR');
    assert.equal(error.payload.code, '300001');
    assert.equal(error.targetOrigin, ADMIN_ORIGIN);
});

test('Turnstile timeout callback produces a bounded TIMEOUT message', async () => {
    const harness = createHarness({ behavior: 'timeout' });
    await harness.hello();

    const timeout = harness.messages.at(-1);
    assert.equal(timeout.payload.type, 'HORUS_TRAFFIC_GATE_TIMEOUT');
    assert.equal(timeout.payload.state, 'TIMEOUT');
    assert.equal(timeout.payload.pageNonce, NONCE);
});

test('Admin test mode is denied outside canonical Admin origin and accepts official Invisible pass key at Admin origin', async () => {
    const denied = createHarness({ parentOrigin: 'https://publisher.example', behavior: 'pass' });
    await denied.hello({ testMode: true, candidateSiteKey: ALWAYS_PASS_INVISIBLE });
    assert.equal(denied.renderCount, 0);
    assert.equal(denied.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
    assert.equal(denied.messages.at(-1).payload.category, 'ADMIN_TEST_ORIGIN_REQUIRED');

    const allowed = createHarness({ parentOrigin: ADMIN_ORIGIN, behavior: 'pass' });
    await allowed.hello({ testMode: true, candidateSiteKey: ALWAYS_PASS_INVISIBLE });
    assert.equal(allowed.renderOptions.sitekey, ALWAYS_PASS_INVISIBLE);
    assert.equal(allowed.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    assert.equal(allowed.messages.at(-1).targetOrigin, ADMIN_ORIGIN);
});

test('invalid or mismatched Site configuration never authorizes a challenge', async () => {
    const wrongSite = configFor('publisher.example');
    wrongSite.siteKey = 'OTHER_SITE';
    const harness = createHarness({ config: wrongSite, behavior: 'pass' });
    await harness.hello();

    assert.equal(harness.renderCount, 0);
    assert.equal(harness.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
});

 test('a rejected server verification never emits PASS even after a client callback', async () => {
    const harness = createHarness({ verificationReplies: [{ status: 422, body: { success: false, retryable: false } }] });
    await harness.hello();
    assert.equal(harness.verificationCalls.length, 1);
    assert.equal(harness.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
    assert.equal(harness.messages.some(item => item.payload.type === 'HORUS_TRAFFIC_GATE_PASS'), false);
});
test('transient verification is retried once with the same token and idempotency key', async () => {
    const harness = createHarness({ verificationReplies: [{ status: 503, body: { success: false, retryable: true } }] });
    await harness.hello();
    assert.equal(harness.messages.filter(({ payload }) => payload.type !== 'HORUS_TRAFFIC_GATE_PROGRESS').at(-1).payload.type, 'HORUS_TRAFFIC_GATE_READY');
    assert.equal(harness.messages.at(-1).payload.phase, 'verify');
    assert.equal(harness.messages.some(({ payload }) => payload.type === 'HORUS_TRAFFIC_GATE_PASS'), false);
    await harness.runTimer(1500);
    assert.equal(harness.verificationCalls.length, 2);
    assert.deepEqual(harness.verificationCalls[0], harness.verificationCalls[1]);
    assert.equal(harness.messages.at(-1).payload.serverVerified, true);
});
test('two transient failures terminate without an unbounded request loop', async () => {
    const fail = { status: 503, body: { success: false, retryable: true } };
    const harness = createHarness({ verificationReplies: [fail, fail] });
    await harness.hello();
    await harness.runTimer(1500);
    assert.equal(harness.verificationCalls.length, 2);
    assert.equal(harness.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
});


test('parked document readiness sends no secret and does not start a challenge or verify', async () => {
    const h = createHarness({documentPreparation:true});
    assert.equal(h.messages.length, 1);
    assert.equal(h.messages[0].payload.type, 'HORUS_TRAFFIC_GATE_DOCUMENT_READY');
    assert.equal(h.messages[0].targetOrigin, 'https://publisher.example');
    assert.deepEqual(Object.keys(h.messages[0].payload).sort(), ['protocolVersion','type']);
    assert.equal(h.scriptRequests.length, 0, 'the library is not executed before HELLO');
    // Download only: the library bytes are preloaded, never run.
    // The token check connection is opened (connection only, nothing sent).
    assert.deepEqual(h.preloads, [{ rel: 'preload', as: 'script', href: 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit' },
        VERIFY_CONNECTION]);
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    await h.hello();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});


test('parked frame with no referrer addresses only the immediate HTTPS parent', async () => {
    const h = createHarness({ documentPreparation: true, hideReferrer: true,
        allowedHostname: 'different.example', ancestorOrigins: ['https://publisher.example', 'https://outer.example'] });
    assert.equal(h.messages.length, 1);
    assert.equal(h.messages[0].targetOrigin, 'https://publisher.example');
    assert.equal(h.messages[0].payload.type, 'HORUS_TRAFFIC_GATE_DOCUMENT_READY');
    assert.equal(h.scriptRequests.length, 0);
    assert.equal(h.preloads.length, 2);
    await h.hello();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
    assert.equal(h.renderCount, 0, 'a preloaded library never lets an unauthorized parent render');
    assert.equal(h.verificationCalls.length, 0);
});

test('opaque immediate parent does not fall through to an outer origin', () => {
    const h = createHarness({ documentPreparation: true, hideReferrer: true,
        ancestorOrigins: ['null', 'https://outer.example'] });
    assert.equal(h.messages.length, 0);
});

test('missing preparation referrer sends no wildcard message and preserves normal HELLO', async () => {
    const h = createHarness({documentPreparation:true, hideReferrer:true});
    assert.equal(h.messages.length, 0);
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    await h.hello();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

for (const elapsed of [10001, 14999, 15000, 16000]) {
    test(`iframe server response at ${elapsed}ms respects the absolute 15 second deadline`, async () => {
        const config = configFor('publisher.example');
        config.trafficGate.timings.maxWaitMs = 15000;
        const h = createHarness({ config, behavior: 'pending', deferVerification: true });
        await h.hello();
        assert.ok(h.timers.some(timer => timer.active && timer.delay === 15000));
        h.elapse(10000);
        const verify = h.renderOptions.callback('test-token');
        await h.flush();
        // Model a delayed network completion before the queued deadline timer.
        h.elapse(elapsed - 10000);
        h.releaseVerification();
        await verify;
        await h.flush();
        const expected = elapsed < 15000 ? 'HORUS_TRAFFIC_GATE_PASS' : 'HORUS_TRAFFIC_GATE_TIMEOUT';
        assert.equal(h.messages.at(-1).payload.type, expected);
        assert.equal(h.verificationCalls.length, 1);
        await h.renderOptions.callback('late-token');
        assert.equal(h.verificationCalls.length, 1);
        assert.equal(h.messages.filter(item => item.payload.type === expected).length, 1);
    });
}

test('iframe timeout aborts pending verification and rejects a later successful response', async () => {
    const config = configFor('publisher.example');
    config.trafficGate.timings.maxWaitMs = 15000;
    const h = createHarness({ config, deferVerification: true });
    await h.hello();
    h.elapse(15000);
    await h.runTimer(15000);
    h.releaseVerification();
    await h.flush();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_TIMEOUT');
    assert.equal(h.messages.some(item => item.payload.type === 'HORUS_TRAFFIC_GATE_PASS'), false);
});

test('a token arriving at the iframe deadline cannot start a verification request', async () => {
    const config = configFor('publisher.example');
    config.trafficGate.timings.maxWaitMs = 15000;
    const h = createHarness({ config, behavior: 'pending' });
    await h.hello();
    h.elapse(15000);
    await h.renderOptions.callback('late-token');
    assert.equal(h.verificationCalls.length, 0);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_TIMEOUT');
});

test('admin test uses the same 25 second verification budget', async () => {
    const h = createHarness({ parentOrigin: ADMIN_ORIGIN, behavior: 'pending' });
    await h.hello({ testMode: true, candidateSiteKey: ALWAYS_PASS_INVISIBLE });
    assert.ok(h.timers.some(timer => timer.active && timer.delay === 25000));
    h.elapse(25000);
    await h.runTimer(25000);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_TIMEOUT');
});


for (const status of [401, 403, 404, 408, 429, 503]) {
    test(`transient config HTTP ${status} retries once and requires verified PASS`, async () => {
        const replies = [status, 200];
        const h = createHarness({ configReplies: replies });
        await h.hello();
        assert.equal(replies.length, 0);
        assert.equal(h.verificationCalls.length, 1);
        assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    });
}

test('exhausted transient config HTTP errors are technical failures, not authorization denial', async () => {
    const h = createHarness({ configReplies: [503, 503] });
    await h.hello();
    assert.equal(h.messages.at(-1).payload.category, 'STATIC_CONFIG_UNAVAILABLE');
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
    assert.equal(h.verificationCalls.length, 0);
});

test('persistent HTTP rejection retries once but never grants permission', async () => {
    const replies = [403, 403];
    const h = createHarness({ configReplies: replies });
    await h.hello();
    assert.equal(replies.length, 0);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
    assert.equal(h.verificationCalls.length, 0);
});

test('secure UUID fallback works without randomUUID, but absent secure crypto fails closed', async () => {
    const h = createHarness({ cryptoOverride: { getRandomValues(bytes) { bytes.fill(42); return bytes; } } });
    await h.hello();
    assert.match(h.verificationCalls[0].requestId, /^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    const unavailable = createHarness({ cryptoOverride: {} });
    await unavailable.hello();
    assert.equal(unavailable.messages.at(-1).payload.category, 'CRYPTO_UNAVAILABLE');
    assert.equal(unavailable.verificationCalls.length, 0);
});


test('parked preload stays inert until a bound HELLO; the challenge still loads the library once', async () => {
    const h = createHarness({ documentPreparation: true });
    assert.equal(h.preloads.length, 2);
    assert.equal(h.scriptRequests.length, 0);
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    assert.equal(h.timers.length, 0, 'no deadline or challenge timer before HELLO');
    await h.hello();
    assert.equal(h.scriptRequests.length, 1);
    assert.equal(h.renderCount, 1);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('a parked document without a valid parent origin preloads nothing', () => {
    const h = createHarness({ documentPreparation: true, hideReferrer: true, ancestorOrigins: ['null'] });
    assert.equal(h.preloads.length, 0);
    assert.equal(h.messages.length, 0);
});

test('a normal (non-parked) gate document does not preload', async () => {
    const h = createHarness();
    assert.equal(h.preloads.length, 0);
    await h.hello();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    assert.deepEqual(h.preloads, [VERIFY_CONNECTION], 'after HELLO only the token check connection is opened, once');
});

test('the token check connection is opened once and never sends or decides anything', async () => {
    const parked = createHarness({ documentPreparation: true });
    await parked.hello();
    assert.equal(parked.preloads.filter(link => link.rel === 'preconnect').length, 1, 'parked + HELLO open it once');
    const denied = createHarness({ allowedHostname: 'different.example' });
    await denied.hello();
    assert.deepEqual(denied.preloads, [VERIFY_CONNECTION]);
    assert.equal(denied.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
    assert.equal(denied.renderCount, 0);
    assert.equal(denied.verificationCalls.length, 0, 'a connection is not a verification');
});

test('the frame reads the small gate view first and authorizes from it', async () => {
    const configUrls = [];
    const h = createHarness({ configUrls });
    await h.hello();
    assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json']);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('an older snapshot without gate.json falls back to production.json with the same checks', async () => {
    const configUrls = [];
    const h = createHarness({ configUrls, missingGateView: true });
    await h.hello();
    assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json', '/configs/HM_TASK49_SITE/production.json']);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    const denied = createHarness({ missingGateView: true, allowedHostname: 'other.example' });
    await denied.hello();
    assert.equal(denied.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
    assert.equal(denied.renderCount, 0);
});

test('an unreachable gate view falls back to production.json without granting anything by itself', async () => {
    const configUrls = [];
    const h = createHarness({ configUrls, missingGateView: 'unreachable' });
    await h.hello();
    assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json', '/configs/HM_TASK49_SITE/production.json']);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    const unavailable = createHarness({ missingGateView: 'unreachable', config: null });
    await unavailable.hello();
    assert.notEqual(unavailable.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    assert.equal(unavailable.renderCount, 0);
});

test('the token is sent as text/plain with no header that needs a CORS preflight', async () => {
    const h = createHarness();
    await h.hello();
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    assert.deepEqual(h.verificationRequests, [{ method: 'POST', credentials: 'omit', headers: { 'Content-Type': 'text/plain;charset=UTF-8' } }]);
    // Same JSON body and bindings as before.
    assert.deepEqual(Object.keys(h.verificationCalls[0]).sort(), ['pageNonce', 'requestId', 'token']);
    assert.equal(h.verificationCalls[0].pageNonce, NONCE);
});

test('PREPARE in a parked frame starts one configuration read and the bound HELLO uses it', async () => {
    const configUrls = [];
    const h = createHarness({ documentPreparation: true, configUrls });
    await h.prepare();
    assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json']);
    // Read only: nothing rendered, verified or posted beyond the readiness ping.
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    assert.equal(h.scriptRequests.length, 0);
    assert.deepEqual(h.messages.map(({ payload }) => payload.type), ['HORUS_TRAFFIC_GATE_DOCUMENT_READY']);
    await h.hello();
    assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json'], 'HELLO reuses the early read');
    assert.equal(h.renderCount, 1);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('an early read never authorizes an unauthorized parent: HELLO checks it exactly as before', async () => {
    const h = createHarness({ documentPreparation: true, parentOrigin: 'https://attacker.example', allowedHostname: 'publisher.example' });
    await h.prepare();
    await h.hello();
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_DENIED');
});

test('PREPARE is ignored outside a parked frame, from another origin or source, or when malformed', async () => {
    const cases = [
        [{ documentPreparation: false }, {}, {}],
        [{ documentPreparation: true }, {}, { origin: 'https://other.example' }],
        [{ documentPreparation: true }, {}, { source: {} }],
        [{ documentPreparation: true }, { protocolVersion: 1 }, {}],
        [{ documentPreparation: true }, { sitePublicKey: 'bad key!' }, {}],
        [{ documentPreparation: true, hideReferrer: true }, {}, {}],
    ];
    for (const [options, overrides, envelope] of cases) {
        const configUrls = [];
        const h = createHarness({ ...options, configUrls });
        await h.prepare(overrides, envelope);
        assert.deepEqual(configUrls, [], JSON.stringify([options, overrides, Object.keys(envelope)]));
        assert.equal(h.renderCount, 0);
        await h.hello();
        assert.deepEqual(configUrls, ['/configs/HM_TASK49_SITE/gate.json'], 'HELLO reads normally');
        assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
    }
});

test('only one PREPARE is accepted, and none after HELLO', async () => {
    const configUrls = [];
    const h = createHarness({ documentPreparation: true, configUrls });
    await h.prepare();
    await h.prepare();
    assert.equal(configUrls.length, 1);
    await h.hello();
    await h.prepare();
    assert.equal(configUrls.length, 1);
    const late = [];
    const after = createHarness({ documentPreparation: true, configUrls: late });
    await after.hello();
    await after.prepare();
    assert.equal(late.length, 1, 'PREPARE after HELLO starts nothing');
});

test('an early read for another site key or older than 5 s is dropped and the frame reads again', async () => {
    const other = [];
    const h = createHarness({ documentPreparation: true, configUrls: other });
    await h.prepare({ sitePublicKey: 'HM_OTHER_SITE' });
    await h.hello();
    assert.deepEqual(other, ['/configs/HM_OTHER_SITE/gate.json', '/configs/HM_TASK49_SITE/gate.json']);
    assert.equal(h.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');

    const stale = [];
    const old = createHarness({ documentPreparation: true, configUrls: stale });
    await old.prepare();
    old.elapse(5001);
    await old.hello();
    assert.deepEqual(stale, ['/configs/HM_TASK49_SITE/gate.json', '/configs/HM_TASK49_SITE/gate.json']);
    assert.equal(old.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');
});

test('a failed early read counts as the first attempt: one fresh retry, never a grant', async () => {
    const recovered = createHarness({ documentPreparation: true, configReplies: [503] });
    await recovered.prepare();
    await recovered.hello();
    assert.equal(recovered.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_PASS');

    const unavailable = createHarness({ documentPreparation: true, configReplies: [503, 503] });
    await unavailable.prepare();
    await unavailable.hello();
    assert.equal(unavailable.renderCount, 0);
    assert.equal(unavailable.verificationCalls.length, 0);
    assert.equal(unavailable.messages.at(-1).payload.type, 'HORUS_TRAFFIC_GATE_ERROR');
});

test('a pending early read is still bounded by the HELLO deadline', async () => {
    const h = createHarness({ documentPreparation: true, deferConfig: true });
    await h.prepare();
    const boot = h.hello();
    await h.flush();
    const deadline = h.timers.find(timer => timer.active && timer.delay === 25000);
    await h.runTimer(deadline.delay);
    h.releaseConfig();
    await boot;
    assert.equal(h.renderCount, 0);
    assert.equal(h.verificationCalls.length, 0);
    assert.deepEqual(h.messages.map(({ payload }) => payload.type), ['HORUS_TRAFFIC_GATE_DOCUMENT_READY', 'HORUS_TRAFFIC_GATE_TIMEOUT']);
});


// --- Session pass (30 minutes after a server-verified PASS) ---------------
// The harness clock starts at Date.now() === 1000 ms, i.e. 1 s: a pass issued
// then expires at 1801 s.

function memoryStorage(initial = {}) {
    const data = new Map(Object.entries(initial));
    return {
        data,
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => { data.set(key, String(value)); },
        removeItem: (key) => { data.delete(key); },
    };
}
const PASS_KEY = `horus.gatePass.v1:${SITE_KEY}`;
const versioned = (version = 3, hostname = 'publisher.example') => ({ ...configFor(hostname), configVersion: version });
const ISSUED = { status: 200, body: { success: true, pageNonce: NONCE, pass: 'payload.signature', passExpiresAt: 1801 } };
const storedPass = (extra = {}) => JSON.stringify({ pass: 'payload.signature', expiresAt: 1801, host: 'publisher.example', configVersion: 3, ...extra });
const types = (harness) => harness.messages.map(({ payload }) => payload.type);

test('a verified PASS sends the binding and keeps the returned 30-minute pass in the frame', async () => {
    const storage = memoryStorage();
    const harness = createHarness({ config: versioned(), storage, verificationReplies: [ISSUED] });
    await harness.hello();
    assert.equal(harness.renderCount, 1);
    assert.deepEqual(harness.verificationCalls[0], {
        token: 'TOKEN_MUST_NOT_LEAVE_FRAME', pageNonce: NONCE, requestId: 'd4b420a9-217b-413b-bf1d-8bf0a1825a7d',
        sitePublicKey: SITE_KEY, host: 'publisher.example', configVersion: 3,
    });
    assert.equal(types(harness).at(-1), 'HORUS_TRAFFIC_GATE_PASS');
    assert.deepEqual(JSON.parse(storage.data.get(PASS_KEY)), { pass: 'payload.signature', expiresAt: 1801, host: 'publisher.example', configVersion: 3 });
    // The pass never reaches the publisher page.
    assert.equal(JSON.stringify(harness.messages).includes('payload.signature'), false);
});

test('the next page of the same visit passes with the stored pass: no challenge, server decides', async () => {
    const storage = memoryStorage({ [PASS_KEY]: storedPass() });
    const harness = createHarness({
        config: versioned(), storage,
        verificationReplies: [{ status: 200, body: { success: true, pageNonce: NONCE, session: true, passExpiresAt: 1801 } }],
    });
    await harness.hello();
    assert.equal(harness.renderCount, 0, 'no Turnstile challenge');
    assert.deepEqual(harness.verificationCalls, [{
        pass: 'payload.signature', pageNonce: NONCE, requestId: 'd4b420a9-217b-413b-bf1d-8bf0a1825a7d',
        sitePublicKey: SITE_KEY, host: 'publisher.example', configVersion: 3,
    }]);
    assert.deepEqual(harness.verificationRequests[0].headers, { 'Content-Type': 'text/plain;charset=UTF-8' });
    assert.deepEqual(types(harness), ['HORUS_TRAFFIC_GATE_PROGRESS', 'HORUS_TRAFFIC_GATE_PASS']);
    assert.equal(harness.messages.at(-1).payload.serverVerified, true);
    assert.equal(storage.data.has(PASS_KEY), true, 'a used pass is not extended or replaced');
});

test('a rejected pass is forgotten and the visitor gets the ordinary challenge (and a new pass)', async () => {
    const storage = memoryStorage({ [PASS_KEY]: storedPass({ pass: 'old.pass' }) });
    const harness = createHarness({
        config: versioned(), storage,
        verificationReplies: [{ status: 422, body: { success: false, retryable: false } }, ISSUED],
    });
    await harness.hello();
    assert.equal(harness.verificationCalls[0].pass, 'old.pass');
    assert.equal(harness.renderCount, 1);
    assert.equal(harness.verificationCalls[1].token, 'TOKEN_MUST_NOT_LEAVE_FRAME');
    assert.equal(types(harness).at(-1), 'HORUS_TRAFFIC_GATE_PASS');
    assert.equal(JSON.parse(storage.data.get(PASS_KEY)).pass, 'payload.signature');
});

test('an unavailable Worker or an answer that is not an explicit session success falls back to the challenge', async () => {
    for (const reply of [
        { status: 503, body: { success: false, retryable: true } },
        { status: 200, body: { success: true, pageNonce: NONCE } },                        // older Worker: not a session answer
        { status: 200, body: { success: true, pageNonce: 'another-nonce-0123456789', session: true } },
        { status: 400, body: { success: false } },
    ]) {
        const storage = memoryStorage({ [PASS_KEY]: storedPass() });
        const harness = createHarness({ config: versioned(), storage, verificationReplies: [reply, { status: 200, body: { success: true, pageNonce: NONCE } }] });
        await harness.hello();
        assert.equal(harness.renderCount, 1, JSON.stringify(reply));
        assert.equal(types(harness).filter(type => type === 'HORUS_TRAFFIC_GATE_PASS').length, 1);
        assert.equal(storage.data.has(PASS_KEY), true, 'only an explicit rejection drops the pass');
    }
});

test('a stored pass for another host, another config version or near expiry is never sent', async () => {
    for (const extra of [{ host: 'other.example' }, { configVersion: 2 }, { expiresAt: 2 }, { pass: 'x'.repeat(1025) }]) {
        const storage = memoryStorage({ [PASS_KEY]: storedPass(extra) });
        const harness = createHarness({ config: versioned(), storage });
        await harness.hello();
        assert.equal(harness.verificationCalls.some(call => 'pass' in call), false, JSON.stringify(extra));
        assert.equal(harness.renderCount, 1);
        assert.equal(storage.data.has(PASS_KEY), false, 'a stale entry is removed');
    }
});

test('a stored pass cannot help an unauthorized parent, a disabled gate or a config without a version', async () => {
    const denied = createHarness({ parentOrigin: 'https://attacker.example', config: versioned(), storage: memoryStorage({ [PASS_KEY]: storedPass({ host: 'attacker.example' }) }) });
    await denied.hello();
    assert.deepEqual(types(denied), ['HORUS_TRAFFIC_GATE_DENIED']);
    assert.equal(denied.verificationCalls.length, 0);

    const disabled = versioned();
    disabled.trafficGate.enabled = false;
    const off = createHarness({ config: disabled, storage: memoryStorage({ [PASS_KEY]: storedPass() }) });
    await off.hello();
    assert.equal(off.verificationCalls.length, 0);
    assert.equal(types(off).at(-1), 'HORUS_TRAFFIC_GATE_ERROR');

    const unversioned = createHarness({ storage: memoryStorage({ [PASS_KEY]: storedPass() }) });
    await unversioned.hello();
    assert.equal(unversioned.verificationCalls.some(call => 'pass' in call || 'host' in call), false);
    assert.equal(unversioned.renderCount, 1);
});

test('storage that throws or is missing only means a normal challenge', async () => {
    const throwing = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('denied'); }, removeItem() { throw new Error('denied'); } };
    for (const storage of [throwing, undefined]) {
        const harness = createHarness({ config: versioned(), storage, verificationReplies: [ISSUED] });
        await harness.hello();
        assert.equal(harness.renderCount, 1);
        assert.equal(types(harness).at(-1), 'HORUS_TRAFFIC_GATE_PASS');
    }
});

test('the pass check stays inside the gate deadline and a late answer cannot pass', async () => {
    const storage = memoryStorage({ [PASS_KEY]: storedPass() });
    const harness = createHarness({ config: versioned(), storage, deferVerification: true });
    const boot = harness.hello();
    for (let round = 0; round < 5; round++) await harness.flush();
    assert.equal(harness.verificationCalls.length, 1);
    harness.elapse(6000);
    await harness.runTimer(6000);
    harness.releaseVerification();
    await boot;
    await harness.flush();
    assert.equal(types(harness).includes('HORUS_TRAFFIC_GATE_PASS'), false);
    assert.equal(types(harness).at(-1), 'HORUS_TRAFFIC_GATE_TIMEOUT');
    assert.equal(harness.renderCount, 0);
});

test('admin test mode never sends a binding, so it never receives a pass', async () => {
    const storage = memoryStorage();
    const harness = createHarness({ parentOrigin: ADMIN_ORIGIN, allowedHostname: 'app.horusmedia.net', storage, verificationReplies: [ISSUED] });
    await harness.hello({ testMode: true, candidateSiteKey: ALWAYS_PASS_INVISIBLE });
    assert.equal(harness.verificationCalls.length, 1);
    assert.equal('host' in harness.verificationCalls[0], false);
    assert.equal(storage.data.size, 0);
});
