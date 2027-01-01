<?php

namespace App\Services\Gam;

use App\Services\Gam\Exceptions\GamTransportException;

final class GamSoapVersionResolver
{
    /**
     * The newest generated SOAP version installed by the Composer-locked
     * official library. Upgrading the library is the only step needed to move
     * every GAM call (reports included) to Google's newest API version.
     *
     * GAM_SOAP_VERSION_OVERRIDE is an emergency rollback of one step: it is
     * honoured only while it names the newest or the previous installed
     * version. A forgotten override can therefore never keep Horus on a
     * version Google has deprecated, and an override whose version a library
     * upgrade removed never stops reporting.
     */
    public function resolve(): string
    {
        $versions = $this->installedVersions();
        if ($versions === []) {
            throw new GamTransportException(
                'No generated Google Ad Manager SOAP API version is installed.',
                'SOAP_LIBRARY_VERSION_MISSING',
            );
        }

        $override = $this->override();

        return $override !== null && $this->overrideStatus($override, $versions) === 'APPLIED' ? $override : $versions[0];
    }

    /**
     * Operator-facing state of the rollback setting: NONE, APPLIED, or IGNORED
     * (a version that is not installed or is older than the previous one).
     */
    public function overrideState(): string
    {
        $override = $this->override();

        return $override === null ? 'NONE' : $this->overrideStatus($override, $this->installedVersions());
    }

    public function override(): ?string
    {
        $override = trim((string) config('gam.soap.version_override', ''));

        return $override === '' ? null : $override;
    }

    /** @param list<string> $versions */
    private function overrideStatus(string $override, array $versions): string
    {
        $sunset = config('gam.soap.sunsets.'.$override);

        return in_array($override, array_slice($versions, 0, 2), true)
            && (! $sunset || now('UTC')->toDateString() < $sunset) ? 'APPLIED' : 'IGNORED';
    }

    /** @return list<string> */
    public function installedVersions(): array
    {
        $root = base_path('vendor/googleads/googleads-php-lib/src/Google/AdsApi/AdManager');
        $versions = [];
        foreach (glob($root.'/v*', GLOB_ONLYDIR) ?: [] as $directory) {
            $version = basename($directory);
            if (preg_match('/^v\d{6}$/', $version) === 1
                && class_exists("Google\\AdsApi\\AdManager\\{$version}\\ServiceFactory")) {
                $versions[] = $version;
            }
        }
        rsort($versions, SORT_STRING);

        return $versions;
    }

    public function namespaceFor(string $version): string
    {
        return "Google\\AdsApi\\AdManager\\{$version}";
    }
}
