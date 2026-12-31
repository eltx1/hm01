<?php

namespace App\Services\Monetization;

use App\Models\Site;
use App\Services\Operations\PlatformControlService;
use App\Services\Serving\SiteEngineStateResolver;

final class SiteServingOverviewService
{
    public function __construct(
        private readonly SiteEngineStateResolver $engines,
        private readonly SiteMonetizationReadinessService $readiness,
        private readonly ReportingHealthService $reporting,
        private readonly PlatformControlService $controls,
    ) {}

    /** @return array<string,mixed> */
    public function forSite(Site $site): array
    {
        $state = $this->engines->resolve($site);
        $readiness = $this->readiness->admin($site);
        $modules = collect($readiness['modules'])->keyBy('key');
        $published = $readiness['published'];
        $prebidModule = (array) ($modules->get('prebid') ?? []);
        $directModule = (array) ($modules->get('native') ?? []);
        $gamModule = (array) ($modules->get('display') ?? []);
        $reporting = $this->reporting->forSite($site);

        return [
            'master' => [
                'status' => $published['master'],
                'configured' => $state->masterServingEnabled ? 'ON' : 'OFF',
                'site_disabled' => $this->controls->disabled('SITE', $site->id, 'AD_SERVING'),
                'health' => $readiness['overall']['status'],
            ],
            'gam' => [
                'status' => $published['gam'],
                'configured' => ! $state->gamRequired ? 'NOT_CONFIGURED' : ($state->gamEnabled ? 'ON' : 'OFF'),
                'site_disabled' => $this->controls->disabled('SITE', $site->id, 'GAM'),
                'mode' => $site->serving_mode->value,
                'connection' => $state->gamConnection?->name,
                'connection_id' => $state->gamConnection?->id,
                'health' => $gamModule['status'] ?? 'NOT_CONFIGURED',
                'reason' => $state->gamReason,
            ],
            'prebid' => [
                'status' => $published['prebid'],
                'configured' => $state->prebidEnabled ? 'ON' : 'OFF',
                'configured_mode' => $state->prebidConfiguredMode->value,
                'resolved_mode' => $state->prebidDeliveryMode->value,
                'build' => data_get($prebidModule, 'diagnostics.build'),
                'health' => $prebidModule['status'] ?? 'NOT_CONFIGURED',
                'reason' => 'PUBLISHED_LOADER_EXCLUDES_PREBID',
            ],
            'direct_js' => [
                'status' => $published['direct_js'],
                'configured' => $state->directJsEnabled ? 'ON' : 'OFF',
                'site_disabled' => $this->controls->disabled('SITE', $site->id, 'DIRECT_JS'),
                'networks' => data_get($directModule, 'diagnostics.provider_names', []),
                'placements' => (int) data_get($directModule, 'diagnostics.eligible_direct_placements', 0),
                'health' => $directModule['status'] ?? 'NOT_CONFIGURED',
                'reason' => $state->directJsReason,
            ],
            'placement_matrix' => $published['placement_matrix'],
            'reporting' => $reporting,
            'production_config' => $published['production_config'],
        ];
    }
}
