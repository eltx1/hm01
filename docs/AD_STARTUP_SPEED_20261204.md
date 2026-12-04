# Advertising startup speed — 2026-12-04

Owner-approved items 1, 2, 3 and 6 of the 2026-12-04 review. Items 4 (session pass
reuse), 5 (CDN WAF challenge, intentional) and 7 (publisher/config clean-up) are
explicitly out of scope.

## 1. Direct GPT sites get the Google ad-path preparation

`HORUS_DIRECT` sites (for example the Bepic game sites) render Google demand through
the trusted Direct GPT adapter, not the GAM engine. Until now only the GAM path
opened the ad/creative connections and prepared the GPT engine (`pubads_impl`).

The Direct GPT preparation point (same host, status, global control, Direct JS
control and Traffic Gate validity checks, where `gpt.js` is already preloaded) now
also calls `prepareGoogleAdPath()` and `prepareGptEngine()`.

Unchanged protection:
- Connections only (`preconnect`/`dns-prefetch`); nothing is requested from an ad server.
- Engine bytes start only on the verified Turnstile `token` progress message, are read
  from the finished `gpt.js` preload and preloaded (download only, never executed).
- A denied/timed-out visitor, or a site with Direct JS disabled, prepares nothing.
- If the Direct adapter already inserted `gpt.js`, no engine hint is added (GPT owns
  that request), so the engine is never requested twice.

Lab reference (throttled mobile, PR experiment): PASS → GPT ready 1579 ms → 1197 ms
with engine preparation at token, plus the creative-host handshakes.

## 2. The parked gate document preloads the Turnstile library

A parked (`#prepare`) verification document that has a valid immediate parent now
adds `<link rel="preload" as="script">` for the official explicit-render Turnstile
script. Download only: the library is not executed, the gate stays `BOOTING`, and a
bound HELLO plus an authorizing configuration are still required before any widget,
token or verification. The script created after HELLO reuses the preloaded bytes.
Lab reference: HELLO → library ≈ 480 ms on a cold throttled mobile.

## 3. Minimal `gate.json` for the verification frame

Each production snapshot publishes `configs/<site>/gate.json`, derived in the same
snapshot from `production.json`: `schemaVersion`, `siteKey`, `configVersion`,
`allowedHostnames`, `trafficGate`. The frame reads it first (still `no-store`) and
applies exactly the same checks. If it is missing (older snapshot, HTTP 404) or
unreachable, the frame reads `production.json` as before. Other HTTP errors keep the
existing single retry. `validate-static-delivery.php` rejects a `gate.json` that is
not the exact subset of its `production.json`.

## 6. Short bounded browser cache for the permanent Loader

`/hm-loader.js` and `/assets/hm-loader.min.js`:
`Cache-Control: public, max-age=60, stale-while-revalidate=240, no-transform`.

Repeat page views within the window skip the revalidation round trip before the
Loader runs. A new Loader reaches a browser at most ~5 minutes later. Protection is
not reduced: emergency controls are in `configs/_global/control.json` (max-age 10),
release pins are in the site configuration, and the Traffic Gate still verifies every
page. The Cloudflare `respect_origin` browser-TTL rule is unchanged.

## Validation

- `node --test tests/Browser/*.test.js` — 1210 pass.
- `node --test tests/Deployment/*.test.mjs` — 133 pass.
- Playwright Traffic Gate + responsive configs on local Chrome (Chromium projects only):
  262 + 10 pass; 4 `early-verification` cases (`silent pending`, `noReferrer`) fail
  identically on the unchanged baseline in this environment and are not affected.
- PHP feature tests (`StaticDeliveryTest`) run in CI.

## Rollback

Revert the commit and rebuild/sync static assets. `gate.json` is optional for the
frame (it falls back to `production.json`).
