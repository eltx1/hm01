# Privacy readiness and live evidence

Privacy Readiness distinguishes a structurally valid runtime policy from a
current browser observation. Neither state is a legal opinion or certification.

## States and evidence

The centralized readiness service returns `READY`, `WARNING`, `BLOCKED`,
`UNKNOWN`, `STALE`, or `NOT_APPLICABLE`, plus machine-readable finding codes.
Site 360 and Monetization Center display separate sections for configuration,
stored browser evidence, TCF, GPP, GPC, Prebid, Google CMP operator evidence, and provider
privacy capabilities.

`CONFIGURED` means the stored runtime policy is structurally valid.
`LIVE_VERIFIED` means a current, bounded one-shot report was accepted from an
authorized publisher hostname and its required APIs/gate checks passed. Live
evidence becomes `STALE` after `PRIVACY_PROBE_STALE_DAYS` (30 days by default).

The policy explicitly records whether TCF, GPP, or Google CMP evidence is
required. Horus does not infer a legal requirement from geography, a CMP ID, or
the mere presence of configuration.

## Browser evidence and manual review

The current Loader does not read diagnostic links or send privacy reports.
Site 360 no longer offers an automatic test. Its former authenticated action
returns HTTP 410 after the existing permission checks. New site configurations
omit the unused diagnostic endpoint. Previously stored observations keep their
timestamps and expiry rules. The legacy receiver still validates any unexpired
single-use tokens issued before the upgrade.

Review the published website in a clean browser. Check the applicable consent
choices, provider behavior and network requests, then record the date, site,
region and result in the operational review without visitor identifiers or
consent strings. Where relevant, update Google CMP operator evidence in Site 360.
Manual CMP evidence does not create a browser observation or a live verification.

## Data boundary

Stored evidence is limited to site/environment, result state, Loader/config
versions, hostname, API detected/responded flags, bounded CMP event metadata,
GPP section identifiers, GPC detection, configured timeout action, Prebid
privacy-module/config flags, privacy-gate result, server observation time, and a
result hash.

The payload and storage schema do not accept complete TC or GPP strings, user
IDs, cookies, fingerprints, browsing history, impressions, bidder responses,
clicks, or ad delivery events. Ordinary web-server request handling may still
observe network metadata under the platform's normal security/logging policy;
the privacy evidence record does not derive or persist an identifier from it.

## Client Traffic Gate / Cloudflare Turnstile

When the optional Horus Client Traffic Gate is enabled for a Site, the browser
may load the Horus-owned cross-origin gate at `verify.horusmedia.net` before ad
monetization. That static gate may execute a Cloudflare Turnstile **Invisible**
client challenge.

Cloudflare's current Turnstile documentation states that operators using
Invisible mode must reference Cloudflare's Turnstile Privacy Addendum in their
own privacy policy. The current addendum describes Cloudflare-side processing
of Turnstile client signals, including network/browser-related signals. Horus
therefore treats the following as the required operational privacy reference:

- [Cloudflare Turnstile Privacy Addendum](https://www.cloudflare.com/turnstile-privacy-policy/)
- [Cloudflare Turnstile documentation](https://developers.cloudflare.com/turnstile/)

Horus does not treat these references as a legal certification. Publishers and
website operators remain responsible for their own notices, lawful-basis
assessment, and other jurisdiction-specific obligations.

The current [Client Traffic Gate](CLIENT_TRAFFIC_GATE.md) requires server-side
verification before ad admission when enabled. Gate verification is independent
of browser consent evidence. Cloudflare challenge analytics,
if available, are external operational data and are not Horus finance,
reporting, payout, or validated-human-traffic evidence.

## Google CMP operator evidence

When a site's runtime policy explicitly requires Google-related CMP evidence,
an Admin may record the CMP name, TCF CMP ID, platform, verification date, and
operator status. Evidence is `VERIFIED`, `NOT_VERIFIED`, `STALE`, or
`NOT_APPLICABLE`. Horus does not bundle or scrape Google's certified-CMP list and
does not label a site “Google compliant” merely because an ID was entered.

The default evidence age is controlled by
`GOOGLE_CMP_EVIDENCE_STALE_DAYS` (90 days). Operators must compare against the
current official source when they verify or renew evidence.

## Provider privacy capabilities

Bidder and Direct JS demand definitions contain only narrow privacy capability
metadata: TCF, GPP, GPC, consent-before-request, storage, and user-sync. Existing
providers default to `UNKNOWN`. An Admin may record `SUPPORTED` or
`NOT_SUPPORTED` only from operator/current official evidence. This is not a
general provider compatibility matrix.

## Official implementation references

- [Prebid consent management — TCF](https://docs.prebid.org/dev-docs/modules/consentManagementTcf.html)
- [Prebid consent management — GPP](https://docs.prebid.org/dev-docs/modules/consentManagementGpp.html)
- [Prebid activity controls](https://docs.prebid.org/dev-docs/activity-controls.html)
- [Prebid Storage Control module](https://docs.prebid.org/dev-docs/modules/storageControl.html)
- [Google publisher CMP requirements](https://support.google.com/adsense/answer/13554116)
- [Cloudflare Turnstile Privacy Addendum](https://www.cloudflare.com/turnstile-privacy-policy/)

These sources describe technical requirements and vendor programs. They do not
make Horus configuration or evidence a legal-compliance determination.
