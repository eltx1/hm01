# Cloudflare Pages Static Edge Setup

`cdn.horusmedia.net` is a Cloudflare Pages static project. Laravel on Hostinger
is the control plane and is never an origin for publisher runtime requests.
`verify.horusmedia.net` is an additional custom hostname on the same pure-static
Pages project for the Horus Client Traffic Gate. The Pages project itself must
not introduce a Pages Function or Worker. Server-side Turnstile verification is a
separate Worker on its own hostname, `siteverify.horusmedia.net` (see
"Siteverify Worker" below).

Cloudflare documents that Pages static asset requests are free and unlimited
when no Function is invoked. This does not make Pages generally unlimited:
builds, files, file size, projects, Functions, and storage have separate limits.
Review the current official [pricing](https://developers.cloudflare.com/pages/functions/pricing/)
and [limits](https://developers.cloudflare.com/pages/platform/limits/) before
changing the configured safety budget.

## Runtime layout

```text
hm-loader.js
assets/loader/hm-loader.HASH.min.js
runtime/loader/...                      (immutable Loader archives for pilots)
runtime/gpt/hm-gpt-direct.HASH.js
runtime/direct/hm-isolated-direct.HASH.js
runtime/video/hm-video-direct.HASH.js
assets/prebid/horus-prebid.HASH.min.js  (kept for older immutable Loader archives)
assets/traffic-gate/horus-traffic-gate.js
traffic-gate/index.html
configs/_global/control.json
configs/{SITE_KEY}/manifest.json
configs/{SITE_KEY}/gate.json            (fields the verification frame needs)
configs/{SITE_KEY}/production.json
configs/{SITE_KEY}/production.vN.HASH.json
configs/{SITE_KEY}/test.json
configs/{SITE_KEY}/preview.json
delivery-manifest.json
_headers
404.html
```

There must be no `functions/` directory or `_worker.js`. CORS, MIME, cache,
noindex, Traffic Gate CSP, and frame policy come from `_headers`, not code
execution.

## Create the Pages project

1. Create the Direct Upload Pages project named `horus-media-cdn` (or set the
   repository variable `CLOUDFLARE_PAGES_PROJECT`).
2. Add `cdn.horusmedia.net` as its normal advertising CDN custom domain and
   complete Cloudflare's DNS verification. Do not point the hostname at
   Hostinger.
3. Add `verify.horusmedia.net` as another custom domain on this exact same
   pure-static Pages project. The Client Traffic Gate is served from
   `https://verify.horusmedia.net/traffic-gate/`.
4. Keep the Pages project free of Functions and Workers. `verify.horusmedia.net`
   must resolve to the same static artifact set so the gate can fetch current
   `/configs/{SITE_KEY}/gate.json` (falling back to `production.json`) with a
   same-origin request. `gate.json` is derived from the same production payload
   in the same snapshot, so it can never authorize a host or gate setting that
   `production.json` does not.
5. Add GitHub Actions secrets:
   - `CLOUDFLARE_ACCOUNT_ID`
   - `CLOUDFLARE_API_TOKEN` with least-privilege Pages Edit access
6. Protect `main` and restrict workflow/secret administration.

For the one-time Turnstile widget setup, follow
`docs/STATIC_TURNSTILE_GATE.md`: create the dedicated **Horus Ad Traffic Gate**
widget, authorize only `verify.horusmedia.net`, select **Invisible**, and copy
only the PUBLIC sitekey into Horus when activation is desired. The widget's
secret is never stored in Horus, the repository or static files: it lives only as
the `TURNSTILE_SECRET` binding of the siteverify Worker.

## Siteverify Worker

`workers/siteverify/index.mjs` runs on `siteverify.horusmedia.net/verify`. It
accepts only the exact `https://verify.horusmedia.net` Origin, a JSON body (sent
as `application/json` or as CORS-safelisted `text/plain`, so the browser needs no
preflight) of at most 4 KB, validates `token`, `pageNonce` and `requestId`, and
calls Cloudflare Siteverify with the `horus_ads` action. Responses are
`no-store`; tokens and IPs are never logged. After a successful Siteverify it
also signs a 30-minute session pass, and it accepts that pass instead of a token
on later pages (no Siteverify call). The pass key is derived from
`TURNSTILE_SECRET`, so no extra secret is needed and rotating it revokes all
passes. See [Session pass](docs/CLIENT_TRAFFIC_GATE.md#session-pass-30-minutes).

`.github/workflows/deploy-siteverify.yml` deploys it on pushes to `main` that
change `workers/siteverify/**`, `scripts/deploy-siteverify.mjs` or the workflow.
`scripts/deploy-siteverify.mjs` reuses the existing invisible **Horus Ad Traffic
Gate** widget, checks zone and Worker/domain ownership, and is a dry-run unless
apply is requested. Because the Worker ships separately from the static edge,
any change to what the gate sends must be accepted by the Worker first and
reach production before the gate starts sending it.

The workflow follows Cloudflare's documented [Direct Upload with CI](https://developers.cloudflare.com/pages/how-to/use-direct-upload-with-continuous-integration/)
pattern and uses `cloudflare/wrangler-action`. Pull requests and normal `main`
pushes build and validate only. A production upload occurs after the control
plane creates an authorized `repository_dispatch`, or an owner explicitly runs
the workflow with `deploy=true`. Missing secrets skip the live step explicitly.

## Configure the Hostinger control plane

Use the static delivery values in `.env.production.example`. Store a fine-grained
GitHub token only in the private Hostinger environment or a non-public file and
reference it with `HORUS_EDGE_GITHUB_TOKEN_REFERENCE=env:HORUS_EDGE_GITHUB_TOKEN`
or `file:/private/path/token`. The token needs only this repository's Contents
read/write and Actions read access plus permission to create repository dispatches.
It must never enter MySQL, logs, static files, CI artifacts, or browser code.

The first batch creates the sanitized orphan `edge-delivery` branch. Subsequent
batches update only allowlisted static paths and remove obsolete managed files.
Cloudflare credentials never exist on Hostinger.

## Operations

- Normal changes wait for the configured batch window.
- Emergency pause is urgent and bypasses that delay.
- Repeated changes for one site/environment collapse to the newest version.
- A batch stays `UPLOADING` until its Pages workflow succeeds.
- Failed batches retain database payloads and can be retried from Operations.
- `HORUS_STATIC_DELIVERY_MONTHLY_BUDGET`, emergency reserve, retention, warning,
  and hard file limit are safety configuration, not claims about provider limits.
- The Traffic Gate page and JavaScript are ordinary files inside each complete
  deterministic static snapshot; they do not create an additional deployment
  backend or per-visitor control-plane request.
- `.github/workflows/sync-production-static-edge.yml` re-publishes the static
  edge every 5 minutes and right after a successful Deploy production, so new
  Loader and gate code reaches the CDN without waiting for a site change.
- The Loader is served with `Cache-Control: max-age=60, stale-while-revalidate=240`;
  immutable hashed files are cached long-term.

## Verification

```bash
curl -I https://cdn.horusmedia.net/hm-loader.js
curl -I https://cdn.horusmedia.net/configs/PUBLIC_SITE_KEY/manifest.json
curl -sS https://cdn.horusmedia.net/configs/PUBLIC_SITE_KEY/production.json | jq .
curl -I https://verify.horusmedia.net/traffic-gate/
curl -I https://verify.horusmedia.net/configs/PUBLIC_SITE_KEY/gate.json
```

In browser Network tools, filter for `horusmedia.net`: normal publisher runtime
requests must use the static Horus origins; there must be zero normal visitor
requests to `app.horusmedia.net`. The only Horus additions to the normal flow are
the static gate iframe on `verify.horusmedia.net` and its token check to
`siteverify.horusmedia.net/verify`.
GPT, GAM, bidder, and approved native requests continue going directly to their
providers. Confirm no Horus visitor cookies and the expected `_headers`
cache/CORS/CSP values. Record the batch ID, manifest hash, workflow run, Pages
URL, and both custom-domain responses as go-live evidence.
