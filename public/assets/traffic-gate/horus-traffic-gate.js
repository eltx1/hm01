(() => {
    'use strict';

    const PROTOCOL_VERSION = 2;
    const GATE_ORIGIN = 'https://verify.horusmedia.net';
    const ADMIN_ORIGIN = 'https://app.horusmedia.net';
    const TURNSTILE_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';
    const PROVIDER = 'CLOUDFLARE_TURNSTILE_SERVER_VERIFIED';
    const MAX_RETRIES = 1;
    const HARD_BOOT_TIMEOUT_MS = 25000;
    const EARLY_CONFIGURATION_READ_MAX_AGE_MS = 5000;
    const DEFAULT_TEST_TIMINGS = Object.freeze({
        initialWaitMs: 1500,
        maxWaitMs: 25000,
        retryIntervalMs: 1500,
    });

    const TYPES = Object.freeze({
        hello: 'HORUS_TRAFFIC_GATE_HELLO',
        prepare: 'HORUS_TRAFFIC_GATE_PREPARE',
        ready: 'HORUS_TRAFFIC_GATE_READY',
        progress: 'HORUS_TRAFFIC_GATE_PROGRESS',
        pass: 'HORUS_TRAFFIC_GATE_PASS',
        error: 'HORUS_TRAFFIC_GATE_ERROR',
        timeout: 'HORUS_TRAFFIC_GATE_TIMEOUT',
        denied: 'HORUS_TRAFFIC_GATE_DENIED',
    });

    const STATES = Object.freeze({
        booting: 'BOOTING',
        parentValidated: 'PARENT_VALIDATED',
        turnstileLoading: 'TURNSTILE_LOADING',
        challengeRunning: 'CHALLENGE_RUNNING',
        passed: 'PASSED',
        error: 'ERROR',
        timeout: 'TIMEOUT',
        denied: 'DENIED',
    });

    let state = STATES.booting;
    let handshakeLocked = false;
    let handshakeStartedAt = null;
    let deadlineAt = null;
    let boundParent = null;
    let widgetId = null;
    let challengeTimer = null;
    let retryTimer = null;
    let retries = 0;
    let terminal = false;
    let verificationPending = false;
    let verificationController = null;
    let verificationConnectionPrepared = false;
    let preparationOrigin = null;
    let earlyConfigurationRead = null;
    let earlyConfigurationReadStarted = false;
    // Set only in normal mode, after the parent host and gate configuration
    // are authorized: what a session pass is bound to and where it is kept.
    let sessionBinding = null;

    const widgetContainer = document.getElementById('horus-turnstile');

    function setState(next) {
        state = next;
        if (document.documentElement?.dataset) {
            document.documentElement.dataset.gateState = next;
        }
    }

    function validPageNonce(value) {
        return typeof value === 'string' && /^[A-Za-z0-9_-]{16,128}$/.test(value);
    }

    function validSitePublicKey(value) {
        return typeof value === 'string' && /^[A-Za-z0-9_-]{3,64}$/.test(value);
    }

    function validTurnstileSiteKey(value) {
        return typeof value === 'string' && /^[A-Za-z0-9_-]{3,255}$/.test(value);
    }

    function parsedHttpsOrigin(origin) {
        try {
            const url = new URL(origin);
            if (url.protocol !== 'https:' || url.origin !== origin || url.username || url.password || url.port !== '') {
                return null;
            }

            return url;
        } catch {
            return null;
        }
    }

    function safeErrorCode(value) {
        const code = String(value ?? 'TURNSTILE_ERROR');
        return /^[A-Za-z0-9_-]{1,32}$/.test(code) ? code : 'TURNSTILE_ERROR';
    }

    function post(type, extra = {}) {
        if (!boundParent) {
            return;
        }

        const message = {
            type,
            protocolVersion: PROTOCOL_VERSION,
            pageNonce: boundParent.pageNonce,
            state,
            ...extra,
        };
        boundParent.source.postMessage(message, boundParent.origin);
    }

    function clearTimers() {
        if (challengeTimer !== null) {
            clearTimeout(challengeTimer);
            challengeTimer = null;
        }
        if (retryTimer !== null) {
            clearTimeout(retryTimer);
            retryTimer = null;
        }
    }

    function armDeadline(delayMs, category) {
        if (terminal) {
            return;
        }
        if (challengeTimer !== null) {
            clearTimeout(challengeTimer);
        }
        challengeTimer = setTimeout(() => timeout(category), Math.max(1, delayMs));
    }

    function deadlineElapsed() {
        if (terminal) return true;
        if (deadlineAt !== null && Date.now() >= deadlineAt) {
            timeout('GATE_MAX_WAIT');
            return true;
        }
        return false;
    }

    function applyConfiguredDeadline(maxWaitMs) {
        deadlineAt = handshakeStartedAt + maxWaitMs;
        const elapsed = handshakeStartedAt === null ? 0 : Math.max(0, Date.now() - handshakeStartedAt);
        const remaining = maxWaitMs - elapsed;
        if (remaining <= 0) {
            timeout('GATE_MAX_WAIT');
            return false;
        }
        armDeadline(remaining, 'GATE_MAX_WAIT');
        return true;
    }

    function removeWidget() {
        if (widgetId === null || typeof window.turnstile?.remove !== 'function') {
            return;
        }

        try {
            window.turnstile.remove(widgetId);
        } catch {
            // Best-effort cleanup only. No exception detail leaves this frame.
        }
        widgetId = null;
    }

    function finish(type, nextState, extra = {}) {
        if (terminal) {
            return;
        }
        terminal = true;
        verificationController?.abort();
        clearTimers();
        setState(nextState);
        post(type, extra);
        removeWidget();
    }

    function deny(category = 'UNAUTHORIZED_PARENT') {
        finish(TYPES.denied, STATES.denied, { category });
    }

    function fail(category = 'TURNSTILE_ERROR', code = null) {
        finish(TYPES.error, STATES.error, {
            category,
            ...(code ? { code: safeErrorCode(code) } : {}),
        });
    }

    function timeout(category = 'TURNSTILE_TIMEOUT') {
        finish(TYPES.timeout, STATES.timeout, { category });
    }

    function validTimings(timings) {
        if (!timings || typeof timings !== 'object') {
            return null;
        }

        const initialWaitMs = Number(timings.initialWaitMs);
        const maxWaitMs = Number(Object.prototype.hasOwnProperty.call(timings, 'attemptWaitMs') ? timings.attemptWaitMs : timings.maxWaitMs);
        const retryIntervalMs = Number(timings.retryIntervalMs);
        if (!Number.isInteger(initialWaitMs) || initialWaitMs < 500 || initialWaitMs > 5000) return null;
        if (!Number.isInteger(maxWaitMs) || maxWaitMs < 2000 || maxWaitMs > 25000) return null;
        if (!Number.isInteger(retryIntervalMs) || retryIntervalMs < 500 || retryIntervalMs > 10000) return null;
        if (maxWaitMs < initialWaitMs) return null;

        return { initialWaitMs, maxWaitMs, retryIntervalMs };
    }

    function originAuthorized(config, parentUrl) {
        if (!config || config.siteKey !== boundParent.sitePublicKey || !Array.isArray(config.allowedHostnames)) {
            return false;
        }

        const allowed = config.allowedHostnames
            .filter((hostname) => typeof hostname === 'string')
            .map((hostname) => hostname.trim().toLowerCase())
            .filter((hostname) => /^[a-z0-9.-]+$/.test(hostname));

        return allowed.includes(parentUrl.hostname.toLowerCase());
    }

    // One bounded read of the site's static configuration from this frame's
    // own origin. It decides nothing: the caller checks the result after a
    // bound HELLO, against that HELLO's origin and site key.
    function readSiteConfigurationOnce(sitePublicKey) {
        const controller = new AbortController();
        let timer;
        // Each HTTP attempt has a fresh timeout; the enclosing gate deadline
        // still bounds the challenge and never grants a PASS.
        return Promise.race([
            (async () => {
                const read = (name) => fetch(`/configs/${encodeURIComponent(sitePublicKey)}/${name}`, {
                    method: 'GET', credentials: 'omit', cache: 'no-store', redirect: 'error',
                    signal: controller.signal, headers: { Accept: 'application/json' },
                });
                // gate.json is the exact authorization subset of
                // production.json from the same snapshot (hosts and
                // gate settings only). If it is missing (an older
                // snapshot) or unreachable, the full configuration is
                // read instead; both are equally authoritative and are
                // checked identically below. Other HTTP errors keep the
                // existing single-retry behavior.
                let response = null;
                try { response = await read('gate.json'); } catch (error) { if (controller.signal.aborted) throw error; }
                if (!response || response.status === 404) response = await read('production.json');
                if (!response.ok) {
                    // An HTTP error may be an edge/proxy response, not
                    // an authorization decision. Retry once, then stay
                    // closed with a technical error. Only a validated
                    // config can authorize (or explicitly deny) a host.
                    throw new Error('STATIC_CONFIG_UNAVAILABLE');
                }
                const config = await response.json();
                if (!config || typeof config !== 'object' || Array.isArray(config)) throw new Error('STATIC_CONFIG_INVALID');
                return config;
            })(),
            new Promise((_, reject) => {
                timer = setTimeout(() => {
                    controller.abort();
                    reject(new Error('STATIC_CONFIG_TIMEOUT'));
                }, 5000);
            }),
        ]).finally(() => clearTimeout(timer));
    }

    // A parked document may start the first read early, while the publisher
    // page is still reading its own configuration (PREPARE carries only the
    // public site key). It is used only by a HELLO for the same site key within
    // EARLY_CONFIGURATION_READ_MAX_AGE_MS, and is checked exactly like a read
    // started at HELLO; otherwise it is dropped and the frame reads again.
    function takeEarlyConfigurationRead(sitePublicKey) {
        const early = earlyConfigurationRead;
        earlyConfigurationRead = null;
        if (!early || early.sitePublicKey !== sitePublicKey
            || Date.now() - early.startedAt > EARLY_CONFIGURATION_READ_MAX_AGE_MS) return null;
        return early.promise;
    }

    async function loadSiteConfiguration(sitePublicKey) {
        const early = takeEarlyConfigurationRead(sitePublicKey);
        for (let attempt = 0; attempt < 2; attempt += 1) {
            if (deadlineElapsed()) throw new Error('GATE_EXPIRED');
            try {
                return await (attempt === 0 && early ? early : readSiteConfigurationOnce(sitePublicKey));
            } catch (error) {
                if (attempt === 1 || deadlineElapsed()) throw error;
            }
        }
    }

    function verificationRequestId() {
        try {
            if (typeof window.crypto?.randomUUID === 'function') return window.crypto.randomUUID();
            if (typeof window.crypto?.getRandomValues !== 'function') return null;
            const bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            bytes[6] = (bytes[6] & 0x0f) | 0x40;
            bytes[8] = (bytes[8] & 0x3f) | 0x80;
            const hex = Array.from(bytes, (value) => value.toString(16).padStart(2, '0')).join('');
            return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
        } catch { return null; }
    }

    // Download only, never execute: a parked document fetches the library
    // bytes while the parent is still reading its configuration. The script
    // element created after HELLO reuses them. No widget, token or verification
    // can exist before the bound HELLO and an authorizing configuration.
    function preloadTurnstileLibrary() {
        try {
            if (typeof window.turnstile?.render === 'function' || document.getElementById('horus-turnstile-api')) return;
            const link = document.createElement('link');
            link.rel = 'preload';
            link.as = 'script';
            link.href = TURNSTILE_SCRIPT_URL;
            document.head.appendChild(link);
        } catch { /* Optional warming; normal loading is unchanged. */ }
    }

    // Connection only (DNS, TCP, TLS) to the token check endpoint, opened from
    // this frame so it lands in the frame's own network partition: browsers do
    // not hand a connection opened by the publisher page to a request made in
    // this cross-site frame. Nothing is sent and nothing is decided here; the
    // token, nonce and server checks are unchanged. crossorigin=anonymous
    // matches the credentials-omitted verification request.
    function prepareVerificationConnection() {
        if (verificationConnectionPrepared) return;
        verificationConnectionPrepared = true;
        try {
            const link = document.createElement('link');
            link.rel = 'preconnect';
            link.href = 'https://siteverify.horusmedia.net';
            link.crossOrigin = 'anonymous';
            document.head.appendChild(link);
        } catch { /* Optional warming; verification is unchanged. */ }
    }

    function loadTurnstileScript() {
        if (typeof window.turnstile?.render === 'function') {
            return Promise.resolve();
        }

        setState(STATES.turnstileLoading);
        return new Promise((resolve, reject) => {
            const existing = document.getElementById('horus-turnstile-api');
            if (existing) {
                existing.addEventListener('load', () => {
                    typeof window.turnstile?.render === 'function' ? resolve() : reject(new Error('TURNSTILE_API_UNAVAILABLE'));
                }, { once: true });
                existing.addEventListener('error', () => reject(new Error('TURNSTILE_SCRIPT_ERROR')), { once: true });
                return;
            }

            const script = document.createElement('script');
            script.id = 'horus-turnstile-api';
            script.src = TURNSTILE_SCRIPT_URL;
            script.async = true;
            script.defer = true;
            script.addEventListener('load', () => {
                typeof window.turnstile?.render === 'function' ? resolve() : reject(new Error('TURNSTILE_API_UNAVAILABLE'));
            }, { once: true });
            script.addEventListener('error', () => reject(new Error('TURNSTILE_SCRIPT_ERROR')), { once: true });
            document.head.appendChild(script);
        });
    }

    function handleTurnstileError(errorCode, timings) {
        if (terminal) {
            return;
        }

        if (retries < MAX_RETRIES && widgetId !== null && typeof window.turnstile?.reset === 'function') {
            post(TYPES.progress, { phase: 'retry' });
            retries += 1;
            retryTimer = setTimeout(() => {
                retryTimer = null;
                if (deadlineElapsed()) return;
                try {
                    window.turnstile.reset(widgetId);
                } catch {
                    fail('TURNSTILE_RESET_ERROR');
                }
            }, timings.retryIntervalMs);
            return;
        }

        fail('TURNSTILE_ERROR', errorCode);
    }

    // The only request to the verification Worker. CORS-safelisted text/plain
    // needs no preflight; the Worker applies identical checks to the JSON body.
    function postVerification(payload, signal) {
        return fetch('https://siteverify.horusmedia.net/verify', {
            method: 'POST', credentials: 'omit', cache: 'no-store', redirect: 'error', signal,
            headers: { 'Content-Type': 'text/plain;charset=UTF-8' },
            body: JSON.stringify(payload),
        });
    }

    // Session pass storage lives in this frame's own origin. Browsers that
    // partition third-party storage keep it per publisher site as well; the
    // Worker binds it to site key, host, config version and network anyway.
    // Storage may be blocked or throw: then every page is simply challenged.
    const SESSION_PASS_PREFIX = 'horus.gatePass.v1:';
    const SESSION_PASS_REQUEST_TIMEOUT_MS = 3000;

    function readSessionPass(binding) {
        try {
            const stored = JSON.parse(window.localStorage.getItem(SESSION_PASS_PREFIX + binding.sitePublicKey) || 'null');
            if (!stored || typeof stored.pass !== 'string' || stored.pass.length > 1024 || !Number.isInteger(stored.expiresAt)
                || stored.host !== binding.host || stored.configVersion !== binding.configVersion
                || stored.expiresAt * 1000 <= Date.now() + 2000) {
                if (stored) forgetSessionPass(binding);
                return null;
            }
            return stored.pass;
        } catch { return null; }
    }

    function storeSessionPass(binding, result) {
        try {
            if (typeof result?.pass !== 'string' || result.pass.length > 1024 || !Number.isInteger(result.passExpiresAt)) return;
            window.localStorage.setItem(SESSION_PASS_PREFIX + binding.sitePublicKey, JSON.stringify({
                pass: result.pass, expiresAt: result.passExpiresAt, host: binding.host, configVersion: binding.configVersion,
            }));
        } catch { /* Optional: without storage the next page is challenged. */ }
    }

    function forgetSessionPass(binding) {
        try { window.localStorage.removeItem(SESSION_PASS_PREFIX + binding.sitePublicKey); } catch { /* Optional. */ }
    }

    // One attempt to finish with a stored pass. The Worker decides; this frame
    // only accepts its explicit success for this page's nonce. Any other result
    // (rejected, network error, timeout, storage unavailable) returns false and
    // the caller runs the ordinary Turnstile challenge within the same deadline.
    async function redeemSessionPass(binding) {
        const pass = readSessionPass(binding);
        if (!pass || deadlineElapsed() || terminal) return false;
        const requestId = verificationRequestId();
        if (!requestId) return false;
        verificationController = new AbortController();
        const timer = setTimeout(() => verificationController?.abort(), SESSION_PASS_REQUEST_TIMEOUT_MS);
        try {
            post(TYPES.progress, { phase: 'verify' });
            const response = await postVerification({
                pass, pageNonce: boundParent.pageNonce, requestId,
                sitePublicKey: binding.sitePublicKey, host: binding.host, configVersion: binding.configVersion,
            }, verificationController.signal);
            const result = await response.json();
            if (terminal || deadlineElapsed()) return terminal;
            if (response.ok && result.success === true && result.session === true && result.pageNonce === boundParent.pageNonce) {
                finish(TYPES.pass, STATES.passed, { provider: PROVIDER, serverVerified: true });
                return true;
            }
            if (response.status === 422) forgetSessionPass(binding);
            return false;
        } catch {
            return terminal;
        } finally {
            clearTimeout(timer);
            verificationController = null;
        }
    }

    async function verifyToken(token, timings) {
        if (deadlineElapsed() || verificationPending) return;
        if (typeof token !== 'string' || !token || token.length > 2048) {
            fail('INVALID_VERIFICATION_TOKEN');
            return;
        }
        post(TYPES.progress, { phase: 'token' });
        verificationPending = true;
        const requestId = verificationRequestId();
        if (!requestId) { fail('CRYPTO_UNAVAILABLE'); return; }
        for (let attempt = 0; attempt < 2 && !deadlineElapsed(); attempt += 1) {
            verificationController = new AbortController();
            const requestTimer = setTimeout(() => verificationController?.abort(), 4000);
            let retryable = true;
            try {
                post(TYPES.progress, { phase: 'verify' });
                // In normal mode the binding lets the Worker issue a session
                // pass with this verified PASS (admin test mode: none).
                const response = await postVerification({
                    token, pageNonce: boundParent.pageNonce, requestId,
                    ...(sessionBinding ? {
                        sitePublicKey: sessionBinding.sitePublicKey, host: sessionBinding.host, configVersion: sessionBinding.configVersion,
                    } : {}),
                }, verificationController.signal);
                const result = await response.json();
                // Do not accept a late server response when browser timers are
                // throttled or queued behind a completed network request.
                if (deadlineElapsed()) return;
                if (response.ok && result.success === true && result.pageNonce === boundParent.pageNonce) {
                    if (sessionBinding) storeSessionPass(sessionBinding, result);
                    finish(TYPES.pass, STATES.passed, { provider: PROVIDER, serverVerified: true });
                    return;
                }
                retryable = (response.status === 429 || response.status >= 500) && result.retryable === true;
            } catch {
                if (terminal) return;
            } finally { clearTimeout(requestTimer); }
            if (!retryable) { fail('VERIFICATION_REJECTED'); return; }
            if (attempt === 0) await new Promise((resolve) => setTimeout(resolve, timings.retryIntervalMs));
        }
        if (!terminal) fail('VERIFICATION_UNAVAILABLE');
    }

    function renderTurnstile(siteKey, timings, testMode) {
        if (deadlineElapsed()) {
            return;
        }
        if (!widgetContainer || typeof window.turnstile?.render !== 'function') {
            fail('TURNSTILE_API_UNAVAILABLE');
            return;
        }

        setState(STATES.challengeRunning);
        post(TYPES.ready, { provider: PROVIDER, testMode });

        try {
            const renderedWidgetId = window.turnstile.render(widgetContainer, {
                sitekey: siteKey,
                execution: 'render',
                action: 'horus_ads',
                cData: boundParent.pageNonce,
                retry: 'never',
                'response-field': false,
                callback: (token) => verifyToken(token, timings),
                'error-callback': (errorCode) => handleTurnstileError(errorCode, timings),
                'timeout-callback': () => timeout('TURNSTILE_TIMEOUT'),
                'unsupported-callback': () => fail('UNSUPPORTED_BROWSER'),
            });
            widgetId = renderedWidgetId;
            if (terminal) {
                removeWidget();
            }
        } catch {
            fail('TURNSTILE_RENDER_ERROR');
        }
    }

    async function startNormalMode(parentUrl) {
        // A well-formed, source-bound HELLO may prepare the library concurrently
        // with the independent config read. Never render a challenge or verify a
        // token until that config authorizes the parent and gate settings.
        const configuration = loadSiteConfiguration(boundParent.sitePublicKey);
        prepareVerificationConnection();
        // Observe rejection immediately, even if config is slow/denied or the
        // deadline expires first. Library availability is not authorization.
        const turnstileReady = loadTurnstileScript().then(() => true, () => false);
        let config;
        try {
            config = await configuration;
        } catch {
            fail('STATIC_CONFIG_UNAVAILABLE');
            return;
        }

        if (terminal) return;
        if (!config || !originAuthorized(config, parentUrl)) {
            deny();
            return;
        }

        const gate = config.trafficGate;
        const timings = validTimings(gate?.timings);
        if (!gate || gate.enabled !== true || gate.readiness !== 'READY'
            || gate.provider !== PROVIDER || gate.gateOrigin !== GATE_ORIGIN
            || !validTurnstileSiteKey(gate.siteKey) || !timings) {
            fail('GATE_NOT_READY');
            return;
        }
        if (!applyConfiguredDeadline(timings.maxWaitMs)) {
            return;
        }

        setState(STATES.parentValidated);
        // Same visit, same site: a valid session pass replaces the challenge.
        // Only after the host and gate settings above are authorized, and only
        // for an integer config version, so any gate change re-challenges.
        if (Number.isInteger(config.configVersion) && config.configVersion > 0) {
            sessionBinding = {
                sitePublicKey: boundParent.sitePublicKey,
                host: parentUrl.hostname.toLowerCase(),
                configVersion: config.configVersion,
            };
            if (await redeemSessionPass(sessionBinding)) return;
            if (terminal) return;
        }
        const libraryAvailable = await turnstileReady;
        if (terminal) return;
        if (!libraryAvailable) {
            fail('TURNSTILE_SCRIPT_ERROR');
            return;
        }
        renderTurnstile(gate.siteKey, timings, false);
    }

    async function startAdminTestMode(parentUrl, data) {
        if (parentUrl.origin !== ADMIN_ORIGIN) {
            deny('ADMIN_TEST_ORIGIN_REQUIRED');
            return;
        }

        if (!validTurnstileSiteKey(data.candidateSiteKey)) {
            fail('INVALID_TEST_SITE_KEY');
            return;
        }
        if (!applyConfiguredDeadline(DEFAULT_TEST_TIMINGS.maxWaitMs)) {
            return;
        }

        setState(STATES.parentValidated);
        try {
            await loadTurnstileScript();
        } catch {
            fail('TURNSTILE_SCRIPT_ERROR');
            return;
        }
        if (terminal) return;
        renderTurnstile(data.candidateSiteKey, DEFAULT_TEST_TIMINGS, true);
    }

    // PREPARE: the parent of a parked document names its public site key so the
    // first configuration read can start while the parent is still reading its
    // own. Accepted once, before HELLO, only from the immediate parent that the
    // readiness ping was addressed to. It renders nothing, verifies nothing and
    // authorizes nothing; HELLO and its checks are unchanged.
    function onPrepareMessage(event, data) {
        if (earlyConfigurationReadStarted || !preparationOrigin || event.origin !== preparationOrigin
            || data.protocolVersion !== PROTOCOL_VERSION || !validSitePublicKey(data.sitePublicKey)) {
            return;
        }
        earlyConfigurationReadStarted = true;
        const promise = readSiteConfigurationOnce(data.sitePublicKey);
        // Observed now: an unused or failed early read is never unhandled.
        promise.catch(() => {});
        earlyConfigurationRead = { sitePublicKey: data.sitePublicKey, startedAt: Date.now(), promise };
    }

    async function onParentMessage(event) {
        if (handshakeLocked || state !== STATES.booting || event.source !== window.parent) {
            return;
        }

        const data = event.data;
        if (data && typeof data === 'object' && data.type === TYPES.prepare) {
            onPrepareMessage(event, data);
            return;
        }
        if (!data || typeof data !== 'object' || data.type !== TYPES.hello
            || data.protocolVersion !== PROTOCOL_VERSION || !validPageNonce(data.pageNonce)
            || !validSitePublicKey(data.sitePublicKey)) {
            return;
        }

        const parentUrl = parsedHttpsOrigin(event.origin);
        if (!parentUrl) {
            return;
        }

        handshakeLocked = true;
        handshakeStartedAt = Date.now();
        deadlineAt = handshakeStartedAt + HARD_BOOT_TIMEOUT_MS;
        boundParent = {
            source: event.source,
            origin: event.origin,
            pageNonce: data.pageNonce,
            sitePublicKey: data.sitePublicKey,
        };
        armDeadline(HARD_BOOT_TIMEOUT_MS, 'GATE_BOOT_TIMEOUT');

        if (window.location.origin !== GATE_ORIGIN) {
            deny('INVALID_GATE_ORIGIN');
            return;
        }

        if (data.testMode === true) {
            await startAdminTestMode(parentUrl, data);
            return;
        }

        await startNormalMode(parentUrl);
    }

    setState(STATES.booting);
    window.addEventListener('message', onParentMessage, false);
    // A readiness ping for a speculative first-party document. It contains no
    // nonce, site key, token, URL or verification result; the parent must still
    // send the ordinary bound HELLO after its configuration is authorized.
    if (window.location.origin === GATE_ORIGIN && window.location.hash === '#prepare') {
        try {
            // Only address the immediate parent. This hint carries no admission decision.
            const parentOrigin = document.referrer
                ? new URL(document.referrer).origin
                : window.location.ancestorOrigins?.[0];
            const parentUrl = parsedHttpsOrigin(parentOrigin);
            if (parentUrl) {
                preparationOrigin = parentUrl.origin;
                window.parent.postMessage({ type: 'HORUS_TRAFFIC_GATE_DOCUMENT_READY', protocolVersion: PROTOCOL_VERSION }, preparationOrigin);
                preloadTurnstileLibrary();
                prepareVerificationConnection();
            }
        } catch { /* Warming is optional; normal verification remains authoritative. */ }
    }
})();
