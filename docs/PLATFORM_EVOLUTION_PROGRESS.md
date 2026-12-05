# Platform evolution progress

> **Update 2026-12-05:** work merged after the 2026-11-19 checkpoint below
> (#338–#361: ad format breakdown and reporting insights, console redesign and
> Arabic interface, monthly payout summary, rewarded message language, ads.txt
> recheck, faster ad startup after PASS, www/apex authorization, Prebid removed
> from the published Loader, GAM SOAP on the newest installed version, and the
> early gate configuration read) is summarized in
> [Current Product Truth, section 14](CURRENT_PRODUCT_TRUTH.md#14-current-capabilities-augustdecember-2026).
> Every merge now deploys through the automatic release chain, whose runs are the
> per-change evidence; this file keeps the 2026-11-19 checkpoint as recorded.

## Verified production checkpoint — 2026-11-19 08:45 UTC

**Current main and verified production SHA:** `23161dd0cec55039f05bb7f1e2bab61e6bbb1249` (merged PR #337; documentation-only). This supersedes the earlier `9d651544...` production checkpoint below, without changing the 16-task external acceptance boundaries.

| Gate | Run | Result |
|---|---|---|
| Tests (PHP 8.2/8.3/8.4, MySQL, frontend, Chromium/WebKit, atomic deployment, release artifact) | [44483062178](https://github.com/eltx1/hm01/actions/runs/44483062178) | success |
| Production release validation | [44483062121](https://github.com/eltx1/hm01/actions/runs/44483062121) | success |
| Static edge validation | [44483062093](https://github.com/eltx1/hm01/actions/runs/44483062093) | success |
| Production deploy | [44488680782](https://github.com/eltx1/hm01/actions/runs/44488680782) | success |
| Production static edge sync | [44489032946](https://github.com/eltx1/hm01/actions/runs/44489032946) | success |
| Production live verification | [44489032822](https://github.com/eltx1/hm01/actions/runs/44489032822) | success |
| Post-live video regression | [44489142959](https://github.com/eltx1/hm01/actions/runs/44489142959) | in progress at checkpoint; **not** asserted successful |
| Production readiness audit | [44489143033](https://github.com/eltx1/hm01/actions/runs/44489143033) | workflow success; **not** proof of business readiness |

**Outstanding acceptance:** [issue #111](https://github.com/eltx1/hm01/issues/111) tracks P1 `real_revenue_path` (no independently verified paid traffic/revenue); [issue #334](https://github.com/eltx1/hm01/issues/334) tracks Cloudflare Analytics Engine entitlement 403/code10089. Keep the 16 tasks open pending external acceptance evidence. No WAF/Click Guard, GAM/Demand, publisher, opt-in/canary, or live revenue changes/claims were made. This checkpoint changes documentation only and must pass required CI before merge.

---

# Verified production follow-up — 2026-11-19 06:09 UTC

**Latest verified production release:** `9d6515446eede170ff9583726a77d18875b36f44` (merged PR #336, documentation-only). All checks below ran against this exact SHA; prior release evidence is retained below for history.

| Gate | Exact run | Result |
|---|---|---|
| Tests: PHP 8.2/8.3/8.4, MySQL, frontend, Chromium/WebKit, atomic deployment | [44449223957](https://github.com/eltx1/hm01/actions/runs/44449223957) | success |
| Production release validation | [44449223911](https://github.com/eltx1/hm01/actions/runs/44449223911) | success |
| Static edge validation | [44449223880](https://github.com/eltx1/hm01/actions/runs/44449223880) | success |
| Production deploy | [44454346546](https://github.com/eltx1/hm01/actions/runs/44454346546) | success |
| Production static edge sync | [44454526400](https://github.com/eltx1/hm01/actions/runs/44454526400) | success |
| Production live verification | [44454526306](https://github.com/eltx1/hm01/actions/runs/44454526306) | success |
| Post-live video regression | [44454630078](https://github.com/eltx1/hm01/actions/runs/44454630078) | success |
| Production readiness audit | [44454630026](https://github.com/eltx1/hm01/actions/runs/44454630026) | workflow success; **NOT_READY** remains the last recorded business verdict |

The [production readiness issue #111](https://github.com/eltx1/hm01/issues/111) retains the blocking P1 `real_revenue_path`: enabled GAM connections have no verified non-dry-run path, approved Demand accounts have no recorded successful tests, and Prebid remains disabled. A green audit workflow is not evidence of live paid impressions or commercial readiness. The independent [Cloudflare Analytics Engine entitlement issue #334](https://github.com/eltx1/hm01/issues/334) remains open with API 403/code 10089; do not claim the Worker or real visitor-speed pilot is live.

**Acceptance boundary:** The 16-task ledger below remains open to its external acceptance evidence. No WAF/Click Guard change, GAM/Demand mode or publisher mutation, opt-in/canary enrollment, Android physical-device claim, or synthetic revenue evidence is authorized by this checkpoint. This documentation-only follow-up must pass the repository's required checks before merging; do not force a redeploy of an already verified release.

---

# Verified production follow-up — 2026-11-19 01:39 UTC

**Latest verified production release:** `842cb707e4bc205db04f3504ca57a70785787c93` (merged PR #335, documentation-only change). This entry supersedes the prior release SHA below; the 16-task acceptance ledger and its external evidence boundaries remain open.

| Gate | Exact run | Result |
|---|---|---|
| Tests: PHP 8.2/8.3/8.4, MySQL, frontend, Chromium/WebKit, atomic deployment | [44418009107](https://github.com/eltx1/hm01/actions/runs/44418009107) | success |
| Production release validation | [44418009054](https://github.com/eltx1/hm01/actions/runs/44418009054) | success |
| Production deploy | [44423883147](https://github.com/eltx1/hm01/actions/runs/44423883147) | success |
| Production static edge sync | [44424144705](https://github.com/eltx1/hm01/actions/runs/44424144705) | success |
| Production live verification | [44424144608](https://github.com/eltx1/hm01/actions/runs/44424144608) | success |
| Post-live video regression | [44424270031](https://github.com/eltx1/hm01/actions/runs/44424270031) | success |
| Production readiness audit | [44424269894](https://github.com/eltx1/hm01/actions/runs/44424269894) | workflow success; **NOT_READY** business verdict |

The latest audit, posted in [issue #111](https://github.com/eltx1/hm01/issues/111), confirms **one blocking P1**: `real_revenue_path`. Two GAM connections are enabled/healthy but none are non-dry-run; five approved Demand accounts have no recorded successful test; Prebid remains disabled. Successful CI and deployment do **not** prove paid impressions or a real monetization path. The Analytics Engine Worker entitlement blocker (Cloudflare 403 / code 10089) remains tracked in [issue #334](https://github.com/eltx1/hm01/issues/334). Task 11 cannot be accepted as live without external entitlement and an authorized, consent-compatible pilot.

**Acceptance boundary:** Keep all 16 tasks open to their documented outstanding real-world checks. No production publisher opt-in, GAM/Demand mode changes, WAF/Click Guard changes, live revenue assertions, or physical Android assertions were performed for this documentation checkpoint. This follow-up is documentation only; do not trigger a forced redeploy of an already verified application release.

---

# Verified delivery checkpoint — 2026-11-18 21:26 UTC

This checkpoint supersedes earlier deployment-status statements below.
**Code merged**, **CI green**, **production release verified**, and **external acceptance**
are separate requirements. The release is verified; the platform is **not**
fully production-ready for a first real-revenue pilot.

## Exact reviewed release

- `main`: `5f442c08e5b428d57491d70b018e8f17fafa43e7`, after
  [PR #332](https://github.com/eltx1/hm01/pull/332) (live managed-video
  revocation/rewarded prompt) and
  [PR #333](https://github.com/eltx1/hm01/pull/333) (WAF-aware installation
  checker guidance).
- Tests (PHP 8.2/8.3/8.4, MySQL, frontend, Chromium/WebKit, deployment):
  [44391112746](https://github.com/eltx1/hm01/actions/runs/44391112746),
  **success**.
- Production release validation:
  [44391112869](https://github.com/eltx1/hm01/actions/runs/44391112869),
  **success**.
- Deploy production:
  [44398130995](https://github.com/eltx1/hm01/actions/runs/44398130995),
  **success**; immutable `horus-production-deploy-proof` artifact retained.
- Static edge sync:
  [44398451785](https://github.com/eltx1/hm01/actions/runs/44398451785),
  **success**.
- Verify production live:
  [44398451937](https://github.com/eltx1/hm01/actions/runs/44398451937),
  **success**; `horus-production-live-proof` artifact retained, exact
  `5f442c08...` release.
- Post-live Video player regression:
  [44398893063](https://github.com/eltx1/hm01/actions/runs/44398893063),
  **success** (browser succeeded; PR-only runtime job skipped by design).
- Production readiness audit:
  [44398893010](https://github.com/eltx1/hm01/actions/runs/44398893010),
  workflow **success**, but the published
  [audit in issue #111](https://github.com/eltx1/hm01/issues/111#issuecomment-6991771613)
  explicitly says **NOT_READY** with one P1 blocker: `real_revenue_path`.
  A successful audit workflow is not a passing readiness verdict.
- The audit records two enabled GAM connections but zero non-dry-run
  connections, five enabled approved Demand accounts but zero recorded tests,
  and no enabled Prebid settings. Do not change provider credentials,
  publisher data, serving modes, or rollout to manufacture a passing result.
- Task 11's separate Worker/Analytics Engine pilot remains externally blocked
  by Cloudflare 403/code 10089; see
  [issue #334](https://github.com/eltx1/hm01/issues/334).
  No Cloudflare WAF/Click Guard permission changes, automatic canary
  enrollment, production publisher-data mutations or real-device/paid
  impression claims are made by this checkpoint.

## 16-task acceptance ledger at this checkpoint

| Task | Source implementation / release evidence | Remaining acceptance boundary |
|---|---|---|
| 01 Site management | Site 360 and operations improvements included in verified main release | Authoritative protection totals and actual device/installation evidence |
| 02 Save/publication | Audited references, delivery status and queue improvements deployed | Historic connection-closed cause not established from incident-window logs |
| 03 Ad diagnostics | Bounded GAM, standalone Prebid, Direct JS and house diagnostics deployed | Real provider/render/impression/revenue confirmation; local frames do not establish it |
| 04 Protection visibility | Local-only protection snapshot comparisons merged and deployed via #326 | Verified site-level production outcomes with denominators and scoped coverage |
| 05 reCAPTCHA status | Saved/confirmed key/status representation deployed | Real external Google verification and execution evidence |
| 06 Reports | Freshness, reconciliation, missing-versus-zero and finality cues deployed | Actual data-source coverage and source reconciliation across reports |
| 07 Earnings/payments | Tested ledger, payout, idempotency and finance safeguards retained | Audit reports incomplete source bindings/coverage and unfinished periods; no synthetic settlement |
| 08 Permissions | Role/tenant isolation and denied-publisher regressions deployed | Only add per-site assignment if an unmet role boundary is proven |
| 09 Health center | Stored health, attention/retry queues and current-domain findings deployed | These are stored observations, not real-time visitor or creative evidence |
| 10 Check my site | SSRF-safe HTML checker and #333 WAF/missing-code guidance deployed | WAF-blocked inspection stays unknown; real browser installation/execution is unproven |
| 11 Visitor speed | Optional client observer, collector/report code deployed in app, default OFF | Analytics Engine account availability, Worker deployment, consented controlled live pilot and real-device checks |
| 12 Recovery | Current-provider-safe preview/recovery concurrency and immutable replay deployed | Operational dry-run/recovery exercise with authorized live evidence |
| 13 Gradual releases | Immutable Loader archives and per-site manual pilot selection in verified main via #331 | No sites opted into canary; real controlled pilot/rollback acceptance unproven |
| 14 Support | Tenant-safe, staff-only minimal diagnostic snapshots deployed | No full raw traces or protected data should be attached |
| 15 Onboarding | Audited, preference-aware reminders and next actions deployed | Sender/delivery effectiveness remains real-world external evidence |
| 16 Referrals | Scoped setup/active site counts and staff/partner/referral tests deployed | Real financial/partner reconciliation is separate from counts |

**Do not close** the 16-task initiative until all required external
acceptance boundaries, particularly monetization readiness, are substantiated.
Historical checkpoints follow for traceability.

---

# Current delivery checkpoint — 2026-11-16 20:56 UTC

This table supersedes the historical checkpoints below. “Implemented” and
“deployed” are separate; synthetic/emulated browser checks do not establish
physical Android advertising results.

Latest verified production application: `e2371e9da6ad583af869c391fe421ad99aa79f57`.
Tests 43946587423 and production validation 43946587512 passed. Deployment
43953110092, static synchronization 43953470486 and live verification
43953470700 succeeded. The verifier confirmed exact Pages assets and all 69
ads.txt artifacts; canonical WAF refusals in that runner remain distinct from
browser delivery evidence. No WAF bypass was introduced.

| Task | Delivered evidence and current state | Remaining boundary |
|---|---|---|
| 01 Site management | Site 360 publication, health, next actions and source review; PR306–309/315/316/320 deployed | Production protection aggregates and actual installation/device evidence cannot be inferred from configuration |
| 02 Save/publication | Audited save references and requested/queued/confirmed states; PR306/307/312 deployed | Original connection-closed incident cause remains unproven; logs did not cover its time window |
| 03 Ad diagnostics | Bounded local GAM, standalone Prebid, Direct JS and house evidence; PR319 deployed | No claim of verified impressions, viewability, revenue or physical Android rendering from frame signals |
| 04 Protection visibility | Existing protection preserved; this branch adds bounded local snapshot comparison by site/device/browser/day | Authoritative per-site production outcome aggregation is not implemented; central hostname/action cannot attribute publishers by itself |
| 05 reCAPTCHA status | Saved versus confirmed activation/key parity; PR307 deployed | Google score and actual runtime execution remain separate evidence, no token verification added |
| 06 Reports | Missing reconciliation evidence distinguished from zero, finality and partial coverage labels; PR317/324 deployed | Existing source/import limitations remain explicit; no financial calculation changes |
| 07 Earnings/payments | Existing ledger/payout system reviewed with finance, retry, reversal and source-integrity tests | Existing tested behavior retained; no new payment processor or commission mathematics claimed |
| 08 Permissions | Staff, publisher, partner and referral permission regressions; PR322 deployed | Extra site-assignment system is conditional on a demonstrated unmet authorization requirement, not silently added |
| 09 Health center | Stored health, publication failure/retry, latest primary-domain ads.txt and production probe attention filters; PR308/316/320 deployed | These recorded attempts are not current visitor protection/rendering totals |
| 10 Check my site | Bounded safe on-demand HTML inspection with DNS pinning, redirect/body/deadline limits; PR309 deployed | Publisher browser currently returns a bare blocked response; no protection bypass or physical-device claim |
| 11 Visitor speed | Opt-in post-PASS client observer, independent collector/report code, default OFF; PR311 deployed in app | Collector deployment blocked by Cloudflare 403/code10089 Analytics Engine account availability; live pilot not completed |
| 12 Recovery | History, allowlisted comparison and current Direct Demand recipe review; PR307/315/318 deployed | PR323 adds current-provider-safe preview, recovery idempotency and MySQL concurrency; review/release pending at this checkpoint |
| 13 Gradual releases | Protected release tooling remains; PR325 implements explicit per-site immutable Loader selection, SRI/build identity and recovery | PR325 CI/release pending; no publisher enrolled |
| 14 Support | Site-linked staff-only immutable minimal diagnostic snapshot; PR307 deployed/tested | No raw traces, secrets, ad identifiers or visitor data attached |
| 15 Onboarding | Existing responsible-party next actions and preference-aware, audited/idempotent stale-setup reminders; PR307/321 deployed | Existing notification preferences and delivery channels remain authoritative |
| 16 Referrals | Scoped active/setup site counts and staff/partner/referral access tests; PR308/322 deployed | Existing finalized, versioned commission and payout rules retained |

## This branch — local protection comparison

Changed files: `scripts/protection-evidence-summary.mjs`,
`resources/js/protection-diagnostics.js`, `resources/js/app.js`,
`resources/views/admin/operations/index.blade.php`,
`tests/Browser/protection-evidence.test.js`, `docs/PROTECTION_EVIDENCE.md`,
`docs/PLATFORM_EVOLUTION_PROGRESS.md`.

Targeted Node tests: 11 passed, 0 failed. Vite production build: passed (71
modules). Diff check passed. Generated Vite artifacts are rebuilt by the release
pipeline and are not committed here. Full Browser-unit suite: 1116 passed, 36 intentional skips, 0 failed
(1152 total). CI results are recorded in the PR. This branch has no publisher Loader or Worker changes and
has not been deployed at this checkpoint.

---

# Platform improvement progress

Each row separates existing functionality from new code and remaining work. No
row is considered deployed without a recorded production release.

| Task | Evidence / implemented work | Remaining acceptance work |
|---|---|---|
| 01 Site management | Existing Site 360; new publication and stored-health summaries (PR306) | Unified action queue and responsive evidence views |
| 02 Save/publication | PR306 publication evidence; follow-up save operation references reuse audited request IDs | Consistent references across remaining settings endpoints; production incident evidence |
| 03 Ad diagnostics | Existing bounded local Loader trace; follow-up local Operations analyzer separates config/CF/request/response/render/no-fill | Full independent-engine coverage and UI/browser verification |
| 04 Protection visibility | Existing verified admission and Click Guard retained | Aggregate outcomes, coverage denominators, device/browser trends |
| 05 Observation status | Follow-up saved versus confirmed configuration/key-match state, no secret/score exposure | Integration and browser verification; real Google dashboard evidence is external |
| 06 Reports | Existing source-aware health, timezone/currency and finality/reconciliation UI | Full freshness/coverage review across every report surface |
| 07 Earnings/payments | Existing statement balances, provisional earnings, finality and idempotent payout workflow | Reconciliation and reversal coverage review before financial changes |
| 08 Permissions | Existing Horus/admin RBAC and organization isolation; new feature tests deny publishers | Site-assignment model only where existing roles cannot meet scope |
| 09 Site health | PR306 paginated stored-check evidence, oldest-observation freshness, no monitor runs on GET | PR308 merged after complete CI; stored finding/stale/missing filters and one-query-per-page regression pass. Production deployed as main 59439b3; canonical Loader cache verification remains open. Cross-source issue queue remains. |
| 10 Check my site | Existing synthetic probe storage and schedule | Bounded on-demand HTML inspection implemented on this branch: public DNS revalidation and explicit cURL address/connection pinning per authorized redirect, 10-second total deadline, 512-KiB response limit, no scripts executed or HTML/URL stored. PR309 merged after complete CI; DNS deadline, public IP classification, redirect/body limits, IDOR and inert-markup regression pass. Production deployed as main 59439b3; canonical Loader cache verification remains open. Real browser execution remains separate evidence. |
| 11 Visitor speed | Existing local timings; analyzer supports one page only | Implemented on this branch: optional sampled post-PASS observer, separate bounded Edge collector, aggregate current-version p50/p75/p95 admin report and audited per-site opt-in. Default OFF. Local tests pass; required CI, Worker/app/static deployment and controlled live pilot pending. GPT display render evidence only; independent-engine coverage remains. |
| 12 Recovery | Existing versions and rollback; follow-up preserves current CF/Click Guard/domain/pause/control settings | Safe diff/dry-run UI and current-provider compatibility validation |
| 13 Gradual releases | Existing protected release/deployment pipeline | Explicit pilot cohort flags, pinned versions, comparisons and recovery tests |
| 14 Support | Existing tenant-safe website linking; follow-up immutable minimal creation-time snapshot for staff | Integration/permission tests and production evidence |
| 15 Onboarding | Existing simplified dashboard → sites → ads.txt → review flow; legacy writes retired | Next-action guidance added for every current lifecycle state; integration CI pending, no retired wizard restored |
| 16 Referrals | Existing PublisherAffiliateService, attribution, finalized-period commission ledger and views | Referral page now has aggregate active/setup website counts, scoped to authorized referral parents with child organization parity and soft deletes retained; PR308 merged after complete CI. Production pending; further partner-role review remains. |

## PR306 baseline validation

An initial feature assertion failed on PHP/SQLite and MySQL because it compared
an inserted in-memory record with a database-normalized record. The only mismatch
was key order / JSON spacing. It was corrected to compare database snapshots both
before and after the GET, retaining strict immutability verification. Full CI passed on d57e5e710c81d53f587fb59813803762e7483439. Review then found that retry/progress delivery-item state must override a historical DELIVERY_FAILED version status; this is fixed with regression cases and CI is rerunning.

## Follow-up validation

- Local PHPUnit 8.4: observation publication and rollback policy, 4 tests / 18 assertions pass.
- Node: analyzer + existing trace + observation suites, 37 tests pass.
- Vite production build passes. Generated build artifacts are not part of the change;
  production release tooling rebuilds them.
- PHP syntax and diff checks pass for edited files.
- Cloud Browser could not reach the isolated local preview (connection refused).
  No successful visual/browser check is claimed from that attempt.
- Follow-up PHP 8.2/8.3/8.4 and Chromium/WebKit passed on its first commit. MySQL found an order-sensitive JSON-key assertion; it now compares the sorted exact key allowlist. Review also found config/controls readiness ambiguity; timing now pairs resource and attempt, with regression tests. Full CI is rerunning.
- Follow-up modifies no Loader source or siteverify worker and adds no browser-to-server
  trace transmission. It does change rollback payload protection and support metadata,
  so integration tests must pass before release.

## Production and current branch evidence (2026-11-14)

- PR306 and PR307 deployed; main EA044 live verification 43624873312 confirms
  application origin HTTP 200 and exact Pages assets. Canonical public Loader
  and sellers URLs returned Cloudflare WAF 403 to that server-side verifier;
  this is not proof of browser ad rendering and no WAF exception was added.
- PR308 / PR309 merged. Main 59439b3 tests and production validation passed, deployment 43647399769
  succeeded. Live verification 43647583804 failed at the canonical Loader cache
  contract: direct read returns correct Loader SHA256 7fcc7a38… but max-age=14400
  instead of required immediate revalidation. No protection rule was changed.
- Read-only save incident probe: PR310. No production settings POST or publish
  experiment; main-only production environment guard remains in place.
- Current performance branch changes configuration builder, optional Loader
  bootstrap, separate observer asset, snapshot delivery, admin report/settings,
  aggregate SQL reader, separate Worker, deployment dry-run/ownership logic
  and regression tests. See workers/diagnostics/README.md for exact fields,
  coverage limits, rollout and recovery. There is no automatic site opt-in.
- Initial PHP regression caught recursive merge retaining stale performance
  fields while disabled. Reserved performance configuration now replaces that
  namespace with an allowlisted policy; the regression verifies private fields
  cannot escape and disabled is exactly `{enabled:false}`.
- Local combined PHP regression: 22 tests / 193 assertions passed before the
  additional immutable-history regression. All Node Browser tests: 1106 pass,
  36 intentionally skipped, 0 failed. New deploy dry-run/idempotence tests: 5 pass.
- New Chromium/Pixel 5/WebKit/iPhone CI cases exercise observer failure and
  stalled loading after ad startup; they have not yet been executed or passed.

## Resume checkpoint (2026-11-15)

The Worker/browser collector, API reader and per-site policy are implemented and
tested locally, but not merged, deployed or enabled on a publisher. Separate
immutable observer archives are committed and retained in snapshots so an asset
refresh cannot strand an older stored site configuration. The standard CI matrix
will verify PHP, MySQL and Chromium/Pixel/WebKit/iPhone before any merge.

PR310 review correctly identified JSON production log formatting. The parser now
supports JSON/text, converts explicit offsets to UTC, redacts raw content, and
reports recognized/unrecognized coverage; 6 deployment/parser tests pass locally.
The original browser ERR_CONNECTION_CLOSED cause is still unproven.

## Follow-up checkpoint — 2026-11-16 (Cairo)

This checkpoint supersedes earlier pending/deployment statements above. Completion
still requires implementation, tests, deployment and appropriate live evidence.

- Last verified application release: main `7a3d9bc94f9700f412cbd998619df36dd7edbd99`,
  deploy 43725174147 and live verification 43725324653 succeeded. PR306–310/313
  are included. Canonical permanent Loader cache now respects origin revalidation;
  direct HTTP 200 and exact unchanged Loader bytes were verified.
- PR311 performance observations and PR312 consistent save references are merged,
  but application deployment has not yet been confirmed. Main `1b686f4` production
  validation 43772982616 remained in progress at this checkpoint.
- Optional separate diagnostics Worker deployment failed with Cloudflare 403,
  code 10089, Analytics Engine availability. No site was automatically opted in.
  Account availability must be resolved before a controlled live pilot. No WAF or
  admission change was used to work around this dependency.
- PR315 configuration history remains open. Effective Direct JS state now uses
  `engines.directJs.enabled`, not the legacy demand flag. Local PHPUnit: 3 tests,
  15 assertions passed; updated required CI pending. No deployment claimed.
- PR316 attention queue remains open. It now includes current production failures
  and scheduled retries, excludes historical failures and retries already uploading,
  and displays queued versus confirmed versions. Local attention/health tests:
  3 tests, 44 assertions passed; updated CI pending. No deployment claimed.
- This reconciliation presentation change shows missing source totals and absent
  comparisons as unavailable, preserves genuine zero, and explains partial versus
  missing comparison evidence. Recorded workflow status is not independently
  verified equality. Financial calculations, import status, ledger, readiness and
  payout rules are unchanged. Local finance/source-integrity suite: 37 tests,
  343 assertions passed. Required CI and deployment pending.

Remaining acceptance work: full independent ad-engine diagnostics; aggregate
protection outcomes with valid denominators; report-surface coverage review;
finance/reversal and partner-role review; site assignment where existing RBAC
cannot express scope; remaining installation/ads.txt/protection/reporting queue
sources; current-provider-safe rollback preview and concurrency; actual immutable
canary version selection and recovery; preference-aware onboarding reminders;
controlled live observation and real publisher/device rendering verification.
The original browser connection-closed incident remains unexplained because the
available production logs did not cover the incident window. Browser emulation
and successful static delivery are not evidence of live physical Android ads.


## Independent engine diagnostic coverage — 2026-11-16

- PR315–317 passed required PHP/MySQL/Chromium/WebKit/release checks and merged;
  main 6a9d7df deployed (43906615698) and live verification 43907014539 passed.
- PR318 current Direct Demand recipe review passed full CI and merged as 0c694a2;
  application deployment remains unconfirmed at this checkpoint.
- Local bounded startup trace now records standalone Prebid start/no-valid-bid/
  timeout/error/frame handoff, Direct JS start/candidate failure/render signal/
  exhausted candidates, and house fallback separately. No extra network, timers,
  provider details or request dependencies are introduced by these trace calls.
- The local analyzer keeps engine evidence separate. Existing GPT first-ad timing
  and optional aggregate collector semantics remain GPT display only. A provider
  frame handoff/render signal is not a verified impression or viewability event.
  The trace deduplicates startup phases per numeric slot and is not refresh totals.
- New runtime regressions prove thrown diagnostic callbacks cannot prevent either
  independent engine rendering. Targeted Node tests: 70 passed, 0 failed.
  Full Node browser suite: 1110 passed, 36 intentional skips, 0 failures.
  Required release CI remains pending before merge.
