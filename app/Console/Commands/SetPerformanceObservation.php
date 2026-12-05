<?php

namespace App\Console\Commands;

use App\Enums\ConfigEnvironment;
use App\Models\Site;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Diagnostics\PerformancePolicy;
use App\Services\Inventory\SiteConfigPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The admin "Performance observation" switch for several sites at once, with
 * exactly the same effect as Admin > Site > Performance: validated rate,
 * audited change, then normal static publication. Default is dry-run.
 * Sites are given as public keys or domains.
 */
final class SetPerformanceObservation extends Command
{
    protected $signature = 'diagnostics:observation {sites* : Public site keys or domains}
        {--disable : Turn observation off instead of on}
        {--sample-bp=100 : Sampled visitors per 10000 page views (1-1000)}
        {--apply : Save, audit and publish; default is dry-run}';

    protected $description = 'Turn opt-in performance observation on or off for chosen sites (same effect as the admin switch)';

    public function handle(PerformancePolicy $policy, AuditRecorder $audit, SiteConfigPublisher $publisher): int
    {
        $rate = filter_var($this->option('sample-bp'), FILTER_VALIDATE_INT);
        if ($rate === false || $rate < 1 || $rate > 1000) {
            $this->error('sample-bp must be an integer between 1 and 1000.');
            return self::FAILURE;
        }
        $enabled = ! $this->option('disable');
        if ($enabled && ! $policy->configured()) {
            $this->error('The separate observation service has not been configured. Collection remains disabled.');
            return self::FAILURE;
        }
        $after = ['enabled' => $enabled, 'sampleBp' => $rate];

        $sites = [];
        foreach ((array) $this->argument('sites') as $input) {
            $site = $this->resolve((string) $input);
            if (! $site) {
                $this->error('Unknown site: '.$input);
                return self::FAILURE;
            }
            $sites[$site->id] = $site;
        }

        foreach ($sites as $site) {
            $before = $site->siteConfig?->observability_settings['performance'] ?? ['enabled' => false, 'sampleBp' => 100];
            if ($before === $after) {
                $this->line('Unchanged: '.$site->public_key);
                continue;
            }
            $this->line(($this->option('apply') ? 'Apply: ' : 'Would apply: ').$site->public_key.' '.json_encode($before).' -> '.json_encode($after));
            if (! $this->option('apply')) continue;

            // The change is attributed to the actor of the live production
            // configuration, as for other operator republishes; no actor, no change.
            $latest = $site->configVersions()->where('environment', ConfigEnvironment::Production->value)->orderByDesc('version')->first();
            $actor = $latest ? User::withoutGlobalScopes()->find($latest->created_by) : null;
            if (! $actor) {
                $this->error('Production configuration actor is unavailable for '.$site->public_key.'; refusing an unaudited update.');
                return self::FAILURE;
            }
            DB::transaction(function () use ($site, $after, $audit, $publisher, $actor) {
                $config = $site->siteConfig()->lockForUpdate()->firstOrFail();
                $settings = $config->observability_settings ?? [];
                $before = $settings['performance'] ?? ['enabled' => false, 'sampleBp' => 100];
                if ($before === $after) return;
                $settings['performance'] = $after;
                $config->update(['observability_settings' => $settings]);
                $audit->record('site.performance_observation.updated', $site->organization_id, $actor, $site, $before, $after);
                $publisher->publishActiveProduction($site->refresh(), $actor);
            });
        }

        return self::SUCCESS;
    }

    private function resolve(string $input): ?Site
    {
        $input = strtolower(trim($input));
        if (! preg_match('/^[a-z0-9._-]{3,80}$/D', $input)) return null;
        $names = array_values(array_unique([$input, 'www.'.$input, (string) preg_replace('/^www\./', '', $input)]));
        $site = Site::withoutGlobalScopes()->where('public_key', $input)->first()
            ?? Site::withoutGlobalScopes()->whereIn('primary_domain', $names)->first();
        if ($site) return $site;
        $id = DB::table('site_domains')->whereIn('domain', $names)->value('site_id');
        return $id ? Site::withoutGlobalScopes()->find($id) : null;
    }
}
