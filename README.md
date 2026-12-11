# Horus Media White Label Ad Network Platform

Control plane for Horus Media's publisher operations, advertising configuration,
direct advertiser campaigns, modular native demand, aggregated reporting,
revenue shares, and billing.

Repository: eltx1/hm01

Production domains:

- Marketing: https://horusmedia.net
- Dashboard: https://app.horusmedia.net
- Advertising CDN: https://cdn.horusmedia.net

## Multi-engine serving model

Horus Media uses one permanent publisher Loader and independent serving engines:
**GAM** (GPT, including the Direct GPT adapter) and **Direct JS** (approved
provider JavaScript and native networks). **Prebid** remains part of the
architecture contract and control plane, but since 2026-12-02 every published
Loader build runs no Prebid auction (see "Current serving state" below).
Serving mode describes how a website is broadly operated; engine state describes
which delivery capabilities are active for its placements.

New websites start in `HORUS_DIRECT`. `HORUS_GAM` remains the first-class
Horus-managed GAM mode and the existing GAM path remains backward compatible. `MCM_PARTNER_GAM` and
`PUBLISHER_GAM` remain optional GAM modes. `HORUS_DIRECT` is the first-class
Horus-managed mode for a site that does not require any GAM connection.
`DIRECT_NATIVE_ONLY` remains a legacy/specialized direct-native mode and
`PAUSED` retains its existing meaning.

```text
Client Traffic Gate (Turnstile, server-verified)  -- PASS required first
    |
Permanent Horus Loader
    +-- GAM Engine       -> GPT -> selected GAM connection (or Direct GPT adapter)
    +-- Direct JS Engine -> approved provider JavaScript
    +-- Prebid Engine    -> architecture contract only; not run by the current Loader
```

A single physical placement still has one clear renderer at a time. The
architecture contract is defined in
[Multi-engine serving](docs/MULTI_ENGINE_SERVING.md).

### Current serving state

- **Admission first.** No ad request, GPT execution or adapter execution happens
  before the Client Traffic Gate returns a server-verified PASS. Verification runs
  in an isolated `verify.horusmedia.net` frame and is checked by the siteverify
  Worker. See [Client Traffic Gate](docs/CLIENT_TRAFFIC_GATE.md).
- **Fast startup after PASS.** The gate frame is parked early, its configuration
  is read in parallel with the Loader's own configuration, the token check needs
  no CORS preflight, and GPT is prepared while the token is being checked. See
  [Ad startup speed](docs/AD_STARTUP_SPEED_20261205.md).
- **No Prebid in the published Loader** (#354). GAM placements take the immediate
  request path; legacy standalone Prebid slots are ignored. The Prebid bundle is
  still published only for older immutable Loader archives, and the global CDN
  control disables Prebid for them.

The Loader, manifests, and versioned runtime configuration remain static CDN
assets. Advertising requests and other publisher runtime requests never transit
the Laravel application. Hostinger remains the control plane only.

Direct advertisers use the Horus Media dashboard. Existing GAM-backed campaign
deployment remains unchanged for GAM-enabled websites and continues to use the
selected website GAM connection, with Horus GAM as the default GAM mode.

## Current release status

The platform is in production. Every merge to `main` runs Production release
validation, then Deploy production, Verify production live and the static edge
sync automatically; rollback is an owner-approved workflow dispatch. See
[Automatic production release chain](docs/DEPLOYMENT.md#automatic-production-release-chain).
The go-live documents below remain the reference checklists for new
environments and audits.

The current Publisher and commercial product flow is defined in
[Current Product Truth](docs/CURRENT_PRODUCT_TRUTH.md). Historical task-era
documents may describe retired onboarding or contract-file workflows; when they
disagree with the current code and executable tests, the current product-truth
document wins.

Use these documents as the release gates:

- [Current Product Truth](docs/CURRENT_PRODUCT_TRUTH.md)
- [Go-live checklist](docs/GO_LIVE_CHECKLIST.md)
- [Controlled pilot runbook](docs/PILOT_RUNBOOK.md)
- [Security and recovery operations](docs/SECURITY_OPERATIONS.md)
- [Portable deployment guide](docs/DEPLOYMENT.md)
- [Hostinger deployment profile](docs/HOSTINGER_DEPLOYMENT.md)
- [Cron jobs](CRON_JOBS.md)
- [Cloudflare and CDN setup](CLOUDFLARE_SETUP.md)

## Implemented scope

This release establishes the Laravel 12 control plane and browser delivery
system:

- PHP 8.2+ and MySQL production configuration
- database sessions, cache, queue, and cron-compatible queue draining
- health check at /up
- centralized exception responses and structured JSON logs
- audit-log model, migration, recorder, and retention command
- responsive admin shell
- PHPUnit with an in-memory SQLite test environment
- Vite assets compiled before deployment
- organization-scoped authentication and account isolation
- system roles, permissions, secure invitations, and audited administration
- optional TOTP and email-verification implementation retained for non-production/future use while current production policy keeps them non-mandatory
- organization, publisher, advertiser, contact, and white-label branding management
- interactive first-super-administrator bootstrap command
- publisher, advertiser, partner, and Horus Media dashboard shells
- account-first public Publisher application followed by human approval and separate per-Website onboarding
- data-only Commercial Terms with status transitions and synchronized default Publisher revenue share
- versioned Revenue Rules with Publisher, Website, Demand Source, Publisher + Demand Source, Campaign, and Global scopes
- Revenue Rule ambiguity protection for overlapping same-rank scope/target/date/currency decisions
- organization-scoped websites, authorized domains, and verification controls
- one complete per-Website ads.txt installation block with OWNERDOMAIN, Horus MANAGERDOMAIN/contact, HMP/HMS, and applicable reviewed demand records
- audited website review, status, serving-mode, revenue-share, and emergency controls
- Google Ad Manager multi-network connection and synchronization layer
- local inventory, transactional static-delivery outbox, Cloudflare Pages pipeline,
  GPT, and permanent Horus Loader
- browser-side Prebid.js and centralized, idempotent Prebid GAM automation
- direct advertiser campaigns, validated creatives, billing profiles, invoices,
  multi-network GAM deployment, lifecycle synchronization, reports, and drift detection
- modular MGID, Taboola, Speakol, Outbrain, and custom demand connectors with
  encrypted credential references, per-site and per-placement controls, GAM or
  direct-JS delivery, ads.txt, aggregated API/CSV reporting, and safe Loader fallback
- unified reporting, reconciliation, revenue-share calculations, statements,
  adjustments, partial payments, advertiser reports, and invoice balances
- Publisher earnings/payment self-service and Admin Finance Operations with
  readiness-gated close, maker-checker payouts, immutable settlements, masked
  verification queues, versioned rules, adjustments, and reconciliation
- first-party organization-scoped Support with threaded public messages,
  confidential Horus notes, private attachments, controlled lifecycle, and SLA
- durable role-targeted Notification Center, idempotent SLA/email automation,
  state-transition alerts, and source-driven Admin/Publisher Action Center

Added since August 2026 (summary in
[Current Product Truth, section 14](docs/CURRENT_PRODUCT_TRUTH.md#14-current-capabilities-augustdecember-2026)):

- Client Traffic Gate with server verification, a 25-second budget, Admin-only
  per-site overrides, and optional default-off reCAPTCHA v3 observation
- faster ad startup after PASS, without Horus CMP waits, and www/apex authorized
  together
- immutable Loader pilots and a Direct GPT adapter; Prebid excluded from the
  published Loader
- redesigned console (dark/light, command palette, mobile navigation) and an
  optional Arabic interface for client workspaces
- site 360, health triage, attention queue, configuration history, installation
  check, setup reminders, local startup and protection diagnostics
- breakdown by ad format, period comparison, daily trends, drop alerts, revenue
  opportunities, eCPM ranking, country/device breakdowns, earnings emails
- monthly payout summary, report finality labels, exact-site GAM reporting with
  optional Video GAM and Unfilled
- THOTH publisher quality advisor, publisher affiliate program, mobile app
  monetization with app-ads.txt
- typed global settings with audited overrides; GAM SOAP on the newest installed
  API version

## Local setup

~~~bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan db:seed
php artisan horus:create-super-admin
npm ci
npm run build
php artisan test
~~~

Use PHP 8.2 or newer and enable PDO SQLite for the test suite. For local MySQL,
set the DB_* variables in .env.

## Production deployment

Build frontend assets before uploading. The application runs on any compatible
PHP 8.2+ web server with MySQL/MariaDB, writable Laravel storage, and cron.
Point the web document root to public/, create a private .env, migrate with
--force, and configure one scheduler cron. GitHub Actions produces a
provider-neutral release archive containing optimized Composer dependencies and
compiled frontend assets.

Use the normal scheduler or cron to run campaigns:monitor --reconcile for
direct campaign lifecycle, aggregated GAM report requests, and drift checks.

## Documentation

When a document disagrees with the code and its executable tests, the code wins.
Documents dated in their title or named `*_TASK_REPORT` are historical records of
one change; the sections below list the current references.

**Product and architecture**
- [Current Product Truth](docs/CURRENT_PRODUCT_TRUTH.md)
- [Product](docs/PRODUCT.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Database](docs/DATABASE.md)
- [Typed global settings and governance](docs/SETTINGS_GOVERNANCE.md)
- [Roadmap](docs/ROADMAP.md)
- [Platform evolution plan](docs/PLATFORM_EVOLUTION_PLAN.md) and
  [progress](docs/PLATFORM_EVOLUTION_PROGRESS.md)

**Ad delivery and the Loader**
- [Inventory and Horus Loader](docs/INVENTORY_AND_LOADER.md)
- [Multi-engine serving](docs/MULTI_ENGINE_SERVING.md) and
  [control center](docs/MULTI_ENGINE_CONTROL_CENTER.md)
- [Immutable Loader pilots](docs/IMMUTABLE_LOADER_PILOTS.md)
- [Static delivery operations](docs/STATIC_DELIVERY_OPERATIONS.md)
- [Website ad controls and rewarded prompt](docs/QUICK_AD_CONTROLS_AND_REWARDED_PROMPT.md)
- [Responsive Display placements](docs/RESPONSIVE_DISPLAY_BUNDLE.md)
- [Video delivery](docs/VIDEO_DELIVERY.md)
- [Direct Demand engine](docs/DIRECT_DEMAND_ENGINE.md) and
  [operations](docs/DIRECT_DEMAND_OPERATIONS.md)
- [Native networks](docs/NATIVE_NETWORKS.md) and
  [security checklist](docs/NATIVE_DEMAND_SECURITY_CHECKLIST.md)
- [Prebid architecture](docs/PREBID_ARCHITECTURE.md),
  [operations](docs/PREBID_OPERATIONS.md) and
  [standalone runtime](docs/PREBID_STANDALONE_RUNTIME.md) (not run by the current Loader)
- [Mobile app monetization](docs/MOBILE_APP_MONETIZATION.md)
- [Direct campaigns](docs/DIRECT_CAMPAIGNS.md)

**Traffic protection and startup**
- [Client Traffic Gate](docs/CLIENT_TRAFFIC_GATE.md)
- [Loader Traffic Gate runtime](docs/LOADER_CLIENT_TRAFFIC_GATE.md)
- [Server-verified advertising gate](docs/TURNSTILE_SERVER_VERIFICATION.md)
- [Static Turnstile gate](docs/STATIC_TURNSTILE_GATE.md)
- [Verified ad startup](docs/VERIFIED_AD_STARTUP.md)
- [Traffic Gate production hardening](docs/TRAFFIC_GATE_PRODUCTION_HARDENING.md)
- [Ad startup speed (latest)](docs/AD_STARTUP_SPEED_20261205.md)
- [Optional reCAPTCHA v3 observation](docs/RECAPTCHA_OBSERVATION.md)
- [Traffic Quality Control Center](docs/TRAFFIC_QUALITY_CONTROL_CENTER.md)
- [Protection evidence](docs/PROTECTION_EVIDENCE.md)
- [Startup diagnostics](docs/STARTUP_TRACE_DIAGNOSTICS.md) and
  [GPT failure diagnostics](docs/GPT_FAILURE_DIAGNOSTICS.md)

**Google Ad Manager**
- [GAM architecture](docs/GAM_ARCHITECTURE.md)
- [GAM setup](docs/GAM_SETUP.md)
- [Connect GAM reporting accounts](docs/GAM_REPORTING_ACCOUNT_ONBOARDING.md)
- [Website reporting through a GAM ad unit](docs/GAM_AD_UNIT_REPORTING.md)
- [Website approval with Google Ad Manager setup](docs/SITE_GAM_APPROVAL.md)
- [GAM report currency recovery](docs/GAM_REPORT_CURRENCY_RECOVERY.md)

**Compliance and supply chain**
- [Ads.txt compliance](docs/ADS_TXT_COMPLIANCE.md)
- [Supply-chain identity](docs/SUPPLY_CHAIN_IDENTITY.md),
  [standards contract](docs/SUPPLY_CHAIN_STANDARDS_CONTRACT.md),
  [static publication](docs/SUPPLY_CHAIN_STATIC_PUBLICATION.md) and
  [control center](docs/SUPPLY_CHAIN_COMPLIANCE.md)
- [Dual Horus seller identity](docs/DUAL_HORUS_SELLER_IDENTITY.md)
- [Privacy readiness](docs/PRIVACY_READINESS.md)
- [Monetization readiness](docs/MONETIZATION_READINESS.md)
- [Configuration recovery](docs/CONFIGURATION_RECOVERY.md)

**Reporting and finance**
- [Reporting](docs/REPORTING.md)
- [Reporting insights](docs/REPORTING_INSIGHTS.md)
- [Breakdown by ad format](docs/AD_FORMAT_BREAKDOWN.md)
- [Report finality](docs/REPORT_FINALITY_DISPLAY.md) and
  [performance metrics](docs/REPORT_PERFORMANCE_METRICS.md)
- [Video reporting](docs/VIDEO_REPORTING.md)
- [Publisher earnings and payments](docs/PUBLISHER_FINANCE.md)
- [Admin Finance Operations](docs/FINANCE_OPERATIONS.md)

**Publishers, support and workspace**
- [Publisher onboarding and websites](docs/PUBLISHER_ONBOARDING.md)
- [Public publisher applications](docs/PUBLIC_PUBLISHER_APPLICATIONS.md) and
  [experience](docs/PUBLISHER_APPLICATION_EXPERIENCE.md)
- [Publisher setup reminders](docs/PUBLISHER_SETUP_REMINDERS.md)
- [Installation evidence queue](docs/INSTALLATION_EVIDENCE_QUEUE.md)
- [THOTH publisher quality advisor](docs/THOTH_PUBLISHER_QUALITY_ADVISOR.md)
- [Support Ticket System](docs/SUPPORT_SYSTEM.md)
- [Notification Center and Action Center](docs/NOTIFICATION_CENTER.md)
- [Brand system and Arabic interface](docs/BRAND_SYSTEM.md)

**Operations, deployment and security**
- [Portable deployment and release chain](docs/DEPLOYMENT.md)
- [Hostinger deployment](docs/HOSTINGER_DEPLOYMENT.md)
- [Production deployment foundation](docs/PRODUCTION_DEPLOYMENT_FOUNDATION.md)
- [Cron jobs](CRON_JOBS.md)
- [Cloudflare and CDN setup](CLOUDFLARE_SETUP.md)
- [Security](docs/SECURITY.md) and [security operations](docs/SECURITY_OPERATIONS.md)
- [Platform access review](docs/PLATFORM_ACCESS_REVIEW.md)
- [Operations data retention](docs/OPERATIONS_DATA_RETENTION.md)
- [Dependency audit exception](docs/DEPENDENCY_AUDIT_EXCEPTION.md)
- [Go-live checklist](docs/GO_LIVE_CHECKLIST.md) and [pilot runbook](docs/PILOT_RUNBOOK.md)
- [Diagnostics Worker (not provisioned)](workers/diagnostics/README.md)
- [Contributor and agent rules](AGENTS.md)

**Historical records** (kept for audit; not current instructions)
- Launch audits: [control plane completion](docs/CONTROL_PLANE_COMPLETION_AUDIT.md),
  [launch readiness](docs/CONTROL_PLANE_LAUNCH_READINESS.md),
  [final launch readiness](docs/FINAL_LAUNCH_READINESS.md),
  [UX launch audit](docs/UX_LAUNCH_AUDIT.md),
  [Task 45 evidence](docs/TASK_45_PRODUCTION_EVIDENCE.md),
  [GAM-less pilot validation](docs/GAM_LESS_PILOT_VALIDATION.md)
- Dated reviews: [ads.txt and rewarded recovery](docs/ADS_TXT_REWARDED_RECOVERY_REPORT.md),
  [dashboard themes review](docs/DASHBOARD_THEME_REPORTING_REVIEW.md),
  [traffic gate resilience](docs/TRAFFIC_GATE_RESILIENCE_20261112.md),
  ad startup speed [2026-11-13](docs/AD_STARTUP_SPEED_20261113.md) and
  [2026-12-04](docs/AD_STARTUP_SPEED_20261204.md),
  [main reporting crash recovery](docs/MAIN_REPORTING_CRASH_RECOVERY.md),
  [publisher finance recheck](docs/PUBLISHER_FINANCE_RECHECK.md)
- Task reports: [GAM ad-unit reporting](docs/GAM_AD_UNIT_REPORTING_TASK_REPORT.md),
  [GAM ad-unit daily refresh](docs/GAM_AD_UNIT_DAILY_REFRESH_TASK_REPORT.md),
  [Google Connect handoff](docs/GAM_GOOGLE_CONNECT_HANDOFF_TASK_REPORT.md),
  [private app upload](docs/GAM_PRIVATE_APP_UPLOAD_TASK_REPORT.md),
  [reporting onboarding](docs/GAM_REPORTING_ONBOARDING_TASK_REPORT.md),
  [simple connect](docs/GAM_SIMPLE_CONNECT_TASK_REPORT.md),
  [site GAM today](docs/SITE_GAM_TODAY_REPORT_TASK_REPORT.md),
  [mobile app monetization](docs/MOBILE_APP_MONETIZATION_TASK_REPORT.md)

## GAM-less controlled pilot baseline (Task 20, historical)

> Since 2026-12-02 the published Loader runs no Prebid auction, so the GAM-less
> path today is Direct JS (and the Direct GPT adapter where configured). The
> paragraph below records the Task 20 baseline.

The multi-engine program is now hardened for a controlled GAM-less pilot. The
release-gated architecture is still one permanent Horus Loader with three
independent engines: `GAM`, `Prebid (GAM_BRIDGE or STANDALONE)`, and `Direct JS`.
`HORUS_DIRECT` may be production-healthy with standalone Prebid and/or Direct JS
without a GAM connection. See `docs/PILOT_RUNBOOK.md` for PILOT A-E and provider
activation gates. OneTag is an optional pinned Prebid adapter; ExoClick has a
reviewed asynchronous Direct JS recipe; Adsterra remains operator-tag-driven
through the generic reviewed importer rather than a guessed hard-coded recipe.
