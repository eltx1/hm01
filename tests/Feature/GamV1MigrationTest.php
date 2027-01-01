<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\RoleName;
use App\Services\Gam\GamApiReadiness;
use App\Services\Gam\GamCapabilityRegistry;
use App\Services\Gam\GamConnectorManager;
use App\Services\Gam\GamRestConnector;
use App\Services\Gam\GamSoapVersionResolver;
use App\Services\Gam\GamV1Payload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\Concerns\InteractsWithGam;
use Tests\Concerns\InteractsWithIdentity;
use Tests\TestCase;

class GamV1MigrationTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, RefreshDatabase;

    private const ROOT = GamRestConnector::API_ROOT.'/networks/123';

    private function connection(bool $reporting = false): array
    {
        Http::preventStrayRequests();
        $this->seedIdentity();
        $org = $this->makeOrganization(OrganizationType::HorusMedia);
        $actor = $this->makeUser($org, RoleName::SuperAdmin);
        $connection = $this->makeGamConnection($org, $actor, [
            'network_code' => '123', 'dry_run_default' => false, 'is_reporting_only' => $reporting,
        ]);
        $cacheKey = 'gam:oauth:'.hash('sha256', $connection->id.'|'.$connection->credential->rotated_at->timestamp);
        Cache::put($cacheKey, Crypt::encryptString('fixture-only'), 60);

        return [app(GamConnectorManager::class)->for($connection), $connection, $actor];
    }

    public function test_only_exact_network_and_permitted_app_summary_reach_the_admin(): void
    {
        [, $connection, $actor] = $this->connection();
        Http::fakeSequence()
            ->push(['name' => 'networks/123', 'networkCode' => '123'])
            ->push(['applications' => [['name' => 'networks/123/applications/1', 'displayName' => 'SECRET_APP', 'approvalStatus' => 'DRAFT']], 'nextPageToken' => 'next'])
            ->push(['applications' => [
                ['name' => 'networks/123/applications/2', 'approvalStatus' => 'APPROVED', 'appStoreId' => 'store', 'appStores' => ['GOOGLE_PLAY']],
                ['name' => 'networks/123/applications/3', 'archived' => true],
            ]]);
        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.gam.connections.readiness', $connection))
            ->assertRedirect(route('admin.gam.connections.show', $connection))
            ->assertSessionHas('gam_readiness_'.$connection->id, ['rest' => 'READY', 'apps' => ['active' => 2, 'unlinked' => 1, 'pending' => 1]]);
        $this->get(route('admin.gam.connections.show', $connection))->assertOk()->assertSee('REST v1 · READY')->assertSee('Missing store link')->assertDontSee('SECRET_APP');
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_network_mismatch_and_disabled_project_are_not_ready_and_reporting_only_never_reads_apps(): void
    {
        [, $connection] = $this->connection(true);
        Http::fakeSequence()
            ->push(['name' => 'networks/123', 'networkCode' => '999'])
            ->push(['error' => ['details' => [['reason' => 'SERVICE_DISABLED']], 'message' => 'raw provider text']], 403)
            ->push(['name' => 'networks/123', 'networkCode' => '123']);
        foreach (['NETWORK_MISMATCH', 'SERVICE_DISABLED', 'READY'] as $status) {
            $this->assertSame(['rest' => $status], app(GamApiReadiness::class)->inspect($connection, true));
        }
        Http::assertSentCount(3);
    }

    public function test_disabled_api_links_only_the_typed_project_for_setup_and_keeps_audits_anonymous(): void
    {
        [, $connection, $actor] = $this->connection(true);
        $detail = ['@type' => 'type.googleapis.com/google.rpc.ErrorInfo', 'domain' => 'googleapis.com',
            'reason' => 'SERVICE_DISABLED', 'metadata' => [
                'consumer' => 'projects/123456789', 'service' => 'admanager.googleapis.com',
                'activationUrl' => 'https://invalid.example/ignore-me',
            ]];
        $error = fn ($details) => ['error' => ['message' => 'raw-message', 'details' => [['locale' => 'en'], $details]]];
        $queue = Http::fakeSequence()->push($error($detail), 403)->push($error($detail), 403);
        foreach ([['metadata' => ['service' => 'other.googleapis.com']], ['domain' => 'other.example'],
            ['metadata' => ['consumer' => 'projects/12345&scope=write']], ['@type' => 'other']] as $bad) {
            $queue->push($error(array_replace_recursive($detail, $bad)), 403);
        }
        $probe = app(GamApiReadiness::class);
        $this->assertSame(['rest' => 'SERVICE_DISABLED'], $probe->inspect($connection));
        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.gam.connections.readiness', $connection))
            ->assertSessionHas('gam_readiness_'.$connection->id, ['rest' => 'SERVICE_DISABLED', 'project' => '123456789']);
        $this->get(route('admin.gam.connections.show', $connection))->assertOk()
            ->assertSee('https://console.cloud.google.com/apis/library/admanager.googleapis.com?project=123456789')
            ->assertDontSee('invalid.example')->assertDontSee('raw-message');
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(['rest' => 'SERVICE_DISABLED'], $probe->inspect($connection, includeSetup: true));
        }
        Http::assertSentCount(6);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_scheduled_line_keeps_integer_money_scope_and_caps_and_patches_only_mutable_fields(): void
    {
        [$api] = $this->connection();
        $line = [
            'name' => 'Scheduled A', 'orderId' => '88', 'lineItemType' => 'STANDARD', 'costType' => 'CPM',
            'costPerUnit' => ['currencyCode' => 'USD', 'microAmount' => 1245678],
            'primaryGoal' => ['goalType' => 'LIFETIME', 'unitType' => 'IMPRESSIONS', 'units' => 8000],
            'creativePlaceholders' => [['size' => ['width' => 320, 'height' => 50, 'isAspectRatio' => false]]],
            'startDateTime' => now()->addDay()->toIso8601String(), 'endDateTime' => now()->addDays(3)->toIso8601String(),
            'targeting' => [
                'inventoryTargeting' => ['targetedAdUnits' => [['adUnitId' => '55', 'includeDescendants' => false]]],
                'geoTargeting' => ['targetedLocations' => [['id' => '77']]],
                'technologyTargeting' => ['deviceCategoryTargeting' => ['targetedDeviceCategories' => [['id' => '4']]]],
            ],
            'frequencyCaps' => [['maxImpressions' => 5, 'numTimeUnits' => 3, 'timeUnit' => 'DAY']],
        ];
        Http::fake([self::ROOT.'/lineItems*' => Http::response(['name' => 'networks/123/lineItems/99'])]);
        $this->assertSame('99', $api->createLineItem($line)->data['id']);
        $this->assertTrue($api->updateLineItem(['id' => '99'] + $line)->success);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r->url() === self::ROOT.'/lineItems'
            && $r['rate'] === ['currencyCode' => 'USD', 'units' => '1', 'nanos' => 245678000]
            && $r['goal']['units'] === '8000' && $r['creativePlaceholders'][0]['size']['sizeType'] === 'PIXEL'
            && $r['order'] === 'networks/123/orders/88' && $r['frequencyCaps'][0]['timeAmount'] === '3'
            && $r['targeting']['inventoryTargeting']['targetedAdUnits'][0] === ['adUnit' => 'networks/123/adUnits/55', 'includeDescendants' => false]
            && $r['targeting']['geoTargeting']['targetedGeos'] === ['networks/123/geoTargets/77']
            && $r['targeting']['technologyTargeting']['deviceCategoryTargeting']['targetedCategories'] === ['networks/123/deviceCategories/4']);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && str_starts_with($r->url(), self::ROOT.'/lineItems/99?updateMask=')
            && ! isset($r['order']) && ! isset($r['creativeRotationType']));
        $line['targeting']['inventoryTargeting']['excludedAdUnits'] = [['adUnitId' => '44']];
        $this->assertFalse(GamV1Payload::supports('createLineItem', $line));
        Http::assertSentCount(2);
    }

    public function test_status_operations_and_reports_cannot_cross_networks_or_bypass_reporting_permission(): void
    {
        [$api] = $this->connection(true);
        Http::fake();
        $this->assertSame('REPORTING_ONLY_ACCOUNT', $api->createCompany(['name' => 'Test', 'type' => 'ADVERTISER'], ['write' => false])->errorCode);
        $this->assertSame('REPORTING_ONLY_ACCOUNT', $api->runReport(['metrics' => ['IMPRESSIONS']])->errorCode);
        foreach (['networks/999/reports/77', 'networks/123/orders/2', '2?x=1', '../11'] as $bad) {
            try {
                $api->runReport(['name' => $bad]);
                $this->fail('Malformed report path');
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('resource', $e->getMessage());
            }
        }
        $this->assertTrue($api->runReport(['name' => 'networks/123/reports/7'], ['dry_run' => true])->dryRun);
        Http::assertNothingSent();
    }

    public function test_ambiguous_write_is_not_replayed_and_legacy_filters_cannot_be_broadened(): void
    {
        [$api] = $this->connection();
        Http::fakeSequence()->push(['error' => ['status' => 'UNAVAILABLE']], 503)->push([])->push([]);
        $this->assertFalse($api->createCompany(['name' => 'Campaign', 'type' => 'ADVERTISER'])->success);
        $statement = ['query' => 'WHERE id = :id', 'values' => [['key' => 'id', 'value' => ['__type' => 'NumberValue', 'value' => '17']]]];
        $this->assertTrue($api->pauseLineItem($statement)->success);
        $this->assertTrue($api->resumeLineItem($statement)->success);
        foreach (['batchPause', 'batchResume'] as $action) {
            Http::assertSent(fn ($r) => $r->url() === self::ROOT.'/lineItems:'.$action && $r['names'] === ['networks/123/lineItems/17']);
        }
        $statement['query'] .= ' AND status = :status';
        $this->assertSame(GamCapabilityRegistry::SOAP, (new GamCapabilityRegistry)->transportFor('pauseLineItem', $statement));
        Http::assertSentCount(3);
    }

    public function test_interactive_create_and_run_use_distinct_idempotency_and_empty_object(): void
    {
        [$api] = $this->connection();
        Http::fakeSequence()->push(['name' => 'networks/123/reports/89'])->push(['name' => 'networks/123/operations/reports/runs/5']);
        $definition = ['reportType' => 'HISTORICAL', 'dimensions' => ['DATE'], 'metrics' => ['IMPRESSIONS'], 'dateRange' => ['relative' => 'YESTERDAY']];
        foreach ([false, true] as $duplicate) {
            $response = $api->runReport($definition, ['idempotency_key' => 'report-1']);
            $this->assertSame($duplicate, $response->duplicate);
            $this->assertSame('networks/123/operations/reports/runs/5', $response->data['name']);
        }
        Http::assertSent(fn ($r) => $r->url() === self::ROOT.'/reports' && $r['reportDefinition'] === $definition);
        Http::assertSent(fn ($r) => $r->url() === self::ROOT.'/reports/89:run' && $r->body() === '{}');
        Http::assertSentCount(2);
    }

    public function test_expired_rollback_is_ignored_even_when_still_installed(): void
    {
        $versions = new GamSoapVersionResolver;
        [$latest, $previous] = $versions->installedVersions();
        config(['gam.soap.version_override' => $previous, 'gam.soap.sunsets.'.$previous => '2027-01-01']);
        $this->travelTo(now('UTC')->setDate(2027, 1, 1)->startOfDay());
        $this->assertSame('IGNORED', $versions->overrideState());
        $this->assertSame($latest, $versions->resolve());
    }
}
