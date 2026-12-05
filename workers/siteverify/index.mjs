const ORIGIN = 'https://verify.horusmedia.net';
const ACTION = 'horus_ads';
const ENDPOINT = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

// Session pass: after a real Siteverify success the Worker may sign a short
// pass so later pages of the same visit skip the challenge. It is a bearer
// value, so it is bound to everything the gate can check:
//   - the publisher site key, its exact parent hostname and config version;
//   - the visitor's network (/24 IPv4, /64 IPv6), mixed into the MAC only, so
//     no IP-derived value is ever stored in the browser;
//   - an absolute expiry fixed at issue time (never extended on use).
// The MAC key is derived from the Turnstile secret with a fixed label, so
// rotating that secret or changing PASS_LABEL revokes every pass at once.
const PASS_TTL_SECONDS = 1800;
const PASS_LABEL = 'horus-session-pass-v1';
const PASS_MAX_LENGTH = 1024;
const SITE_KEY = /^[A-Za-z0-9_-]{3,64}$/;
const HOSTNAME = /^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/;
const encoder = new TextEncoder();

function base64url(bytes) {
    let binary = '';
    for (const byte of bytes) binary += String.fromCharCode(byte);
    return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

function fromBase64url(value) {
    const binary = atob(value.replace(/-/g, '+').replace(/_/g, '/') + '='.repeat((4 - (value.length % 4)) % 4));
    return Uint8Array.from(binary, (char) => char.charCodeAt(0));
}

// The network the request comes from, coarse enough to survive ordinary
// address changes on one connection, narrow enough that a pass copied to a
// different network is useless. Unknown or malformed: no pass at all.
export function networkPrefix(ip) {
    const value = String(ip || '').trim().toLowerCase();
    const v4 = value.match(/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/);
    if (v4) return v4.slice(1, 5).every((part) => Number(part) <= 255) ? `4:${v4[1]}.${v4[2]}.${v4[3]}` : null;
    if (!/^[0-9a-f:]+$/.test(value) || !value.includes(':')) return null;
    const [head, tail = ''] = value.split('::');
    if (value.split('::').length > 2) return null;
    const left = head ? head.split(':') : [];
    const right = tail ? tail.split(':') : [];
    const missing = value.includes('::') ? 8 - left.length - right.length : 0;
    const groups = [...left, ...Array(Math.max(0, missing)).fill('0'), ...right];
    if (groups.length !== 8 || groups.some((group) => !/^[0-9a-f]{1,4}$/.test(group))) return null;
    return `6:${groups.slice(0, 4).map((group) => parseInt(group, 16).toString(16)).join(':')}`;
}

async function passKey(secret) {
    const root = await crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign']);
    const derived = await crypto.subtle.sign('HMAC', root, encoder.encode(PASS_LABEL));
    return crypto.subtle.importKey('raw', derived, { name: 'HMAC', hash: 'SHA-256' }, false, ['sign', 'verify']);
}

function passBinding(body) {
    if (!SITE_KEY.test(String(body.sitePublicKey || '')) || typeof body.host !== 'string' || !HOSTNAME.test(body.host)
        || !Number.isInteger(body.configVersion) || body.configVersion < 1 || body.configVersion > 1e9) return null;
    return { s: body.sitePublicKey, h: body.host, c: body.configVersion };
}

export async function issuePass(secret, binding, prefix, now = Date.now()) {
    const issued = Math.floor(now / 1000);
    const payload = base64url(encoder.encode(JSON.stringify({ v: 1, ...binding, i: issued, e: issued + PASS_TTL_SECONDS })));
    const mac = await crypto.subtle.sign('HMAC', await passKey(secret), encoder.encode(`${payload}|${prefix}`));
    return { pass: `${payload}.${base64url(new Uint8Array(mac))}`, passExpiresAt: issued + PASS_TTL_SECONDS };
}

// Returns the pass expiry (seconds) when every binding matches, else null.
export async function checkPass(secret, pass, binding, prefix, now = Date.now()) {
    if (typeof pass !== 'string' || pass.length > PASS_MAX_LENGTH || !/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/.test(pass)) return null;
    const [payload, mac] = pass.split('.');
    let valid = false;
    try {
        // Constant-time comparison inside WebCrypto.
        valid = await crypto.subtle.verify('HMAC', await passKey(secret), fromBase64url(mac), encoder.encode(`${payload}|${prefix}`));
    } catch { return null; }
    if (!valid) return null;
    let claims;
    try { claims = JSON.parse(new TextDecoder().decode(fromBase64url(payload))); } catch { return null; }
    const seconds = Math.floor(now / 1000);
    if (!claims || claims.v !== 1 || claims.s !== binding.s || claims.h !== binding.h || claims.c !== binding.c
        || !Number.isInteger(claims.i) || !Number.isInteger(claims.e) || claims.e - claims.i !== PASS_TTL_SECONDS
        || claims.i > seconds + 60 || claims.e <= seconds) return null;
    return claims.e;
}

export async function verifyRequest(request, env, upstream = fetch) {
    const headers = {
        'Content-Type': 'application/json',
        'Cache-Control': 'no-store',
        'X-Content-Type-Options': 'nosniff',
        'Vary': 'Origin',
    };
    const respond = (status, data) => new Response(JSON.stringify(data), { status, headers });
    if (new URL(request.url).pathname !== '/verify') return respond(404, { success: false });
    if (request.headers.get('Origin') !== ORIGIN) return respond(403, { success: false });
    headers['Access-Control-Allow-Origin'] = ORIGIN;
    if (request.method === 'OPTIONS') {
        headers['Access-Control-Allow-Methods'] = 'POST';
        headers['Access-Control-Allow-Headers'] = 'Content-Type';
        // Cache only the browser's permission to POST from our exact gate origin.
        // POST responses remain no-store and every token still reaches Siteverify.
        headers['Access-Control-Max-Age'] = '600';
        return new Response(null, { status: 204, headers });
    }
    if (request.method !== 'POST') return respond(405, { success: false });
    // application/json needs a CORS preflight (one extra round trip before every
    // first verification); text/plain is a CORS-safelisted type that does not.
    // Both carry the same JSON body and get exactly the same checks: the exact
    // Origin above, the size bound and field validation below, and Siteverify.
    const type = String(request.headers.get('Content-Type') || '').toLowerCase();
    if (!type.startsWith('application/json') && !type.startsWith('text/plain')) return respond(415, { success: false });
    // Bound the actual body, including chunked requests. Never log tokens or IPs.
    const reader = request.body?.getReader();
    if (!reader) return respond(400, { success: false });
    let bytes = 0;
    const chunks = [];
    try {
        while (true) {
            const { value, done } = await reader.read();
            if (done) break;
            bytes += value.byteLength;
            if (bytes > 4096) {
                await reader.cancel();
                return respond(413, { success: false });
            }
            chunks.push(value);
        }
    } catch { return respond(400, { success: false }); }
    let body;
    try {
        const joined = new Uint8Array(bytes);
        let offset = 0;
        for (const chunk of chunks) { joined.set(chunk, offset); offset += chunk.byteLength; }
        body = JSON.parse(new TextDecoder().decode(joined));
    } catch { return respond(400, { success: false }); }
    if (!body || typeof body.pageNonce !== 'string' || !/^[A-Za-z0-9_-]{16,128}$/.test(body.pageNonce)
        || typeof body.requestId !== 'string' || !/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i.test(body.requestId)) {
        return respond(400, { success: false });
    }
    // Exactly one proof: a fresh Turnstile token, or a session pass.
    const hasToken = Object.prototype.hasOwnProperty.call(body, 'token');
    const hasPass = Object.prototype.hasOwnProperty.call(body, 'pass');
    if (hasToken === hasPass) return respond(400, { success: false });
    if (hasToken && (typeof body.token !== 'string' || !body.token || body.token.length > 2048)) return respond(400, { success: false });
    if (!env.TURNSTILE_SECRET) return respond(503, { success: false, retryable: true });
    const binding = passBinding(body);
    const prefix = networkPrefix(request.headers.get('CF-Connecting-IP'));
    if (hasPass) {
        // A rejected pass is final for that pass; the gate drops it and runs
        // the normal challenge. Nothing about the reason is disclosed.
        if (!binding || !prefix) return respond(422, { success: false, retryable: false });
        const expiresAt = await checkPass(env.TURNSTILE_SECRET, body.pass, binding, prefix);
        if (expiresAt === null) return respond(422, { success: false, retryable: false });
        return respond(200, { success: true, pageNonce: body.pageNonce, session: true, passExpiresAt: expiresAt });
    }
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 3500);
    try {
        const response = await upstream(ENDPOINT, {
            // Workers rejects redirect:"error" before sending the request.
            // manual + the response.ok check below rejects every redirect
            // without ever forwarding the secret to another destination.
            method: 'POST', redirect: 'manual', signal: controller.signal,
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                secret: env.TURNSTILE_SECRET,
                response: body.token,
                idempotency_key: body.requestId,
                ...(request.headers.get('CF-Connecting-IP') ? { remoteip: request.headers.get('CF-Connecting-IP') } : {}),
            }),
        });
        if (!response.ok) return respond(503, { success: false, retryable: true });
        const result = await response.json();
        if (result.success !== true) {
            const transient = Array.isArray(result['error-codes']) && result['error-codes'].includes('internal-error');
            return respond(transient ? 503 : 422, { success: false, retryable: transient });
        }
        if (result.hostname !== 'verify.horusmedia.net' || result.action !== ACTION || result.cdata !== body.pageNonce) {
            return respond(422, { success: false, retryable: false });
        }
        // Older gates send no binding and keep the exact previous response.
        if (!binding || !prefix) return respond(200, { success: true, pageNonce: body.pageNonce });
        return respond(200, { success: true, pageNonce: body.pageNonce, ...(await issuePass(env.TURNSTILE_SECRET, binding, prefix)) });
    } catch { return respond(503, { success: false, retryable: true }); }
    finally { clearTimeout(timer); }
}

export default { fetch: (request, env) => verifyRequest(request, env) };
