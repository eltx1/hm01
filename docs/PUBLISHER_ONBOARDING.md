# Publisher Onboarding and Websites

## Scope

The module implements company/contact onboarding, encrypted payment profiles,
publisher contracts and private documents, websites, authorized domains,
ownership verification, placement planning, final submission, Horus Media
review, operational status controls, revenue-share controls, and append-oriented
history. It does not call GAM, Prebid bidders, native networks, or another
advertising API.

## Public application handoff

The optional public application flow is a gate before this seven-step process,
not a replacement for it:

```mermaid
flowchart LR
    A["Public application"] --> B["Publisher approval"]
    B --> C["Seven-step onboarding"]
    C --> D["Website review"]
    D --> E["Separate production activation"]
```

An applicant has no onboarding permission or Publisher role while its
Organization remains `PENDING`. Admin approval atomically activates the existing
canonical account and assigns `PUBLISHER_ADMIN`, then sends that user to step 1.
No Site is created from the application domain. The domain is only application
and quality-review evidence until the user deliberately creates a website in
step 4. Existing Admin-created Publishers and invitation users bypass the public
application flow and remain backward compatible.

## Seven-step onboarding

1. Company and primary contact details.
2. Payment method and encrypted account/tax references.
3. Draft contract terms and revenue share.
4. First website; `HORUS_GAM` is assigned unconditionally.
5. Meta, text-file, DNS TXT, or later manual verification.
6. Placement planning only; no ad units are created.
7. Final submission into website review.

Verification state is review evidence, not a serving-mode eligibility rule. It
never prevents an administrator from choosing `HORUS_GAM`.

## Website lifecycle

Publisher submission moves `DRAFT`, `PENDING_VERIFICATION`, or `REJECTED` to
`PENDING_REVIEW`. Horus Media may approve or reject the review, activate an
approved site, suspend an approved/active site, restore a suspension to its
recorded prior state, or archive an ended website while retaining history.
Every transition appends `site_status_history` and an audit event.

Emergency pause transactionally selects `PAUSED`, increments configuration
version, appends serving-mode history, and suspends the site where applicable.
Reactivation never silently changes serving mode.

## Serving configuration

`sites.public_key` is stable and appears in the installation tag:

```html
<script async src="https://cdn.horusmedia.net/loader.js" data-horus-site="hm_PUBLIC_KEY"></script>
```

No network code or serving mode appears in the tag. `sites.serving_mode` and
`site_serving_settings.serving_mode` both start as `HORUS_DIRECT` for new
websites and are updated in one transaction. Each real change appends `serving_mode_changes` with the
previous/new modes, administrator, reason, time, and optional rollback link.

A new website starts at 80% (`NEW_WEBSITE_PUBLISHER_SHARE_PERCENT`). A
negotiated active contract keeps its own percentage; the former 70% default and
publishers without terms start at 80%. When the starting share differs from the
publisher's contract it is recorded as the website revenue rule, so the ledger
and Website 360 always agree. New publishers' registration terms also start at
80%. Websites that were not active yet when this shipped (`DRAFT`,
`PENDING_VERIFICATION`, `PENDING_REVIEW`) were moved once by migration
(`NotYetActiveSiteDefaults`): `HORUS_GAM` became `HORUS_DIRECT` and the former
70% default became 80%, with serving-mode history and audit rows. Paused or
partner GAM modes, negotiated shares and shares set on purpose for a website
were kept. Approved, active and later websites and all contracts are unchanged.
Publisher-facing website requests cannot override it; only the audited Horus
Media serving-control workflow can change the site revenue share. Changes to
publisher-visible Prebid or native-demand preferences increment the site's
configuration version for future loader configuration publication.

## Optional Client Traffic Gate integration

Horus Media may enable the optional **Client Traffic Gate** for a Site as a
client-only soft traffic filter before monetization. When enabled, the permanent
Horus Loader may create a hidden cross-origin frame at:

```text
https://verify.horusmedia.net/traffic-gate/
```

and that Horus-owned frame may run a Cloudflare Turnstile Invisible client
challenge. Horus does not perform server-side Turnstile token validation for ad
serving and does not describe the browser result as human verification, valid
traffic, bot verification, fraud prevention, or IVT clearance.

A Publisher with a restrictive Content Security Policy must permit the Horus
gate frame, for example:

```text
frame-src https://verify.horusmedia.net
```

The Publisher does **not** need to add `https://challenges.cloudflare.com` to
its own CSP merely because Turnstile runs inside the separate Horus-owned gate
document. The gate document carries its own Cloudflare CSP allowances.

Publishers should ensure their visitor-facing privacy notice accurately states
that Horus may execute a client-side Cloudflare traffic challenge before ad
monetization when this optional control is enabled. Cloudflare's current
Invisible-mode documentation requires operators to reference the
[Cloudflare Turnstile Privacy Addendum](https://www.cloudflare.com/turnstile-privacy-policy/)
in their own privacy policy. This documentation is operational guidance, not a
legal certification or legal opinion.

## Domain verification

- Meta tag: `horus-site-verification` token in the home page.
- Text file: token at `/.well-known/horus-verification.txt`.
- DNS TXT: `horus-site-verification=<token>` at `_horus-verify.<domain>`.
- Manual: explicit Horus administrator decision with an audited reason.

HTTP checks accept only valid public-domain targets, reject private/reserved
addresses, pin the request to the validated DNS answer when cURL is available,
disable redirects, enforce connection/response timeouts, and limit the response
body used for validation.

## Authorization

All publisher records carry `organization_id` and use the tenant global scope.
Publisher viewers can view sites and agreements but cannot mutate onboarding,
branding, payment data, or websites. Only Horus roles with `sites.review`,
`sites.serving.manage`, `contracts.manage`, or `publisher_payments.manage` can
perform their corresponding administrative actions. Internal notes and review
reasons are never rendered in publisher pages.
