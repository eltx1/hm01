# Database

## Production and test engines

Production uses MySQL through Laravel's PDO driver. Tests use in-memory SQLite
where behavior is portable. MySQL-specific behavior must receive an integration
test before the related feature ships.

## Foundation tables

Laravel's foundation migrations provide:

- `users` and password reset tokens
- `sessions`
- `cache` and cache locks
- `jobs`, job batches, and failed jobs

The Horus foundation adds `audit_logs` with ULID primary keys, optional
organization, actor and subject identifiers, event name, request metadata,
before/after values, metadata, and creation time.

## Tenant isolation

Business tables carry an `organization_id`. Publisher and advertiser models
apply an authenticated organization global scope; Horus Media administrators
are the explicit cross-organization exception. Other application queries must
be scoped by explicit scopes, policies, or repositories. Unique constraints
should generally include `organization_id`. Cross-organization administration
must be an explicit, authorized, audited path.

`audit_logs.organization_id` is nullable only for platform-wide and pre-
authentication events.

## Identity and account tables

Phase 1 adds `organizations`, organization-bound `users`, `roles`,
`permissions`, `role_permissions`, `user_roles`, `user_invitations`,
`login_events`, `publishers`, `publisher_contacts`, `advertisers`, and
`advertiser_contacts`. Users and account records use soft deletion where a
recoverable lifecycle is required. Invitations store only a SHA-256 hash of a
256-bit random, single-use token and expire after 48 hours.

Administrator two-factor fields are encrypted through Laravel casts. They
store the TOTP secret and hashed, single-use recovery codes. Horus Media
administrators must complete enrollment and a challenge before entering the
administrative control plane.

Organizations contain dashboard title, logo path, primary color, support email,
status, and Horus-only internal notes. Publisher and advertiser contacts are
separate organization-scoped records. The Horus Media organization type is
immutable and only one such organization may exist.

## Identifier and time conventions

- Prefer ULIDs for internal externally visible records.
- Use stable random public keys distinct from database IDs for loader URLs.
- Store timestamps in UTC and present them in user-selected time zones.
- Store money in integer minor units plus ISO 4217 currency.
- Store percentages as fixed-precision decimals, never floating point.
- Store source identifiers as strings to avoid upstream integer-width coupling.

## Publisher onboarding and website tables

Phase 2 adds `publisher_contracts`, `publisher_payment_profiles`, `sites`,
`site_domains`, `site_verifications`, `site_reviews`, `site_notes`,
`site_status_history`, `site_serving_settings`, and `serving_mode_changes`.
Every tenant table carries `organization_id`; route-model binding therefore
inherits the same publisher isolation as queries.

Payment account details and tax identifiers use encrypted Laravel casts.
Contract files are referenced by private-disk paths and never served directly
from the public directory. Monetary thresholds use fixed-precision decimals,
and revenue shares use `DECIMAL(5,2)`.

`sites.public_key` is a random stable loader identifier. Both the site and its
one-to-one serving settings keep a `HORUS_GAM` column default; websites created
through the lifecycle service are written as `HORUS_DIRECT`. Serving changes increment a
configuration version and append a row with administrator, reason, timestamp,
and optional rollback reference. Status history and verification attempts are
append-oriented rather than overwritten.

## Google Ad Manager tables

The GAM integration adds:

- `gam_connections`: driver, type, selected network, health, primary Horus flag,
  default dry-run policy, and non-secret configuration.
- `gam_credentials`: one encrypted `env:` or `file:` reference per connection,
  plus non-secret identity hints and scopes. Raw keys and tokens are prohibited.
- `gam_networks`: accessible network metadata synchronized from Google.
- `gam_connection_permissions`: validated capabilities such as API access and
  network read access.
- `gam_api_operations`: the idempotency ledger and sanitized request/response
  audit for every connector operation.
- `gam_remote_objects`: stable mappings from local Horus records to upstream GAM
  object IDs.
- `gam_sync_runs`: synchronization summaries and counters.
- `gam_sync_logs`: structured events belonging to synchronization runs.
- `gam_errors`: categorized, retryable, resolvable upstream failures.

`sites.gam_connection_id` is nullable. When absent, the resolver automatically
uses the enabled primary `HORUS_GAM` connection for a `HORUS_GAM` website. An
explicit assignment changes only that website.

The operation idempotency key is unique per connection. A successful operation
is returned as a duplicate on repeat execution. Failed or dry-run operation
records are safely reused, allowing an administrator to preview an operation
and later perform that exact write without creating a second ledger row.

Request and response payloads are sanitized recursively before storage.
Credential references are encrypted with the Laravel application key; resolved
credential files and OAuth access tokens are not stored in these tables.

## Inventory and browser delivery tables

The inventory and Horus Loader layer adds:

- `ad_units`: local website inventory, stable codes, enablement, GAM sync status,
  and last synchronized payload hash.
- `ad_unit_sizes`: fixed or fluid sizes accepted by a local ad unit.
- `placements`: browser slot codes, type, status, lazy loading, refresh,
  SafeFrame, collapse, and ordering behavior.
- `placement_sizes`: fixed/fluid sizes plus viewport and device-specific size
  mapping rules.
- `placement_targeting`: page-level and placement-level public targeting values.
- `site_layout_profiles`: audited snapshots created when a layout is duplicated.
- `site_configs`: one delivery profile per site with active loader/tag releases,
  pause state, debug and house-test flags, cache TTL, and environment pointers.
- `config_versions`: immutable preview, test, and production JSON snapshots with
  checksums, paths, publication actors, rollback sources, and timestamps.
- `tag_versions`: versioned GPT URL and public GPT defaults.
- `loader_releases`: versioned readable/minified loader asset paths and checksums.

The existing `gam_remote_objects` table maps local `ad_units` to remote GAM ad
unit IDs. Layout duplication intentionally creates no remote mappings for the
target website.

Static JSON is written to a deployable CDN directory, not served dynamically by
Laravel. Database versions remain the audit source while the current JSON alias
is the browser delivery source. No impression, bid, visitor, or slot-render
event is stored by this layer.

## Reporting and finance storage

Reporting migrations store aggregate dimensions and hourly/daily/monthly
metrics only. No raw ad request, bidstream, impression event, visitor, or
browser event log belongs in Laravel. Imports use source, report date,
dimension hash, checksum, source-row hash, and revision for idempotent upserts.

Financial periods freeze monthly snapshots and Publisher statements. Revenue
rules retain immutable effective versions; adjustments retain separate creator
and decision evidence; reconciliation retains source/stored differences.

`publisher_payments` is the requested payout and lifecycle record.
`publisher_payment_settlements` is append-only evidence of actual settlement.
Its immutable reference is globally unique so one external settlement cannot
be applied to two payouts, and its amount/currency
reconcile the denormalized paid and balance fields under row locks. Creation,
approval, scheduling, or external-processing state alone never reduces
Publisher liability.

## Support storage

The Support domain adds `support_tickets`, `support_ticket_messages`,
`support_ticket_attachments`, `support_ticket_events`, and
`support_sla_policies`. Tickets are organization-owned and use ULIDs plus a
unique non-sequential `HM-TKT-...` display number. Message visibility is typed
as public or internal. Customer controllers query public messages only.

Attachment rows reference randomized private-disk paths and both the parent
ticket and message; every download revalidates that complete relationship.
Ticket events are append-oriented operational evidence. SLA policies store
integer minute targets, while each ticket persists its due, pause, response,
resolution, and close timestamps for deterministic scheduler evaluation.

## Notification storage

`horus_notifications` is recipient-owned durable event storage. It uses bounded
non-secret presentation fields, controlled route names/parameters, related
entity aliases, read/email timestamps, and a unique SHA-256 deduplication key.
Indexes cover recipient unread lists, organization/category history, pending
email delivery, and related-entity lookup. It does not use an unrestricted
polymorphic class name or store source secrets and private message content.

`notification_preferences` has one unique user/category row with in-app and
email channel choices. `support_tickets` gains an indexed status/resolution due
path so scheduled SLA evaluation remains bounded.

## Tables added since August 2026

Grouped by area; each migration in `database/migrations/` is the exact schema.

**Platform settings and quality (THOTH)**
- `global_settings`: audited database overrides of platform settings; a key without
  a row falls back to its configuration default (`GlobalSettingsService`).
- `ai_provider_connections`, `thoth_settings`: optional THOTH provider connection and
  settings (credentials encrypted, never in configuration files).
- `publisher_quality_profiles`, `publisher_quality_review_runs`,
  `publisher_quality_decisions`, `site_quality_review_runs`: THOTH publisher and site
  quality reviews and human decisions ([THOTH](THOTH_PUBLISHER_QUALITY_ADVISOR.md)).

**Publisher applications** ([Public applications](PUBLIC_PUBLISHER_APPLICATIONS.md))
- `publisher_applications`, `publisher_application_domain_claims`,
  `publisher_application_revisions`, `publisher_application_events`: account-first
  application, its domain claims (with ads.txt verification), revisions and events.
  Applications are decoupled from Websites; a Website is onboarded separately.
- `publisher_application_legal_acceptances`, `publisher_application_marketing_consents`:
  legal acceptance and consent evidence.
- `publisher_affiliate_commissions` (+ columns on `publishers`, `publisher_statements`):
  publisher affiliate referrals and their commissions.

**Supply chain and ads.txt** ([Supply-chain identity](SUPPLY_CHAIN_IDENTITY.md))
- `bidder_ads_txt_records`, `platform_ads_txt_records`: reviewed ads.txt lines per
  Prebid bidder account and platform-wide.
- `supply_chain_origin_checks`: ads.txt delegation and origin checks per site.
- `static_global_artifact_changes`: change log for global static artifacts
  (`sellers.json`, platform ads.txt) published through static delivery.
- Columns on `seller_declarations` for the Horus-managed and dual seller identity
  lifecycle, and on `site_serving_settings` for the supply-chain contract,
  management role, ads.txt delegation and redirect status.

**Monetization health and financial integrity**
- `monetization_health_states`: current health per site/engine (from
  `monetization:health-check`).
- `monetization_financial_bindings` (+ columns on report tables and
  `report_import_jobs`): binds each imported financial row to its exact source.
- `gam_revenue_corrections`, `gam_revenue_correction_receipts`: audited historical
  revenue corrections and their receipts.

**Privacy** ([Privacy readiness](PRIVACY_READINESS.md))
- `privacy_diagnostic_tokens`, `privacy_diagnostic_evidence`, `google_cmp_evidence`:
  bounded privacy/CMP diagnostics and evidence.

**Site GAM reporting** ([GAM ad unit reporting](GAM_AD_UNIT_REPORTING.md))
- `site_gam_report_bindings` (+ reporting account identity on `gam_connections`):
  reporting-only binding of a site to its exact GAM ad unit, independent of delivery.
- `site_gam_unfilled_reports`: per-unit Unfilled, kept apart from revenue.
- `site_gam_video_report_bindings`, `site_gam_video_unfilled_reports`: the same for
  optional Video GAM.
- `site_gam_reporting_network_locks`, `site_gam_reporting_unit_claims`: writer
  locks and unit ownership so two sites never import the same unit.
- `site_gam_ad_format_reports`: revenue and delivery per site and ad format
  ([Ad format breakdown](AD_FORMAT_BREAKDOWN.md)).
- `site_gam_dimension_reports`: per site country and device breakdowns
  ([Reporting insights](REPORTING_INSIGHTS.md)).

**Mobile apps** ([Mobile app monetization](MOBILE_APP_MONETIZATION.md))
- `mobile_apps`, `mobile_app_ad_units`, `mobile_app_report_bindings` (+ columns on
  `report_dimensions`, `seller_declarations`): apps, their ad units (a unit path may
  be reused across formats) and exact-app report bindings.

**Delivery, protection and interface columns**
- `site_serving_settings.traffic_gate_state`, `traffic_gate_policy` (`INHERIT` by
  default): per-site Traffic Gate overrides; Traffic Gate admin permissions are
  seeded by migration. The default verification wait is 25 seconds.
- `site_serving_settings.recaptcha_observation_enabled`, `_site_key`,
  `_secret` (encrypted cast, hidden): optional post-PASS reCAPTCHA observation
  ([reCAPTCHA observation](RECAPTCHA_OBSERVATION.md)).
- `site_configs.observability_settings` (JSON): per-site opt-in performance
  observation (`performance.enabled`, `performance.sampleBp`). Collection needs a
  separately provisioned observation service; see
  [diagnostics Worker](../workers/diagnostics/README.md).
- `site_configs.video_inventory_type`: video inventory type for the site.
- `sites.reward_prompt_language` (`auto` by default): language of the rewarded prompt.
- `users.locale`: optional interface language per user (Arabic interface for
  client workspaces).
- `static_delivery_batches`: operations evidence columns.

## Migrations and retention

Migrations are forward-only in production and run with `php artisan migrate
--force`. Backups are required before material schema changes. Audit retention
defaults to seven years (2,555 days) and must be reviewed against applicable
legal requirements before launch.
