<?php

namespace App\Services\Sites;

use App\Enums\ConfigEnvironment;
use App\Models\Site;

final class RecaptchaObservationSummary
{
    public function forSite(Site $site): array
    {
        $settings = $site->servingSettings;
        $number = (int) ($site->siteConfig?->production_version ?? 0);
        $version = $site->siteConfig?->versions?->where('environment', ConfigEnvironment::Production)->firstWhere('version', $number);
        $confirmed = (new SitePublicationSummary)->describe($version?->version, $version?->status?->value,
            $version?->deliveryItem?->status?->value, $number ?: null)['state'] === 'PUBLISHED';

        $published = $confirmed ? $version->payload : null;
        $build = $published['loader']['runtimeBuild'] ?? null;

        return $this->describe((bool) $settings?->recaptcha_observation_enabled,
            $settings?->recaptcha_observation_site_key, $confirmed, $published['recaptchaObservation'] ?? null) + [
                'published_version' => $confirmed ? $number : null,
                'published_readiness' => $this->readiness($published),
                'pinned_build' => is_string($build) && preg_match('/^sha256:[a-f0-9]{64}$/D', $build) ? substr($build, 7, 16) : null,
            ];
    }

    /** Explain the confirmed payload only. This is never an admission decision or a browser result. */
    public function readiness(?array $published): string
    {
        $key = $published['recaptchaObservation']['siteKey'] ?? null;

        return match (true) {
            $published === null => 'UNCONFIRMED',
            ($published['recaptchaObservation']['enabled'] ?? null) !== true => 'OFF',
            ! is_string($key) || ! preg_match('/^[A-Za-z0-9_-]{20,200}$/D', $key) => 'INVALID_SITE_KEY',
            ($published['status'] ?? null) !== 'active' || ($published['immediatePause'] ?? false)
                || ($published['controls']['adServingDisabled'] ?? false) => 'SITE_STOPPED',
            ($published['trafficGate']['enabled'] ?? null) !== true => 'CLOUDFLARE_DISABLED',
            ($published['trafficGate']['readiness'] ?? null) !== 'READY'
                || ($published['trafficGate']['provider'] ?? null) !== 'CLOUDFLARE_TURNSTILE_SERVER_VERIFIED' => 'CLOUDFLARE_NOT_READY',
            default => 'REQUIRES_PASS',
        };
    }

    public function describe(bool $enabled, ?string $siteKey, bool $confirmed, ?array $publicObservation): array
    {
        $publishedEnabled = $confirmed && is_bool($publicObservation['enabled'] ?? null) ? $publicObservation['enabled'] : null;
        $keyMatches = $publishedEnabled === true && is_string($publicObservation['siteKey'] ?? null)
            ? $enabled && $siteKey !== null && $siteKey === $publicObservation['siteKey'] : null;
        $state = match (true) {
            ! $enabled && $publishedEnabled === true => 'DISABLE_PENDING',
            ! $enabled => 'DISABLED',
            ! $confirmed || $publishedEnabled === null => 'NO_PUBLICATION_EVIDENCE',
            $publishedEnabled !== true || $keyMatches !== true => 'UPDATE_PENDING',
            default => 'CONFIGURATION_PUBLISHED',
        };
        $label = match ($state) {
            'DISABLE_PENDING' => 'Disabled in saved settings; published configuration still enables observation',
            'DISABLED' => 'Observation disabled in saved settings',
            'NO_PUBLICATION_EVIDENCE' => 'Enabled in saved settings; publication not confirmed',
            'UPDATE_PENDING' => 'Saved settings differ from confirmed production configuration',
            default => 'Observation configuration published',
        };

        return ['state' => $state, 'label' => $label, 'saved_enabled' => $enabled,
            'site_key_present' => $siteKey !== null && trim($siteKey) !== '', 'published_enabled' => $publishedEnabled,
            'published_key_matches' => $keyMatches];
    }
}
