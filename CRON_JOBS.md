# Production Cron Jobs

Horus Media uses one once-per-minute scheduler entry. The application drains
database-backed work in bounded runs; it does not require a permanent worker,
Redis, Supervisor, Docker, or WebSockets.

## Required scheduler entry

Replace the PHP and release paths with the values on the host:

~~~cron
* * * * * /usr/bin/php /home/ACCOUNT/apps/horus-media/artisan schedule:run >> /home/ACCOUNT/logs/horus-scheduler.log 2>&1
~~~

Use an absolute PHP path. Keep the cron output outside public web roots and
rotate the log through the hosting provider or log retention policy.

## Release verification

1. The entry runs once per minute.
2. storage/logs/ contains no scheduler exceptions.
3. The Operations dashboard reports a healthy scheduler heartbeat within three minutes.
4. The database jobs and failed_jobs tables are writable.
5. A scheduled dry-run or test job completes without duplicate execution.

Do not add a second scheduler entry for the same release. During an atomic
release switch, keep only one active scheduler for the production application.

## Registered schedule

All times are UTC (`config/app.php` timezone). The source of truth is
`routes/console.php`; `php artisan schedule:list` prints the same list on the host.

| Command | When | Purpose |
| --- | --- | --- |
| `operations:heartbeat scheduler` | every minute | Database-backed scheduler heartbeat shown in Operations. |
| `static-delivery:process` | every minute | Batch, submit and reconcile the static Cloudflare Pages delivery outbox. |
| `queue:work database --stop-when-empty` | every minute | Drains the database queue in a bounded run (`operations.queue_max_time`, `operations.queue_tries`). |
| `adtech:probe` | every 15 min | Ad-tech availability probe per active site. |
| `monetization:health-check` | every 15 min | Monetization health states per site. |
| `support:sla-monitor` | every 5 min | Idempotent Support SLA warnings and breaches. |
| `notifications:deliver-email` | every 5 min | Pending notification email, without a permanent worker. |
| `campaigns:monitor --reconcile` | every 5 min | Direct campaign lifecycle, aggregated GAM delivery reports, drift checks. |
| `reporting:sync-site-gam` | every 5 min | Reporting-only GAM ad units, independent of ad delivery. A session-owned writer lock adds exclusion; keep the mutex name. |
| `reporting:sync-site-gam-video` | every 5 min | Optional Video GAM finances and independent unit Unfilled. |
| `reporting:sync-mobile-apps` | every 5 min | Exact-app Google reports and finalized publisher earnings. |
| `reporting:import hourly --retry-failed` | hourly at :12 | Aggregated GAM, native and configured report sources. |
| `reporting:close-ready-periods --force` | hourly at :40 | Catches up ended financial periods in order; all readiness gates kept. |
| `data-retention:prune --execute` | daily 00:40 | Bounded operational data retention; permanent business history untouched. |
| `audit-logs:prune` | daily 02:15 | Audit records past the configured retention. |
| `supply-chain:check` | daily 03:20 | ads.txt / supply-chain verification per site. |
| `reporting:import daily --retry-failed` | daily 04:10 | Daily import pass with retries. |
| `reporting:ad-format-alerts` | daily 07:35 | Sharp revenue or eCPM drops per website and ad format, notified to reporting staff. |
| `reporting:send-earnings-digests --period=daily` | daily 08:15 | Publisher earnings digest (in-app + email, per preferences). |
| `reporting:send-earnings-digests --period=weekly` | Monday 08:25 | Weekly publisher earnings digest. |
| `sites:remind-setup --apply` | daily 09:15 | Reminds eligible publishers of their pending setup action. |

Most entries use `withoutOverlapping`; a long run is skipped, never doubled.
Keep these operations enabled in production and inspect failed jobs before
retrying them.

## Outside the Laravel scheduler

These run in GitHub Actions, not on the host cron:

- **Sync production static edge** (`.github/workflows/sync-production-static-edge.yml`):
  every 5 minutes and after each successful **Deploy production** run. It keeps
  the Cloudflare static edge (`cdn.horusmedia.net`, `verify.horusmedia.net`:
  Loader, runtime files, site configurations, Traffic Gate documents) in step
  with the deployed release.
- **Deploy Turnstile Siteverify Worker** (`deploy-siteverify.yml`): on every push
  to `main` that changes `workers/siteverify/`, `scripts/deploy-siteverify.mjs`
  or the workflow itself.

The full release chain (validation → deploy → live verification → edge sync) is
described in [Deployment](docs/DEPLOYMENT.md#automatic-production-release-chain).

For a manual operational check:

~~~bash
php artisan schedule:list
php artisan campaigns:monitor --reconcile
php artisan queue:failed
php artisan static-delivery:process --reconcile-only
~~~

Run manual commands in maintenance windows when they can produce external writes.
GAM and provider writes remain dry-run until an administrator explicitly confirms
them.

## Failure response

If the scheduler is unhealthy:

- check the cron path and PHP version;
- check .env, database connectivity, and writable storage/ and bootstrap/cache/;
- inspect failed_jobs and application JSON logs;
- resolve the root cause before retrying external writes;
- record the incident and the affected reporting/campaign period.

Never silently delete failed jobs or reset operation ledgers to recover.
