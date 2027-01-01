# Optional reCAPTCHA v3 observation

Admin → Sites → selected site → Serving Control Center → Google reCAPTCHA v3.

Disabled by default. Use a score-based v3 web key registered for the actual publisher domain. Saving an active site uses normal static publication. An optional secret is encrypted at rest and unused. Leave the field blank to retain it or select Remove to clear it. The browser needs only the public site key.

## What runs

- The Loader schedules one background attempt per document after Cloudflare has returned a server-verified `PASSED`. Disabled, pending, rejected and timed-out gates start no Google work. Horus sends no preconnect or observation script request before this boundary.
- A one-second delay, idle scheduling and low fetch priority give ad startup precedence. The Loader skips publisher-owned reCAPTCHA widgets and scripts. It never overwrites their keys or runs its action against their SDK.
- Google’s `api.js` can finish loading while only `grecaptcha.ready` exists. The Loader queues the callback, reads the current API again when Google is ready and checks for `execute` at that point. A stale configuration, changed key, inactive site, disallowed host or revoked PASS cancels the attempt. A ten-second deadline covers the SDK, readiness and execution. Late or repeated callbacks cannot trigger another execution.
- The fixed action is `horus_cf_pass`. Tokens are discarded in the browser. Horus never submits them to a server, reads a score, creates Cloud assessments or uses the result to change Cloudflare admission or ad decisions. There is no attempt retry, refresh loop or Horus telemetry. Google’s SDK still uses network, CPU and a cookie.
- The observation script and scoped badge stylesheet inherit the Horus embed’s nonce when supplied. Horus leaves the publisher’s security policy intact. Consult [Google’s CSP and branding guidance](https://developers.google.com/recaptcha/docs/faq). The Horus badge is hidden with key-scoped `visibility:hidden`. Publishers must visibly include “This site is protected by reCAPTCHA.” in the user flow and handle applicable disclosures and consent. Horus does not insert a notice or change the publisher’s CMP.

## Check a live page

1. In Serving Control Center, compare the saved settings with the **confirmed production version**, gate readiness and any pinned Loader build. The newest queued version can still be awaiting delivery. These checks cannot confirm a browser execution.
2. On a normal page with the Horus embed, check the in-browser diagnostic after startup.

```js
HorusMediaLoader.getRuntimeBuild()
HorusMediaLoader.getRecaptchaObservation()
```

3. In [Google reCAPTCHA Admin](https://www.google.com/recaptcha/admin/), select the same v3 key and date range. Inspect **Number of Requests** for `horus_cf_pass`. Other actions may share a key. Traffic volume affects chart availability and score accuracy. A Google Cloud assessment chart measures a different backend workflow. A successful browser call cannot confirm what Google has displayed.

| Local evidence | What to check |
| --- | --- |
| `DISABLED_FOR_SITE`, `INVALID_SITE_KEY`, `CLOUDFLARE_*` or `WAITING_FOR_CLOUDFLARE_PASS` | Check the delivered configuration and current Cloudflare state. Do not bypass Turnstile. |
| `PUBLISHER_RECAPTCHA_PRESENT` | The publisher already has a widget or script. Check another eligible page. |
| `cancelled` | Inspect the reason for a changed config, blocked host, paused site or retired PASS. |
| `GOOGLE_CSP_BLOCKED`, `SDK_NETWORK_ERROR` or `SDK_LOAD_TIMEOUT` | Inspect network and CSP errors for Google’s script, frame and connect origins. Browsers may hide the blocked URI. |
| `SDK_API_MISSING`, `GOOGLE_READY_TIMEOUT`, `SDK_EXECUTE_MISSING` | Check the bootstrap, then the Google locale runtime on www.gstatic.com. The normal intermediate step is `google_ready_wait`. |
| `EXECUTE_REJECTED`, `EXECUTE_THREW`, `EXECUTE_TIMEOUT` or `EMPTY_TOKEN` | Check the v3 key type, registered domain and network. Only recognized error descriptions are exposed. |
| `completed` and `tokenReceived: true` | Google’s SDK returned a nonempty token. No backend verification is performed. Check Google Admin separately. |

The local snapshot contains milestone timings, the current gate status and best-effort resource counts for anchor/reload requests carrying this key. Requests inside cross-origin frames may be invisible to the top page. Missing resource timing does not prove a failed execution. Neither keys nor tokens appear in the snapshot. Debug-enabled sites log only phases, reasons and allowlisted error descriptions.

## Release and rollback

The read-only **Diagnose reCAPTCHA observation** workflow checks up to 20 enabled sites. Its HTML scan does not execute JavaScript. `published_loader_pin` compares the confirmed build selection with the release on disk. `DIFFERENT` indicates a separate immutable build, `UNPINNED` means no runtime build pin, and `UNKNOWN` means evidence is missing or invalid. Check the live release workflow’s CDN byte comparison separately and confirm the runtime on an actual page.

The compiled-browser tests hold both Cloudflare verification and Google’s second-stage SDK under a nonce-based CSP. Fixtures check that ads proceed independently and that disabled or denied pages never load Google. They generate no real traffic or Google chart evidence. To roll back, disable observation for the site and allow normal CDN publication, or restore the previous release. Already loaded scripts remain until the page is reloaded.

See [Google’s asynchronous loading guide](https://developers.google.com/recaptcha/docs/loading), [v3 actions](https://developers.google.com/recaptcha/docs/v3), [Admin analytics](https://developers.google.com/recaptcha/docs/analytics) and [Cloudflare server-side validation](https://developers.cloudflare.com/turnstile/get-started/server-side-validation/).
