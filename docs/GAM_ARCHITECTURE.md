# Google Ad Manager Architecture

## Fixed default

Horus Media's Google Ad Manager network (`HORUS_GAM`) is the main and default ad
server. A newly created website persists `HORUS_DIRECT` as its serving mode;
an administrator switches a website to `HORUS_GAM` from Website 360. No
automatic ownership, MCM, publisher-GAM, or other business-rule gate prevents
Horus Media administrators from selecting or activating it.

Optional alternatives are `MCM_PARTNER_GAM`, `PUBLISHER_GAM`,
`DIRECT_NATIVE_ONLY`, and `PAUSED`.

## Selection model

The website configuration owns the serving-mode selection. The publisher loader
contains only a stable Horus site key and loader version. It contains no fixed
GAM network code, so an administrator can change serving mode or assign a
specific GAM connection without asking the publisher to edit their page.

Resolution order:

1. An enabled connection explicitly assigned to the website.
2. The single enabled primary `HORUS_GAM` connection for `HORUS_GAM` sites.
3. The best enabled MCM partner connection for `MCM_PARTNER_GAM` sites.
4. An enabled publisher connection owned by the publisher organization for
   `PUBLISHER_GAM` sites.

Assigning one website never changes another website. Serving mode and
connection changes increment the site's configuration version and publish a new
production static configuration. The permanent installation code is unchanged.

## API and browser boundary

Laravel uses GAM APIs only for control-plane management and reporting imports.
Browser ad calls go from GPT directly to the configured GAM network.

```text
Laravel administrator action
  -> local inventory and GAM API synchronization
  -> static public JSON publication

Publisher browser
  -> Horus Loader from CDN
  -> static JSON from CDN
  -> GPT
  -> selected GAM network
```

There is no Laravel request per impression, slot, bid, or refresh. The browser
never receives GAM credentials.

Every connector write:

- supports dry-run output before execution
- uses deterministic idempotency keys and local-to-remote reconciliation
- audits intent, sanitized request, result, attempts, and upstream identifiers
- retries reads safely and retries writes only when the transport confirms that
  retrying cannot duplicate an upstream object
- stores categorized errors without credential material

## Inventory synchronization

Local ad units belong to a website. Synchronization resolves that website's
current GAM connection and creates or updates the corresponding GAM ad unit.
Each connection supplies a non-secret `configuration.root_ad_unit_id` used as
the remote parent.

`gam_remote_objects` stores the local ad-unit ID, remote GAM ID, connection,
payload hash, status, and synchronization time. A matching hash is considered in
sync. A changed hash is reported as a difference and may be deliberately
resynchronized. Changing a site's selected GAM connection produces a separate
mapping in that connection rather than reusing an unrelated remote ID.

Placements are browser slot definitions. They contain the stable placement code,
local ad-unit assignment, fixed/fluid sizes, responsive size mappings,
targeting, lazy loading, refresh, collapse, SafeFrame, and pause state.

## Static configuration

Laravel publishes public static JSON for `PREVIEW`, `TEST`, and `PRODUCTION`.
Each publication creates:

```text
configs/{SITE_KEY}/production.v{VERSION}.json
configs/{SITE_KEY}/production.json
```

The versioned object is immutable evidence. The current alias is the URL fetched
by the loader. Rollback creates a new version copied from the selected prior
payload and records its source instead of editing historical data.

Static configurations include the resolved GAM network code and public slot
settings only. They exclude:

- private keys and credential references
- OAuth material
- internal database IDs that are not required for delivery
- revenue shares and payment data
- contracts and internal notes

An immediate site pause publishes a file that tells the loader to stop before
GPT is loaded. A disabled placement remains in the public configuration for
operational diagnostics but is not defined or requested by the loader.

## Horus Loader and GPT

The permanent publisher script is:

```html
<script async
        src="https://cdn.horusmedia.net/hm-loader.js"
        data-site-key="PUBLIC_SITE_KEY"></script>
```

The loader:

- validates the current hostname against the static configuration
- loads GPT at most once
- defines active GAM slots and responsive mappings
- applies page and placement targeting
- configures lazy loading, empty collapse, SafeFrame, and optional refresh
- supports interstitial and rewarded out-of-page formats
- discovers added placement elements for practical SPA navigation
- supports loader and configuration version selection
- renders diagnostics only in debug mode
- catches failures without breaking the publisher page

The loader and configuration are public CDN resources. No cookie or credential
is needed to retrieve them. See `docs/INVENTORY_AND_LOADER.md` for the complete
runtime and cache policy.

## REST-first hybrid GAM integration

Production connection records use the `HYBRID` driver. `GamHybridConnector`
consults `GamCapabilityRegistry` before every request. REST v1 handles networks,
inventory, placements, custom targeting and orders. The registry now promotes
company writes, third-party HTML creatives, simple line/creative associations,
single-ID lifecycle actions and future scheduled lines with compatible targeting,
rates and frequency caps. A creative can appear in multiple lines. The association
ID is the line ID and creative ID together. Unsupported payloads (including
immediate starts, files and legacy archive statements) keep their original SOAP
semantics. A future start is never invented for a live campaign.

The route is chosen before sending anything. A REST authentication, permission,
quota, timeout, or ambiguous write failure is never replayed through SOAP. Both
transports use the same dry-run, idempotency, sanitized audit, retry, and remote
mapping executor. REST canonical resource names are normalized to terminal IDs
when a downstream SOAP object needs a numeric reference.

### Migration window

The [GA announcement](https://developers.google.com/ads/blog/posts/2026/12/the-google-ad-manager-api-is-now-generally-available)
identifies the final SOAP version. The sunset calendar is centralized in
`config/gam.php`. New SOAP clients are blocked from 1 February 2027. The last
SOAP release closes on 1 March 2028. A Composer upgrade alone cannot complete
the migration. The resolver ignores an expired rollback even if the library
still includes it.

Use **Admin → Google Ad Manager connections → Check REST v1 access**. The
network response must match the selected account. For SERVICE_DISABLED enable
Ad Manager API in the Google Cloud project owning the credential. Authorized
setup administrators get a project-specific console link when Google reports
a numeric consumer for this service. The link opens the API page without
making changes. Compare the **project number** in Project info with the number
on that link. A default project name, a text project ID and a signed-in email
do not establish a match. Reopen the link as a project administrator if needed,
enable the service on the exact project and recheck each connection.

Administrators with reporting source permissions also get an independent
Interactive report list check after the network matches. This requests one
resource name plus pagination metadata and the optional count. It returns
only a status and, if available, a count. EMPTY means a readable empty list.
A denied, malformed or incomplete answer is never displayed as zero. This
read does not start jobs, switch imports or change any balances.
The public audit never requests project details. No new scope
or account is granted by this check. Application review totals are fetched only
on request for full connections. Incomplete pagination yields unknown totals.
Check the authoritative Google **Inventory → Apps** screen and confirm each
public package/store ID before linking. An empty Apps to confirm queue does
not establish that the apps already listed have store links.

The `Diagnose GAM API version` workflow checks both transports when the deployed
release has the v1 probe. A successful network read does not establish permission
to run a report or modify inventory. Existing financial jobs and site approval
still depend on the official SOAP library. For report parity, use the ID of
an existing *Interactive* report. Never reuse a SOAP saved query ID.

```sh
php artisan gam:interactive-report ORGANIZATION_ID CONNECTION_ID REPORT_ID
php artisan gam:interactive-report ORGANIZATION_ID CONNECTION_ID REPORT_ID --run --expect-rows=7 --expect-range=2026-11-01..2026-11-07 --expect-sum=IMPRESSIONS=123
```

The first command is offline. The second starts an existing report and checks
the operation and result network, pagination and expected totals. It cannot
create a report, import rows or certify financial reconciliation. Match exact
scope, date, timezone, currency, dimensions, row counts, micros, adjustments and
finality against independently reconciled data before switching a paid source.
A missing total is unknown. Revert application code through the normal release
rollback if needed. Do not replay uncertain remote writes.


## Credentials

The database never stores raw private keys, refresh tokens, client secrets, or
credential JSON. `gam_credentials.reference` is encrypted and accepts only
references such as:

```text
env:GAM_HORUS_SERVICE_ACCOUNT_PATH
file:/home/account/private/gam-horus.json
```

The resolved file must be readable and outside the public web directory. OAuth
access tokens are cached only as Laravel-encrypted ciphertext.

## Implemented GAM data model

- `gam_connections`: Horus, MCM partner, and publisher connection definitions
- `gam_networks`: networks discovered through each credential
- `gam_credentials`: encrypted references and non-secret hints
- `gam_connection_permissions`: validated API/network capabilities
- `gam_remote_objects`: local-to-GAM identifier mappings
- `gam_api_operations`: sanitized request/response and idempotency ledger
- `gam_sync_runs`: synchronization execution summaries
- `gam_sync_logs`: structured per-run events
- `gam_errors`: categorized and resolvable failures
- `sites.gam_connection_id`: optional explicit website assignment

Only one connection can be selected as primary `HORUS_GAM` by the service
layer. Creating the first Horus connection automatically makes it primary.

## Connector surface

`GamConnectorInterface` provides a stable internal contract for:

- connection and network discovery
- companies
- ad units and placements
- custom targeting keys and values
- orders and line items
- creatives and associations
- line-item pause and activation
- generic archive actions
- report jobs
- remote-object lookup

`GamRestConnector` implements published REST capabilities. `GamSoapConnector`
and `GamOfficialSoapTransport` cover only the fallback route using generated
official value objects. `GamMockConnector` implements the entire contract for
deterministic tests. Connector operations pass through `GamOperationExecutor`
for dry-run, idempotency, retries, sanitization, mappings, and error capture.

## Administrator workflow

The Horus Media administrator console provides:

- add and edit connection
- select primary `HORUS_GAM`
- enable/disable and default dry-run settings
- test credentials and synchronize network metadata
- view permission checks, health, operations, and open errors
- assign a connection to a specific website
- create local ad units and synchronize them to the selected GAM
- create and bulk-create placements
- configure sizes, responsive mappings, targeting, lazy loading, refresh,
  SafeFrame, and collapse behavior
- preview, publish, pause, resume, and roll back static configurations
- duplicate a local layout to another website without copying remote IDs

The control plane never exposes credential material to browser JavaScript.

## Deployment profile

Production requires PHP 8.2+, OpenSSL, and cURL. The application remains compatible with Hostinger shared/cloud
hosting: no root process, Redis, Supervisor, Docker, WebSockets, permanent
worker, or impression endpoint is required.

### Admin network comparison
On a GAM connection, Compare REST and SOAP starts two network reports for yesterday in publisher time.
Only Horus administrators with connection management, test, view and source management can run it.
A fixed hidden USD report is reused by idempotency key. An ambiguous create requires investigation.
The report has no recipients, user input or schedule. Generic reporting-only writes remain blocked.
Results reuse the same jobs for 20 minutes, separate Main and Video and check the exact unit and
site scope, including www ownership. NO ROW ON EITHER is missing evidence. No financial
checkpoints, corrections, serving configuration or balances change. No automatic source switch.
