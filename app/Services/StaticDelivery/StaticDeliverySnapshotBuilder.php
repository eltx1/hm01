<?php

namespace App\Services\StaticDelivery;

use App\Enums\ConfigVersionStatus;
use App\Models\ConfigVersion;
use App\Models\PlatformControl;
use App\Models\SyntheticProbeResult;
use App\Services\StaticDelivery\Data\StaticDeliverySnapshot;
use App\Services\StaticDelivery\Exceptions\StaticDeliveryException;
use App\Services\SupplyChain\SupplyChainArtifactBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class StaticDeliverySnapshotBuilder
{
    // scripts/publisher-loader-source.mjs strips auctions. This also covers archived Loader pins.
    public const PREBID_DISABLED = true;

    public function __construct(
        private readonly CanonicalJson $canonicalJson,
        private readonly PublicPayloadGuard $payloadGuard,
        private readonly StaticPathGuard $pathGuard,
        private readonly SupplyChainArtifactBuilder $supplyChain,
    ) {}

    /** Stable release assets only: configuration and probe timestamps cannot enqueue extra uploads. */
    public function assetFingerprint(): string
    {
        $files = $this->baseAssets();
        ksort($files);

        return $this->hashFiles($files);
    }

    /** @param list<string>|null $selectedPendingVersionIds */
    public function build(?array $selectedPendingVersionIds = null, ?array $confirmedHealth = null): StaticDeliverySnapshot
    {
        $files = array_merge($this->baseAssets(), $this->supplyChain->files());
        $generatedAt = $this->snapshotTimestamp();
        $retention = max(1, (int) config('static-delivery.retention_per_environment', 5));
        $versions = ConfigVersion::withoutGlobalScopes()
            ->with('site:id,public_key')
            ->orderBy('site_id')->orderBy('environment')->orderByDesc('version')
            ->get();
        if ($selectedPendingVersionIds !== null) {
            $confirmedStatuses = [
                ConfigVersionStatus::Deployed,
                ConfigVersionStatus::Published,
                ConfigVersionStatus::RolledBack,
            ];
            $effectiveCeilings = $versions
                ->filter(fn (ConfigVersion $version) => in_array($version->status, $confirmedStatuses, true))
                ->groupBy(fn (ConfigVersion $version) => $version->site_id.'|'.$version->environment->value)
                ->map(fn (Collection $group) => (int) $group->max('version'));
            $versions->whereIn('id', $selectedPendingVersionIds)->each(function (ConfigVersion $version) use ($effectiveCeilings): void {
                $key = $version->site_id.'|'.$version->environment->value;
                $effectiveCeilings->put($key, max((int) $effectiveCeilings->get($key, 0), $version->version));
            });
            $versions = $versions->filter(function (ConfigVersion $version) use ($effectiveCeilings): bool {
                $ceiling = $effectiveCeilings->get($version->site_id.'|'.$version->environment->value);

                return $ceiling !== null && $version->version <= $ceiling;
            });
        }
        $versions = $versions
            ->groupBy(fn (ConfigVersion $version) => $version->site_id.'|'.$version->environment->value);

        $siteManifests = [];
        foreach ($versions as $group) {
            /** @var Collection<int, ConfigVersion> $group */
            $latest = $group->first();
            if (! $latest?->site) {
                continue;
            }
            $siteKey = $this->pathGuard->siteKey($latest->site->public_key);
            $environment = strtolower($latest->environment->value);
            foreach ($group->take($retention) as $version) {
                $this->payloadGuard->validate($version->payload);
                $encoded = $this->canonicalJson->encode($version->payload);
                if (! hash_equals($version->checksum, hash('sha256', $encoded))) {
                    throw new StaticDeliveryException('CHECKSUM_MISMATCH', "Stored configuration checksum mismatch for {$siteKey} v{$version->version}.");
                }
                $path = "configs/{$siteKey}/{$environment}.v{$version->version}.".substr($version->checksum, 0, 16).'.json';
                $files[$this->pathGuard->path($path)] = $encoded;
            }

            $current = $this->canonicalJson->encode($latest->payload);
            $immutablePath = "configs/{$siteKey}/{$environment}.v{$latest->version}.".substr($latest->checksum, 0, 16).'.json';
            $files[$this->pathGuard->path("configs/{$siteKey}/{$environment}.json")] = $current;
            if ($environment === 'production') {
                // The verification frame only needs these fields. It is derived
                // from the same payload in the same snapshot, so it can never
                // authorize a host or gate setting that production.json does not.
                $files[$this->pathGuard->path("configs/{$siteKey}/gate.json")] = $this->canonicalJson->encode(
                    self::trafficGateView(is_array($latest->payload) ? $latest->payload : []),
                );
            }
            $siteManifests[$siteKey]['siteKey'] = $siteKey;
            $siteManifests[$siteKey]['generatedAt'] = $latest->created_at->utc()->toIso8601String();
            $siteManifests[$siteKey]['environments'][$environment] = [
                'version' => $latest->version,
                'path' => '/'.$immutablePath,
                'sha256' => $latest->checksum,
            ];
        }

        foreach ($siteManifests as $siteKey => $manifest) {
            ksort($manifest['environments']);
            $files[$this->pathGuard->path("configs/{$siteKey}/manifest.json")] = $this->canonicalJson->encode($manifest);
        }

        $files['configs/_global/control.json'] = $this->canonicalJson->encode($this->globalControl());
        $files['health/delivery.json'] = $this->canonicalJson->encode($confirmedHealth ?? $this->deliveryHealth());
        ksort($files);
        $manifestHash = $this->hashFiles($files);
        $files['delivery-manifest.json'] = $this->canonicalJson->encode([
            'schemaVersion' => 1,
            'manifestHash' => $manifestHash,
            'generatedAt' => $generatedAt,
            'fileCount' => count($files) + 1,
            'files' => collect($files)->map(fn (string $contents) => hash('sha256', $contents))->all(),
        ]);
        ksort($files);

        $hardLimit = max(1, (int) config('static-delivery.file_budget.hard_limit', 20000));
        $warning = min($hardLimit, max(1, (int) config('static-delivery.file_budget.warning_threshold', 18000)));
        $maxFileBytes = max(1, (int) config('static-delivery.file_budget.max_file_bytes', 26214400));
        foreach ($files as $path => $contents) {
            if (strlen($contents) > $maxFileBytes) {
                throw new StaticDeliveryException('FILE_SIZE_EXCEEDED', "Static file {$path} exceeds the configured Pages file-size limit.");
            }
        }
        if (count($files) > $hardLimit) {
            throw new StaticDeliveryException('FILE_BUDGET_EXCEEDED', 'Static snapshot has '.count($files)." files; configured hard limit is {$hardLimit}.");
        }

        return new StaticDeliverySnapshot(
            files: $files,
            manifestHash: $manifestHash,
            totalBytes: array_sum(array_map('strlen', $files)),
            nearFileBudget: count($files) >= $warning,
        );
    }

    /** @return array<string, string> */
    private function baseAssets(): array
    {
        $loader = $this->readRequired(public_path('assets/hm-loader.min.js'));
        $loaderHash = hash('sha256', $loader);
        $gptDirect = $this->readRequired(public_path('assets/hm-gpt-direct.js'));
        $gptDirectHash = hash('sha256', $gptDirect);
        $isolatedDirect = $this->readRequired(public_path('assets/hm-isolated-direct.js'));
        $isolatedDirectHash = hash('sha256', $isolatedDirect);
        $videoDirect = $this->readRequired(public_path('assets/hm-video-direct.js'));
        $videoDirectHash = hash('sha256', $videoDirect);
        $prebid = $this->readRequired(public_path('assets/prebid/horus-prebid.min.js'));
        $prebidHash = hash('sha256', $prebid);
        $trafficGateHtml = $this->readRequired(public_path('traffic-gate/index.html'));
        $trafficGateJs = $this->readRequired(public_path('assets/traffic-gate/horus-traffic-gate.js'));
        // Ship the small gate runtime in the document: no extra blocking script
        // fetch. Authorize only these exact bytes, never arbitrary inline script.
        if (stripos($trafficGateJs, '</script') !== false) {
            throw new StaticDeliveryException('ASSET_INVALID', 'Traffic Gate runtime cannot be embedded safely.');
        }
        $externalGateTag = '<script src="/assets/traffic-gate/horus-traffic-gate.js?v=2" defer></script>';
        if (substr_count($trafficGateHtml, $externalGateTag) !== 1 || substr_count($trafficGateHtml, '</body>') !== 1) {
            throw new StaticDeliveryException('ASSET_INVALID', 'Traffic Gate document template changed unexpectedly.');
        }
        $trafficGateHtml = str_replace($externalGateTag, '', $trafficGateHtml);
        $trafficGateHtml = str_replace('</body>', '<script data-hm-gate-runtime="/assets/traffic-gate/horus-traffic-gate.js">'.$trafficGateJs.'</script>'."\n</body>", $trafficGateHtml);
        $gateScriptHash = 'sha256-'.base64_encode(hash('sha256', $trafficGateJs, true));

        return [
            'hm-loader.js' => $loader,
            'assets/hm-loader.min.js' => $loader,
            'assets/loader/hm-loader.'.substr($loaderHash, 0, 16).'.min.js' => $loader,
            'assets/hm-gpt-direct.js' => $gptDirect,
            'assets/gpt/hm-gpt-direct.'.substr($gptDirectHash, 0, 16).'.js' => $gptDirect,
            'assets/hm-isolated-direct.js' => $isolatedDirect,
            'assets/direct/hm-isolated-direct.'.substr($isolatedDirectHash, 0, 16).'.js' => $isolatedDirect,
            'assets/hm-video-direct.js' => $videoDirect,
            'assets/video/hm-video-direct.'.substr($videoDirectHash, 0, 16).'.js' => $videoDirect,

            // These content-addressed copies intentionally live outside every
            // prefix managed by pre-Quick static-delivery releases. If the app
            // is rolled back, the old snapshot driver will not delete runtimes
            // still referenced by persisted Quick Monetize configurations.
            'runtime/gpt/hm-gpt-direct.'.substr($gptDirectHash, 0, 16).'.js' => $gptDirect,
            'runtime/direct/hm-isolated-direct.'.substr($isolatedDirectHash, 0, 16).'.js' => $isolatedDirect,
            'runtime/video/hm-video-direct.'.substr($videoDirectHash, 0, 16).'.js' => $videoDirect,
            ...($this->performanceAssets()),
            ...(app(\App\Services\Inventory\LoaderArchiveRegistry::class)->assets()),

            'assets/prebid/horus-prebid.min.js' => $prebid,
            'assets/prebid/horus-prebid.'.substr($prebidHash, 0, 16).'.min.js' => $prebid,
            'assets/prebid/horus-prebid.sha256' => $prebidHash."\n",
            'traffic-gate/index.html' => $trafficGateHtml,
            'assets/traffic-gate/horus-traffic-gate.js' => $trafficGateJs,
            '_headers' => $this->headers($gateScriptHash),
            '_routes.json' => $this->routes(),
            '404.html' => "<!doctype html><meta charset=\"utf-8\"><meta name=\"robots\" content=\"noindex\"><title>Not found</title>\n",
        ];
    }

    private function globalControl(): array
    {
        $records = PlatformControl::query()->where('scope_type', 'PLATFORM')->get()->keyBy('control_key');
        $changedAt = $records->max('changed_at');
        $timestamp = $changedAt ? Carbon::parse($changedAt)->utc() : Carbon::createFromTimestampUTC(0);
        $legacyNativeDisabled = (bool) $records->get('NATIVE_DEMAND')?->is_disabled;
        $controls = [
            'adServingDisabled' => (bool) $records->get('AD_SERVING')?->is_disabled,
            'gamDisabled' => (bool) $records->get('GAM')?->is_disabled,
            // Archived loader pins also consume this control on every boot.
            'prebidDisabled' => self::PREBID_DISABLED,
            'directJsDisabled' => (bool) $records->get('DIRECT_JS')?->is_disabled || $legacyNativeDisabled,
            'nativeDemandDisabled' => $legacyNativeDisabled,
        ];
        if ($records->has('TRAFFIC_GATE')) {
            $controls['trafficGateDisabled'] = (bool) $records->get('TRAFFIC_GATE')?->is_disabled;
        }

        return [
            'schemaVersion' => 2,
            'version' => $timestamp->getTimestampMs(),
            'generatedAt' => $timestamp->toIso8601String(),
            'controls' => $controls,
        ];
    }

    private function snapshotTimestamp(): string
    {
        $configTime = ConfigVersion::withoutGlobalScopes()->max('created_at');
        $controlTime = PlatformControl::query()->max('changed_at');
        $timestamps = array_filter([$configTime, $controlTime]);
        if ($timestamps === []) {
            return Carbon::createFromTimestampUTC(0)->toIso8601String();
        }

        return collect($timestamps)->map(fn ($value) => Carbon::parse($value)->utc())->sortDesc()->first()->toIso8601String();
    }

    private function deliveryHealth(): array
    {
        $latest = SyntheticProbeResult::withoutGlobalScopes()->latest('observed_at')->limit(100)->get()->unique('site_id')->values();

        return [
            'schemaVersion' => 1,
            'status' => $latest->isNotEmpty() && $latest->every(fn ($probe) => $probe->status === 'PASS') ? 'healthy' : 'unknown',
            'probeCount' => $latest->count(),
            'lastObservedAt' => $latest->max('observed_at')?->utc()->toIso8601String(),
        ];
    }

    private function routes(): string
    {
        return $this->canonicalJson->encode([
            'version' => 1,
            'include' => ['/*'],
            'exclude' => ['/traffic-gate/*', '/assets/traffic-gate/*'],
        ]);
    }

    private function headers(string $gateScriptHash): string
    {
        $headers = <<<'HEADERS'
/*
  Access-Control-Allow-Origin: *
  X-Content-Type-Options: nosniff

/hm-loader.js
  Cache-Control: public, max-age=60, stale-while-revalidate=240, no-transform
  Content-Type: application/javascript; charset=utf-8

/assets/loader/*
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/assets/hm-loader.min.js
  Cache-Control: public, max-age=60, stale-while-revalidate=240, no-transform
  Content-Type: application/javascript; charset=utf-8

/assets/hm-gpt-direct.js
  Cache-Control: public, max-age=300, stale-while-revalidate=86400
  Content-Type: application/javascript; charset=utf-8

/assets/gpt/*
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/assets/hm-isolated-direct.js
  Cache-Control: public, max-age=300, stale-while-revalidate=86400
  Content-Type: application/javascript; charset=utf-8

/assets/hm-video-direct.js
  Cache-Control: public, max-age=300, stale-while-revalidate=86400
  Content-Type: application/javascript; charset=utf-8

/assets/video/*
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/assets/direct/*
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/runtime/*
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/assets/prebid/*.min.js
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/javascript; charset=utf-8

/assets/prebid/horus-prebid.min.js
  Cache-Control: public, max-age=300, stale-while-revalidate=86400
  Content-Type: application/javascript; charset=utf-8

/traffic-gate/*
  Cache-Control: public, max-age=300, must-revalidate, no-transform
  Content-Type: text/html; charset=utf-8
  Content-Security-Policy: default-src 'none'; script-src 'self' https://challenges.cloudflare.com; frame-src https://challenges.cloudflare.com; connect-src 'self' https://challenges.cloudflare.com https://siteverify.horusmedia.net; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'none'; object-src 'none'; frame-ancestors https:
  X-Content-Type-Options: nosniff
  X-Robots-Tag: noindex, nofollow

/assets/traffic-gate/*
  Cache-Control: public, max-age=300, must-revalidate
  Content-Type: application/javascript; charset=utf-8
  X-Content-Type-Options: nosniff
  X-Robots-Tag: noindex

/configs/_global/control.json
  Cache-Control: public, max-age=10, must-revalidate, stale-while-revalidate=30
  Content-Type: application/json; charset=utf-8
  X-Robots-Tag: noindex

/configs/*/manifest.json
  Cache-Control: public, max-age=15, must-revalidate, stale-while-revalidate=60
  Content-Type: application/json; charset=utf-8
  X-Robots-Tag: noindex

/configs/*/*.v*.json
  Cache-Control: public, max-age=31536000, immutable
  Content-Type: application/json; charset=utf-8
  X-Robots-Tag: noindex

/configs/*/*.json
  Cache-Control: public, max-age=30, must-revalidate, stale-while-revalidate=60
  Content-Type: application/json; charset=utf-8
  X-Robots-Tag: noindex

/sellers.json
  Cache-Control: public, max-age=300, must-revalidate, stale-while-revalidate=3600
  Content-Type: application/json; charset=utf-8
  X-Content-Type-Options: nosniff

/supply/sellers.json
  Cache-Control: public, max-age=300, must-revalidate, stale-while-revalidate=3600
  Content-Type: application/json; charset=utf-8
  X-Content-Type-Options: nosniff

/supply/*/ads.txt
  Cache-Control: public, max-age=300, must-revalidate, stale-while-revalidate=3600
  Content-Type: text/plain; charset=utf-8
  X-Content-Type-Options: nosniff

/supply/*/*/ads.txt
  Cache-Control: public, max-age=300, must-revalidate, stale-while-revalidate=3600
  Content-Type: text/plain; charset=utf-8
  X-Content-Type-Options: nosniff
HEADERS;

        return str_replace("script-src 'self' https://challenges.cloudflare.com;", "script-src 'self' https://challenges.cloudflare.com '{$gateScriptHash}';", $headers);
    }

    /**
     * Minimal public view read by the Traffic Gate frame: exactly the fields it
     * uses to authorize a parent origin and its gate settings.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function trafficGateView(array $payload): array
    {
        $view = ['schemaVersion' => 1];
        foreach (['siteKey', 'configVersion', 'allowedHostnames', 'trafficGate'] as $key) {
            if (array_key_exists($key, $payload)) {
                $view[$key] = $payload[$key];
            }
        }

        return $view;
    }

    private function performanceAssets(): array
    {
        $files = [];
        foreach (glob(public_path('assets/performance/hm-performance.*.js')) ?: [] as $path) {
            $bytes = $this->readRequired($path);
            $expected = 'hm-performance.'.substr(hash('sha256', $bytes), 0, 16).'.js';
            if (basename($path) !== $expected) throw new StaticDeliveryException('ASSET_INVALID', 'Performance archive content does not match its immutable name.');
            $files['runtime/performance/'.$expected] = $bytes;
        }

        return $files;
    }

    private function readRequired(string $path): string
    {
        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false || $contents === '') {
            throw new StaticDeliveryException('ASSET_MISSING', 'Required compiled static asset is missing: '.basename($path));
        }

        return $contents;
    }

    /** @param array<string, string> $files */
    private function hashFiles(array $files): string
    {
        $context = hash_init('sha256');
        foreach ($files as $path => $contents) {
            hash_update($context, $path."\0".hash('sha256', $contents)."\n");
        }

        return hash_final($context);
    }
}
