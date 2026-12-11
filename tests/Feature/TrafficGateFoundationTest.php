<?php

namespace Tests\Feature;

use App\Enums\ConfigEnvironment;
use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Enums\SiteStatus;
use App\Enums\TrafficGateReadiness;
use App\Enums\TrafficGateSitePolicy;
use App\Enums\TrafficGateSiteState;
use App\Models\AuditLog;
use App\Models\StaticDeliveryItem;
use App\Services\Inventory\SiteConfigPublisher;
use App\Services\Inventory\SiteConfigurationBuilder;
use App\Services\Operations\PlatformControlService;
use App\Services\Settings\GlobalSettingsService;
use App\Services\Settings\TypedSettingsRegistry;
use App\Services\StaticDelivery\PublicPayloadGuard;
use App\Services\StaticDelivery\StaticDeliverySnapshotBuilder;
use App\Services\TrafficGate\TrafficGateConfigurationResolver;
use App\Services\TrafficGate\TrafficGateGlobalSettingsService;
use App\Services\TrafficGate\TrafficGateSiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class TrafficGateFoundationTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private const PASSWORD = 'Task48-Operations-Password!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        config([
            'static-delivery.normal_batch_interval_minutes' => 30,
            'traffic_gate.origin' => 'https://verify.horusmedia.net',
            'traffic_gate.enabled' => false,
            'traffic_gate.site_key' => null,
            'traffic_gate.policy' => 'BALANCED',
            'traffic_gate.initial_wait_ms' => 1500,
            'traffic_gate.max_wait_ms' => 6000,
            'traffic_gate.retry_interval_ms' => 1500,
            'traffic_gate.activity_recovery_enabled' => true,
        ]);
    }

    public function test_default_disabled_global_enable_disable_and_missing_sitekey_readiness(): void
    {
        [$site, $admin] = $this->fixture();
        $resolver = app(TrafficGateConfigurationResolver::class);
        $settings = app(GlobalSettingsService::class);

        $default = $resolver->resolve($site);
        $this->assertFalse($default->enabled);
        $this->assertSame(TrafficGateReadiness::Disabled, $default->readiness);
        $this->assertSame('BALANCED', $default->policy->value);

        $settings->set($admin, 'traffic_gate.enabled', true, 'Task 48 missing key readiness test.');
        $missing = $resolver->resolve($site->refresh());
        $this->assertTrue($missing->enabled);
        $this->assertSame(TrafficGateReadiness::ConfigurationRequired, $missing->readiness);

        $settings->set($admin, 'traffic_gate.site_key', '0x4AAAAA_task48_public_key', 'Task 48 public site key test.');
        $ready = $resolver->resolve($site->refresh());
        $this->assertTrue($ready->enabled);
        $this->assertSame(TrafficGateReadiness::Ready, $ready->readiness);

        $settings->set($admin, 'traffic_gate.enabled', false, 'Task 48 global disable test.');
        $disabled = $resolver->resolve($site->refresh());
        $this->assertFalse($disabled->enabled);
        $this->assertSame(TrafficGateReadiness::Disabled, $disabled->readiness);
    }

    public function test_invalid_gate_origin_never_activates_or_reaches_browser_payload(): void
    {
        [$site, $admin] = $this->fixture();
        $this->configureReadyGlobal($admin);
        config(['traffic_gate.origin' => 'https://third-party.example']);

        $resolver = app(TrafficGateConfigurationResolver::class);
        $this->assertFalse($resolver->validOrigin('https://third-party.example'));
        $resolved = $resolver->resolve($site);

        $this->assertTrue($resolved->enabled);
        $this->assertNull($resolved->gateOrigin);
        $this->assertSame(TrafficGateReadiness::InvalidConfiguration, $resolved->readiness);

        $payload = app(SiteConfigPublisher::class)->preview($site->refresh(), ConfigEnvironment::Production);
        $this->assertTrue($payload['trafficGate']['enabled']);
        $this->assertNull($payload['trafficGate']['gateOrigin']);
        $this->assertSame('INVALID_CONFIGURATION', $payload['trafficGate']['readiness']);
        $this->assertStringNotContainsString('third-party.example', json_encode($payload['trafficGate'], JSON_THROW_ON_ERROR));
    }

    public function test_strict_balanced_and_permissive_policy_resolution(): void
    {
        [$site, $admin] = $this->fixture();
        $settings = app(GlobalSettingsService::class);
        $settings->set($admin, 'traffic_gate.site_key', '0x4AAAAA_task48_policy_key', 'Task 48 public policy test key.');
        $settings->set($admin, 'traffic_gate.enabled', true, 'Task 48 policy resolution enable.');

        foreach (['STRICT', 'BALANCED', 'PERMISSIVE'] as $policy) {
            $settings->set($admin, 'traffic_gate.policy', $policy, 'Task 48 policy preset test.');
            $this->assertSame($policy, app(TrafficGateConfigurationResolver::class)->resolve($site->refresh())->policy->value);
        }
    }

    public function test_site_inherit_enabled_disabled_and_policy_override(): void
    {
        [$site, $admin] = $this->fixture();
        $settings = app(GlobalSettingsService::class);
        $settings->set($admin, 'traffic_gate.site_key', '0x4AAAAA_task48_override_key', 'Task 48 override public key.');
        $resolver = app(TrafficGateConfigurationResolver::class);

        $inherit = $resolver->resolve($site->refresh());
        $this->assertFalse($inherit->enabled);
        $this->assertSame(TrafficGateReadiness::Disabled, $inherit->readiness);

        $site->servingSettings()->update([
            'traffic_gate_state' => TrafficGateSiteState::Enabled,
            'traffic_gate_policy' => TrafficGateSitePolicy::Strict,
        ]);
        $enabled = $resolver->resolve($site->refresh());
        $this->assertTrue($enabled->enabled);
        $this->assertSame('STRICT', $enabled->policy->value);
        $this->assertSame(TrafficGateReadiness::Ready, $enabled->readiness);

        $settings->set($admin, 'traffic_gate.enabled', true, 'Task 48 global enable for site disable test.');
        $site->servingSettings()->update(['traffic_gate_state' => TrafficGateSiteState::Disabled]);
        $disabled = $resolver->resolve($site->refresh());
        $this->assertFalse($disabled->enabled);
        $this->assertSame(TrafficGateReadiness::Disabled, $disabled->readiness);

        $site->servingSettings()->update([
            'traffic_gate_state' => TrafficGateSiteState::Inherit,
            'traffic_gate_policy' => TrafficGateSitePolicy::Permissive,
        ]);
        $this->assertSame('PERMISSIVE', $resolver->resolve($site->refresh())->policy->value);
    }

    public function test_timing_bounds_and_cross_field_relationship_are_enforced(): void
    {
        [, $admin] = $this->fixture();
        $registry = app(TypedSettingsRegistry::class);

        foreach ([
            ['traffic_gate.initial_wait_ms', 499],
            ['traffic_gate.max_wait_ms', 25001],
            ['traffic_gate.retry_interval_ms', 0],
        ] as [$key, $value]) {
            try {
                $registry->normalize($key, $value);
                $this->fail("{$key} should reject {$value}.");
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }

        $settings = app(GlobalSettingsService::class);
        $settings->set($admin, 'traffic_gate.initial_wait_ms', 5000, 'Task 48 upper initial wait bound.');

        $this->expectException(ValidationException::class);
        $settings->set($admin, 'traffic_gate.max_wait_ms', 2000, 'Task 48 invalid cross-field wait relationship.');
    }

    public function test_public_static_payload_is_sanitized_and_existing_serving_configuration_is_unchanged(): void
    {
        [$site, $admin] = $this->fixture();
        $this->configureReadyGlobal($admin);

        $baseline = app(SiteConfigurationBuilder::class)->build($site->refresh(), ConfigEnvironment::Production, 1);
        $payload = app(SiteConfigPublisher::class)->preview($site->refresh(), ConfigEnvironment::Production);

        $this->assertTrue($payload['trafficGate']['enabled']);
        $this->assertSame('CLOUDFLARE_TURNSTILE_SERVER_VERIFIED', $payload['trafficGate']['provider']);
        $this->assertSame('https://verify.horusmedia.net', $payload['trafficGate']['gateOrigin']);
        $this->assertSame('BALANCED', $payload['trafficGate']['policy']);
        $this->assertSame('READY', $payload['trafficGate']['readiness']);
        $this->assertStringNotContainsString('secret', strtolower(json_encode($payload['trafficGate'], JSON_THROW_ON_ERROR)));
        $this->assertStringNotContainsString('credential', strtolower(json_encode($payload['trafficGate'], JSON_THROW_ON_ERROR)));
        app(PublicPayloadGuard::class)->validate($payload);

        foreach (['engines', 'prebid', 'directDemand', 'gpt', 'controls', 'placements'] as $key) {
            // Content, not key order: MySQL JSON columns normalize object key order
            // once standalone Prebid settings are first persisted.
            $this->assertSame($this->canonical($baseline[$key]), $this->canonical($payload[$key]), "Traffic Gate must not change existing {$key} configuration.");
        }

        $this->assertArrayNotHasKey('secret', config('traffic_gate'));
        $this->assertArrayNotHasKey('secret_key', config('traffic_gate'));
    }

    public function test_global_emergency_disable_wins_over_site_enabled_and_is_in_global_static_control(): void
    {
        [$site, $admin] = $this->fixture();
        $this->configureReadyGlobal($admin);
        $site->servingSettings()->update(['traffic_gate_state' => TrafficGateSiteState::Enabled]);

        app(PlatformControlService::class)->set(
            'PLATFORM',
            null,
            'TRAFFIC_GATE',
            true,
            'Task 48 emergency bypass test.',
            $admin,
        );

        $resolved = app(TrafficGateConfigurationResolver::class)->resolve($site->refresh());
        $this->assertFalse($resolved->enabled);
        $this->assertSame(TrafficGateReadiness::Disabled, $resolved->readiness);
        $this->assertTrue(AuditLog::query()->where('event', 'traffic_gate.emergency_disabled')->exists());

        $snapshot = app(StaticDeliverySnapshotBuilder::class)->build();
        $control = json_decode($snapshot->files['configs/_global/control.json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($control['controls']['trafficGateDisabled']);
        $this->assertArrayHasKey('adServingDisabled', $control['controls']);
        $this->assertArrayHasKey('gamDisabled', $control['controls']);
        $this->assertArrayHasKey('prebidDisabled', $control['controls']);
        $this->assertArrayHasKey('directJsDisabled', $control['controls']);
    }

    public function test_global_and_site_changes_publish_normally_and_are_audited(): void
    {
        [$site, $admin] = $this->fixture(active: true);

        app(TrafficGateGlobalSettingsService::class)->set(
            $admin,
            'traffic_gate.site_key',
            '0x4AAAAA_task48_publication_key',
            'Task 48 normal global publication.',
        );
        app(TrafficGateGlobalSettingsService::class)->set(
            $admin,
            'traffic_gate.enabled',
            true,
            'Task 48 normal enable publication.',
        );

        $this->assertTrue(StaticDeliveryItem::withoutGlobalScopes()
            ->where('site_id', $site->id)
            ->where('priority', 'NORMAL')
            ->exists());
        $this->assertFalse(StaticDeliveryItem::withoutGlobalScopes()
            ->where('site_id', $site->id)
            ->where('priority', 'URGENT')
            ->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'traffic_gate.site_key_replaced')->exists());
        $this->assertTrue(AuditLog::query()->where('event', 'traffic_gate.enabled')->exists());

        $version = app(TrafficGateSiteSettingsService::class)->update(
            $site->refresh(),
            TrafficGateSiteState::Enabled,
            TrafficGateSitePolicy::Permissive,
            $admin,
            'Task 48 site override publication.',
        );
        $this->assertNotNull($version);
        $this->assertSame('NORMAL', $version->deliveryItem->priority->value);
        $this->assertTrue(AuditLog::query()->where('event', 'traffic_gate.site_override_changed')->exists());
    }

    public function test_platform_emergency_disable_queues_urgent_static_delivery(): void
    {
        [$site, $admin] = $this->fixture(active: true);
        $this->configureReadyGlobal($admin);

        $this->actingAs($admin)
            ->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.operations.controls'), [
                'scope_type' => 'PLATFORM',
                'scope_id' => null,
                'control_key' => 'TRAFFIC_GATE',
                'is_disabled' => '1',
                'reason' => 'Task 48 production traffic gate incident.',
                'current_password' => self::PASSWORD,
            ])->assertRedirect();

        $urgent = StaticDeliveryItem::withoutGlobalScopes()
            ->where('site_id', $site->id)
            ->where('priority', 'URGENT')
            ->latest('created_at')
            ->first();

        $this->assertNotNull($urgent);
        $this->assertTrue($urgent->available_at->lessThanOrEqualTo(now()));
        $this->assertTrue(AuditLog::query()->where('event', 'traffic_gate.emergency_disabled')->exists());
    }

    /** @return array{0:\App\Models\Site,1:\App\Models\User} */
    public function test_refresh_contract_is_dry_run_by_default_and_idempotent_without_changing_inventory(): void
    {
        [$site, $admin] = $this->fixture(active: true);
        $this->configureReadyGlobal($admin);
        $publisher = app(SiteConfigPublisher::class);
        $publisher->publishActiveProduction($site, $admin);
        $latest = $site->configVersions()->orderByDesc('version')->firstOrFail();
        $payload = $latest->payload;
        $payload['trafficGate']['provider'] = 'CLOUDFLARE_TURNSTILE_CLIENT_ONLY';
        $latest->update(['payload' => $payload]);
        $before = $site->configVersions()->count();
        $this->artisan('traffic-gate:refresh-configs')->assertSuccessful();
        $this->assertSame($before, $site->configVersions()->count());
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $this->assertSame($before + 1, $site->configVersions()->count());
        $next = $site->configVersions()->orderByDesc('version')->firstOrFail()->payload;
        $this->assertSame('CLOUDFLARE_TURNSTILE_SERVER_VERIFIED', $next['trafficGate']['provider']);
        $this->assertEquals($payload['placements'], $next['placements']);
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $this->assertSame($before + 1, $site->configVersions()->count());
    }

    public function test_refresh_republishes_sites_whose_authorized_hostnames_gained_the_www_counterpart(): void
    {
        [$site, $admin] = $this->fixture(active: true);
        $this->configureReadyGlobal($admin);
        app(SiteConfigPublisher::class)->publishActiveProduction($site, $admin);
        $latest = $site->configVersions()->orderByDesc('version')->firstOrFail();
        $payload = $latest->payload;
        // A config published before www counterparts were authorized.
        $payload['allowedHostnames'] = [$site->primary_domain];
        $latest->update(['payload' => $payload]);
        $before = $site->configVersions()->count();
        $this->artisan('traffic-gate:refresh-configs')->assertSuccessful();
        $this->assertSame($before, $site->configVersions()->count());
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $this->assertSame($before + 1, $site->configVersions()->count());
        $next = $site->configVersions()->orderByDesc('version')->firstOrFail()->payload;
        $this->assertContains($site->primary_domain, $next['allowedHostnames']);
        $this->assertContains('www.'.preg_replace('/^www\./', '', $site->primary_domain), $next['allowedHostnames']);
        $this->assertEquals($payload['placements'], $next['placements']);
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $this->assertSame($before + 1, $site->configVersions()->count(), 'idempotent once current');
    }

    public function test_fifteen_second_default_and_persisted_upgrade_reconcile_static_configs_without_inventory_changes(): void
    {
        $defaults = require config_path('traffic_gate.php');
        $this->assertSame(25000, $defaults['max_wait_ms']);
        [$site, $admin] = $this->fixture(active: true);
        $this->configureReadyGlobal($admin);
        $settings = app(GlobalSettingsService::class);
        $settings->set($admin, 'traffic_gate.max_wait_ms', 10000, 'Previous default.');
        app(SiteConfigPublisher::class)->publishActiveProduction($site, $admin);
        $before = $site->configVersions()->orderByDesc('version')->firstOrFail()->payload;
        $count = $site->configVersions()->count();
        $migration = require database_path('migrations/2026_10_08_220000_extend_default_traffic_gate_wait.php');
        $migration->up();
        $this->assertSame(15000, $settings->get('traffic_gate.max_wait_ms'));
        $auditCount = AuditLog::query()->where('event', 'traffic_gate.timings_changed')->count();
        $migration->up();
        $this->assertSame($auditCount, AuditLog::query()->where('event', 'traffic_gate.timings_changed')->count());
        $this->artisan('traffic-gate:refresh-configs')->assertSuccessful();
        $this->assertSame($count, $site->configVersions()->count());
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $after = $site->configVersions()->orderByDesc('version')->firstOrFail()->payload;
        $this->assertSame(15000, $after['trafficGate']['timings']['maxWaitMs']);
        $this->assertSame('CLOUDFLARE_TURNSTILE_SERVER_VERIFIED', $after['trafficGate']['provider']);
        $this->assertSame($before['placements'], $after['placements']);
        $this->assertSame($before['trafficGate']['timings']['initialWaitMs'], $after['trafficGate']['timings']['initialWaitMs']);
        $this->assertSame($before['trafficGate']['timings']['retryIntervalMs'], $after['trafficGate']['timings']['retryIntervalMs']);
        $this->artisan('traffic-gate:refresh-configs', ['--apply' => true])->assertSuccessful();
        $this->assertSame($count + 1, $site->configVersions()->count());
    }

    public function test_deadline_migration_preserves_custom_values_and_absent_overrides(): void
    {
        [, $admin] = $this->fixture();
        $settings = app(GlobalSettingsService::class);
        $migration = require database_path('migrations/2026_10_08_220000_extend_default_traffic_gate_wait.php');
        $migration->up();
        $this->assertDatabaseMissing('global_settings', ['key' => 'traffic_gate.max_wait_ms']);
        foreach ([6000, 12000, 15000] as $custom) {
            $settings->set($admin, 'traffic_gate.max_wait_ms', $custom, 'Custom deadline.');
            $migration->up();
            $migration->down();
            $this->assertSame($custom, $settings->get('traffic_gate.max_wait_ms'));
        }
    }

    public function test_canonical_origin_rejects_components_the_browser_rejects(): void
    {
        $resolver = app(TrafficGateConfigurationResolver::class);
        foreach (['?x=1', '#fragment', ':8443', ':443', '/path', '/?x=1'] as $suffix) {
            $this->assertFalse($resolver->validOrigin('https://verify.horusmedia.net'.$suffix));
        }
        $this->assertFalse($resolver->validOrigin('https://u:p@verify.horusmedia.net'));
        $this->assertFalse($resolver->validOrigin('HTTPS://VERIFY.HORUSMEDIA.NET'));
        $this->assertTrue($resolver->validOrigin('https://verify.horusmedia.net'));
        $this->assertTrue($resolver->validOrigin('https://verify.horusmedia.net/'));
    }

    public function test_twenty_five_second_migration_is_audited_idempotent_and_preserves_custom_settings(): void
    {
        [$site, $admin] = $this->fixture();
        $settings = app(GlobalSettingsService::class);
        $migration = require database_path('migrations/2026_11_12_130000_extend_traffic_gate_wait_to_twenty_five_seconds.php');
        $migration->up();
        $this->assertDatabaseMissing('global_settings', ['key' => 'traffic_gate.max_wait_ms']);
        foreach ([6000, 12000, 20000, 25000] as $custom) {
            $settings->set($admin, 'traffic_gate.max_wait_ms', $custom, 'Preserve custom timeout.');
            $migration->up();
            $this->assertSame($custom, $settings->get('traffic_gate.max_wait_ms'));
        }
        $settings->set($admin, 'traffic_gate.max_wait_ms', 15000, 'Upgrade previous default.');
        $migration->up();
        $this->assertSame(25000, $settings->get('traffic_gate.max_wait_ms'));
        $payload = app(TrafficGateConfigurationResolver::class)->resolve($site)->toPublicArray();
        $this->assertSame(15000, $payload['timings']['maxWaitMs']);
        $this->assertSame(25000, $payload['timings']['attemptWaitMs']);
        $auditCount = AuditLog::query()->where('event', 'traffic_gate.timings_changed')->count();
        $migration->up();
        $this->assertSame($auditCount, AuditLog::query()->where('event', 'traffic_gate.timings_changed')->count());
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function fixture(bool $active = false): array
    {
        $horusOrganization = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $admin = $this->makeUser($horusOrganization, RoleName::SuperAdmin, [
            'password' => Hash::make(self::PASSWORD),
            'email_verified_at' => now(),
        ]);
        $publisherUser = $this->makeUser(
            $this->makeOrganization(OrganizationType::Publisher, 'Task 48 Publisher'),
            RoleName::PublisherAdmin,
        );
        $publisher = $this->makePublisherFor($publisherUser);
        $site = $this->makeSiteFor($publisher, $publisherUser);

        if ($active) {
            $site->update(['status' => SiteStatus::Active]);
        }

        return [$site->refresh(), $admin];
    }

    private function configureReadyGlobal(\App\Models\User $admin): void
    {
        $settings = app(GlobalSettingsService::class);
        $settings->set($admin, 'traffic_gate.site_key', '0x4AAAAA_task48_ready_key', 'Task 48 ready public site key.');
        $settings->set($admin, 'traffic_gate.enabled', true, 'Task 48 ready global enable.');
    }
}
