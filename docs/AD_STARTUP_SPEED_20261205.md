# Advertising startup speed — 2026-12-05

Follow-up review of the 2026-12-04 work (#356, #357, #358). Protection is unchanged:
no ad request, GPT execution or adapter execution before the verified PASS, and
nothing new happens for a visitor who never receives a Turnstile token.

## 1. The GPT engine preparation had silently stopped working

The token-gated engine preparation reads `gpt.js` (download only, never executed)
to find the versioned engine URL (`/pagead/managed/js/gpt/<version>/pubads_impl.js`)
and preloads it, so the engine is already downloading when PASS arrives.

Google changed the shape of `gpt.js` in 2026-12: it now declares four engine URL
templates (connect + main hosts) and passes the version far from the template
declaration. The old parser required the version within 300 characters of the
literal, so it returned `null` on every page view: the optimisation had been off in
production without any error.

New parser (`gptEngineUrlFromSource`):

- the `securepubads.g.doubleclick.net` template literal must appear exactly once;
- the minified variable it is assigned to is found right before it;
- every call that passes that variable with an `m20XXXXXXXXXX` version is collected;
  exactly one distinct version is required, otherwise nothing is preloaded;
- the earlier shape is still accepted.

Validated against live `gpt.js` (6 fetches, 3 different engine versions served on
the same day) and covered by unit tests for every ambiguous shape.

## 2. The read runs only where it is free

Real-browser lab without request interception (`ops/audit/gpt-read-cache-lab.mjs`,
local origin with Google's exact response headers, 3 runs per browser):

| Browser | gpt.js requests without read | with read |
| --- | --- | --- |
| Chromium | 1 | 1 |
| WebKit | 1 | 3 |
| Firefox | 1 | 2 |

Only Chromium answers the read from the finished preload. Before the parser broke,
every iOS visitor on a GAM site paid two extra `gpt.js` downloads.

The Loader now reads only when `navigator.userAgentData` exists (Chromium-based
engines: Chrome, Edge, Samsung Internet, Opera, Android WebView; never WebKit or
Gecko) and Data Saver is off. Any other browser skips this optional step; all other
preparation (connections, `gpt.js` preload) is unchanged.

## 3. Enabled for Direct GPT sites

With the read limited to Chromium, the reason it was kept off the Direct GPT path
(WebKit re-downloading `gpt.js`) no longer applies. `HORUS_DIRECT` sites now get the
same token-gated engine preload as GAM sites, at the same reviewed preparation point
(host, status, global control, Direct JS control and Traffic Gate checks).

## 4. Measurement tooling

- `diagnose-field-ad-speed.yml` + `ops/audit/field-ad-speed.php`: read-only,
  aggregate real-visitor percentiles (p50/p75 of config, Cloudflare total, after PASS,
  first ad; outcomes) per site, device and 6-hour window from the opt-in performance
  observation dataset. Prints whether observation is enabled for each site.
- Startup field trace: the article picker now accepts `?id=` article links and skips
  static assets; the workflow accepts URLs with a query string.

## 5. Faster token check after Turnstile (phase 1 of 2)

After Turnstile returns a token, the frame POSTs it to `siteverify.horusmedia.net`.
On a first page view that request paid, in sequence: a new connection (DNS, TCP,
TLS), a CORS preflight (`OPTIONS`, because the body is sent as `application/json`),
then the POST.

- The verification frame now opens that connection itself (`preconnect`,
  `crossorigin=anonymous`, matching the credentials-omitted POST): while parked,
  and at HELLO otherwise. The Loader's existing preconnect from the publisher page
  stays, but browsers partition connections between a page and a cross-site
  frame, so it cannot serve the frame's request. Connection only: nothing is
  sent, and a denied parent never gets a verification.
- The siteverify Worker also accepts `text/plain` (a CORS-safelisted type that
  needs no preflight). Same JSON body, same exact-Origin check, size bound, field
  validation, Siteverify call and hostname/action/cdata binding. Other types are
  still refused (415).

Phase 2, after this Worker is live: the frame sends `text/plain`, removing the
preflight round trip. It ships separately so the frame never sends a type the
deployed Worker would refuse.

## Validation

- `node --test tests/Browser/*.test.js` — 1218 pass.
- Playwright Traffic Gate config, Chromium desktop + mobile — 242 pass; responsive
  viewport config, Chromium — 30 pass. WebKit projects run in CI (not installed
  locally). Specs that intercept `gpt.js` now count the engine read (`fetch`)
  separately: at most 1 in Chromium, 0 in WebKit; the GPT script is still fetched
  exactly once.

## Rollback

Revert the commit and rebuild the Loader. The step is optional: without it, GPT
loads exactly as before, after PASS.
