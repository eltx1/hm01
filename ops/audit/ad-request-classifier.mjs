/*
 * Decides which browser requests the ad startup field trace may send.
 * Ad serving, bidding, impression and viewability requests are always blocked;
 * libraries, the Traffic Gate, Turnstile and the publisher page are allowed.
 */
// Hosts whose requests are ad serving, bidding or measurement. Never allowed out.
const AD_HOST_SUFFIXES = [
    'adnxs.com', 'rubiconproject.com', 'pubmatic.com', 'openx.net', 'casalemedia.com', 'indexww.com', 'criteo.com', 'criteo.net',
    'amazon-adsystem.com', 'taboola.com', 'outbrain.com', 'exoclick.com', 'exosrv.com', 'exdynsrv.com', 'smartadserver.com',
    'adform.net', 'teads.tv', 'sharethrough.com', '3lift.com', 'triplelift.com', '33across.com', 'yieldmo.com', 'sovrn.com',
    'lijit.com', 'media.net', 'gumgum.com', 'onetag-sys.com', 'adsrvr.org', 'bidswitch.net', 'googleadservices.com',
    'adservice.google.com', 'yandex.ru', 'mgid.com', 'adsterra.com', 'propellerads.com', 'popads.net', 'revcontent.com',
];
// Google ad-tech hosts: only these library/config paths may load; everything else (ads, pings) is aborted.
const GOOGLE_AD_HOSTS = ['doubleclick.net', 'googlesyndication.com', 'googletagservices.com'];
const GOOGLE_LIBRARY_PATHS = [/^\/tag\/js\//, /^\/pagead\/managed\/js\//, /^\/pagead\/js\//, /^\/pagead\/ppub_config/, /^\/safeframe\//];
const AD_PATHS = [/\/gampad\/ads/, /\/pagead\/ads/, /\/pagead\/adview/, /\/pcs\/view/, /\/activeview/, /\/openrtb2?\//, /\/hb\/?$/, /\/bid(s|request)?(\/|\?|$)/];

const hostMatches = (host, suffixes) => suffixes.some((suffix) => host === suffix || host.endsWith(`.${suffix}`));
export const isHorus = (host) => host === 'horusmedia.net' || host.endsWith('.horusmedia.net');

export function classify(rawUrl) {
    let url;
    try { url = new URL(rawUrl); } catch { return 'allow'; }
    if (!/^https?:$/.test(url.protocol) || isHorus(url.hostname) || url.hostname === 'challenges.cloudflare.com') return 'allow';
    if (hostMatches(url.hostname, AD_HOST_SUFFIXES)) return 'block';
    if (hostMatches(url.hostname, GOOGLE_AD_HOSTS)) return GOOGLE_LIBRARY_PATHS.some((p) => p.test(url.pathname)) ? 'allow' : 'block';
    if (AD_PATHS.some((p) => p.test(url.pathname))) return 'block';
    return 'allow';
}

