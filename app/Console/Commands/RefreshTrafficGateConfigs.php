<?php

namespace App\Console\Commands;

use App\Enums\ConfigEnvironment;
use App\Enums\SiteStatus;
use App\Enums\StaticDeliveryPriority;
use App\Models\Site;
use App\Models\User;
use App\Services\Inventory\SiteConfigPublisher;
use App\Services\Inventory\SiteConfigurationBuilder;
use App\Services\TrafficGate\TrafficGateConfigurationResolver;
use Illuminate\Console\Command;

final class RefreshTrafficGateConfigs extends Command
{
    protected $signature = 'traffic-gate:refresh-configs {--apply : Publish changed gate configuration; default is dry-run}';
    protected $description = 'Republish changed Traffic Gate contracts (gate settings and authorized hostnames) for active publishers without changing ad inventory';

    public function handle(SiteConfigPublisher $publisher, TrafficGateConfigurationResolver $resolver, SiteConfigurationBuilder $builder): int
    {
        foreach (Site::withoutGlobalScopes()->where('status', SiteStatus::Active->value)->whereNull('deleted_at')->cursor() as $site) {
            $latest = $site->configVersions()->where('environment', ConfigEnvironment::Production->value)->orderByDesc('version')->first();
            if (! $latest) continue;
            $next = $resolver->resolve($site)->toPublicArray();
            // The gate and the Loader authorize the page by allowedHostnames, so
            // a changed hostname list is part of the same contract.
            $hostnames = $builder->allowedHostnames($site->loadMissing('domains'));
            if (data_get($latest->payload, 'trafficGate') == $next
                && (array) data_get($latest->payload, 'allowedHostnames', []) === $hostnames) continue;
            $this->line(($this->option('apply') ? 'Publish: ' : 'Would publish: ').$site->public_key);
            if (! $this->option('apply')) continue;
            $actor = User::withoutGlobalScopes()->find($latest->created_by);
            if (! $actor) {
                $this->error('Original configuration actor is unavailable; refusing an unaudited update.');
                return self::FAILURE;
            }
            $publisher->publishActiveProduction($site, $actor, StaticDeliveryPriority::Urgent);
        }
        return self::SUCCESS;
    }
}
