// Ad path preparation during verification.
//
// Runs inside the existing preparation step, after its host, site status,
// global control, Traffic Gate validity and active-GAM checks, at the same
// point where the official GPT script is already preloaded. Nothing here runs
// GPT, defines a slot, sends an ad request or changes a gate decision: ad
// requests still wait for the verified PASS exactly as before.
//
// 1. Connections: open TCP/TLS to Google's ad and creative hosts.
// 2. GPT engine bytes: once GPT's own preload has finished, read the engine
//    version that gpt.js names and preload that engine file (download only).
//    Every step is optional and fails closed to "do nothing": if Google changes
//    the file, the version format, the path or the host, no hint is added and
//    GPT loads its engine itself after PASS, exactly as it does today.
const MARKER = 'prepareGoogleAdPath';

const HELPER = `    // Connections only (TCP/TLS), opened in parallel with verification so the
    // first ad and creative after PASS skip their handshakes. No request is sent.
    var GOOGLE_AD_PATH_CONNECTIONS = [
        ['preconnect', 'https://tpc.googlesyndication.com'],
        ['preconnect', 'https://pagead2.googlesyndication.com'],
        ['dns-prefetch', 'https://googleads.g.doubleclick.net'],
        ['dns-prefetch', 'https://s0.2mdn.net']
    ];

    function prepareGoogleAdPath(config) {
        GOOGLE_AD_PATH_CONNECTIONS.forEach(function (hint) { addPreparationHint(hint[0], hint[1]); });
        var hasVideo = (config.placements || []).some(function (placement) {
            return placement && placement.enabled && placement.status === 'active' && placement.type === 'VIDEO';
        });
        if (hasVideo) addPreparationHint('preconnect', 'https://pubads.g.doubleclick.net');
    }

    var GPT_ENGINE_ORIGIN = 'https://securepubads.g.doubleclick.net';
    var GPT_ENGINE_PATH = '/pagead/managed/js/gpt/';
    var GPT_ENGINE_FILE = '/pubads_impl.js';

    // Pure parser, exported for tests: the engine URL GPT itself will request,
    // or null when gpt.js does not match the reviewed shape exactly.
    function gptEngineUrlFromSource(text) {
        if (typeof text !== 'string' || text.length > 3000000) return null;
        // gpt.js names the engine as two literals around a version string:
        // ["https://securepubads.g.doubleclick.net/pagead/managed/js/gpt/","/pubads_impl.js"]
        // followed shortly by the version ("m" + 12 digits). Anything else: no hint.
        var path = text.indexOf('"' + GPT_ENGINE_ORIGIN + GPT_ENGINE_PATH + '"');
        if (path < 0 || text.indexOf('"' + GPT_ENGINE_ORIGIN + GPT_ENGINE_PATH + '"', path + 1) !== -1) return null;
        var at = text.indexOf('"' + GPT_ENGINE_FILE + '"', path);
        if (at < 0 || at - path > 120) return null;
        var match = /"(m20\\d{10})"/.exec(text.slice(at, at + 300));
        return match ? GPT_ENGINE_ORIGIN + GPT_ENGINE_PATH + match[1] + GPT_ENGINE_FILE : null;
    }

    // Armed during preparation; started only when the gate reports that
    // Turnstile produced a token. By then the challenge has finished all of its
    // own downloads and only the small server verification remains, so these
    // bytes never compete with verification for bandwidth (measured: starting
    // earlier slowed verification by ~1 s on a slow phone). A visitor that is
    // denied or never gets a token downloads nothing.
    function prepareGptEngine(gptHref) {
        try {
            if (state.gptEnginePreparation || gptScriptCrossOrigin(gptHref) !== 'anonymous'
                || typeof window.fetch !== 'function' || typeof window.PerformanceObserver !== 'function') return;
            state.gptEnginePreparation = 'armed';
            state.gptEngineHref = gptHref;
        } catch (error) {}
    }

    function startGptEnginePreparation() {
        if (state.gptEnginePreparation !== 'armed') return;
        state.gptEnginePreparation = 'waiting';
        var gptHref = state.gptEngineHref;
        try {
            var observer = new window.PerformanceObserver(function (list) {
                var entries = list.getEntries();
                for (var i = 0; i < entries.length; i += 1) {
                    if (entries[i].name !== gptHref) continue;
                    observer.disconnect();
                    readGptEngine(gptHref);
                    return;
                }
            });
            // Read only once GPT's own preload has finished, so the bytes come
            // from the browser cache instead of a second download.
            observer.observe({ type: 'resource', buffered: true });
            window.setTimeout(function () { try { observer.disconnect(); } catch (error) {} }, 15000);
        } catch (error) {}
    }

    function gptScriptInPage(gptHref) {
        try {
            var scripts = document.getElementsByTagName ? document.getElementsByTagName('script') || [] : [];
            for (var i = 0; i < scripts.length; i += 1) {
                var src = scripts[i] && (typeof scripts[i].src === 'string' ? scripts[i].src : scripts[i].getAttribute && scripts[i].getAttribute('src')) || '';
                if (src === gptHref || src.indexOf(gptHref + '?') === 0) return true;
            }
        } catch (error) { return true; }
        return false;
    }

    function readGptEngine(gptHref) {
        if (state.gptEnginePreparation !== 'waiting') return;
        state.gptEnginePreparation = 'reading';
        try {
            window.fetch(gptHref, { mode: 'cors', credentials: 'same-origin', cache: 'force-cache' }).then(function (response) {
                return response && response.ok ? response.text() : '';
            }).then(function (text) {
                // After PASS GPT already requests its engine; never add a second request.
                // The Direct GPT adapter injects gpt.js itself, so a GPT script
                // element in the page also means the engine request is GPT's own.
                if (state.gptPromise || (window.googletag && window.googletag.apiReady) || gptScriptInPage(gptHref)) return;
                var href = gptEngineUrlFromSource(text);
                if (!href) return;
                var parent = document.head || document.documentElement;
                if (!parent) return;
                var link = document.createElement('link');
                link.setAttribute('rel', 'preload');
                link.setAttribute('as', 'script');
                link.setAttribute('href', href);
                // Same request mode as GPT's own engine script, so the bytes are reused.
                link.setAttribute('crossorigin', 'anonymous');
                link.setAttribute('data-hm-preparation', '1');
                parent.appendChild(link);
                state.gptEnginePreparation = 'preloaded';
                if (typeof startupTrace === 'function') startupTrace('GPT engine prepared');
            })['catch'](function () {});
        } catch (error) {}
    }

`;

export function applyAdPathPreparationTransform(input) {
    let source = String(input);
    if (source.includes(MARKER)) return source;
    const declaration = '    function prepareStaticConnections(config) {';
    // The reviewed point after every existing check, where official GPT is preloaded.
    const gptPreload = "            addPreparationHint('preload', url.href, 'script', gptScriptCrossOrigin(url.href));";
    if (source.split(declaration).length !== 2 || source.split(gptPreload).length !== 2) {
        throw new Error('Ad path preparation requires the reviewed GPT preparation boundary');
    }
    // The verified progress branch (origin, source, nonce and protocol already
    // checked). Progress stays diagnostic: it settles and extends nothing.
    const tokenProgress = '            if (Object.prototype.hasOwnProperty.call(phases, message.phase)) startupTrace(phases[message.phase], { attempt: state.gateTraceAttempt });';
    if (source.split(tokenProgress).length !== 2) {
        throw new Error('Ad path preparation requires the reviewed Traffic Gate progress boundary');
    }
    source = source.replace(tokenProgress, () => tokenProgress + "\n            if (message.phase === 'token') startGptEnginePreparation();");
    // HORUS_DIRECT sites render Google demand through the trusted Direct GPT
    // adapter, not the GAM engine. Their reviewed preparation point (after the
    // same host/status/control/gate checks, where gpt.js is preloaded) gets the
    // same connections and token-gated engine preparation as the GAM path.
    const directGptPreload = "                    addPreparationHint('preload', 'https://securepubads.g.doubleclick.net/tag/js/gpt.js', 'script', 'anonymous');";
    if (source.split(directGptPreload).length !== 2) {
        throw new Error('Ad path preparation requires the reviewed Direct GPT preparation boundary');
    }
    source = source.replace(declaration, () => HELPER + declaration);
    source = source.replace(directGptPreload, () => directGptPreload
        + "\n                    prepareGoogleAdPath(config);\n                    prepareGptEngine('https://securepubads.g.doubleclick.net/tag/js/gpt.js');");
    return source.replace(gptPreload, () => gptPreload + '\n            prepareGoogleAdPath(config);\n            prepareGptEngine(url.href);');
}
