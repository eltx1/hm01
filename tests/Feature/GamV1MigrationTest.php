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

    public function test_connection_detail_limits_recent_operations_without_loading_payloads_or_other_networks(): void
    {
        [, $connection, $actor] = $this->connection(true);
        $other = $this->makeGamConnection($actor->organization, $actor, ['is_primary' => false]);
        $values = [
            'organization_id' => $connection->organization_id, 'service' => 'ReportService',
            'method' => 'getReportJobStatus', 'status' => 'SUCCEEDED',
            'response_payload' => ['private' => 'not-for-the-screen'],
        ];
        for ($i = 0; $i < 22; $i++) {
            $this->travel(1)->seconds();
            $connection->operations()->create(['operation' => 'read-number-'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)] + $values);
        }
        $other->operations()->create(['operation' => 'other-network'] + $values);
        $this->travelBack();

        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.gam.connections.show', $connection))->assertOk()
            ->assertViewHas('connection', fn ($model) => $model->operations->count() === 20
                && ! array_key_exists('response_payload', $model->operations->first()->getAttributes())
                && ! $model->relationLoaded('sites') && $model->sites_count === 0)
            ->assertSee('read-number-21')->assertSee('read-number-02')->assertDontSee('read-number-01')
            ->assertDontSee('other-network')->assertDontSee('not-for-the-screen');
        Http::assertNothingSent();
    }

    public function test_only_exact_network_and_permitted_app_summary_reach_the_admin(): void
    {
        [, $connection, $actor] = $this->connection();
        Http::fakeSequence()
            ->push(['name' => 'networks/123', 'networkCode' => '123'])
            ->push(['reports' => [['name' => 'networks/123/reports/987654321', 'displayName' => 'PRIVATE_REPORT']],
                'totalSize' => 7, 'nextPageToken' => 'PRIVATE_TOKEN'])
            ->push(['applications' => [['name' => 'networks/123/applications/1', 'displayName' => 'SECRET_APP', 'approvalStatus' => 'DRAFT']], 'nextPageToken' => 'next'])
            ->push(['applications' => [
                ['name' => 'networks/123/applications/2', 'approvalStatus' => 'APPROVED', 'appStoreId' => 'store', 'appStores' => ['GOOGLE_PLAY']],
                ['name' => 'networks/123/applications/3', 'archived' => true],
            ]]);
        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.gam.connections.readiness', $connection))
            ->assertRedirect(route('admin.gam.connections.show', $connection))
            ->assertSessionHas('gam_readiness_'.$connection->id, ['rest' => 'READY',
                'reports' => ['status' => 'ACCESSIBLE', 'count' => 7], 'apps' => ['active' => 2, 'unlinked' => 1, 'pending' => 1]]);
        $this->get(route('admin.gam.connections.show', $connection))->assertOk()
            ->assertSee('REST v1 · READY')->assertSee('Missing store link')->assertDontSee('SECRET_APP')
            ->assertSee('Interactive report list · ACCESSIBLE')->assertSee('Available reports · 7')
            ->assertDontSee('987654321')->assertDontSee('PRIVATE_REPORT')->assertDontSee('PRIVATE_TOKEN');
        Http::assertSent(fn ($r) => urldecode($r->url()) === self::ROOT.'/reports?pageSize=1&fields=reports.name,nextPageToken,totalSize');
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_report_list_denial_does_not_change_network_status_or_read_apps_on_a_reporting_only_connection(): void
    {
        [, $connection, $actor] = $this->connection(true);
        Http::fakeSequence()
            ->push(['name' => 'networks/123', 'networkCode' => '123'])
            ->push(['error' => ['message' => 'PRIVATE_DENIAL']], 403);
        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.gam.connections.readiness', $connection))
            ->assertSessionHas('gam_readiness_'.$connection->id, ['rest' => 'READY', 'reports' => ['status' => 'PERMISSION_DENIED']]);
        $this->get(route('admin.gam.connections.show', $connection))->assertOk()
            ->assertSee('Interactive report list · PERMISSION_DENIED')->assertSee('report permissions')
            ->assertDontSee('Available reports')->assertDontSee('PRIVATE_DENIAL');
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET' || str_contains($r->url(), '/applications'));
        $this->assertDatabaseCount('gam_api_operations', 0);
        $this->assertDatabaseCount('report_import_jobs', 0);
    }

    public function test_report_check_rejects_foreign_and_invalid_results_and_never_invents_a_count_for_failures(): void
    {
        [, $connection] = $this->connection(true);
        $page = ['reports' => [['name' => 'networks/123/reports/777']]];
        $invalid = ['status' => 'INVALID_RESPONSE'];
        $cases = [
            ['{}', 200, ['status' => 'EMPTY', 'count' => 0]],
            [['reports' => [], 'totalSize' => 0], 200, ['status' => 'EMPTY', 'count' => 0]],
            [$page, 200, ['status' => 'ACCESSIBLE']],
            [['reports' => [['name' => 'networks/999/reports/777']]], 200, ['status' => 'NETWORK_MISMATCH']],
            [['reports' => [['name' => 'networks/123/reports/777:run']]], 200, $invalid],
            [['reports' => null], 200, $invalid],
            [['totalSize' => 1], 200, $invalid],
            [['nextPageToken' => 'private'], 200, $invalid],
            [$page + ['totalSize' => 0], 200, $invalid],
            [$page + ['totalSize' => '2'], 200, $invalid],
            [$page + ['totalSize' => 2], 200, $invalid],
            [['error' => ['message' => 'private']], 200, $invalid],
            ['[]', 200, $invalid],
            ['not-json', 200, $invalid],
            [['error' => ['details' => [['reason' => 'ACCESS_TOKEN_SCOPE_INSUFFICIENT']]]], 403, ['status' => 'SCOPE_REQUIRED']],
            [[], 429, ['status' => 'RATE_LIMITED']],
            [[], 503, ['status' => 'UNAVAILABLE']],
        ];
        $queue = Http::fakeSequence();
        foreach ($cases as [$body, $status, $expected]) {
            $queue->push(['name' => 'networks/123', 'networkCode' => '123'])->push($body, $status);
            $this->assertSame(['rest' => 'READY', 'reports' => $expected],
                app(GamApiReadiness::class)->inspect($connection, includeReports: true));
        }
        Http::assertSentCount(2 * count($cases));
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

    public function test_report_timeout_does_not_prevent_the_independent_apps_check(): void
    {
        [, $connection] = $this->connection();
        Http::fakeSequence()
            ->push(['name' => 'networks/123', 'networkCode' => '123'])
            ->pushFailedConnection()
            ->push(['applications' => []]);
        $this->assertSame([
            'rest' => 'READY', 'reports' => ['status' => 'UNAVAILABLE'],
            'apps' => ['active' => 0, 'unlinked' => 0, 'pending' => 0],
        ], app(GamApiReadiness::class)->inspect($connection, includeApps: true, includeReports: true));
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
            ->assertSee('https://console.cloud.google.com/home/dashboard?project=123456789')
            ->assertSee('The project number must be')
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

    public function test_comparison_is_a_fixed_hidden_report_and_is_reused(): void
    {
        [, $c, $actor] = $this->connection(true);
        $this->actingAs($actor)->withSession(['two_factor_passed_at' => now()->timestamp])->get(route('admin.gam.connections.show', $c))->assertOk()->assertSee('Compare REST and SOAP');
        $this->post(route('admin.gam.connections.parity', $c))->assertOk()->assertSee('DRY_RUN');
        $api = app()->makeWith(GamRestConnector::class, ['gamConnection' => $c]);
        $this->assertTrue($api->comparisonReport()->dryRun);
        Http::assertNothingSent();
        Http::fake([self::ROOT.'/reports' => Http::response(['name' => 'networks/123/reports/567'])]);
        $this->assertTrue($api->comparisonReport(true)->success);
        $this->assertTrue($api->comparisonReport(true)->duplicate);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->data()['visibility'] === 'HIDDEN'
            && $request->data()['reportDefinition']['dimensions'] === ['AD_UNIT_ID', 'SITE']);
        $this->assertSame('REPORTING_ONLY_ACCOUNT', $api->runReport(['metrics' => ['CLICKS']])->errorCode);
    }

    public function test_parity_detects_a_single_micro_and_never_promotes_absent_rows(): void
    {
        $soap = new \App\Services\Reporting\GamParityRows;
        $rest = new \App\Services\Reporting\GamParityRows;
        $columns = array_map(fn ($name) => 'Column.'.$name, array_keys(\App\Services\Reporting\SiteGamReportMetrics::COLUMNS));
        $day = '2026-12-30';
        $soap->soap("Dimension.DATE,Dimension.AD_UNIT_ID,Dimension.SITE_NAME,".implode(',', $columns)."\n$day,123,www.example.com,9,8,7,1,1000000,4,5\n", $day, 'USD', null);
        $dims = [['intValue' => '123'], ['stringValue' => 'www.example.com']];
        $metrics = array_map(fn ($x) => ['intValue' => (string) $x], [9,8,7,1,1000001,4,5]);
        $rest->rest($dims, $metrics);
        $this->assertStringContainsString('revenue_micros', $soap->compare($rest, '123', 'example.com', $day, [])['details']);
        $this->assertSame('NO ROW ON EITHER', $soap->compare($rest, '123', 'example.com', $day, [[$day,$day]])['status']);
        $this->assertSame('NO ROW ON EITHER', $soap->compare($rest, '124', 'example.com', $day, [])['status']);
        $rest = new \App\Services\Reporting\GamParityRows;
        $this->assertSame('DIFFERENCE', $soap->compare($rest, '123', 'example.com', $day, [])['status']);
        $metrics[4] = ['intValue' => '1000000'];
        $rest->rest($dims, $metrics);
        $this->assertSame('MATCH', $soap->compare($rest, '123', 'example.com', $day, [])['status']);
        $this->expectException(\App\Services\Gam\GamInteractiveReportException::class);
        $rest->rest($dims, $metrics);
    }

    public function test_network_comparison_completes_both_real_parsers_and_does_not_claim_empty_coverage(): void
    {
        [, $c, $actor] = $this->connection(true);
        $date = now('Europe/London')->subDay();
        $d = ['year' => $date->year, 'month' => $date->month, 'day' => $date->day];
        $name = 'networks/123/reports/7';
        $report = GamRestConnector::comparisonRequest($c)['body'] + ['name' => $name];
        $columns = array_map(fn ($name) => 'Column.'.$name, array_keys(\App\Services\Reporting\SiteGamReportMetrics::COLUMNS));
        $csv = "Dimension.DATE,Dimension.AD_UNIT_ID,Dimension.SITE_NAME,".implode(',', $columns)."\n".$date->toDateString().",123,example.com,9,8,7,1,1000000,4,5\n";
        Http::fake([
            self::ROOT.'/reports' => Http::response($report),
            self::ROOT.'/reports/7' => Http::response($report),
            self::ROOT.'/reports/7:run' => Http::response(['name' => 'networks/123/operations/reports/runs/8', 'done' => true,
                'response' => ['reportResult' => $name.'/results/9']]),
            self::ROOT.'/reports/7/results/9:fetchRows*' => Http::response(['totalRowCount' => 1,
                'dateRanges' => [['startDate' => $d, 'endDate' => $d]],
                'rows' => [['dimensionValues' => [['intValue' => '123'], ['stringValue' => 'example.com']],
                    'metricValueGroups' => [['primaryValues' => array_map(fn ($v) => ['intValue' => (string) $v], [9,8,7,1,1000000,4,5])]]]]]),
        ]);
        $client = $this->mock(\App\Services\Reporting\GamAdUnitReportClient::class);
        $client->shouldReceive('call')->times(3)->andReturn(
            ['networkCode' => '123', 'timeZone' => 'Europe/London', 'currencyCode' => 'USD'],
            ['id' => '8'], ['value' => 'COMPLETED']);
        $client->shouldReceive('download')->once()->andReturn($csv);
        $result = app(\App\Services\Reporting\GamNetworkParity::class)->run($c, true);
        $this->assertSame('REVIEW', $result['status']);
        $this->assertSame(0, $result['matched']);
        $this->assertDatabaseCount('daily_reports', 0);
    }

    public function test_rest_precision_is_visible_without_hiding_cent_boundaries_or_blocking_other_sites(): void
    {
        $soap = new \App\Services\Reporting\GamParityRows;
        $rest = new \App\Services\Reporting\GamParityRows;
        $columns = array_map(fn ($name) => 'Column.'.$name, array_keys(\App\Services\Reporting\SiteGamReportMetrics::COLUMNS));
        $day = '2026-12-30';
        $csv = "Dimension.DATE,Dimension.AD_UNIT_ID,Dimension.SITE_NAME,".implode(',', $columns)."\n";
        foreach (['a' => [1.0000003701,1000000], 'b' => [1.0049998,1005000], 'c' => [1.03,1030000],
            'd' => [-0.12345645,-123456], 'e' => [1.000001,1000000]] as $host => [$usd, $micros]) {
            $csv .= "$day,123,$host.test,9,8,7,1,$micros,4,5\n";
            $values = array_map(fn ($v) => ['intValue' => (string) $v], [9,8,7,1,0,4,5]);
            $values[4] = ['doubleValue' => $usd];
            $rest->rest([['intValue' => '123'], ['stringValue' => "$host.test"]], $values);
        }
        $soap->soap($csv, $day, 'USD', null);
        $check = fn ($host) => $soap->compare($rest, '123', "$host.test", $day, []);
        $this->assertSame('SUBMICRO', $check('a')['status']);
        $this->assertStringContainsString('1.0000003701', $check('a')['details']);
        $this->assertSame('DIFFERENCE', $check('b')['status']);
        $this->assertStringContainsString('USD cents', $check('b')['details']);
        $this->assertSame('MATCH', $check('c')['status']);
        $this->assertSame('SUBMICRO', $check('d')['status']);
        $this->assertSame('DIFFERENCE', $check('e')['status']);
    }

    public function test_network_rows_with_empty_sites_or_unknown_units_are_counted_and_isolated(): void
    {
        $soap = new \App\Services\Reporting\GamParityRows;
        $rest = new \App\Services\Reporting\GamParityRows;
        $columns = array_map(fn ($key) => 'Column.'.$key, array_keys(\App\Services\Reporting\SiteGamReportMetrics::COLUMNS));
        $day = '2026-12-30';
        $soap->soap("Dimension.DATE,Dimension.AD_UNIT_ID,Dimension.SITE_NAME,".implode(',', $columns)
            ."\n$day,123,,9,8,7,1,1000000,4,5\n$day,123,a.test,9,8,7,1,1000000,4,5\n", $day, 'USD', null);
        $values = array_map(fn ($v) => ['intValue' => (string) $v], [9,8,7,1,1000000,4,5]);
        $rest->captureRest([['intValue' => '-1'], ['stringValue' => 'a.test']], $values);
        $rest->captureRest([['intValue' => '123'], ['stringValue' => '']], $values);
        $valid = [['stringValue' => '123'], ['stringValue' => 'a.test']];
        $rest->captureRest($valid, $values);
        $this->assertSame(['SITE_EMPTY' => 1], $soap->diagnostics()['issues']);
        $this->assertSame(['received' => 3, 'units' => 1, 'issues' => ['UNIT_intValue' => 1, 'SITE_stringValue' => 1]], $rest->diagnostics());
        $this->assertSame('MATCH', $soap->compare($rest, '123', 'a.test', $day, [])['status']);
        $rest->captureRest($valid, $values);
        $this->assertSame('INVALID ROW', $soap->compare($rest, '123', 'a.test', $day, [])['status']);
        $this->assertSame(1, $rest->diagnostics()['issues']['DUPLICATE_UNIT_SITE']);
    }
}
