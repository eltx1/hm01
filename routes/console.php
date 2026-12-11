<?php

use App\Models\Site;
use App\Models\SyntheticProbeResult;
use App\Services\Compliance\AdsTxtVerifier;
use App\Services\Monetization\MonetizationHealthMonitor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;
use Symfony\Component\Console\Command\Command;

Artisan::command('adtech:probe {--site=} {--environment=production}', function (): int {
    $environment = strtolower((string) $this->option('environment'));
    $sites = Site::withoutGlobalScopes()->when($this->option('site'), fn ($query, $id) => $query->whereKey($id))->get();
    foreach ($sites as $site) {
        $started = hrtime(true);
        $url = rtrim((string) config('horus.cdn_url'), '/').'/configs/'.$site->public_key.'/manifest.json';
        try {
            $response = Http::timeout(10)->acceptJson()->get($url);
            $manifest = $response->json();
            $entry = data_get($manifest, 'environments.'.$environment);
            $checks = [
                'http' => $response->successful(), 'siteKey' => data_get($manifest, 'siteKey') === $site->public_key,
                'environment' => is_array($entry), 'checksum' => preg_match('/^[a-f0-9]{64}$/', (string) data_get($entry, 'sha256')) === 1,
            ];
            $status = ! in_array(false, $checks, true) ? 'PASS' : 'FAIL';
        } catch (Throwable $exception) {
            $checks = ['http' => false, 'error' => mb_substr($exception->getMessage(), 0, 500)];
            $status = 'FAIL';
        }
        SyntheticProbeResult::withoutGlobalScopes()->create([
            'organization_id' => $site->organization_id, 'site_id' => $site->id, 'probe' => 'STATIC_RUNTIME',
            'environment' => strtoupper($environment), 'status' => $status,
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'checks' => $checks,
            'release' => (string) data_get($entry ?? [], 'version'), 'observed_at' => now(),
        ]);
        $this->line($site->display_name.': '.$status);
    }

    return Command::SUCCESS;
})->purpose('Probe static Horus runtime without publisher impression telemetry.');

Artisan::command('supply-chain:check {--site=}', function (AdsTxtVerifier $verifier): int {
    $sites = Site::withoutGlobalScopes()->when($this->option('site'), fn ($query, $id) => $query->whereKey($id))->get();
    $errors = 0;
    foreach ($sites as $site) {
        try {
            $check = $verifier->verify($site, 'SCHEDULED');
            $this->line($site->display_name.': '.$check->status);
        } catch (Throwable $exception) {
            $this->error($site->display_name.': verifier error');
            $errors++;
        }
    }

    return $errors === 0
        ? Command::SUCCESS
        : Command::FAILURE;
})->purpose('Safely verify publisher ads.txt 1.1 compliance and retain deduplicated history.');

Artisan::command('monetization:health-check {--site=}', function (MonetizationHealthMonitor $monitor): int {
    $sites = Site::withoutGlobalScopes()
        ->where('status', 'ACTIVE')
        ->when($this->option('site'), fn ($query, $id) => $query->whereKey($id))
        ->get();
    foreach ($sites as $site) {
        $states = $monitor->observe($site);
        $broken = collect($states)->where('status', 'BROKEN')->count();
        $this->line($site->display_name.': '.($broken === 0 ? 'HEALTHY' : $broken.' condition(s) require attention'));
    }

    return Command::SUCCESS;
})->purpose('Observe multi-engine monetization health and emit deduplicated state-transition notifications.');

// This atomic single-row heartbeat must not be silenced by an abandoned job mutex.
Schedule::command('operations:heartbeat scheduler')->everyMinute();
Schedule::command('static-delivery:process')->everyMinute()->withoutOverlapping(10);
Artisan::command('gam:check-site-approval', function (\App\Services\Gam\GamApprovalInventory $inventory): int {
    $connections = \App\Models\GamConnection::withoutGlobalScopes()->whereNull('deleted_at')->where('is_enabled', true)
        ->where('is_reporting_only', true)->get();
    $passed = 0;
    foreach ($connections->values() as $index => $connection) {
        $label = 'Network #'.($index + 1);
        try {
            $sites = null;
            $preview = $inventory->prepare($connection, 'horus-approval-check.invalid', dryRun: true, progress: function (string $step, string $state) use (&$sites): void {
                if ($step === 'site' && $state !== 'running') {
                    $sites = $state;
                }
            });
            $passed++;
            // Google's site review never blocks a setup, so a GAM Sites problem is only a warning.
            if ($sites === 'warning') {
                $this->warn($label.': GAM Sites check needs attention; website setups continue without Google\'s site review');
            }
            // Reads cannot prove write access, but the Google user's role shows whether writes are expected to pass.
            if ($preview['access']['administrator'] ?? false) {
                $this->line($label.': Google user role Administrator; site and ad unit writes are expected to pass');
            } else {
                $this->warn($label.": Google user role '".($preview['access']['role'] ?? 'unknown')."' is not Administrator; Google may refuse creating sites or ad units");
            }
        } catch (Throwable $exception) {
            $step = explode(' — ', $exception->getMessage(), 2)[0];
            $this->error($label.': read check failed at '.(preg_match('/^[A-Za-z]+Service\.[A-Za-z]+$/D', $step) ? $step : 'inventory validation'));
        }
    }
    $this->line("GAM approval preview: {$passed}/{$connections->count()} connected reporting networks passed");
    return $connections->isNotEmpty() && $passed === $connections->count() ? 0 : 1;
});
Artisan::command('gam:process-site-approvals', function (\App\Services\Sites\SiteGamApprovalService $service): void {
    $pending = \App\Models\SiteGamApproval::whereIn('status', ['QUEUED', 'RUNNING'])
        ->where('next_attempt_at', '<=', now())->orderBy('next_attempt_at')->limit(5)->get();
    foreach ($pending as $approval) $service->process($approval);
});
Schedule::command('gam:process-site-approvals')->everyMinute()->withoutOverlapping(20)->runInBackground();
Schedule::command('adtech:probe')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('monetization:health-check')->everyFifteenMinutes()->withoutOverlapping(10);
Schedule::command('supply-chain:check')->dailyAt('03:20')->withoutOverlapping(30);
Schedule::command('support:sla-monitor')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('notifications:deliver-email')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('queue:work database --stop-when-empty --max-time='.(int) config('operations.queue_max_time', 50).' --tries='.(int) config('operations.queue_tries', 3))
    ->everyMinute()->withoutOverlapping();
Schedule::command('campaigns:monitor --reconcile')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('data-retention:prune --execute')->dailyAt('00:40')->withoutOverlapping(180);
Schedule::command('audit-logs:prune')->dailyAt('02:15');
Schedule::command('reporting:import hourly --retry-failed')->hourlyAt(12)->withoutOverlapping();
// Session-owned writer lock in the command provides exclusion beyond this launch throttle.
// Keep the same mutex name: pre-deploy locks expire naturally, never force-clear them.
Schedule::command('reporting:sync-site-gam')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('reporting:ad-format-alerts')->dailyAt('07:35')->withoutOverlapping();
Schedule::command('reporting:send-earnings-digests --period=daily')->dailyAt('08:15')->withoutOverlapping();
Schedule::command('reporting:send-earnings-digests --period=weekly')->weeklyOn(1, '08:25')->withoutOverlapping();
Schedule::command('reporting:sync-site-gam-video')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('reporting:import daily --retry-failed')->dailyAt('04:10')->withoutOverlapping();
Schedule::command('reporting:close-ready-periods --force')->hourlyAt(40)->withoutOverlapping();

\Illuminate\Support\Facades\Schedule::command('reporting:sync-mobile-apps')->everyFiveMinutes()->withoutOverlapping(15);

// Existing cron/notification outbox; no permanent worker or ad runtime dependency.
Schedule::command('sites:remind-setup --apply')->dailyAt('09:15')->timezone('UTC')->withoutOverlapping();
