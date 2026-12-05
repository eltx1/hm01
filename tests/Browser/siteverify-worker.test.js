import test from 'node:test';
import assert from 'node:assert/strict';
import { verifyRequest } from '../../workers/siteverify/index.mjs';
const nonce = '0123456789abcdef0123456789abcdef';
const body = { token: 'test-token', pageNonce: nonce, requestId: 'd4b420a9-217b-413b-bf1d-8bf0a1825a7d' };
const env = { TURNSTILE_SECRET: 'unit-test-secret' };
function request(data = body, origin = 'https://verify.horusmedia.net', type = 'application/json') {
    return new Request('https://siteverify.horusmedia.net/verify', {
        method: 'POST', headers: { Origin: origin, 'Content-Type': type, 'CF-Connecting-IP': '192.0.2.1' }, body: JSON.stringify(data),
    });
}
const result = { success: true, hostname: 'verify.horusmedia.net', action: 'horus_ads', cdata: nonce };
const upstream = (value) => async () => Response.json(value);
test('only a validated hostname/action/page binding succeeds; secret travels only to Cloudflare', async () => {
    let calls = 0;
    const response = await verifyRequest(request(), env, async (url, options) => {
        calls++;
        assert.equal(url, 'https://challenges.cloudflare.com/turnstile/v0/siteverify');
        const sent = JSON.parse(options.body);
        assert.equal(sent.secret, env.TURNSTILE_SECRET);
        assert.equal(sent.idempotency_key, body.requestId);
        assert.equal(sent.remoteip, '192.0.2.1');
        return Response.json(result);
    });
    assert.equal(calls, 1);
    assert.deepEqual(await response.json(), { success: true, pageNonce: nonce });
    assert.equal(response.headers.get('Cache-Control'), 'no-store');
    assert.equal(response.headers.get('Access-Control-Allow-Origin'), 'https://verify.horusmedia.net');
});
test('hostname, action and cdata mismatch reject otherwise successful tokens', async () => {
    for (const key of ['hostname', 'action', 'cdata']) {
        const response = await verifyRequest(request(), env, upstream({ ...result, [key]: 'wrong' }));
        assert.equal(response.status, 422);
        assert.equal((await response.json()).success, false);
    }
});
test('wrong origin, oversized and malformed requests never reach Siteverify', async () => {
    let calls = 0;
    const spy = async () => { calls++; return Response.json(result); };
    assert.equal((await verifyRequest(request(body, 'https://evil.example'), env, spy)).status, 403);
    for (const invalid of [null, {}, { ...body, token: 'x'.repeat(2100) }, { ...body, pageNonce: 'x' }, { ...body, requestId: 'bad' }]) {
        assert.equal((await verifyRequest(request(invalid), env, spy)).status, 400);
    }
    assert.equal((await verifyRequest(request({ padding: 'x'.repeat(5000) }), env, spy)).status, 413);
    assert.equal(calls, 0);
});
test('replayed/rejected tokens are terminal, transient faults retryable, never fail open', async () => {
    for (const code of ['timeout-or-duplicate', 'invalid-input-response']) {
        const response = await verifyRequest(request(), env, upstream({ success: false, 'error-codes': [code] }));
        assert.deepEqual(await response.json(), { success: false, retryable: false });
    }
    for (const fn of [upstream({ success: false, 'error-codes': ['internal-error'] }), async () => { throw new Error('network'); }, async () => new Response('bad', { status: 502 })]) {
        const response = await verifyRequest(request(), env, fn);
        assert.equal(response.status, 503);
        assert.deepEqual(await response.json(), { success: false, retryable: true });
    }
    assert.equal((await verifyRequest(request(), {}, upstream(result))).status, 503);
});
test('preflight is origin-restricted and makes no validation call', async () => {
    const response = await verifyRequest(new Request('https://siteverify.horusmedia.net/verify', { method: 'OPTIONS', headers: { Origin: 'https://verify.horusmedia.net' } }), env, () => { throw new Error('must not call'); });
    assert.equal(response.status, 204);
    assert.equal(response.headers.get('Access-Control-Allow-Methods'), 'POST');
    assert.equal(response.headers.get('Access-Control-Max-Age'), '600');
    assert.equal(response.headers.get('Access-Control-Allow-Origin'), 'https://verify.horusmedia.net');
    assert.equal(response.headers.get('Access-Control-Allow-Headers'), 'Content-Type');
    assert.equal(response.headers.get('Access-Control-Allow-Credentials'), null);
    assert.equal(response.headers.get('Vary'), 'Origin');
    const denied = await verifyRequest(new Request('https://siteverify.horusmedia.net/verify', { method: 'OPTIONS', headers: { Origin: 'https://evil.example' } }), env);
    assert.equal(denied.status, 403);
    assert.equal(denied.headers.get('Access-Control-Max-Age'), null);
    assert.equal(denied.headers.get('Access-Control-Allow-Origin'), null);
});

test('cached CORS permission never caches verification or skips the next token check', async () => {
    let calls = 0;
    const verify = async () => {
        calls++;
        return Response.json(calls === 1 ? result : { success: false, 'error-codes': ['timeout-or-duplicate'] });
    };
    const first = await verifyRequest(request(), env, verify);
    const replay = await verifyRequest(request(), env, verify);
    assert.equal(first.status, 200);
    assert.equal(replay.status, 422);
    assert.equal(calls, 2);
    for (const response of [first, replay]) {
        assert.equal(response.headers.get('Cache-Control'), 'no-store');
        assert.equal(response.headers.get('Access-Control-Max-Age'), null);
    }
});

test('a preflight-free text/plain request gets exactly the same checks as application/json', async () => {
    for (const type of ['text/plain;charset=UTF-8', 'text/plain']) {
        let calls = 0;
        const spy = async () => { calls++; return Response.json(result); };
        const ok = await verifyRequest(request(body, 'https://verify.horusmedia.net', type), env, spy);
        assert.equal(ok.status, 200);
        assert.deepEqual(await ok.json(), { success: true, pageNonce: nonce });
        assert.equal(ok.headers.get('Access-Control-Allow-Origin'), 'https://verify.horusmedia.net');
        assert.equal(calls, 1);
        // Same origin restriction, binding checks and validation as before.
        assert.equal((await verifyRequest(request(body, 'https://evil.example', type), env, spy)).status, 403);
        assert.equal((await verifyRequest(request({ ...body, pageNonce: 'x' }, 'https://verify.horusmedia.net', type), env, spy)).status, 400);
        assert.equal((await verifyRequest(request(body, 'https://verify.horusmedia.net', type), env, upstream({ ...result, cdata: 'wrong' }))).status, 422);
        assert.equal(calls, 1, 'rejected requests never reach Siteverify');
    }
});
test('other content types are still refused before Siteverify', async () => {
    let calls = 0;
    const spy = async () => { calls++; return Response.json(result); };
    for (const type of ['application/x-www-form-urlencoded', 'multipart/form-data; boundary=x', 'text/html', '']) {
        assert.equal((await verifyRequest(request(body, 'https://verify.horusmedia.net', type), env, spy)).status, 415, type);
    }
    assert.equal(calls, 0);
});

// Session pass: issued only with a real Siteverify success, redeemed only with
// every binding intact, never extended, and never a reason to call Siteverify.
import { issuePass, checkPass, networkPrefix } from '../../workers/siteverify/index.mjs';
const binding = { sitePublicKey: 'hm_4d3w9vwlxnyudvz18m1zcas8', host: 'www.snorvideo.com', configVersion: 7 };
function passRequest(data, ip = '192.0.2.77') {
    return new Request('https://siteverify.horusmedia.net/verify', {
        method: 'POST', headers: { Origin: 'https://verify.horusmedia.net', 'Content-Type': 'text/plain;charset=UTF-8', 'CF-Connecting-IP': ip },
        body: JSON.stringify(data),
    });
}
const passBody = (pass, extra = {}) => ({ pass, pageNonce: nonce, requestId: body.requestId, ...binding, ...extra });
async function issueThroughWorker(ip = '192.0.2.1') {
    const response = await verifyRequest(passRequest({ ...body, ...binding }, ip), env, upstream(result));
    assert.equal(response.status, 200);
    return response.json();
}

test('a verified token with a binding returns a 30-minute pass; without one the response is unchanged', async () => {
    const before = Math.floor(Date.now() / 1000);
    const issued = await issueThroughWorker();
    assert.equal(issued.success, true);
    assert.equal(issued.pageNonce, nonce);
    assert.match(issued.pass, /^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]{43}$/);
    assert.ok(issued.passExpiresAt >= before + 1800 && issued.passExpiresAt <= before + 1802);
    // The pass carries no IP-derived value: only site key, host, version and times.
    const claims = JSON.parse(Buffer.from(issued.pass.split('.')[0], 'base64url').toString());
    assert.deepEqual(Object.keys(claims).sort(), ['c', 'e', 'h', 'i', 's', 'v']);
    assert.equal(JSON.stringify(claims).includes('192.0.2'), false);
    // A rejected token never produces a pass.
    const rejected = await verifyRequest(passRequest({ ...body, ...binding }), env, upstream({ ...result, cdata: 'other' }));
    assert.equal(rejected.status, 422);
    assert.equal('pass' in await rejected.json(), false);
    // Older gates (no binding) keep the exact previous response.
    assert.deepEqual(await (await verifyRequest(request(), env, upstream(result))).json(), { success: true, pageNonce: nonce });
    // Admin-test-style or malformed bindings get no pass.
    for (const extra of [{ host: 'Not A Host' }, { configVersion: '7' }, { configVersion: 0 }, { sitePublicKey: 'bad key!' }]) {
        const response = await verifyRequest(passRequest({ ...body, ...binding, ...extra }), env, upstream(result));
        assert.deepEqual(await response.json(), { success: true, pageNonce: nonce });
    }
});

test('a pass is redeemed without Siteverify only on the same site, host, version and network', async () => {
    const { pass, passExpiresAt } = await issueThroughWorker('192.0.2.1');
    let calls = 0;
    const spy = async () => { calls++; return Response.json(result); };
    // Same /24 network: accepted, not extended.
    const ok = await verifyRequest(passRequest(passBody(pass), '192.0.2.200'), env, spy);
    assert.equal(ok.status, 200);
    assert.deepEqual(await ok.json(), { success: true, pageNonce: nonce, session: true, passExpiresAt });
    for (const [data, ip] of [
        [passBody(pass), '198.51.100.1'],                                  // another network
        [passBody(pass, { host: 'snorvideo.com' }), '192.0.2.1'],         // another host of the same site
        [passBody(pass, { sitePublicKey: 'hm_other_site_key' }), '192.0.2.1'],
        [passBody(pass, { configVersion: 8 }), '192.0.2.1'],              // gate/site config changed
        [passBody(pass.slice(0, -2) + (pass.endsWith('AA') ? 'BB' : 'AA')), '192.0.2.1'], // tampered MAC
        [passBody(pass, { host: undefined }), '192.0.2.1'],               // binding missing
    ]) {
        const response = await verifyRequest(passRequest(data, ip), env, spy);
        assert.equal(response.status, 422, JSON.stringify(data).slice(0, 80));
        assert.deepEqual(await response.json(), { success: false, retryable: false });
    }
    // A different secret (rotation) revokes every pass.
    assert.equal((await verifyRequest(passRequest(passBody(pass), '192.0.2.1'), { TURNSTILE_SECRET: 'rotated' }, spy)).status, 422);
    // Both or neither proof is malformed.
    assert.equal((await verifyRequest(passRequest({ ...passBody(pass), token: 'x' }), env, spy)).status, 400);
    assert.equal((await verifyRequest(passRequest({ pageNonce: nonce, requestId: body.requestId, ...binding }), env, spy)).status, 400);
    // Without a client address there is no pass at all.
    const noIp = new Request('https://siteverify.horusmedia.net/verify', { method: 'POST', headers: { Origin: 'https://verify.horusmedia.net', 'Content-Type': 'text/plain' }, body: JSON.stringify(passBody(pass)) });
    assert.equal((await verifyRequest(noIp, env, spy)).status, 422);
    assert.equal(calls, 0, 'a pass never reaches Siteverify');
});

test('a pass expires 30 minutes after the challenge and cannot be forged or stretched', async () => {
    const claimsBinding = { s: binding.sitePublicKey, h: binding.host, c: binding.configVersion };
    const prefix = networkPrefix('192.0.2.1');
    const now = Date.UTC(2026, 11, 5, 12, 0, 0);
    const { pass, passExpiresAt } = await issuePass('secret', claimsBinding, prefix, now);
    assert.equal(passExpiresAt, now / 1000 + 1800);
    assert.equal(await checkPass('secret', pass, claimsBinding, prefix, now + 1799_000), passExpiresAt);
    assert.equal(await checkPass('secret', pass, claimsBinding, prefix, now + 1800_000), null);
    // Issued in the future (clock games) is refused.
    const future = await issuePass('secret', claimsBinding, prefix, now + 120_000);
    assert.equal(await checkPass('secret', future.pass, claimsBinding, prefix, now), null);
    // Re-signing a longer lifetime requires the key; editing the payload breaks the MAC.
    const [payload, mac] = pass.split('.');
    const longer = JSON.parse(Buffer.from(payload, 'base64url').toString());
    longer.e += 3600;
    const edited = `${Buffer.from(JSON.stringify(longer)).toString('base64url')}.${mac}`;
    assert.equal(await checkPass('secret', edited, claimsBinding, prefix, now), null);
    assert.equal(await checkPass('secret', 'x'.repeat(2000), claimsBinding, prefix, now), null);
});

test('network prefixes are coarse and strict', () => {
    assert.equal(networkPrefix('203.0.113.9'), '4:203.0.113');
    assert.equal(networkPrefix('203.0.113.250'), networkPrefix('203.0.113.1'));
    assert.notEqual(networkPrefix('203.0.114.1'), networkPrefix('203.0.113.1'));
    assert.equal(networkPrefix('2001:db8:0:42:1::7'), '6:2001:db8:0:42');
    assert.equal(networkPrefix('2001:0db8:0000:0042:ffff:8a2e:0370:7334'), '6:2001:db8:0:42');
    for (const bad of ['', null, '1.2.3', '256.1.1.1', 'example.com', '::ffff:1.2.3.4', '1::2::3']) assert.equal(networkPrefix(bad), null, String(bad));
});
