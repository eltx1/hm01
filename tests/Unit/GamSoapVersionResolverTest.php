<?php

namespace Tests\Unit;

use App\Services\Gam\GamSoapVersionResolver;
use Tests\TestCase;

/**
 * Versions are read from the installed official library, never hard-coded, so
 * these tests keep holding after every library upgrade.
 */
class GamSoapVersionResolverTest extends TestCase
{
    private function installed(): array
    {
        $versions = app(GamSoapVersionResolver::class)->installedVersions();
        $this->assertGreaterThanOrEqual(3, count($versions), 'The official library ships several supported SOAP versions.');

        return $versions;
    }

    public function test_installed_versions_are_newest_first_and_loadable(): void
    {
        $versions = $this->installed();
        $sorted = $versions;
        rsort($sorted, SORT_STRING);

        $this->assertSame($sorted, $versions);
        foreach ($versions as $version) {
            $this->assertMatchesRegularExpression('/^v\d{6}$/', $version);
            $this->assertTrue(class_exists("Google\\AdsApi\\AdManager\\{$version}\\ServiceFactory"));
        }
    }

    public function test_without_override_the_newest_installed_version_is_used(): void
    {
        $versions = $this->installed();
        config(['gam.soap.version_override' => null]);
        $resolver = app(GamSoapVersionResolver::class);

        $this->assertSame($versions[0], $resolver->resolve());
        $this->assertSame('NONE', $resolver->overrideState());

        config(['gam.soap.version_override' => '   ']);
        $this->assertSame($versions[0], $resolver->resolve());
        $this->assertSame('NONE', $resolver->overrideState());
    }

    public function test_override_rolls_back_one_version_only(): void
    {
        $versions = $this->installed();
        $resolver = app(GamSoapVersionResolver::class);

        config(['gam.soap.version_override' => $versions[1]]);
        $this->assertSame($versions[1], $resolver->resolve());
        $this->assertSame('APPLIED', $resolver->overrideState());

        config(['gam.soap.version_override' => $versions[0]]);
        $this->assertSame($versions[0], $resolver->resolve());
        $this->assertSame('APPLIED', $resolver->overrideState());
    }

    public function test_a_forgotten_override_on_an_older_version_cannot_pin_a_deprecated_version(): void
    {
        $versions = $this->installed();
        $resolver = app(GamSoapVersionResolver::class);

        config(['gam.soap.version_override' => end($versions)]);

        $this->assertSame($versions[0], $resolver->resolve());
        $this->assertSame('IGNORED', $resolver->overrideState());
    }

    public function test_an_override_removed_by_a_library_upgrade_does_not_stop_gam_calls(): void
    {
        $versions = $this->installed();
        $resolver = app(GamSoapVersionResolver::class);

        foreach (['v199901', 'v999912', 'latest', '../v1'] as $override) {
            config(['gam.soap.version_override' => $override]);
            $this->assertSame($versions[0], $resolver->resolve(), $override);
            $this->assertSame('IGNORED', $resolver->overrideState(), $override);
        }
    }
}
