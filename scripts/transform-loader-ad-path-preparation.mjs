// Ad path preparation during verification.
//
// Runs inside the existing preparation step, after its host, site status,
// global control, Traffic Gate validity and active-GAM checks, at the same
// point where the official GPT script is already preloaded. It only opens
// connections to Google's ad-serving and creative hosts. It sends no HTTP
// request, defines no slot, runs no GPT code and changes no gate decision:
// ad requests still wait for the verified PASS exactly as before.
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
    source = source.replace(declaration, () => HELPER + declaration);
    return source.replace(gptPreload, () => gptPreload + '\n            prepareGoogleAdPath(config);');
}
