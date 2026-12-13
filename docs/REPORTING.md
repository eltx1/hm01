# Horus Media Reporting and Finance

## Source of truth

Horus GAM is the primary reporting source. Optional MCM partner GAM and publisher GAM connections, Prebid estimates, MGID, Taboola, Speakol, Outbrain, custom CSV files, and approved manual adjustments remain separately identifiable while being normalized into one Horus Media reporting ledger.

### Canonical reporting currency

Horus Media uses **USD as the canonical GAM reporting currency**. Google Ad Manager network currency (for example AED, EGP, EUR, or GBP) is source metadata, not the dashboard currency. Website GAM report queries explicitly request USD from Google, so FX is performed by Ad Manager's reporting system before Horus receives monetary values. Horus never converts an AED amount by merely relabeling it as USD. Open legacy Site GAM connections can be re-fetched in USD; closed financial history remains immutable and requires an explicit Finance-approved cutover rather than silent rewriting.

The Laravel control plane stores aggregated rows only. It never receives ad requests and never stores impression-level, bid-request, visitor, or browser telemetry. Transfer files are private, bounded, checksummed, and processed outside the public web root.

### Monetization financial-source binding

Every production `DemandAccount` and `BidderAccount` has an explicit, auditable binding to the canonical `ReportSource` and, when applicable, `ReportSourceConnection`. The binding declares the method (`API`, `CSV`, `MANUAL`, or `ESTIMATE`), currency, timezone, effective state, and whether that exact provider/method combination is capable of finalized settlement data. ExoClick and OneTag are first-class source codes. A future provider without an implemented source uses `CUSTOM_CSV`; operators must not guess API contracts.

The canonical financial sequence is:

```text
monetization account -> financial source binding -> import -> reconciliation
-> settlement-eligible finalized row -> revenue share -> statement -> payout
```

Financial-source cutovers are non-destructive and exclusive. When an account is
rebound to a different canonical report source, the previous connection is
disabled for future polling/retry, pending or failed work on that retired
connection is superseded, and historical imported rows remain immutable and
traceable to the old connection. Only the current enabled binding may create
future provider financial rows.

**BID PRICE ≠ REALIZED REVENUE.** Browser auction CPM is diagnostic auction data, not proof that the provider realized or will pay that revenue.

**ESTIMATED DATA ≠ PAYOUT-ELIGIBLE FINALIZED DATA.** `PREBID_ESTIMATES` is permanently estimate-only. A finalized label requested by a caller cannot make that source settlement eligible; the import boundary downgrades it to estimated and records a machine-readable reason.

Site GAM reporting is **not** implicit financial coverage for Direct JS, VAST, or standalone Prebid. A provider/bidder binding may rely on Site GAM coverage only when its non-secret configuration explicitly sets `site_gam_included=true` with a specific evidence reason, and every mapped website has complete finalized Site GAM coverage for the period. That attestation is exclusive: while enabled, provider-specific financial rows are excluded from the ledger so the same realized revenue cannot be counted twice. If declared Site GAM coverage is incomplete, Finance close fails closed rather than falling back to provider rows. Without the attestation, provider-specific finalized reporting remains required.

API finality requires a real configured connector. ExoClick may use the existing operator-configured demand report path only when the approved HTTPS base and report path exist. OneTag API remains not configured until a real supported connector is implemented. CSV data passes the existing private-file, checksum, normalization, idempotency, reconciliation, and close pipeline. Manual provider data requires Finance permission, a specific reason, an explicit manual-capable binding, and audit evidence; normal revenue adjustments remain a separate controlled workflow.

## Reporting grain

The unified ledger supports hourly estimates, finalized daily rows, and immutable monthly closing snapshots. Rows are keyed by source connection, date or hour, normalized dimension hash, and revision.

Supported dimensions are publisher, website, placement, GAM network, demand network, bidder, advertiser, campaign, country, device, browser, operating system, and ad size. Missing dimensions remain null instead of inventing mappings.

Supported aggregate metrics are ad requests, matched requests, unfilled requests, impressions, clicks, fill rate, CTR, viewability, gross revenue, eCPM, CPC, video starts, and completed views. Money is stored in integer minor units. Rates use basis points or integer micro-units.

## Import lifecycle

1. Cron discovers active report source connections.
2. Hourly imports are estimated; daily imports become finalized only when the bound source and actual import method are settlement eligible.
3. The source connector returns a bounded aggregate report.
4. CSV and manual imports pass through the same normalization pipeline.
5. A checksum and deterministic idempotency key prevent duplicate imports.
6. Each normalized row receives a deterministic source-row hash.
7. Existing rows are unchanged when the hash matches, or revised when finalized source data changes while the period is open. A settlement-eligible `FINALIZED` row is monotonic and cannot be downgraded to `ESTIMATED`.
8. Source totals are reconciled with stored totals and discrepancies above the configured threshold generate warnings.
9. Failures are categorized, retained, and eligible for cron-compatible retry.
10. A closed financial period rejects every automatic revision.

The scheduled commands are:

```bash
php artisan reporting:import hourly --retry-failed
php artisan reporting:import daily --retry-failed
php artisan reporting:close-period 2026-07 --currency=USD --force
```

These commands are short-lived and compatible with shared or cloud hosting cron. They do not require Redis, Supervisor, Docker, WebSockets, or a permanent worker.

## Revenue calculation

```text
Gross Revenue
- Demand Partner Deductions
- Invalid Traffic Adjustments
- Other Approved Adjustments
= Net Revenue

Net Revenue × Publisher Share = Publisher Earnings
Net Revenue × Horus Media Share = Horus Media Earnings
Net Revenue × optional MCM Partner Share = MCM Partner Earnings
```

The three share percentages are stored as basis points and must total exactly 10,000. The rounding remainder belongs to Horus Media so the three earnings amounts always equal net revenue exactly.

## Revenue rules and versions

Rules may be global or scoped to a publisher, website, demand source, or campaign. The active rule with the highest specificity wins: campaign, demand source, website, publisher, then global. Priority resolves ties within the same scope.

Website 360 revenue-share changes atomically create or version the canonical `WEBSITE` RevenueRule used by the ledger; serving metadata is not a second financial source of truth. Higher-specificity campaign/demand-source exceptions can still override the website default by design.

Every percentage change creates a new `revenue_rule_versions` row. Existing versions are never overwritten. A new version cannot start within a closed financial period, and reports retain the version that calculated them.

## Adjustments and reconciliation

Adjustments are positive deduction amounts classified as demand-partner deduction, invalid traffic, or another approved adjustment. Creation and approval are separate audited operations. Approved impact is allocated using the applicable revenue-share version and included in the monthly publisher statement. Closed periods accept no new adjustments; corrections belong to the next open period.

Every import creates a reconciliation record containing source totals, stored totals, differences, maximum discrepancy basis points, and warnings. The report source connection retains last-attempt, last-success, last-finalized, status, and error state.

## Financial periods

A financial period is opened automatically by the first import for a currency. Closing locks the period, aggregates finalized daily rows into monthly snapshots, generates publisher statements, records approved adjustments, stores totals and a snapshot hash, and marks the period closed.

Once closed, imports, revenue rules, or adjustments cannot rewrite that period automatically. The monthly rows and statements carry hashes for traceability.

Normal close also checks active production Demand and Bidder accounts relevant to the currency and period. Missing bindings, estimate-only methods, stale/failed imports, currency mismatch, absent period coverage, or unresolved reconciliation block normal close. The existing permissioned, reasoned, audited Finance override remains the only exception path. Even an override cannot convert ineligible rows into a payable statement: monthly aggregation and statement generation select only `settlement_eligible` finalized rows.

## Adding a provider

1. Add a canonical source code only when the provider is actually supported; otherwise select `CUSTOM_CSV`.
2. Bind the `DemandAccount` or `BidderAccount` to that canonical source and connection.
3. Declare the real method and currency. Keep credentials in the existing encrypted/server-side credential reference system; binding metadata is non-secret.
4. Mark API finality capable only after a real connector and operator configuration exist. Never invent endpoints, parameters, fields, credentials, or publisher IDs.
5. Send all API, CSV, or controlled manual data through `ReportImportService` and reconciliation. Never add provider-specific financial tables or browser telemetry.

## Publisher statements and payments

A statement contains gross revenue, deductions, net revenue, publisher earnings, payment threshold, paid amount, balance due, line items, source rows, and an immutable snapshot hash.

Each month retains its own credits and settlements, including balances below the contractual threshold. A new statement always starts at zero. Payable statements may require the publisher to upload a private PDF or image invoice. Finance can create and approve payments, settle a full or partial amount, and store the Horus payment reference. Partial settlement updates the remaining statement balance without deleting payment history.

Finance operations use an append-only settlement ledger. Creation, independent
approval, scheduling, and external-processing state do not reduce a statement
balance. Only an immutable settlement reference and positive minor-unit amount
do. A settlement reference is globally unique and cannot be reused for another
payout. General dashboard summaries show one explicit currency and the latest
statement balance per Publisher/currency; the Finance dashboard shows all
currencies separately. The Admin dashboard, readiness-gated close, payout workbench, verification
queue, adjustment lifecycle, and reconciliation remediation are documented in
[`FINANCE_OPERATIONS.md`](FINANCE_OPERATIONS.md).

The Publisher product surface, payment-profile verification lifecycle, private
invoice ownership rules, Publisher-safe CSV, currency separation, and
requested-versus-settled payout presentation are documented in
[`PUBLISHER_FINANCE.md`](PUBLISHER_FINANCE.md).

Publishers can view only their organization-scoped reports and statements, download CSV, print the HTML statement, and upload their invoice. Horus administrators can view gross revenue, net revenue, publisher earnings, Horus margin, optional MCM earnings, and all outstanding payments.

## Advertiser reporting and invoices

Campaign delivery from Horus GAM or an explicitly selected GAM connection enters `advertiser_reports` and the same unified import history. Advertisers see only their own campaign impressions, clicks, CTR, spend, remaining budget, and invoices.

The existing campaign invoice entity is extended rather than duplicated. It stores paid amount, balance due, payment reference, linked financial period, report snapshot, and snapshot hash. The invoice can be synchronized from finalized campaign-cost reports.

## Security and audit

- No production credential or raw source file is public.
- Uploaded reports and publisher invoices are stored on the private local disk.
- Publisher invoice downloads require explicit statement ownership and return
  private, no-store responses.
- Encrypted payment account, routing, and tax values are masked after save and
  excluded from HTML, validation old input, and audit metadata.
- Every manual import, revenue-rule version, adjustment decision, financial close, statement generation, and publisher payment is audited.
- Financial close locks the period and rejects unfinished periods unless a
  separately permitted, reasoned, audited override is used.
- Organization global scopes protect publisher and advertiser views; Horus administrators retain cross-organization reporting access.
- External report reads are deterministic and idempotent. No reporting operation changes publisher installation code or the browser delivery path.

## Release validation

Run the focused financial and integration suite before the complete repository matrix:

```bash
php artisan migrate:fresh --seed --force
php artisan route:list --path=reporting
php artisan test \
  tests/Unit/RevenueCalculationTest.php \
  tests/Feature/ReportingFinancialSystemTest.php \
  tests/Feature/DirectCampaignSystemTest.php \
  tests/Feature/DemandNetworkSystemTest.php
```

The focused suite verifies duplicate and checksum protection, unified Horus GAM and alternative-source totals, revenue formulas and exact rounding, rule specificity and version history, reconciliation, closed-period immutability, statement thresholds and independent monthly balances, audited adjustments, private invoice upload, partial payment, advertiser balances, and publisher isolation.

A reporting release must additionally pass PHP 8.2, PHP 8.3, PHP 8.4, SQLite and MySQL migrations, the complete backend suite, dependency audit, Horus Loader browser tests, production asset compilation, and browser distribution verification. Temporary transport or materialization files must never remain in the final tree.

## Current reporting features (2026-12)

- [Breakdown by ad format](AD_FORMAT_BREAKDOWN.md): per publisher, per website
  and across all websites, reconciled with the main totals.
- [Reporting insights](REPORTING_INSIGHTS.md): previous-period comparison,
  daily trend by format, daily drop alerts (`reporting:ad-format-alerts`),
  revenue opportunities, eCPM ranking (admin), country and device breakdowns
  (`site_gam_dimension_reports`) and daily/weekly earnings emails.
- [Website reporting through a GAM ad unit](GAM_AD_UNIT_REPORTING.md) and
  [Video reporting](VIDEO_REPORTING.md): exact-site reporting independent of
  delivery, including optional Video GAM and Unfilled.
- [Report finality](REPORT_FINALITY_DISPLAY.md) and
  [performance metrics](REPORT_PERFORMANCE_METRICS.md).
- [GAM report currency recovery](GAM_REPORT_CURRENCY_RECOVERY.md).
- Admin monthly payout summary:
  [Admin Finance Operations](FINANCE_OPERATIONS.md#monthly-payout-summary).
- Scheduled reporting commands and their times: [Cron jobs](../CRON_JOBS.md).
