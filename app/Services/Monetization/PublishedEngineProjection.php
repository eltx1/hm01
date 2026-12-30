<?php

namespace App\Services\Monetization;

use App\Enums\ConfigEnvironment;
use App\Models\ConfigVersion;
use App\Models\Site;
use App\Services\Operations\PlatformControlService;
use App\Services\Sites\SitePublicationSummary;
use App\Services\StaticDelivery\StaticDeliverySnapshotBuilder;

/** Read-only eligibility from confirmed static configuration and platform controls. Never an ad request or impression. */
final class PublishedEngineProjection
{
    public function __construct(
        private readonly SitePublicationSummary $publication,
        private readonly PlatformControlService $controls,
    ) {}

    public function forSite(Site $site, ?ConfigVersion $latest): array
    {
        $config = $site->siteConfig;
        if ($latest && ($latest->site_id !== $site->id || $latest->organization_id !== $site->organization_id
            || $latest->site_config_id !== $config?->id || $latest->environment !== ConfigEnvironment::Production)) {
            $latest = null;
        }
        $number = (int) ($config?->production_version ?? 0);
        $version = null;
        if ($number > 0) {
            $version = $latest?->version === $number ? $latest : $config->versions()
                ->where('organization_id', $site->organization_id)->where('site_id', $site->id)
                ->where('environment', ConfigEnvironment::Production->value)
                ->where('version', $number)->with('deliveryItem')->first();
        }

        $confirmed = $version && ! $version->rolled_back_at && $this->publication->describe(
            $version->version, $version->status->value, $version->deliveryItem?->status?->value, $number,
        )['state'] === 'PUBLISHED';
        $payload = $confirmed ? (array) $version->payload : [];
        $master = ($payload['status'] ?? null) === 'active' && ! ($payload['immediatePause'] ?? false)
            && ! $this->blocked($payload, 'AD_SERVING', 'adServingDisabled');
        $gam = $master && ! $this->blocked($payload, 'GAM', 'gamDisabled');
        $direct = $master && ! $this->blocked($payload, 'DIRECT_JS', 'directJsDisabled', 'directDemandDisabled')
            && ! $this->blocked($payload, 'NATIVE_DEMAND', 'nativeDemandDisabled');

        $demand = $payload['directDemand'] ?? $payload['nativeDemand'] ?? [];
        $matrix = [];
        foreach ($payload['placements'] ?? [] as $placement) {
            $code = (string) ($placement['code'] ?? '');
            $renderer = $placement['renderer'] ?? 'NONE';
            $conflict = ($placement['rendererConflict'] ?? false) || $renderer === 'CONFLICT';
            $unsupported = StaticDeliverySnapshotBuilder::PREBID_DISABLED && $renderer === 'PREBID_STANDALONE';
            $eligible = $master && ! $conflict && ! $unsupported
                && ($placement['enabled'] ?? false) === true && ($placement['status'] ?? null) === 'active';
            $hasPath = filled($placement['adUnitPath'] ?? null);
            $gamSlot = $eligible && $gam && $hasPath;
            $entry = $demand['placements'][$code] ?? [];
            $hasDemand = $eligible && $direct && (! $hasPath || $gamSlot)
                && ($demand['enabled'] ?? false) && ($entry['enabled'] ?? false);
            $providers = $hasDemand ? collect($entry['candidates'] ?? [])
                ->filter(fn ($candidate) => is_array($candidate) && $this->directCandidate($candidate))
                ->map(fn (array $candidate) => $candidate['network'] ?? 'Direct JS')
                ->unique()->values()->all() : [];
            $house = $hasDemand && ! empty($entry['house']);
            $matrix[] = [
                'placement' => $code,
                'name' => $placement['name'] ?? $code,
                'gam' => $gamSlot ? 'ON' : 'OFF',
                'prebid' => 'OFF',
                'direct_js' => $providers === [] ? 'OFF' : ($gamSlot ? 'Fallback · ' : '').implode(', ', $providers),
                'renderer' => $renderer,
                'status' => match (true) {
                    $conflict => 'CONFLICT',
                    $unsupported => 'UNAVAILABLE',
                    $gamSlot || $providers !== [] || $house => 'ELIGIBLE',
                    default => 'DISABLED',
                },
            ];
        }

        return [
            'master' => ! $confirmed ? 'UNKNOWN' : ($master ? 'ON' : 'OFF'),
            'gam' => ! $confirmed ? 'UNKNOWN' : (collect($matrix)->contains('gam', 'ON') ? 'ON' : 'OFF'),
            'prebid' => 'OFF',
            'direct_js' => ! $confirmed ? 'UNKNOWN' : (collect($matrix)->contains(fn ($row) => $row['direct_js'] !== 'OFF') ? 'ON' : 'OFF'),
            'placement_matrix' => $matrix,
            'production_config' => [
                'version' => $confirmed ? $version->version : null,
                'status' => $confirmed ? $version->status->value : null,
                'published_at' => $confirmed ? $version->published_at?->toIso8601String() : null,
                'latest_version' => $latest?->version,
                'latest_status' => $latest?->status?->value,
            ],
        ];
    }

    /** Mirror the published Loader's directCandidates filter, including isolated tags. */
    private function directCandidate(array $candidate): bool
    {
        $tag = $candidate['tag'] ?? null;
        if (($candidate['gamManaged'] ?? false) || ! is_array($tag)) {
            return false;
        }
        if (($tag['executionMode'] ?? '') === 'ISOLATED_IFRAME') {
            return ! empty($tag['isolation']['html']) && ! empty($tag['isolation']['csp']);
        }

        return (is_array($tag['scripts'] ?? null) && $tag['scripts'] !== []) || ! empty($tag['scriptUrl']);
    }

    private function blocked(array $payload, string $control, string ...$flags): bool
    {
        $values = array_key_exists('controls', $payload) ? $payload['controls'] : [];
        if (! is_array($values) || $this->controls->disabled('PLATFORM', null, $control)) {
            return true;
        }

        foreach ($flags as $flag) {
            if (array_key_exists($flag, $values) && $values[$flag] !== false) {
                return true;
            }
        }

        return false;
    }
}
