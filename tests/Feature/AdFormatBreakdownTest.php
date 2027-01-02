<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Enums\RoleName;
use App\Models\DailyReport;
use App\Models\GamConnection;
use App\Models\ReportDimension;
use App\Models\SiteGamAdFormatReport;
use App\Models\SiteGamReportBinding;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\GamSoapPayloadHydrator;
use App\Services\Gam\GamSoapVersionResolver;
use App\Services\Reporting\AdFormatBreakdownService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Reporting\SiteGamAdFormatSynchronizer;
use App\Services\Reporting\SiteGamReportMetrics;
use App\Services\Reporting\SiteGamReportingService;
use Carbon\CarbonImmutable;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\InteractsWithGam;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class AdFormatBreakdownTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private const DAY = '2026-09-20';

    private object $google;

    /** Rows Google returns for the ad format report: [date, site, format name, requests, matched, impressions, clicks, revenue micros]. */
    private array $formatRows = [];

    /** Country / device rows Google returns: kind => [[date, site, key, name, impressions, revenue micros]]. */
    private array $dimensionRows = ['COUNTRY' => [], 'DEVICE' => []];

    private function context(): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-09-21 10:00:00', 'UTC'));
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, ReportingSeeder::class]);
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $admin = $this->makeUser($horus, RoleName::SuperAdmin);
        $org = $this->makeOrganization(OrganizationType::Publisher, 'Publisher');
        $user = $this->makeUser($org, RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($user);
        $site = $this->makeSiteFor($publisher, $user);
        $gam = $this->makeGamConnection($horus, $admin);
        $this->google = new class implements GamSoapTransportInterface
        {
            public array $calls = [];
            public bool $rejectFormat = false;
            public int $jobs = 0;

            public function call(GamConnection $connection, string $service, string $method, array $payload = []): array
            {
                $this->calls[] = compact('service', 'method', 'payload');
                // Exercise the generated SDK objects, including the format dimensions.
                $versions = app(GamSoapVersionResolver::class);
                $namespace = $versions->namespaceFor($versions->resolve());
                $reflection = new \ReflectionClass($namespace.'\\'.$service);
                app(GamSoapPayloadHydrator::class)->arguments($reflection->newInstanceWithoutConstructor(), $method, $payload, $namespace);
                if ($method === 'runReportJob' && $this->rejectFormat
                    && in_array('INVENTORY_FORMAT_NAME', $payload['reportJob']['reportQuery']['dimensions'], true)) {
                    throw new \RuntimeException('ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS');
                }

                return match ($method) {
                    'getCurrentNetwork' => ['networkCode' => $connection->network_code, 'currencyCode' => 'USD', 'timeZone' => 'Africa/Cairo'],
                    'getAdUnitsByStatement' => ['results' => [['id' => '12345', 'name' => 'Publisher unit', 'adUnitCode' => 'publisher_unit']]],
                    'runReportJob' => ['id' => (string) ++$this->jobs, 'reportQuery' => ['reportCurrency' => 'USD']],
                    'getReportJobStatus' => ['value' => 'COMPLETED'],
                    'getReportDownloadUrlWithOptions' => ['value' => 'https://storage.googleapis.com/report.csv?signature=private'],
                    default => throw new \RuntimeException('Unexpected Google call: '.$method),
                };
            }

            public function lastQuery(): array
            {
                return collect($this->calls)->where('method', 'runReportJob')->last()['payload']['reportJob']['reportQuery'];
            }
        };
        $this->app->instance(GamSoapTransportInterface::class, $this->google);
        Http::preventStrayRequests();
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->download())]);
        $binding = app(SiteGamReportingService::class)->bind($site, $gam->id, 'Publisher unit', $admin);
        app(RevenueRuleService::class)->createRule(['name' => 'Website split', 'scope_type' => 'WEBSITE', 'scope_id' => $site->id,
            'effective_from' => '2026-09-01', 'publisher_share_bp' => 8000, 'horus_share_bp' => 2000, 'mcm_partner_share_bp' => 0], $admin);

        return [$admin, $publisher, $user, $site, $binding];
    }

    /** Serve whichever report the fake Google job was asked for, within its own dates. */
    private function download(): string
    {
        $query = $this->google->lastQuery();
        $date = fn (array $day) => sprintf('%04d-%02d-%02d', $day['year'], $day['month'], $day['day']);
        [$from, $to] = [$date($query['startDate']), $date($query['endDate'])];
        $stream = fopen('php://temp', 'w+');
        $dimensionKind = in_array('COUNTRY_CODE', $query['dimensions'], true) ? 'COUNTRY' : (in_array('DEVICE_CATEGORY_NAME', $query['dimensions'], true) ? 'DEVICE' : null);
        if ($dimensionKind) {
            // Like Google: COUNTRY_NAME automatically adds the COUNTRY_CRITERIA_ID column.
            if (in_array('COUNTRY_NAME', $query['dimensions'], true)) $query['dimensions'][] = 'COUNTRY_CRITERIA_ID';
            fputcsv($stream, [...array_map(fn ($dimension) => 'Dimension.'.$dimension, $query['dimensions']),
                ...array_map(fn ($column) => 'Column.'.$column, $query['columns'])], escape: '');
            foreach ($this->dimensionRows[$dimensionKind] as [$day, $site, $key, $name, $impressions, $micros]) {
                if ($day < $from || $day > $to) continue;
                $dimensions = ['DATE' => $day, 'AD_UNIT_ID' => '12345', 'SITE_NAME' => $site, 'COUNTRY_CODE' => $key, 'COUNTRY_NAME' => $name,
                    'DEVICE_CATEGORY_ID' => (string) (crc32($name) % 1000), 'DEVICE_CATEGORY_NAME' => $name, 'COUNTRY_CRITERIA_ID' => (string) (2000 + crc32($key) % 1000)];
                $columns = ['AD_EXCHANGE_TOTAL_REQUESTS' => $impressions + 10, 'AD_EXCHANGE_RESPONSES_SERVED' => $impressions,
                    'AD_EXCHANGE_LINE_ITEM_LEVEL_IMPRESSIONS' => $impressions, 'AD_EXCHANGE_LINE_ITEM_LEVEL_CLICKS' => 1,
                    'AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE' => 'US$ '.$micros,
                    'AD_EXCHANGE_ACTIVE_VIEW_VIEWABLE_IMPRESSIONS' => intdiv($impressions, 2), 'AD_EXCHANGE_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS' => $impressions];
                fputcsv($stream, [...array_map(fn ($dimension) => $dimensions[$dimension], $query['dimensions']),
                    ...array_map(fn ($column) => $columns[$column], $query['columns'])], escape: '');
            }
        } elseif (in_array('INVENTORY_FORMAT_NAME', $query['dimensions'], true)) {
            fputcsv($stream, ['Dimension.DATE', 'Dimension.AD_UNIT_ID', 'Dimension.SITE_NAME', 'Dimension.INVENTORY_FORMAT', 'Dimension.INVENTORY_FORMAT_NAME',
                ...array_map(fn ($column) => 'Column.'.$column, $query['columns'])], escape: '');
            foreach ($this->formatRows as $index => [$day, $site, $name, $requests, $matched, $impressions, $clicks, $micros]) {
                if ($day < $from || $day > $to) continue;
                $values = [$requests, $matched, $impressions, $clicks, 'US$ '.$micros];
                if (count($query['columns']) > count(SiteGamReportMetrics::CORE_COLUMNS)) array_push($values, intdiv($impressions, 2), $impressions);
                fputcsv($stream, [$day, '12345', $site, (string) ($index + 1), $name, ...$values], escape: '');
            }
        } else {
            // The unchanged ledger import: one exact-site total for the day.
            fputcsv($stream, ['Dimension.DATE', 'Dimension.AD_UNIT_ID', 'Dimension.SITE_NAME', ...array_map(fn ($column) => 'Column.'.$column, $query['columns'])], escape: '');
            if (self::DAY >= $from && self::DAY <= $to) {
                fputcsv($stream, [self::DAY, '12345', $this->hostname(), 120, 100, 100, 4, 'US$ 100000000', 50, 100], escape: '');
            }
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function hostname(): string
    {
        return \App\Models\Site::withoutGlobalScopes()->firstOrFail()->primary_domain;
    }

    private function importLedger(SiteGamReportBinding $binding): void
    {
        $job = app(ReportImportService::class)->runConnection($binding->connection, CarbonImmutable::parse(self::DAY),
            CarbonImmutable::parse(self::DAY), ReportGranularity::Daily, ReportFinality::Finalized);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
    }

    private function syncFormats(SiteGamReportBinding $binding): array
    {
        $sync = app(SiteGamAdFormatSynchronizer::class);
        $result = [];
        for ($pass = 0; $pass < 30; $pass++) {
            $result = $sync->sync($binding);
            if (! in_array($result['status'], ['COMPLETED', 'PENDING'], true)) break;
        }

        return $result;
    }

    private function threeFormats(): void
    {
        $host = $this->hostname();
        $this->formatRows = [
            [self::DAY, $host, 'Banner', 70, 60, 60, 2, 60000000],
            [self::DAY, $host, 'Interstitial', 30, 25, 25, 1, 30000000],
            [self::DAY, $host, 'Rewarded', 20, 15, 15, 1, 10000000],
            // Another hostname on the same unit is never attributed to this website.
            [self::DAY, 'other.example', 'Anchor', 99, 99, 99, 9, 99000000],
        ];
    }

    public function test_sync_uses_the_bound_unit_exact_site_and_inventory_format_without_changing_financial_rows(): void
    {
        [, , , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $before = DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $dimensions = ReportDimension::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $this->threeFormats();

        $this->assertSame('CURRENT', $this->syncFormats($binding)['status']);

        $query = $this->google->lastQuery();
        $this->assertSame(['DATE', 'AD_UNIT_ID', 'SITE_NAME', 'INVENTORY_FORMAT', 'INVENTORY_FORMAT_NAME'], $query['dimensions']);
        $this->assertSame(array_keys(SiteGamReportMetrics::COLUMNS), $query['columns']);
        $this->assertSame('FLAT', $query['adUnitView']);
        $this->assertSame('USD', $query['reportCurrency']);
        $this->assertSame('PUBLISHER', $query['timeZoneType']);
        $this->assertSame('12345', $query['statement']['values'][0]['value']['value']);
        $rows = SiteGamAdFormatReport::withoutGlobalScopes()->orderBy('ad_format')->get();
        $this->assertSame(['BANNER', 'INTERSTITIAL', 'REWARDED'], $rows->pluck('ad_format')->all());
        $this->assertSame([60000000, 30000000, 10000000], $rows->pluck('revenue_micros')->all());
        $this->assertSame([$site->id], $rows->pluck('site_id')->unique()->values()->all());
        $this->assertSame([$binding->id], $rows->pluck('site_gam_report_binding_id')->unique()->values()->all());
        $this->assertSame(30, $rows->firstWhere('ad_format', 'BANNER')->active_view_viewable_impressions);
        // Ledger facts and dimensions are untouched.
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($dimensions, ReportDimension::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());

        // A corrected snapshot replaces the day's formats; it never adds up.
        $this->formatRows = [[self::DAY, $this->hostname(), 'Banner', 100, 90, 90, 3, 100000000]];
        $binding->connection->update(['configuration' => array_replace_recursive($binding->connection->fresh()->configuration,
            [SiteGamAdFormatSynchronizer::STATE_KEY => ['next_refresh_at' => now()->subMinute()->toIso8601String()]])]);
        $this->syncFormats($binding);
        $this->assertSame(['BANNER'], SiteGamAdFormatReport::withoutGlobalScopes()->pluck('ad_format')->all());
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
    }

    public function test_ledger_amounts_are_split_by_format_and_always_add_up_to_the_main_report(): void
    {
        [, , , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);
        $ledger = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(10000, (int) $ledger->gross_revenue_minor);
        $this->assertSame(8000, (int) $ledger->publisher_earnings_minor);

        $sites = collect([$site->fresh()]);
        $publisher = app(AdFormatBreakdownService::class)->summary($sites, self::DAY, self::DAY, publisherView: true);
        $formats = $publisher['formats']->keyBy('key');
        $this->assertSame(['BANNER', 'INTERSTITIAL', 'REWARDED'], $publisher['formats']->pluck('key')->all());
        $this->assertSame([4800, 2400, 800], [$formats['BANNER']['earnings_minor'], $formats['INTERSTITIAL']['earnings_minor'], $formats['REWARDED']['earnings_minor']]);
        $this->assertSame(8000, $publisher['totals']['earnings_minor']);
        $this->assertSame(6000, $formats['BANNER']['share_bp']);
        $this->assertSame(60, $formats['BANNER']['impressions']);
        $this->assertSame(80000, $formats['BANNER']['ecpm_minor']);
        $this->assertSame(5000, $formats['BANNER']['viewability_bp']);
        $this->assertSame(10, $formats['BANNER']['ad_exchange_unmatched_requests']);
        $this->assertNull($publisher['not_broken_down']);
        foreach ([...$publisher['formats'], $publisher['totals']] as $row) {
            $this->assertArrayNotHasKey('gross_revenue_minor', $row);
            $this->assertArrayNotHasKey('horus_earnings_minor', $row);
        }

        $admin = app(AdFormatBreakdownService::class)->summary($sites, self::DAY, self::DAY, publisherView: false);
        $this->assertSame(10000, $admin['totals']['gross_revenue_minor']);
        $this->assertSame(8000, $admin['totals']['publisher_earnings_minor']);
        $this->assertSame(2000, $admin['totals']['horus_earnings_minor']);
        $this->assertSame(6000, $admin['formats']->firstWhere('key', 'BANNER')['gross_revenue_minor']);
        $this->assertSame([self::DAY], $admin['days']->pluck('date')->all());
        $this->assertSame(10000, $admin['days'][0]['total']);
    }

    public function test_days_without_format_evidence_stay_visible_as_not_broken_down(): void
    {
        [, , , $site, $binding] = $this->context();
        $this->importLedger($binding);

        $summary = app(AdFormatBreakdownService::class)->summary(collect([$site->fresh()]), self::DAY, self::DAY, publisherView: true);
        $this->assertFalse($summary['has_breakdown']);
        $this->assertSame(['NOT_BROKEN_DOWN'], $summary['formats']->pluck('key')->all());
        $this->assertSame(8000, $summary['not_broken_down']['earnings_minor']);
        $this->assertSame(100, $summary['not_broken_down']['impressions']);
        $this->assertSame(8000, $summary['totals']['earnings_minor']);
    }

    public function test_unsupported_format_dimension_backs_off_without_touching_the_ledger(): void
    {
        [, , , , $binding] = $this->context();
        $this->importLedger($binding);
        $before = DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $this->google->rejectFormat = true;

        $this->assertSame('FORMAT_DIMENSION_UNSUPPORTED', app(SiteGamAdFormatSynchronizer::class)->sync($binding)['status']);
        $state = $binding->connection->fresh()->configuration[SiteGamAdFormatSynchronizer::STATE_KEY];
        $this->assertTrue(CarbonImmutable::parse($state['retry_at'])->gt(now()->addHours(23)));
        $this->assertArrayNotHasKey('pending', $state);
        $calls = count($this->google->calls);
        $this->assertSame('FORMAT_DIMENSION_UNSUPPORTED', app(SiteGamAdFormatSynchronizer::class)->sync($binding)['status']);
        $this->assertCount($calls, $this->google->calls, 'An unsupported network must not be asked again before the back-off.');
        $this->assertSame(0, SiteGamAdFormatReport::withoutGlobalScopes()->count());
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame('ACTIVE', $binding->connection->fresh()->status->value);
    }

    public function test_publisher_page_button_csv_and_privacy(): void
    {
        [, , $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);

        $this->actingAs($user)->get(route('publisher.reporting.index', ['from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertSee('Breakdown by Ad Format')
            ->assertSee(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY]));

        $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()
            ->assertSeeInOrder(['Banner', 'Interstitial', 'Rewarded'])
            ->assertSee('48.00')->assertSee('24.00')->assertSee('8.00')
            ->assertDontSee('Horus margin')->assertDontSee('Gross revenue')->assertDontSee('data-ad-format="ANCHOR"', false);
        $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'site' => $site->id]))->assertOk()->assertSee('Banner');

        $csv = $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'export' => 'csv']))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Ad format', $csv);
        $this->assertStringContainsString('Banner', $csv);
        $this->assertStringContainsString('48.00', $csv);
        $this->assertStringNotContainsString('Horus margin', $csv);

        // Another publisher's website is never reachable through the site filter.
        $otherOrg = $this->makeOrganization(OrganizationType::Publisher, 'Other publisher');
        $otherUser = $this->makeUser($otherOrg, RoleName::PublisherAdmin);
        $this->makePublisherFor($otherUser);
        $this->actingAs($otherUser)->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'site' => $site->id]))->assertNotFound();
        $this->actingAs($otherUser)->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertDontSee('data-ad-format="INTERSTITIAL"', false)->assertSee('No reports for these dates');
        // Admin routes stay staff-only: another tenant cannot even resolve the publisher,
        // and the publisher itself is refused by the staff permission gate.
        $this->actingAs($otherUser)->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $site->publisher_id]))->assertNotFound();
        $this->actingAs($user)->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $site->publisher_id]))->assertForbidden();
    }

    public function test_admin_sees_the_publisher_breakdown_with_gross_and_margin(): void
    {
        [$admin, $publisher, , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $this->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertSee('Breakdown by Ad Format');
        $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'site' => $site->id, 'from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()
            ->assertSeeInOrder(['Banner', 'Interstitial', 'Rewarded'])
            ->assertSee('Horus margin')->assertSee('60.00')->assertSee('Publisher earnings');
        $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertSee('All websites');
        $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'site' => '01JFOREIGNSITE0000000000000']))->assertNotFound();
        $csv = $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'from' => self::DAY, 'to' => self::DAY, 'export' => 'csv']))
            ->assertOk()->streamedContent();
        $this->assertStringContainsString('Horus margin', $csv);
        $this->assertStringContainsString('60.00', $csv);
    }

    public function test_all_websites_view_matches_the_publisher_main_report_including_amounts_without_a_website(): void
    {
        [, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);
        // A publisher-level fact that is not tied to one website (e.g. an unmapped demand row).
        $original = DailyReport::withoutGlobalScopes()->sole();
        $dimension = ReportDimension::withoutGlobalScopes()->create(['organization_id' => $publisher->organization_id,
            'publisher_id' => $publisher->id, 'dimension_hash' => hash('sha256', 'publisher-level-test')]);
        $extra = $original->replicate();
        $extra->forceFill(['report_dimension_id' => $dimension->id, 'publisher_earnings_minor' => 500,
            'gross_revenue_minor' => 625, 'horus_earnings_minor' => 125, 'impressions' => 7])->save();

        $main = app(\App\Services\Reporting\PublisherPerformanceService::class)->summary($publisher, self::DAY, self::DAY);
        $this->assertSame(8500, $main['earnings_minor']);
        $all = app(AdFormatBreakdownService::class)->summary(collect([$site->fresh()]), self::DAY, self::DAY, publisherView: true, publisher: $publisher);
        $this->assertSame($main['earnings_minor'], $all['totals']['earnings_minor']);
        $this->assertSame(500, $all['not_broken_down']['earnings_minor']);
        $this->assertSame(4800, $all['formats']->firstWhere('key', 'BANNER')['earnings_minor']);
        // A single website never includes publisher-level amounts.
        $one = app(AdFormatBreakdownService::class)->summary(collect([$site->fresh()]), self::DAY, self::DAY, publisherView: true);
        $this->assertSame(8000, $one['totals']['earnings_minor']);
        $this->assertNull($one['not_broken_down']);

        $this->actingAs($user)->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertSee('Not broken down')->assertSee('85.00');
        $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'site' => $site->id]))
            ->assertOk()->assertDontSee('data-ad-format="NOT_BROKEN_DOWN"', false);
    }

    public function test_admin_sees_format_sync_status_and_entry_points_without_calling_google(): void
    {
        [$admin, $publisher, , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $sync = app(SiteGamAdFormatSynchronizer::class);
        $this->assertSame('WAITING', $sync->status($site->fresh())['state']);

        $this->threeFormats();
        $this->syncFormats($binding);
        $status = $sync->status($site->fresh());
        $this->assertSame('CURRENT', $status['state']);
        $this->assertSame('2026-09-21', $status['synced_through'], 'The hourly refresh includes today’s running totals.');
        $calls = count($this->google->calls);
        $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'from' => self::DAY, 'to' => self::DAY]))
            ->assertOk()->assertSee('Ad format data status')->assertSee('data-ad-format-sync="CURRENT"', false)->assertSee('21 Sep 2026');
        $this->assertCount($calls, $this->google->calls, 'Viewing reports must never call Google.');

        $binding->connection->update(['configuration' => array_replace_recursive($binding->connection->fresh()->configuration, [
            SiteGamAdFormatSynchronizer::STATE_KEY => ['error' => 'FORMAT_DIMENSION_UNSUPPORTED', 'retry_at' => now()->addDay()->toIso8601String()],
        ])]);
        $this->assertSame('UNSUPPORTED', $sync->status($site->fresh())['state']);
        $this->get(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'site' => $site->id]))
            ->assertOk()->assertSee('data-ad-format-sync="UNSUPPORTED"', false);

        $other = $this->makeSiteFor($publisher, $admin, ['primary_domain' => 'second-site.example', 'display_name' => 'Second site']);
        $this->assertSame('NOT_CONNECTED', $sync->status($other)['state']);

        $this->get(route('admin.publishers.show', $publisher))->assertOk()
            ->assertSee(route('admin.reporting.publishers.ad-formats', $publisher));
        $this->get(route('admin.reporting.websites.index', ['from' => self::DAY, 'to' => self::DAY]))->assertOk()->assertSee('Breakdown by Ad Format');
    }

    public function test_sync_works_while_a_publisher_is_signed_in(): void
    {
        [, , $user, , $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        // The signed-in publisher's organization scope must not hide the Horus GAM connection.
        $this->actingAs($user);
        $this->assertSame('CURRENT', $this->syncFormats($binding)['status']);
        $this->assertSame(3, SiteGamAdFormatReport::withoutGlobalScopes()->count());
    }

    public function test_recent_days_are_synchronized_first_then_history_backwards(): void
    {
        [, , , $site, $binding] = $this->context();
        $binding->update(['starts_on' => '2026-07-01']);
        $this->importLedger($binding);
        $this->threeFormats();
        $sync = app(SiteGamAdFormatSynchronizer::class);
        $date = fn (array $day) => sprintf('%04d-%02d-%02d', $day['year'], $day['month'], $day['day']);

        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $first = $this->google->lastQuery();
        // Publishers open Today/Yesterday first: they are ready after one pass.
        $this->assertSame(['2026-09-15', '2026-09-21'], [$date($first['startDate']), $date($first['endDate'])]);
        $this->assertSame(3, SiteGamAdFormatReport::withoutGlobalScopes()->whereDate('report_date', self::DAY)->count());
        $this->assertSame('BACKFILLING', $sync->status($site->fresh())['state']);
        $this->assertSame('2026-09-21', $sync->status($site->fresh())['synced_through']);

        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $second = $this->google->lastQuery();
        $this->assertSame(['2026-08-15', '2026-09-14'], [$date($second['startDate']), $date($second['endDate'])]);
        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $third = $this->google->lastQuery();
        $this->assertSame(['2026-07-15', '2026-08-14'], [$date($third['startDate']), $date($third['endDate'])]);
        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $this->assertSame('2026-07-01', $date($this->google->lastQuery()['startDate']));
        $this->assertSame('CURRENT', $sync->sync($binding)['status']);
        $this->assertSame('CURRENT', $sync->status($site->fresh())['state']);
        // History passes never removed the recent rows.
        $this->assertSame(3, SiteGamAdFormatReport::withoutGlobalScopes()->whereDate('report_date', self::DAY)->count());
    }

    public function test_ad_formats_are_reachable_from_the_sidebar_and_main_reports_pages(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $this->get(route('admin.reporting.index'))->assertOk()
            ->assertSee(route('admin.reporting.ad-formats'), false)->assertSee('Ad formats');
        $this->get(route('admin.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('All publishers')->assertSeeInOrder(['Banner', 'Interstitial', 'Rewarded'])
            ->assertSee('Horus margin')->assertSee('data-ad-format-sync="CURRENT"', false);
        $this->get(route('admin.reporting.ad-formats', ['publisher' => $publisher->id, 'from' => self::DAY, 'to' => self::DAY]))
            ->assertRedirect(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'from' => self::DAY, 'to' => self::DAY]));
        $csv = $this->get(route('admin.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'export' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Banner', $csv);

        $this->actingAs($user)->get(route('publisher.reporting.index'))->assertOk()
            ->assertSee(route('publisher.reporting.ad-formats'), false);
        $this->get(route('publisher.reporting.ad-formats'))->assertOk()->assertSee('Ad formats');
        $this->get(route('admin.reporting.ad-formats'))->assertForbidden();
    }

    public function test_admin_format_status_uses_batched_binding_queries_and_keeps_disconnected_sites_scoped(): void
    {
        [$admin, $publisher, , $site] = $this->context();
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $calls = count($this->google->calls);
        $measure = function (string $url): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $response = $this->get($url)->assertOk();
                $count = collect(DB::getQueryLog())->filter(fn ($query) => str_contains($query['query'], 'site_gam_report_bindings'))->count();
                return [$count, $response->viewData('syncStatuses')];
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }
        };
        $all = route('admin.reporting.ad-formats');
        $one = route('admin.reporting.publishers.ad-formats', $publisher);
        [$allQueries] = $measure($all);
        [$publisherQueries] = $measure($one);
        $this->assertGreaterThan(0, $allQueries);
        $this->assertGreaterThan(0, $publisherQueries);
        for ($i = 0; $i < 4; $i++) {
            $other = $this->makeSiteFor($publisher, $admin, ['primary_domain' => "inactive-{$i}.example"]);
        }

        [$expandedQueries, $network] = $measure($all);
        [$scopedQueries, $scoped] = $measure($one);
        $this->assertSame($allQueries, $expandedQueries);
        $this->assertSame($publisherQueries, $scopedQueries);
        $this->assertSame([$site->id], $network->keys()->all());
        $this->assertSame('WAITING', $network[$site->id]['state']);
        $this->assertSame('NOT_CONNECTED', $scoped[$other->id]['state']);
        $this->assertCount($calls, $this->google->calls);
    }

    public function test_report_scope_pickers_submit_without_inline_scripts_or_noscript_and_preserve_metrics(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->makeSiteFor($publisher, $user);
        $filters = ['from' => self::DAY, 'to' => self::DAY, 'by' => 'device', 'metrics' => ['clicks', 'viewability_bp']];
        $this->withSession(['two_factor_passed_at' => now()->timestamp]);
        foreach ([
            [$admin, 'admin.reporting.ad-formats', [], 'publisher', $publisher->id],
            [$admin, 'admin.reporting.publishers.ad-formats', ['publisher' => $publisher], 'site', $site->id],
            [$user, 'publisher.reporting.ad-formats', [], 'site', $site->id],
        ] as [$actor, $route, $params, $field, $value]) {
            $page = $this->actingAs($actor)->get(route($route, $params + $filters))->assertOk();
            $dom = new \DOMDocument;
            @$dom->loadHTML($page->getContent());
            $xpath = new \DOMXPath($dom);
            $form = $xpath->query("//form[@method='get' and .//select[@name='$field']]")->item(0);
            $this->assertNotNull($form, $route);
            $this->assertSame(0, $xpath->query('.//*[@onchange]', $form)->length);
            $this->assertSame(1, $xpath->query('.//button[@type="submit" and not(ancestor::noscript) and not(@disabled) and not(@hidden)]', $form)->length);
            $this->assertSame(1, $xpath->query(".//option[@value='$value']", $form)->length);
            $fields = [];
            foreach ($xpath->query('.//input[@type="hidden"]', $form) as $input) {
                $fields[] = urlencode($input->getAttribute('name')).'='.urlencode($input->getAttribute('value'));
            }
            parse_str(implode('&', $fields), $hidden);
            $this->assertEquals($filters, $hidden);
            $result = $this->get(route($route, $params + [$field => $value] + $hidden));
            if ($field === 'publisher') {
                $result->assertRedirect(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher] + $filters));
            } else {
                $result->assertOk()->assertViewHas('selectedSite', $value)->assertViewHas('reportMetrics', $filters['metrics']);
            }
        }
    }

    public function test_breakdown_controls_preserve_columns_and_site_for_both_roles_without_offering_unit_totals(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $metrics = ['clicks', 'viewability_bp'];
        $filters = ['from' => self::DAY, 'to' => self::DAY, 'by' => 'country', 'metrics' => $metrics];
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $this->get(route('admin.reporting.ad-formats', ['publisher' => $publisher->id] + $filters))
            ->assertRedirect(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher] + $filters));

        foreach ([
            [$admin, 'admin.reporting.publishers.ad-formats', ['publisher' => $publisher]],
            [$user, 'publisher.reporting.ad-formats', []],
        ] as [$actor, $route, $params]) {
            $page = $this->actingAs($actor)->get(route($route, $params + ['site' => $site->id] + $filters))
                ->assertOk()->assertViewHas('reportMetrics', $metrics)
                ->assertDontSee('value="unfilled_impressions"', false)->assertDontSee('Ad format data status');
            $dom = new \DOMDocument;
            @$dom->loadHTML($page->getContent());
            $link = (new \DOMXPath($dom))->query('//nav[@aria-label="Breakdown by"]/a[normalize-space(.)="Device"]')->item(0);
            $this->assertNotNull($link);
            parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY), $query);
            $this->assertSame($site->id, $query['site']);
            $this->assertSame($metrics, $query['metrics']);
            $this->assertSame('device', $query['by']);
            $this->assertSame(self::DAY, $query['from']);
            $this->assertSame(self::DAY, $query['to']);
            $this->get($link->getAttribute('href'))->assertOk()->assertViewHas('reportMetrics', $metrics);
            $csv = $this->get(route($route, $params + $query + ['export' => 'csv']))->assertOk()->streamedContent();
            $this->assertStringStartsWith('Device,Clicks,"Active View",', $csv);
            $this->assertStringNotContainsString('Unfilled impressions', $csv);
            $this->get(route($route, $params + ['by' => ['device']]))->assertSessionHasErrors('by');
            $this->get(route($route, $params + ['metrics' => ['unfilled_impressions']]))
                ->assertOk()->assertViewHas('reportMetrics', fn ($keys) => in_array('impressions', $keys, true) && ! in_array('unfilled_impressions', $keys, true));
        }
    }

    public function test_admin_website_report_includes_this_websites_ad_formats_for_the_same_period(): void
    {
        [$admin, $publisher, , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);

        $response = $this->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('href="#ad-formats"', false)->assertSee('id="ad-formats"', false)
            ->assertSeeInOrder(['Daily breakdown', 'Ad formats', 'Banner', 'Interstitial', 'Rewarded'])
            ->assertSee('60.00')->assertSee('Open full ad format breakdown')
            ->assertSee(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'site' => $site->id, 'from' => self::DAY, 'to' => self::DAY]));
        // Compact inside the website report: no second daily table.
        $response->assertDontSee('Daily breakdown by ad format');

        // A period without reports shows no empty ad format section.
        $this->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => '2026-09-01', 'to' => '2026-09-02']))->assertOk()
            ->assertDontSee('id="ad-formats"', false);
        $this->get(route('admin.sites.show', $site))->assertOk()
            ->assertSee(route('admin.reporting.publishers.ad-formats', ['publisher' => $publisher, 'site' => $site->id]), false);
    }

    public function test_publisher_website_page_shows_its_own_earnings_by_ad_format(): void
    {
        [, , $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->threeFormats();
        $this->syncFormats($binding);

        $this->actingAs($user)->get(route('publisher.sites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('href="#website-reports"', false)->assertSee('Earnings by ad format')
            ->assertSeeInOrder(['Banner', 'Interstitial', 'Rewarded'])
            ->assertSee('80.00')->assertSee('48.00')->assertSee('24.00')
            ->assertDontSee('Horus margin')->assertDontSee('Gross revenue')
            ->assertSee(route('publisher.reporting.ad-formats', ['site' => $site->id, 'from' => self::DAY, 'to' => self::DAY]))
            // Period shortcuts return to the website reports section.
            ->assertSee('#website-reports"', false);
        // Default period still renders without query parameters.
        $this->get(route('publisher.sites.show', $site))->assertOk()->assertSee('Earnings by ad format');

        $other = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Other'), RoleName::PublisherAdmin);
        $this->makePublisherFor($other);
        $this->assertContains($this->actingAs($other)->get(route('publisher.sites.show', $site))->status(), [403, 404]);
    }

    /** Copy the imported day's ledger fact to another day with scaled amounts. */
    private function ledgerDay(string $day, float $scale): void
    {
        $original = DailyReport::withoutGlobalScopes()->whereDate('report_date', self::DAY)->firstOrFail();
        $copy = $original->replicate();
        $copy->forceFill(['report_date' => $day,
            'gross_revenue_minor' => (int) round($original->gross_revenue_minor * $scale),
            'publisher_earnings_minor' => (int) round($original->publisher_earnings_minor * $scale),
            'horus_earnings_minor' => (int) round($original->horus_earnings_minor * $scale),
            'impressions' => (int) round($original->impressions * $scale)])->save();
    }

    public function test_reports_compare_with_the_previous_equal_length_period(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $this->ledgerDay('2026-09-19', 0.5);

        $this->actingAs($user)->get(route('publisher.reporting.index', ['from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('report-delta--up', false)->assertSee('+100.0%')->assertSee('vs previous day');
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('report-delta--up', false)->assertSee('+100.0%');
        // Nothing to compare with: no badge, never a fake percentage.
        $this->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => '2026-09-19', 'to' => '2026-09-19']))->assertOk()
            ->assertDontSee('report-delta--', false);
    }

    public function test_full_ad_format_page_shows_a_daily_stacked_trend_with_fixed_format_colours(): void
    {
        [, , $user, , $binding] = $this->context();
        $this->importLedger($binding);
        $this->ledgerDay('2026-09-18', 0.6);
        $this->ledgerDay('2026-09-19', 0.8);
        $host = $this->hostname();
        foreach (['2026-09-18' => 0.6, '2026-09-19' => 0.8, self::DAY => 1.0] as $day => $scale) {
            $this->formatRows[] = [$day, $host, 'Banner', 70, 60, (int) (60 * $scale), 2, (int) (60000000 * $scale)];
            $this->formatRows[] = [$day, $host, 'Interstitial', 30, 25, (int) (25 * $scale), 1, (int) (40000000 * $scale)];
        }
        $this->syncFormats($binding);

        $response = $this->actingAs($user)->get(route('publisher.reporting.ad-formats', ['from' => '2026-09-18', 'to' => self::DAY]))->assertOk()
            ->assertSee('Your earnings by ad format over time')
            ->assertSee('format-segment format-slot-1', false)->assertSee('format-segment format-slot-2', false);
        // Three days, two formats each: six segments, each with its own tooltip value.
        $this->assertSame(6, substr_count($response->getContent(), 'class="format-segment'));
        $response->assertSee('20 Sep 2026 · Banner: 48.00 USD');
        // The compact website report has no trend chart.
        $this->get(route('publisher.sites.show', ['site' => $binding->site_id, 'from' => '2026-09-18', 'to' => self::DAY]))->assertOk()
            ->assertDontSee('over time');
    }

    /** Stored Google format evidence for one day, written directly for detector tests. */
    private function formatRow(SiteGamReportBinding $binding, string $day, string $format, int $impressions, int $revenueMicros): void
    {
        $binding->loadMissing('connection');
        SiteGamAdFormatReport::withoutGlobalScopes()->create([
            'organization_id' => $binding->organization_id, 'report_source_connection_id' => $binding->report_source_connection_id,
            'site_gam_report_binding_id' => $binding->id, 'site_id' => $binding->site_id, 'gam_connection_id' => $binding->gam_connection_id,
            'network_code' => $binding->network_code, 'ad_unit_id' => $binding->ad_unit_id, 'hostname' => $this->hostname(),
            'report_date' => $day, 'timezone' => 'Africa/Cairo', 'ad_format' => $format, 'impressions' => $impressions, 'clicks' => 0,
            'revenue_micros' => $revenueMicros, 'google_report_job_id' => '1', 'reported_at' => now(),
        ]);
    }

    public function test_drop_alerts_compare_each_website_format_with_its_own_recent_baseline(): void
    {
        [$admin, $publisher, , $site, $binding] = $this->context();
        for ($i = 14; $i >= 1; $i--) {
            $day = CarbonImmutable::parse(self::DAY)->subDays($i)->toDateString();
            $this->formatRow($binding, $day, 'BANNER', 10000, 20_000_000);       // $20/day, $2 eCPM
            $this->formatRow($binding, $day, 'INTERSTITIAL', 4000, 16_000_000);  // $16/day, $4 eCPM
            $this->formatRow($binding, $day, 'ANCHOR', 300, 600_000);            // tiny: never alerts
        }
        $this->formatRow($binding, self::DAY, 'BANNER', 10000, 6_000_000);         // revenue -70%
        $this->formatRow($binding, self::DAY, 'INTERSTITIAL', 4000, 8_000_000);    // revenue -50% boundary: eCPM -50%
        $this->formatRow($binding, self::DAY, 'ANCHOR', 10, 1_000);

        $drops = app(\App\Services\Reporting\AdFormatDropDetector::class)->detect(self::DAY);
        $this->assertSame([['BANNER', 'revenue', -7000], ['INTERSTITIAL', 'ecpm', -5000]],
            $drops->map(fn ($d) => [$d['format'], $d['metric'], $d['change_bp']])->all());
        $this->assertSame(600, $drops->first()['current']);
        $this->assertSame(2000, $drops->first()['baseline']);
        // An unsynchronized day is unknown, never a drop.
        $this->assertCount(0, app(\App\Services\Reporting\AdFormatDropDetector::class)->detect('2026-09-21'));

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('reporting:ad-format-alerts', ['--date' => self::DAY]));
        $this->assertStringContainsString('"drops":2', \Illuminate\Support\Facades\Artisan::output());
        $notification = \App\Models\HorusNotification::query()->where('recipient_id', $admin->id)->where('type', 'AD_FORMAT_DROP')->orderBy('title')->first();
        $this->assertNotNull($notification);
        $this->assertStringContainsString('Banner revenue down 70%', $notification->title);
        $count = \App\Models\HorusNotification::query()->where('type', 'AD_FORMAT_DROP')->count();
        // Re-running the same day never duplicates notifications.
        \Illuminate\Support\Facades\Artisan::call('reporting:ad-format-alerts', ['--date' => self::DAY]);
        $this->assertSame($count, \App\Models\HorusNotification::query()->where('type', 'AD_FORMAT_DROP')->count());
        $this->assertSame(0, \App\Models\HorusNotification::query()->where('type', 'AD_FORMAT_DROP')->where('organization_id', $publisher->organization_id)->count());

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.ad-formats'))->assertOk()
            ->assertSee('Drops detected yesterday (2)')->assertSee('data-ad-format-drop="BANNER"', false);
    }

    public function test_revenue_opportunities_use_the_median_of_at_least_three_peer_websites(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding); // 100.00 gross / 80.00 publisher: the website's own 80% ratio
        $peerRow = function (string $siteId, string $day, string $format, int $micros) use ($binding): void {
            SiteGamAdFormatReport::withoutGlobalScopes()->create([
                'organization_id' => $binding->organization_id, 'report_source_connection_id' => $binding->report_source_connection_id,
                'site_gam_report_binding_id' => $binding->id, 'site_id' => $siteId, 'gam_connection_id' => $binding->gam_connection_id,
                'network_code' => $binding->network_code, 'ad_unit_id' => $binding->ad_unit_id, 'hostname' => 'peer.example',
                'report_date' => $day, 'timezone' => 'Africa/Cairo', 'ad_format' => $format, 'impressions' => 1000, 'clicks' => 0,
                'revenue_micros' => $micros, 'google_report_job_id' => '1', 'reported_at' => now()]);
        };
        $this->formatRow($binding, self::DAY, 'BANNER', 1000, 600_000_000);
        $peers = collect(range(1, 3))->map(fn ($i) => $this->makeSiteFor($publisher, $user, ['primary_domain' => "peer{$i}.example", 'display_name' => "Peer {$i}"]));
        // The sidecar is unique per source connection and day: give each test peer its own day.
        foreach ($peers->take(2) as $i => $peer) {
            $peerRow($peer->id, '2026-09-1'.($i + 1), 'BANNER', 75_000_000);
            $peerRow($peer->id, '2026-09-1'.($i + 1), 'REWARDED', 25_000_000);
        }
        $service = app(\App\Services\Reporting\AdFormatOpportunityService::class);
        // Two peers are not enough to publish an aggregate.
        $this->assertCount(0, $service->forSite($site->fresh(), false));

        $peerRow($peers[2]->id, '2026-09-13', 'BANNER', 50_000_000);
        $peerRow($peers[2]->id, '2026-09-13', 'REWARDED', 50_000_000);
        $admin_ = $service->forSite($site->fresh(), false);
        $this->assertSame(['REWARDED'], $admin_->pluck('format')->all());
        // Median share 25%: 600 * 0.25 / 0.75 = 200.00 gross; publisher sees 80% of it.
        $this->assertSame(20000, $admin_->first()['estimated_minor']);
        $this->assertSame(2500, $admin_->first()['median_share_bp']);
        $this->assertSame(16000, $service->forSite($site->fresh(), true)->first()['estimated_minor']);

        $this->actingAs($user)->get(route('publisher.sites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('Revenue opportunities')->assertSee('Enable Rewarded')->assertSee('+160.00 USD');
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => self::DAY, 'to' => self::DAY]))->assertOk()
            ->assertSee('Enable Rewarded')->assertSee('+200.00 USD');
    }

    public function test_admin_ranks_websites_by_ecpm_within_each_format(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->formatRow($binding, self::DAY, 'BANNER', 10000, 20_000_000); // $2.00 eCPM
        $peer = $this->makeSiteFor($publisher, $user, ['primary_domain' => 'peer.example', 'display_name' => 'Peer site']);
        $tiny = $this->makeSiteFor($publisher, $user, ['primary_domain' => 'tiny.example', 'display_name' => 'Tiny site']);
        foreach ([[$peer, '2026-09-19', 5000, 15_000_000], [$tiny, '2026-09-18', 100, 9_000_000]] as [$other, $day, $impressions, $micros]) {
            SiteGamAdFormatReport::withoutGlobalScopes()->create([
                'organization_id' => $binding->organization_id, 'report_source_connection_id' => $binding->report_source_connection_id,
                'site_gam_report_binding_id' => $binding->id, 'site_id' => $other->id, 'gam_connection_id' => $binding->gam_connection_id,
                'network_code' => $binding->network_code, 'ad_unit_id' => $binding->ad_unit_id, 'hostname' => $other->primary_domain,
                'report_date' => $day, 'timezone' => 'Africa/Cairo', 'ad_format' => 'BANNER', 'impressions' => $impressions, 'clicks' => 0,
                'revenue_micros' => $micros, 'google_report_job_id' => '1', 'reported_at' => now()]);
        }
        $ranking = app(\App\Services\Reporting\AdFormatRankingService::class)
            ->rank(\App\Models\Site::withoutGlobalScopes()->with('publisher')->get(), '2026-09-14', self::DAY);
        $banner = $ranking->get('BANNER');
        $this->assertSame(['Peer site', 'Example Site'], $banner['sites']->pluck('site')->all()); // tiny site below the impression floor
        $this->assertSame([300, 200], $banner['sites']->pluck('ecpm_minor')->all());
        $this->assertSame(250, $banner['median_ecpm_minor']);

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.ad-formats', ['from' => '2026-09-14', 'to' => self::DAY]))->assertOk()
            ->assertSee('Website ranking by eCPM per format')->assertSeeInOrder(['Peer site', 'Example Site'])
            ->assertSee('network median eCPM 2.50 USD');
        $this->actingAs($user)->get(route('publisher.reporting.ad-formats', ['from' => '2026-09-14', 'to' => self::DAY]))->assertOk()
            ->assertDontSee('Website ranking by eCPM');
    }

    private function syncDimensions(SiteGamReportBinding $binding): void
    {
        $sync = app(\App\Services\Reporting\SiteGamDimensionSynchronizer::class);
        foreach (['COUNTRY', 'DEVICE'] as $kind) {
            for ($pass = 0; $pass < 10; $pass++) {
                if (! in_array($sync->sync($binding, $kind)['status'], ['COMPLETED', 'PENDING'], true)) break;
            }
        }
    }

    public function test_country_and_device_breakdowns_split_the_same_ledger_without_touching_it(): void
    {
        [$admin, $publisher, $user, $site, $binding] = $this->context();
        $this->importLedger($binding);
        $before = DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $host = $this->hostname();
        $this->dimensionRows = [
            'COUNTRY' => [[self::DAY, $host, 'US', 'United States', 70, 70_000_000], [self::DAY, $host, 'EG', 'Egypt', 30, 30_000_000],
                [self::DAY, 'other.example', 'FR', 'France', 99, 99_000_000]],
            'DEVICE' => [[self::DAY, $host, 'Desktop', 'Desktop', 40, 25_000_000], [self::DAY, $host, 'Smartphone', 'Smartphone', 60, 75_000_000]],
        ];
        $this->syncDimensions($binding);

        $this->assertSame(['EG', 'US'], \App\Models\SiteGamDimensionReport::withoutGlobalScopes()->where('kind', 'COUNTRY')->orderBy('dimension_key')->pluck('dimension_key')->all());
        $this->assertSame(['DESKTOP', 'SMARTPHONE'], \App\Models\SiteGamDimensionReport::withoutGlobalScopes()->where('kind', 'DEVICE')->orderBy('dimension_key')->pluck('dimension_key')->all());
        $queries = collect($this->google->calls)->where('method', 'runReportJob')->map(fn ($call) => $call['payload']['reportJob']['reportQuery']['dimensions']);
        $this->assertTrue($queries->contains(['DATE', 'AD_UNIT_ID', 'SITE_NAME', 'COUNTRY_CODE', 'COUNTRY_NAME']));
        $this->assertTrue($queries->contains(['DATE', 'AD_UNIT_ID', 'SITE_NAME', 'DEVICE_CATEGORY_ID', 'DEVICE_CATEGORY_NAME']));
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());

        $country = app(AdFormatBreakdownService::class)->summary(collect([$site->fresh()]), self::DAY, self::DAY, publisherView: true, dimension: 'COUNTRY');
        $this->assertSame(['United States' => 5600, 'Egypt' => 2400], $country['formats']->pluck('earnings_minor', 'label')->all());
        $this->assertSame(8000, $country['totals']['earnings_minor']);

        $this->actingAs($user)->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'by' => 'country']))->assertOk()
            ->assertSee('Your earnings by country')->assertSeeInOrder(['United States', 'Egypt'])->assertSee('56.00')
            ->assertDontSee('over time')->assertSee('aria-current="true">Country', false);
        $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'by' => 'device']))->assertOk()
            ->assertSee('Your earnings by device')->assertSeeInOrder(['Smartphone', 'Desktop'])->assertSee('60.00')
            ->assertSee('by device over time');
        $csv = $this->get(route('publisher.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'by' => 'country', 'export' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringStartsWith('Country,', $csv);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.ad-formats', ['from' => self::DAY, 'to' => self::DAY, 'by' => 'device']))->assertOk()
            ->assertSee('Gross revenue by device')->assertSee('75.00');
    }

    public function test_long_country_tail_is_folded_into_other_countries(): void
    {
        [, , , $site, $binding] = $this->context();
        $this->importLedger($binding);
        $host = $this->hostname();
        foreach (range(1, 18) as $i) {
            $this->dimensionRows['COUNTRY'][] = [self::DAY, $host, 'C'.chr(64 + $i), 'Country '.chr(64 + $i), 10, (19 - $i) * 1_000_000];
        }
        $this->syncDimensions($binding);
        $summary = app(AdFormatBreakdownService::class)->summary(collect([$site->fresh()]), self::DAY, self::DAY, publisherView: false, dimension: 'COUNTRY');
        $this->assertCount(16, $summary['formats']);
        $this->assertSame('Other countries', $summary['formats']->last()['label']);
        $this->assertSame(10000, $summary['formats']->sum('gross_revenue_minor'));
    }

    public function test_publishers_receive_daily_and_weekly_earnings_reports_by_notification_and_email(): void
    {
        [$admin, $publisher, $user, , $binding] = $this->context();
        $this->importLedger($binding);
        $this->ledgerDay('2026-09-19', 0.5);
        $this->threeFormats();
        $this->syncFormats($binding);
        \Illuminate\Support\Facades\Mail::fake();

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('reporting:send-earnings-digests', ['--period' => 'daily', '--date' => self::DAY]));
        $item = \App\Models\HorusNotification::query()->where('recipient_id', $user->id)->where('type', 'EARNINGS_REPORT_DAILY')->sole();
        $this->assertSame('Yesterday: 80.00 USD earned', $item->title);
        $this->assertStringContainsString('(+100.0% vs the previous day)', $item->message);
        $this->assertStringContainsString('Top ad formats: Banner 60%, Interstitial 30%, Rewarded 10%.', $item->message);
        $this->assertStringNotContainsString('100.00', $item->message); // never gross revenue
        $this->assertSame(\App\Enums\NotificationCategory::Reports, $item->category);
        $this->assertTrue((bool) $item->email_requested);
        $this->assertSame(0, \App\Models\HorusNotification::query()->where('recipient_id', $admin->id)->where('type', 'EARNINGS_REPORT_DAILY')->count());

        // Idempotent for the same day.
        \Illuminate\Support\Facades\Artisan::call('reporting:send-earnings-digests', ['--period' => 'daily', '--date' => self::DAY]);
        $this->assertSame(1, \App\Models\HorusNotification::query()->where('type', 'EARNINGS_REPORT_DAILY')->count());

        // Delivered by the existing email pipeline.
        \Illuminate\Support\Facades\Artisan::call('notifications:deliver-email');
        \Illuminate\Support\Facades\Mail::assertSent(\App\Mail\HorusNotificationMail::class, fn ($mail) => $mail->hasTo($user->email) && $mail->item->is($item));

        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('reporting:send-earnings-digests', ['--period' => 'weekly', '--date' => self::DAY]));
        $weekly = \App\Models\HorusNotification::query()->where('type', 'EARNINGS_REPORT_WEEKLY')->sole();
        $this->assertSame('Last 7 days: 120.00 USD earned', $weekly->title);
        $this->assertStringContainsString('14 Sep – 20 Sep 2026', $weekly->message);

        // A user who turns the Reports email off still gets the in-app report only.
        app(\App\Services\Notifications\HorusNotificationService::class)->savePreference($user, \App\Enums\NotificationCategory::Reports, true, false);
        \Illuminate\Support\Facades\Artisan::call('reporting:send-earnings-digests', ['--period' => 'daily', '--date' => '2026-09-19']);
        $this->assertFalse((bool) \App\Models\HorusNotification::query()->where('type', 'EARNINGS_REPORT_DAILY')->whereNot('id', $item->id)->sole()->email_requested);
        $this->actingAs($user)->get(route('notifications.preferences'))->assertOk()->assertSee('Reports');
    }
}
