# Horus Client Traffic Gate

Status: in production with server verification. The sections after "Current
verification flow" record the Task 48 control-plane foundation; where they say a
capability is deferred or absent, the current flow below is authoritative.

The **Horus Client Traffic Gate** runs Cloudflare Turnstile Invisible in an
isolated frame and releases advertising only after a server-verified PASS.

## Current verification flow (2026-12-05)

This section describes the gate as it runs today and supersedes task-era
statements further down in this and the related gate documents.

1. **Admission before advertising.** With the gate enabled, the Loader makes no
   ad request, runs no GPT command and executes no adapter before a
   server-verified PASS. All enabled policies (`STRICT`, `BALANCED`,
   `PERMISSIVE`) require verification; the legacy names no longer soft-allow.
2. **Parked frame.** As soon as the Loader starts, it parks the verification
   frame `https://verify.horusmedia.net/traffic-gate/?protocol=2#prepare`, which
   loads in parallel with the Loader's own configuration reads.
3. **PREPARE.** When the parked frame reports `DOCUMENT_READY`, the Loader sends
   `HORUS_TRAFFIC_GATE_PREPARE` with only the protocol version and the public
   site key. The frame starts one read of `/configs/{SITE_KEY}/gate.json`
   (falling back to `production.json`). This read authorizes nothing: HELLO
   reuses it only for the same site key and only if it is under 5 seconds old;
   otherwise HELLO reads again.
4. **HELLO and host check.** After the Loader's configuration is ready, HELLO binds
   a fresh page nonce. The frame checks the parent hostname against the site's
   `allowedHostnames` (www and apex are authorized together) before rendering
   the invisible Turnstile widget.
5. **Server verification.** The token goes to
   `https://siteverify.horusmedia.net/verify` as JSON with
   `Content-Type: text/plain` (no CORS preflight). The Worker checks the exact
   origin, size and fields, then Cloudflare Siteverify: success, hostname
   `verify.horusmedia.net`, action `horus_ads` and the matching nonce.
6. **Budget.** The default and maximum verification deadline is 25 seconds
   (`traffic_gate.max_wait_ms`, 2000–25000 ms). The deadline never extends for
   retries, resets or visitor activity.
7. **After PASS.** GPT has already been prepared while the token was checked;
   ads are requested immediately. Failure removes the frame and never shows ads;
   article access is unchanged.

8. **Repeat pages.** For 30 minutes after a solve, later pages of the same visit
   on the same site and network are admitted with a server-checked session pass
   instead of a new challenge (see "Session pass" below).

Per-site state and policy overrides (`sites.traffic_gate_state`,
`sites.traffic_gate_policy`) are Admin-only. Optional reCAPTCHA v3 observation
after PASS is documented in [reCAPTCHA observation](RECAPTCHA_OBSERVATION.md) and
never blocks ads. Startup timing work is recorded in
[Ad startup speed](AD_STARTUP_SPEED_20261205.md).


## Session pass (30 minutes)

After a real Turnstile solve and a successful Siteverify, the siteverify Worker
returns a signed **session pass** together with the PASS. For the next 30
minutes, later pages of the same visit on the same site are admitted by the
Worker checking that pass instead of running a new challenge (about 0.2 s
instead of 6–10 s).

What the pass is bound to (all checked by the Worker on every use):

| Binding | Effect |
|---|---|
| Publisher site key and exact parent hostname | useless on any other site or hostname (www and apex are separate) |
| Site configuration version | any gate or site configuration change requires a new challenge |
| Visitor network (/24 IPv4, /64 IPv6) | a pass copied to another network is rejected; it is mixed into the signature only, so no IP-derived value is stored in the browser |
| Absolute expiry, fixed when issued | 30 minutes after the solve; using the pass never extends it |
| HMAC key derived from the Turnstile secret | cannot be forged; rotating the Turnstile secret revokes every pass |

How it runs:

- The pass is kept only in the verification frame's own storage on
  `verify.horusmedia.net` (`horus.gatePass.v1:<siteKey>`). The publisher page
  never sees it; browsers that partition third-party storage also keep it per
  publisher site.
- Redemption happens only after the frame has authorized the parent host and
  gate settings exactly as before, and only within the same gate deadline. The
  frame accepts only the Worker's explicit `session: true` success for this
  page's nonce.
- Any failure (rejected, expired, other network, Worker unavailable, storage
  blocked) falls back to the ordinary challenge on that page; an explicit
  rejection deletes the stored pass. Admin test mode never receives a pass.
- The Loader is unchanged: it still releases ads only on a server-verified PASS
  from the bound frame. In the startup trace, a session-pass page shows
  `CF verify` followed by `CF pass` with no `CF token`.

Trade-off accepted by the owner (2026-12-05): a browser that solves one
challenge is admitted for 30 minutes on that site and network without another
challenge, the same model as Cloudflare's own clearance cookie.

## Product boundary

The Client Traffic Gate is not a traffic-verification or IVT certification system. Horus must not describe it as **HUMAN VERIFIED**, **VALID TRAFFIC**, **BOT VERIFIED**, or **IVT CLEARED**. Appropriate language includes **CLIENT TRAFFIC GATE**, **CLIENT GATE PASSED**, and **SOFT TRAFFIC FILTER**.

Task 48 adds no Turnstile script or iframe, Loader blocking, browser activity recovery implementation, Siteverify request, Worker validation, server-side token validation, per-visitor Laravel request, pageview database write, traffic telemetry, or IVT score.

The existing Publisher Registration/Application Turnstile integration is separate. Its Siteverify, secret, hostname/action checks, replay protection, and production fail-closed behavior are unchanged.

## Global typed settings

The editable non-secret settings use the existing Typed Global Settings architecture:

- `traffic_gate.enabled`
- `traffic_gate.site_key` — public Turnstile site key
- `traffic_gate.policy`
- `traffic_gate.initial_wait_ms`
- `traffic_gate.max_wait_ms`
- `traffic_gate.retry_interval_ms`
- `traffic_gate.activity_recovery_enabled`

There is no Turnstile secret in this namespace.

The gate origin is intentionally not a typed editable setting. It comes from constrained Horus configuration:

```dotenv
HORUS_TRAFFIC_GATE_ORIGIN=https://verify.horusmedia.net
```

The only accepted effective origin is HTTPS `verify.horusmedia.net` with no credentials, port, query, or fragment. Admin may see the effective origin but cannot redirect the gate to an arbitrary third-party URL.

## Policies

Exactly three global/effective policies exist: `STRICT`, `BALANCED`, and `PERMISSIVE`.

- `STRICT` — only a future PASS result authorizes monetization.
- `BALANCED` — PASS authorizes immediately; a future technical failure may recover through trusted browser activity and must not automatically be labelled a bot.
- `PERMISSIVE` — PASS authorizes immediately; a future technical failure/stall may soft-allow after a bounded timeout.

Task 48 publishes these policy identifiers only. Their browser behavior is deferred to Task 50. Default policy: `BALANCED`.

## Timing bounds and defaults

| Setting | Default | Minimum | Maximum |
| --- | ---: | ---: | ---: |
| `initial_wait_ms` | 1500 | 500 | 5000 |
| `max_wait_ms` | 25000 | 2000 | 25000 |
| `retry_interval_ms` | 1500 | 500 | 10000 |

`max_wait_ms` must be greater than or equal to `initial_wait_ms`. Zero, negative, arbitrary-string, unbounded, and minutes-long waits are rejected by the typed settings layer. Corrupt or invalid persisted timing state still resolves to `INVALID_CONFIGURATION` rather than activating the browser gate.

`activity_recovery_enabled` defaults to `true`; Task 48 does not implement activity recovery. (Current behaviour: it now enables bounded automatic recovery after a technical failure, visible tab or not, plus the online/visible-return/pageshow triggers; see `docs/TRAFFIC_GATE_RESILIENCE_20261112.md`.)

## Per-Site overrides

`site_serving_settings` owns the constrained Site override contract.

Gate state: `INHERIT`, `ENABLED`, `DISABLED`.

Policy: `INHERIT`, `STRICT`, `BALANCED`, `PERMISSIVE`.

Timings remain global. A Site cannot define arbitrary JavaScript behavior or an arbitrary gate origin.

`TrafficGateConfigurationResolver` is the canonical effective-configuration source. Controllers and Blade views consume its output rather than reconstructing enablement/readiness rules.

## Readiness and activation safety

Published readiness values are `READY`, `DISABLED`, `CONFIGURATION_REQUIRED`, and `INVALID_CONFIGURATION`.

A requested enabled state becomes effective only when the public site key exists, the fixed origin is valid, timings are valid, and the global emergency disable is not active. Incomplete or invalid Traffic Gate configuration never pauses existing GAM, Prebid, or Direct JS delivery by itself.

## Public static payload

The existing Site static configuration receives one additive `trafficGate` object:

```json
{
  "trafficGate": {
    "enabled": true,
    "provider": "CLOUDFLARE_TURNSTILE_CLIENT_ONLY",
    "gateOrigin": "https://verify.horusmedia.net",
    "siteKey": "PUBLIC_SITE_KEY",
    "policy": "BALANCED",
    "timings": {
      "initialWaitMs": 1500,
      "maxWaitMs": 6000,
      "retryIntervalMs": 1500
    },
    "activityRecoveryEnabled": true,
    "readiness": "READY"
  }
}
```

Only public/non-secret values are emitted and the payload continues through `PublicPayloadGuard`. No Cloudflare token, Turnstile secret, Worker secret, Laravel credential, session data, or Publisher-private information is emitted.

The Loader is intentionally unchanged by Task 48 and ignores this new additive configuration until a later runtime task implements it.

## Static Delivery and emergency bypass

Routine global changes and Site overrides republish active Production configuration through existing `NORMAL` Static Delivery batching. No controller deploys directly to Cloudflare/GitHub and the browser does not fetch configuration from Laravel.

Operations adds a platform-only `TRAFFIC_GATE` emergency control. The global edge artifact exposes `controls.trafficGateDisabled`.

A platform Traffic Gate disable wins over every Site `ENABLED` override and queues active Production configurations with `URGENT` priority so operators do not wait for the normal batching window during a gate incident. Re-enabling follows normal publication semantics.

## Audit

Task 48 records dedicated events for global Traffic Gate enabled/disabled changes, policy changes, timing changes, public site-key replacement, activity-recovery setting changes, Site override changes, and emergency disable/clear. The feature contains no secret to record.
