<?php

namespace Tests\Feature;

use App\Enums\OrganizationType;
use App\Enums\PublisherInvoiceStatus;
use App\Enums\PublisherPaymentProfileStatus;
use App\Enums\ReportFinality;
use App\Enums\FinancialReportingMethod;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Enums\ReportSourceCode;
use App\Enums\RoleName;
use App\Models\ConfigVersion;
use App\Models\DailyReport;
use App\Models\DemandAccount;
use App\Models\DemandNetwork;
use App\Models\DemandSite;
use App\Models\GamApiOperation;
use App\Models\GamConnection;
use App\Models\HourlyReport;
use App\Models\PublisherContract;
use App\Models\PublisherStatement;
use App\Models\ReportImportJob;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Models\SiteGamReportBinding;
use App\Services\Gam\Contracts\GamSoapTransportInterface;
use App\Services\Gam\GamSoapPayloadHydrator;
use App\Services\Gam\GamSoapVersionResolver;
use App\Services\Monetization\ReportingHealthService;
use App\Services\Reporting\Connectors\GamAdUnitReportConnector;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\MonetizationFinancialBindingService;
use App\Services\Reporting\MonetizationFinancialReadinessService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\PublisherStatementService;
use App\Services\Reporting\PublisherPaymentService;
use App\Services\Reporting\PublisherPaymentProfileService;
use App\Services\Reporting\ReportingBridge;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Reporting\SiteGamFinancialCoverage;
use App\Services\Reporting\SiteGamReportingService;
use App\Services\Reporting\SiteGamReportSynchronizer;
use App\Services\Reporting\SiteGamReportMetrics;
use App\Services\Reporting\SiteGamTodayReport;
use App\Services\Reporting\UnifiedReportService;
use Carbon\CarbonImmutable;
use Database\Seeders\DemandNetworkSeeder;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithGam;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class SiteGamReportingTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private object $google;
    private string $reportHostname;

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
        $this->reportHostname = $site->primary_domain;
        $gam = $this->makeGamConnection($horus, $admin);
        $this->google = new class implements GamSoapTransportInterface
        {
            public array $calls = [];

            public array $units = [['id' => '12345', 'name' => 'Publisher unit', 'adUnitCode' => 'publisher_unit']];

            public string $status = 'COMPLETED';
            public bool $failStatus = false;

            public string $url = 'https://storage.googleapis.com/report.csv?signature=private-download';

            public string $timezone = 'Africa/Cairo';

            public string $currency = 'USD';

            public array $networks = [];

            public int $jobs = 0;

            public ?string $reportCurrency = null;
            public bool $rejectSiteDimension = false;
            public bool $rejectOptionalViewability = false;

            public function call(GamConnection $connection, string $service, string $method, array $payload = []): array
            {
                $this->calls[] = compact('service', 'method', 'payload') + ['connection_id' => $connection->id];
                // Exercise the generated SDK objects too, not just our fake responses.
                $versions = app(GamSoapVersionResolver::class);
                $namespace = $versions->namespaceFor($versions->resolve());
                $reflection = new \ReflectionClass($namespace.'\\'.$service);
                app(GamSoapPayloadHydrator::class)->arguments($reflection->newInstanceWithoutConstructor(), $method, $payload, $namespace);

                if ($method === 'runReportJob' && in_array('HOUR', $payload['reportJob']['reportQuery']['dimensions'], true)) {
                    throw new \RuntimeException('ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS');
                }
                if ($method === 'runReportJob' && $this->rejectSiteDimension
                    && in_array('SITE_NAME', $payload['reportJob']['reportQuery']['dimensions'], true)) {
                    throw new \RuntimeException('ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS');
                }

                if ($method === 'runReportJob' && $this->rejectOptionalViewability
                    && array_intersect(array_keys(SiteGamReportMetrics::OPTIONAL_COLUMNS), $payload['reportJob']['reportQuery']['columns'])) {
                    throw new \RuntimeException('ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS');
                }

                if ($method === 'getReportJobStatus' && $this->failStatus) throw new \RuntimeException('Transient transport unavailable');

                return match ($method) {
                    'getCurrentNetwork' => $this->networks[$connection->id] ?? ['networkCode' => $connection->network_code, 'currencyCode' => $this->currency, 'timeZone' => $this->timezone],
                    'getAdUnitsByStatement' => ['results' => $this->units],
                    'runReportJob' => ['id' => (string) ++$this->jobs, 'reportQuery' => ['reportCurrency' => $this->reportCurrency]],
                    'getReportJobStatus' => ['value' => $this->status],
                    'getReportDownloadUrlWithOptions' => ['value' => $this->url],
                    default => throw new \RuntimeException('Unexpected Google call: '.$method),
                };
            }
        };
        $this->app->instance(GamSoapTransportInterface::class, $this->google);
        Http::preventStrayRequests();

        return [$admin, $publisher, $user, $site, $gam];
    }

    private function bind(array $context): SiteGamReportBinding
    {
        return app(SiteGamReportingService::class)->bind($context[3], $context[4]->id, 'Publisher unit', $context[0]);
    }

    private function csv(array $rows = [['2026-09-20', '12345', 120, 100, 95, 3, 'US$ 123450000']], bool $hourly = false, ?string $hostname = null, bool $viewability = true): string
    {
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ['Dimension.DATE', ...($hourly ? ['Dimension.HOUR'] : []), 'Dimension.AD_UNIT_ID', 'Dimension.SITE_NAME',
            ...array_map(fn ($column) => 'Column.'.$column, array_keys($viewability ? SiteGamReportMetrics::COLUMNS : SiteGamReportMetrics::CORE_COLUMNS))], escape: '');
        foreach ($rows as $row) {
            if ($viewability && count($row) === ($hourly ? 8 : 7)) {
                $row = [...$row, 40, 80];
            }
            array_splice($row, $hourly ? 3 : 2, 0, [$hostname ?? $this->reportHostname]);
            fputcsv($stream, $row, escape: '');
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function import(SiteGamReportBinding $binding, string $from = '2026-09-20', string $to = '2026-09-20')
    {
        return app(ReportImportService::class)->runConnection($binding->connection, CarbonImmutable::parse($from),
            CarbonImmutable::parse($to), ReportGranularity::Daily, ReportFinality::Finalized);
    }

    private function legacyTotalScope(array $scope): array
    {
        $scope['version'] = 'AD_UNIT_AND_EXACT_SITE_V1';
        unset($scope['metric_basis']);
        $keys = ['version', 'binding_id', 'network_code', 'ad_unit_id', 'hostname', 'currency', 'timezone', 'effective_from'];
        $scope['fingerprint'] = hash('sha256', json_encode(array_combine($keys, array_map(fn ($key) => $scope[$key], $keys)), JSON_THROW_ON_ERROR));

        return $scope;
    }

    public function test_import_intersects_selected_unit_and_exact_registered_site_using_adx_metrics_and_provenance(): void
    {
        $context = $this->context();
        $context[3]->update(['primary_domain' => 'news.publisher.example']);
        $this->reportHostname = 'news.publisher.example';
        $binding = $this->bind($context);
        $csv = $this->csv([['2026-09-20', '12345', 120, 100, 95, 3, 'US$ 1000000']]);
        foreach (['publisher.example', 'other.publisher.example', 'www.news.publisher.example', '(unknown)', '(Not applicable)'] as $foreignSite) {
            $extra = $this->csv([['2026-09-20', '12345', 120, 100, 95, 3, 'US$ 9000000']], hostname: $foreignSite);
            $csv .= substr($extra, strpos($extra, "\n") + 1);
        }
        Http::fake(['storage.googleapis.com/*' => Http::response($csv)]);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(1000, (int) $row->gross_revenue_minor);
        $this->assertSame(190, (int) $row->impressions);
        $this->assertSame($this->reportHostname, data_get($row->dimension->external_dimensions, 'gam_report_site'));
        $query = collect($this->google->calls)->firstWhere('method', 'runReportJob')['payload']['reportJob']['reportQuery'];
        $this->assertSame(['DATE', 'AD_UNIT_ID', 'SITE_NAME'], $query['dimensions']);
        $this->assertSame('WHERE AD_UNIT_ID = :unit', $query['statement']['query']);
        $this->assertSame([
            'AD_EXCHANGE_TOTAL_REQUESTS', 'AD_EXCHANGE_RESPONSES_SERVED',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_IMPRESSIONS', 'AD_EXCHANGE_LINE_ITEM_LEVEL_CLICKS',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE', 'AD_EXCHANGE_ACTIVE_VIEW_VIEWABLE_IMPRESSIONS',
            'AD_EXCHANGE_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS',
        ], $query['columns']);
        $this->assertSame('AD_EXCHANGE_V1', data_get($row->dimension->external_dimensions, 'gam_report_basis'));
        $scope = data_get($binding->connection->fresh()->configuration, 'site_report_scope');
        $this->assertSame('AD_UNIT_AND_EXACT_SITE_V2', $scope['version']);
        $this->assertSame('AD_EXCHANGE_V1', $scope['metric_basis']);
        $this->assertSame($scope['fingerprint'], data_get($row->dimension->external_dimensions, 'gam_report_scope'));
        $this->assertSame(40, (int) $row->unfilled_requests);
        $this->assertSame(40, app(\App\Services\Reporting\PerformanceMetrics::class)
            ->summarize(collect([$row->fresh()]), 'gross_revenue_minor')['ad_exchange_unmatched_requests']);
        $this->assertNull($row->unfilled_impressions);
    }

    public function test_import_validation_failure_marks_source_unhealthy_and_releases_completed_google_job(): void
    {
        $context = $this->context();
        $binding = $this->bind($context);
        $day = CarbonImmutable::parse('2026-09-21', $binding->connection->timezone);
        Http::fake(['storage.googleapis.com/*' => Http::sequence()
            ->push($this->csv([['2026-09-21', '12345', 0, 0, 0, 0, 0, 0, 0]]))
            ->push($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 'US$ 1000000', 40, 80]]))
            ->push($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 'US$ 1000000', 40, 80]]))]);
        $run = fn () => app(ReportImportService::class)->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $run()->status);
        // Exercise a local validator after Google has completed its report.
        $rejectUpdate = true;
        DailyReport::updating(function () use (&$rejectUpdate): void {
            if ($rejectUpdate) throw ValidationException::withMessages(['report' => 'Temporary report validation failure.']);
        });
        $this->google->status = 'IN_PROGRESS';
        $pending = $run();
        $this->assertSame(ReportImportStatus::Pending, $pending->status);
        $this->google->status = 'COMPLETED';
        $failed = $run();
        $this->assertSame(ReportImportStatus::Failed, $failed->status);
        $source = $binding->connection->fresh();
        $this->assertSame('ERROR', $source->status->value);
        $this->assertStringContainsString('Temporary report validation failure', $source->last_error);
        $this->assertEmpty(data_get($source->configuration, 'google_jobs'));
        $this->assertSame(ReportImportStatus::Duplicate, $pending->fresh()->status);
        $this->assertTrue($failed->next_retry_at->gt(now()));
        $this->assertSame(0, (int) DailyReport::withoutGlobalScopes()->sole()->impressions);
        $rejectUpdate = false;
        $this->assertSame(ReportImportStatus::Completed, $run()->status);
        $this->assertSame(3, $this->google->jobs);
        $source = $source->fresh();
        $this->assertSame('ACTIVE', $source->status->value);
        $this->assertNull($source->last_error);
        $this->assertSame(95, (int) DailyReport::withoutGlobalScopes()->sole()->impressions);
        $this->assertSame(100, (int) DailyReport::withoutGlobalScopes()->sole()->gross_revenue_minor);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inconsistentGoogleViewability')]
    public function test_inconsistent_optional_active_view_keeps_exact_site_revenue_and_recovers_without_duplicate_facts(int $viewable, int $measurable, bool $missingHeader): void
    {
        [$admin, $publisher, $user, $site] = $context = $this->context();
        $binding = $this->bind($context);
        $day = CarbonImmutable::parse('2026-09-21', $binding->connection->timezone);
        $inconsistent = $this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 'US$ 1000000', $viewable, $measurable]]);
        if ($missingHeader) $inconsistent = str_replace('Column.AD_EXCHANGE_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS', 'Column.IGNORED_OPTIONAL_METRIC', $inconsistent);
        Http::fake(['storage.googleapis.com/*' => Http::sequence()
            ->push($this->csv([['2026-09-21', '12345', 0, 0, 0, 0, 0, 0, 0]]))
            ->push($inconsistent)
            ->push($this->csv([['2026-09-21', '12345', 240, 200, 190, 6, 'US$ 2000000', 80, 160]]))]);
        $run = fn () => app(ReportImportService::class)->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $run()->status);
        $job = $run();
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertContains(['code' => 'GAM_OPTIONAL_ACTIVE_VIEW_UNAVAILABLE', 'dates' => ['2026-09-21']], $job->warnings);
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(100, (int) $row->gross_revenue_minor);
        $this->assertSame(95, (int) $row->impressions);
        $this->assertNull($row->active_view_viewable_impressions);
        $this->assertNull($row->active_view_measurable_impressions);
        $this->assertNull($row->viewability_bp);
        $this->assertEmpty(data_get($binding->connection->fresh()->configuration, 'google_jobs'));
        $this->actingAs($user)->get(route('publisher.reporting.index', ['from' => '2026-09-21', 'to' => '2026-09-21']))
            ->assertOk()->assertSee('Unavailable')->assertDontSee('Gross revenue')
            ->assertViewHas('performance', fn ($summary) => $summary['impressions'] === 95 && $summary['earnings_minor'] === 70 && $summary['viewability_bp'] === null);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.websites.show', ['site' => $site, 'from' => '2026-09-21', 'to' => '2026-09-21']))->assertOk()->assertSee('Unavailable');
        $this->assertSame(ReportImportStatus::Completed, $run()->status);
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(200, (int) $row->gross_revenue_minor);
        $this->assertSame(190, (int) $row->impressions);
        $this->assertSame(5000, (int) $row->viewability_bp);
        $this->assertSame(3, $this->google->jobs);
    }

    public static function inconsistentGoogleViewability(): array
    {
        return ['viewable exceeds measurable' => [50, 40, false], 'zero measurable' => [5, 0, false], 'missing paired column' => [40, 80, true]];
    }

    public function test_missing_optional_pair_does_not_block_days_without_an_exact_site_row(): void
    {
        $binding = $this->bind($this->context());
        $csv = str_replace('Column.AD_EXCHANGE_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS', 'Column.IGNORED_OPTIONAL_METRIC', $this->csv(rows: []));
        Http::fake(['storage.googleapis.com/*' => Http::response($csv)]);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(0, (int) $row->impressions);
        $this->assertSame(0, (int) $row->gross_revenue_minor);
        $this->assertNull($row->active_view_viewable_impressions);
        $this->assertNull($row->active_view_measurable_impressions);
        $this->assertNull($row->viewability_bp);
    }

    public function test_unscoped_google_csv_and_unsupported_site_query_cannot_import_or_fallback(): void
    {
        $binding = $this->bind($this->context());
        $csv = str_replace(['Dimension.AD_UNIT_ID,Dimension.SITE_NAME', ','.$this->reportHostname.','], ['Dimension.AD_UNIT_ID', ','], $this->csv());
        Http::fake(['storage.googleapis.com/*' => Http::response($csv)]);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        $this->assertDatabaseCount('daily_reports', 0);
        $this->google->rejectSiteDimension = true;
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        $this->assertDatabaseCount('daily_reports', 0);
        foreach (collect($this->google->calls)->where('method', 'runReportJob') as $call) {
            $this->assertContains('SITE_NAME', $call['payload']['reportJob']['reportQuery']['dimensions']);
            $this->assertContains('AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE', $call['payload']['reportJob']['reportQuery']['columns']);
        }
    }

    public function test_missing_duplicate_and_total_metric_headers_cannot_import_as_adx_or_become_zero_reports(): void
    {
        $binding = $this->bind($this->context());
        $valid = $this->csv();
        $invalidReports = [];
        foreach (array_keys(SiteGamReportMetrics::CORE_COLUMNS) as $column) {
            $invalidReports[] = str_replace('Column.'.$column, 'Column.MISSING_ADX_METRIC', $valid);
        }
        $invalidReports[] = str_replace('Column.AD_EXCHANGE_LINE_ITEM_LEVEL_CLICKS', 'Column.AD_EXCHANGE_LINE_ITEM_LEVEL_IMPRESSIONS', $valid);
        $invalidReports[] = str_replace([
            'AD_EXCHANGE_TOTAL_REQUESTS', 'AD_EXCHANGE_RESPONSES_SERVED',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_IMPRESSIONS', 'AD_EXCHANGE_LINE_ITEM_LEVEL_CLICKS',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE',
        ], [
            'TOTAL_AD_REQUESTS', 'TOTAL_RESPONSES_SERVED',
            'TOTAL_LINE_ITEM_LEVEL_IMPRESSIONS', 'TOTAL_LINE_ITEM_LEVEL_CLICKS',
            'TOTAL_LINE_ITEM_LEVEL_ALL_REVENUE',
        ], $valid);
        $responses = Http::sequence();
        foreach ($invalidReports as $csv) {
            $responses->push($csv);
        }
        Http::fake(['storage.googleapis.com/*' => $responses]);

        foreach ($invalidReports as $csv) {
            $job = $this->import($binding);
            $this->assertSame(ReportImportStatus::Failed, $job->status);
            $this->assertStringContainsString('missing required dimensions or metrics', $job->error_message);
            $this->assertDatabaseCount('daily_reports', 0);
        }
        $this->assertSame(count($invalidReports), $this->google->jobs);
    }

    public function test_legacy_total_basis_automatically_cuts_over_to_adx_without_rewriting_historical_facts(): void
    {
        $binding = $this->bind($this->context());
        Http::fake(['storage.googleapis.com/*' => Http::sequence()->push($this->csv())
            ->push($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 'US$ 2000000']]))]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $old = DailyReport::withoutGlobalScopes()->sole();
        $configuration = $binding->connection->fresh()->configuration;
        $legacyScope = $this->legacyTotalScope($configuration['site_report_scope']);
        $configuration['site_report_scope'] = $legacyScope;
        $dimensions = $old->dimension->external_dimensions;
        $dimensions['gam_report_scope'] = $legacyScope['fingerprint'];
        unset($dimensions['gam_report_basis']);
        $old->dimension->update(['external_dimensions' => $dimensions]);
        $before = $old->getAttributes();
        $binding->connection->update(['configuration' => $configuration]);
        $results = app(SiteGamReportSynchronizer::class)->sync($binding->fresh());
        $this->assertCount(1, $results);
        $this->assertSame(ReportImportStatus::Completed, $results[0]->status, $results[0]->error_message ?? '');
        $scope = data_get($binding->connection->fresh()->configuration, 'site_report_scope');
        $this->assertSame('2026-09-21', $scope['effective_from']);
        $this->assertSame('AD_EXCHANGE_V1', $scope['metric_basis']);
        $this->assertNotSame($legacyScope['fingerprint'], $scope['fingerprint']);
        $this->assertTrue($scope['historical_review_required']);
        $this->assertSame($before, $old->fresh()->getAttributes());
        $this->assertSame($dimensions, $old->fresh()->dimension->external_dimensions);
        $this->assertSame($legacyScope, data_get($binding->connection->fresh()->configuration, 'site_report_scope_history.0'));
        $this->assertSame(2, DailyReport::withoutGlobalScopes()->count());
        $historical = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $historical->status);
        $this->assertStringContainsString('cutover', $historical->error_message);
        $this->assertSame($before, $old->fresh()->getAttributes());
        $this->assertSame($dimensions, $old->fresh()->dimension->external_dimensions);
    }

    public function test_adx_basis_cannot_resume_a_pending_total_report_for_the_same_site_and_dates(): void
    {
        $binding = $this->bind($this->context());
        $configuration = $binding->connection->configuration;
        $legacyScope = $this->legacyTotalScope($configuration['site_report_scope']);
        $legacyColumns = ['TOTAL_AD_REQUESTS', 'TOTAL_RESPONSES_SERVED', 'TOTAL_UNMATCHED_AD_REQUESTS',
            'TOTAL_LINE_ITEM_LEVEL_IMPRESSIONS', 'TOTAL_LINE_ITEM_LEVEL_CLICKS', 'TOTAL_LINE_ITEM_LEVEL_ALL_REVENUE',
            'TOTAL_ACTIVE_VIEW_VIEWABLE_IMPRESSIONS', 'TOTAL_ACTIVE_VIEW_MEASURABLE_IMPRESSIONS',
            'TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS'];
        $legacyKey = hash('sha256', $legacyScope['fingerprint'].'|DAILY|2026-09-20|2026-09-20|USD|'.implode(',', $legacyColumns));
        $legacyJob = ['id' => '77', 'requested_at' => now()->toIso8601String(),
            'scope_fingerprint' => $legacyScope['fingerprint'], 'confirmed_report_currency' => 'USD'];
        $configuration['site_report_scope'] = $legacyScope;
        $configuration['google_jobs'] = [$legacyKey => $legacyJob];
        $binding->connection->update(['configuration' => $configuration]);
        Http::fake(['storage.googleapis.com/*' => Http::response($this->csv())]);

        $job = $this->import($binding->fresh());

        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertSame(1, $this->google->jobs);
        $statusCalls = collect($this->google->calls)->where('method', 'getReportJobStatus');
        $this->assertSame(['1'], $statusCalls->pluck('payload.reportJobId')->values()->all());
        $scope = data_get($binding->connection->fresh()->configuration, 'site_report_scope');
        $this->assertSame('AD_EXCHANGE_V1', $scope['metric_basis']);
        $this->assertNotSame($legacyScope['fingerprint'], $scope['fingerprint']);
        $this->assertSame($legacyJob, data_get($binding->connection->fresh()->configuration, 'google_jobs.'.$legacyKey));
        $this->assertSame('AD_EXCHANGE_V1', data_get(DailyReport::withoutGlobalScopes()->sole()->dimension->external_dimensions, 'gam_report_basis'));
    }

    public function test_already_imported_today_is_preserved_and_automatic_scope_starts_next_network_day(): void
    {
        $binding = $this->bind($this->context());
        $day = CarbonImmutable::parse('2026-09-21', 'Africa/Cairo');
        Http::fake(['storage.googleapis.com/*' => Http::response($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 'US$ 2000000']]))]);
        $job = app(ReportImportService::class)->runConnection($binding->connection, $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $before = DailyReport::withoutGlobalScopes()->sole()->getAttributes();
        $configuration = $binding->connection->fresh()->configuration;
        unset($configuration['site_report_scope']);
        $binding->connection->update(['configuration' => $configuration]);
        $calls = count($this->google->calls);
        $this->assertSame([], app(SiteGamReportSynchronizer::class)->sync($binding->fresh()));
        $this->assertSame('2026-09-22', data_get($binding->connection->fresh()->configuration, 'site_report_scope.effective_from'));
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->sole()->getAttributes());
        $this->assertCount($calls, $this->google->calls);
    }

    public function test_hostname_change_cannot_resume_the_previous_domains_pending_report(): void
    {
        $context = $this->context();
        $binding = $this->bind($context);
        $this->google->status = 'IN_PROGRESS';
        $this->assertSame(ReportImportStatus::Pending, $this->import($binding)->status);
        $oldScope = data_get($binding->connection->fresh()->configuration, 'site_report_scope');
        $context[3]->update(['primary_domain' => 'another.publisher.example']);
        $this->reportHostname = 'another.publisher.example';
        $this->google->status = 'COMPLETED';
        Http::fake(['storage.googleapis.com/*' => Http::response($this->csv())]);
        $job = $this->import($binding->fresh());
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertSame(2, $this->google->jobs);
        $newScope = data_get($binding->connection->fresh()->configuration, 'site_report_scope');
        $this->assertNotSame($oldScope['fingerprint'], $newScope['fingerprint']);
        $this->assertSame('another.publisher.example', data_get(DailyReport::withoutGlobalScopes()->sole()->dimension->external_dimensions, 'gam_report_site'));
    }

    public function test_conflicting_same_day_scope_facts_are_not_overwritten_or_duplicated(): void
    {
        $binding = $this->bind($this->context());
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $row = DailyReport::withoutGlobalScopes()->sole();
        $dimensions = $row->dimension->external_dimensions;
        unset($dimensions['gam_report_scope']);
        $row->dimension->update(['external_dimensions' => $dimensions]);
        $before = $row->getAttributes();
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        $this->assertStringContainsString('historical comparison preview', $job->error_message);
        $this->assertDatabaseCount('daily_reports', 1);
        $this->assertSame($before, $row->fresh()->getAttributes());
    }

    public function test_scoped_downward_correction_zeroes_the_same_fact_when_only_another_site_remains(): void
    {
        $binding = $this->bind($this->context());
        Http::fake(['storage.googleapis.com/*' => Http::sequence()->push($this->csv())
            ->push($this->csv(hostname: 'different.publisher.example'))]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $row = DailyReport::withoutGlobalScopes()->sole();
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertDatabaseCount('daily_reports', 1);
        $this->assertSame($row->id, DailyReport::withoutGlobalScopes()->sole()->id);
        $this->assertSame(0, (int) $row->fresh()->gross_revenue_minor);
        $this->assertSame(0, (int) $row->fresh()->impressions);
        $this->assertNull($row->fresh()->unfilled_impressions);
        $this->assertSame('AD_EXCHANGE_V1', data_get($row->fresh()->dimension->external_dimensions, 'gam_report_basis'));
    }

    public function test_json_key_reordering_does_not_create_another_scope_or_cutover(): void
    {
        $binding = $this->bind($this->context());
        $configuration = $binding->connection->configuration;
        $original = $configuration['site_report_scope'];
        $configuration['site_report_scope'] = array_reverse($original, true);
        $binding->connection->update(['configuration' => $configuration]);
        $events = \App\Models\AuditLog::query()->where('event', 'reporting.site_gam.exact_site_scope')->count();
        $scope = app(\App\Services\Reporting\SiteGamReportScope::class)->ensure($binding->fresh());
        $this->assertSame($original['fingerprint'], $scope['fingerprint']);
        $this->assertSame($original['effective_from'], $scope['effective_from']);
        $this->assertSame($events, \App\Models\AuditLog::query()->where('event', 'reporting.site_gam.exact_site_scope')->count());
        $this->assertArrayNotHasKey('site_report_scope_history', $binding->connection->fresh()->configuration);
    }

    public function test_unsupported_adx_viewability_retries_core_metrics_with_the_same_site_scope_and_null_counters(): void
    {
        $context = $this->context();
        $binding = $this->bind($context);
        $this->google->rejectOptionalViewability = true;
        Http::fake(['storage.googleapis.com/*' => Http::response($this->csv(viewability: false))]);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(12345, (int) $row->gross_revenue_minor);
        $this->assertSame(20, (int) $row->unfilled_requests);
        $this->assertSame(20, app(\App\Services\Reporting\PerformanceMetrics::class)
            ->summarize(collect([$row->fresh()]), 'gross_revenue_minor')['ad_exchange_unmatched_requests']);
        $this->assertNull($row->unfilled_impressions);
        $this->assertNull($row->active_view_viewable_impressions);
        $this->assertNull($row->active_view_measurable_impressions);
        $this->assertNull($row->viewability_bp);
        $expectedTotals = [
            'ad_requests' => 120, 'matched_requests' => 100, 'impressions' => 95,
            'clicks' => 3, 'gross_revenue_minor' => 12345,
        ];
        $sourceTotals = $job->source_totals;
        ksort($expectedTotals);
        ksort($sourceTotals); // MySQL JSON objects do not preserve insertion order.
        $this->assertSame($expectedTotals, $sourceTotals);
        foreach (['active_view_viewable_impressions', 'active_view_measurable_impressions', 'unfilled_impressions'] as $field) {
            $this->assertArrayNotHasKey($field, $job->source_totals);
        }
        $queries = collect($this->google->calls)->where('method', 'runReportJob')->pluck('payload.reportJob.reportQuery')->values();
        $this->assertCount(2, $queries);
        $this->assertSame(array_keys(SiteGamReportMetrics::COLUMNS), $queries[0]['columns']);
        $this->assertSame([
            'AD_EXCHANGE_TOTAL_REQUESTS', 'AD_EXCHANGE_RESPONSES_SERVED',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_IMPRESSIONS', 'AD_EXCHANGE_LINE_ITEM_LEVEL_CLICKS',
            'AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE',
        ], $queries[1]['columns']);
        $this->assertSame(['DATE', 'AD_UNIT_ID', 'SITE_NAME'], $queries[1]['dimensions']);
        $this->assertSame(array_diff_key($queries[0], ['columns' => true]), array_diff_key($queries[1], ['columns' => true]));
        $this->assertSame('AD_EXCHANGE_V1', data_get($row->dimension->external_dimensions, 'gam_report_basis'));
    }

    public function test_site_page_shows_current_estimates_without_changing_finalized_totals_or_calling_google(): void
    {
        $context = [$admin, , $publisherUser, $site] = $this->context();
        $binding = $this->bind($context);
        Http::fake(['storage.googleapis.com/*' => Http::sequence()->push($this->csv())
            ->push($this->csv([['2026-09-21', '12345', 180, 150, 125, 5, 456780000]]))]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $day = CarbonImmutable::parse('2026-09-21', 'Africa/Cairo');
        $job = app(ReportImportService::class)->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $job->status);
        $calls = count($this->google->calls);
        $count = ReportImportJob::count();

        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.sites.show', $site))->assertOk()
            ->assertSee('Today so far')->assertSee('456.78 USD')->assertSee('Last imported: 2026-09-21 13:00:00')
            ->assertSee('View full website report')
            ->assertSee(route('admin.reporting.websites.show', $site), false)
            ->assertViewHas('todayReport', fn ($report) => $report['available'] && $report['impressions'] === 125 && $report['clicks'] === 5);
        $this->assertSame($calls, count($this->google->calls));
        $this->assertSame($count, ReportImportJob::count());
        $this->assertFalse($job->settlement_eligible);
        $this->assertSame(12345, app(UnifiedReportService::class)->adminSummary('2026-09-01', '2026-09-21', 'USD')['gross_revenue_minor']);
        $this->actingAs($publisherUser)->get(route('admin.sites.show', $site))->assertForbidden();
    }

    public function test_today_report_uses_network_midnight_and_distinguishes_pending_data_from_a_real_zero(): void
    {
        $context = [$admin, , , $site] = $this->context();
        $binding = $this->bind($context);
        $day = CarbonImmutable::parse('2026-09-21', 'Africa/Cairo');
        Http::fake(['storage.googleapis.com/*' => Http::sequence()
            ->push($this->csv([['2026-09-21', '12345', 180, 150, 125, 5, 456780000]]))->push($this->csv([]))]);
        app(ReportImportService::class)->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        // UTC is still September 21, but this network's new day has started.
        $this->travelTo(CarbonImmutable::parse('2026-09-21 22:30:00', 'UTC'));
        $report = app(SiteGamTodayReport::class)->forSite($site->fresh());
        $this->assertSame('2026-09-22', $report['date']);
        $this->assertFalse($report['available']);
        $this->assertNull($report['updated_at']);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.sites.show', $site))->assertOk()->assertSee("Today's report has not arrived yet.", false)->assertDontSee('456.78 USD');

        $nextDay = $day->addDay();
        $job = app(ReportImportService::class)->runConnection($binding->connection->fresh(), $nextDay, $nextDay->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $job->status);
        $report = app(SiteGamTodayReport::class)->forSite($site->fresh());
        $this->assertTrue($report['available']);
        $this->assertSame(0, $report['gross_revenue_minor']);
        $this->assertSame('2026-09-22 01:30:00', $report['updated_at']);
        $this->get(route('admin.sites.show', $site))->assertOk()->assertSee('0.00 USD')->assertDontSee('report has not arrived yet');
    }

    public function test_today_report_is_scoped_to_the_bound_website_and_requires_reporting_permission(): void
    {
        $context = [$admin, $publisher, $publisherUser, $site] = $this->context();
        $binding = $this->bind($context);
        $day = CarbonImmutable::parse('2026-09-21', 'Africa/Cairo');
        Http::fake(['storage.googleapis.com/*' => Http::response($this->csv([['2026-09-21', '12345', 180, 150, 125, 5, 456780000]]))]);
        app(ReportImportService::class)->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
        $otherSite = $this->makeSiteFor($publisher, $publisherUser);
        $this->assertNull(app(SiteGamTodayReport::class)->forSite($otherSite));
        $row = DailyReport::withoutGlobalScopes()->sole();
        $row->dimension->update(['site_id' => $otherSite->id]);
        $this->assertFalse(app(SiteGamTodayReport::class)->forSite($site->fresh())['available']);
        $row->dimension->update(['site_id' => $site->id]);

        $support = $this->makeUser($admin->organization, RoleName::SupportAgent);
        $this->actingAs($support)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.sites.show', $site))->assertOk()->assertViewHas('todayReport', null)->assertDontSee('456.78 USD');
        $binding->connection->update(['organization_id' => $admin->organization_id]);
        $this->assertNull(app(SiteGamTodayReport::class)->forSite($site->fresh()));
    }

    public function test_admin_connects_in_one_submission_with_no_serving_changes_and_safe_search(): void
    {
        $context = [$admin, , $user, $site, $gam] = $this->context();
        $before = $site->fresh()->getAttributes();
        $configs = ConfigVersion::query()->count();
        $this->google->currency = 'AED';
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.sites.reporting.gam.store', $site), [
            'gam_connection_id' => $gam->id, 'ad_unit' => 'Publisher unit',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.sites.show', $site).'#reporting');
        $binding = SiteGamReportBinding::withoutGlobalScopes()->sole();
        $this->assertSame('2026-09-01', $binding->starts_on->toDateString());
        $this->assertSame('Africa/Cairo', $binding->connection->timezone);
        $this->assertSame('USD', $binding->connection->currency);
        $this->assertSame('USD', data_get($binding->connection->configuration, 'report_currency'));
        $this->assertSame('AED', data_get($binding->connection->configuration, 'source_network_currency'));
        $this->assertSame($site->organization_id, $binding->connection->organization_id);
        $this->assertSame($before, $site->fresh()->getAttributes());
        $this->assertSame($configs, ConfigVersion::query()->count());
        $this->assertSame($binding->id, $this->bind($context)->id);
        $this->actingAs($admin)->get(route('admin.sites.show', $site))->assertOk()->assertSee('Connect an Ad Manager ad unit')->assertSee('data-gam-report-binding', false);
        $query = "unit' OR id > 0";
        $this->getJson(route('admin.sites.reporting.gam.units', $site).'?'.http_build_query(['gam_connection_id' => $gam->id, 'q' => $query]))
            ->assertOk()->assertJsonPath('units.0.id', '12345');
        $call = end($this->google->calls);
        $this->assertStringNotContainsString($query, $call['payload']['filterStatement']['query']);
        $this->assertSame('%'.$query.'%', $call['payload']['filterStatement']['values'][0]['value']['value']);
        $this->actingAs($user)->post(route('admin.sites.reporting.gam.store', $site), ['gam_connection_id' => $gam->id, 'ad_unit' => '12345'])->assertForbidden();
        $this->getJson(route('admin.sites.reporting.gam.units', $site).'?gam_connection_id='.$gam->id)->assertForbidden();
    }

    public function test_existing_open_legacy_site_gam_connection_is_normalized_to_usd_without_replacing_binding(): void
    {
        [$admin] = $context = $this->context();
        $binding = $this->bind($context);
        $configuration = $binding->connection->configuration ?? [];
        $configuration['google_jobs'] = ['stale' => ['id' => '77', 'requested_at' => now()->toIso8601String()]];
        $configuration['sync_due'] = ['stale' => now()->addHour()->toIso8601String()];
        $binding->connection->update(['currency' => 'AED', 'configuration' => $configuration]);
        $this->google->currency = 'AED';

        $same = app(SiteGamReportingService::class)->bind($context[3], $context[4]->id, '12345', $admin);

        $this->assertSame($binding->id, $same->id);
        $this->assertSame('USD', $same->connection->currency);
        $this->assertSame('AED', data_get($same->connection->configuration, 'source_network_currency'));
        $this->assertSame('USD', data_get($same->connection->configuration, 'report_currency'));
        $this->assertArrayNotHasKey('google_jobs', $same->connection->configuration);
        $this->assertArrayNotHasKey('sync_due', $same->connection->configuration);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'reporting.site_gam.currency_normalized',
            'auditable_id' => $binding->id,
        ]);
    }

    public function test_ambiguous_unit_and_foreign_publisher_account_are_rejected_without_creating_a_binding(): void
    {
        [$admin, , $user, $site] = $context = $this->context();
        $other = $this->makeOrganization(OrganizationType::Publisher, 'Other');
        $foreign = $this->makeGamConnection($other, $admin);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.sites.reporting.gam.store', $site), ['gam_connection_id' => $foreign->id, 'ad_unit' => '12345'])->assertSessionHasErrors('gam_connection_id');
        $this->google->units[] = ['id' => '67890', 'name' => 'Publisher unit', 'adUnitCode' => 'other'];
        $this->post(route('admin.sites.reporting.gam.store', $site), ['gam_connection_id' => $context[4]->id, 'ad_unit' => 'Publisher unit'])->assertSessionHasErrors('ad_unit');
        $this->assertDatabaseCount('site_gam_report_bindings', 0);
    }

    public function test_same_hostname_cannot_be_assigned_twice_even_with_duplicate_connections(): void
    {
        [$admin, $publisher, $user, , $gam] = $context = $this->context();
        $this->bind($context);
        $otherUser = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, 'Second publisher'), RoleName::PublisherAdmin);
        $second = $this->makeSiteFor($this->makePublisherFor($otherUser), $otherUser, ['primary_domain' => $context[3]->primary_domain]);
        $duplicate = $this->makeGamConnection($admin->organization, $admin, ['network_code' => $gam->network_code]);
        $this->expectException(ValidationException::class);
        app(SiteGamReportingService::class)->bind($second, $duplicate->id, '12345', $admin);
    }

    public function test_real_csv_units_currency_rules_and_publisher_reports_use_the_existing_financial_pipeline(): void
    {
        [$admin, $publisher, , $site] = $context = $this->context();
        $this->google->currency = 'AED';
        $binding = $this->bind($context);
        app(RevenueRuleService::class)->createRule(['name' => 'Website split', 'scope_type' => 'WEBSITE', 'scope_id' => $site->id,
            'effective_from' => '2026-09-01', 'publisher_share_bp' => 8000, 'horus_share_bp' => 2000, 'mcm_partner_share_bp' => 0], $admin);
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame(12345, (int) $row->gross_revenue_minor);
        $this->assertSame(9876, (int) $row->publisher_earnings_minor);
        $this->assertTrue($row->settlement_eligible);
        $this->assertSame($site->organization_id, $row->organization_id);
        $this->assertSame($site->id, $row->dimension->site_id);
        $this->assertSame('MATCHED', $job->reconciliations()->sole()->status->value);
        $summary = app(UnifiedReportService::class)->publisherSummary($publisher, CarbonImmutable::parse('2026-09-20'), CarbonImmutable::parse('2026-09-20'));
        $this->assertSame(9876, $summary['revenue_minor']);
        $query = collect($this->google->calls)->firstWhere('method', 'runReportJob')['payload']['reportJob']['reportQuery'];
        $this->assertSame('FLAT', $query['adUnitView']);
        $this->assertSame('12345', $query['statement']['values'][0]['value']['value']);
        $this->assertSame('USD', $query['reportCurrency']);
        $this->assertSame('USD', $row->currency);
        $this->assertContains('AD_EXCHANGE_LINE_ITEM_LEVEL_REVENUE', $query['columns']);
        foreach (array_keys(SiteGamReportMetrics::OPTIONAL_COLUMNS) as $column) {
            $this->assertContains($column, $query['columns']);
        }
        $metrics = DailyReport::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(40, (int) $metrics->active_view_viewable_impressions);
        $this->assertSame(80, (int) $metrics->active_view_measurable_impressions);
        $this->assertSame(5000, (int) $metrics->viewability_bp);
        $this->assertNull($metrics->unfilled_impressions);
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.reporting.index', ['currency' => 'AED']))
            ->assertOk()
            ->assertViewHas('summary', fn (array $summary): bool => $summary['currency'] === 'USD')
            ->assertSee('Horus requests GAM revenue from Google in USD');
        $this->assertStringNotContainsString('private-download', GamApiOperation::query()->get()->toJson());
    }

    public function test_new_sites_share_the_same_automatic_currency_path_without_unit_specific_configuration(): void
    {
        [$admin, $publisher, $user, $firstSite, $gam] = $this->context();
        $this->google->currency = 'AED';
        $sites = [$firstSite, $this->makeSiteFor($publisher, $user), $this->makeSiteFor($publisher, $user)];
        $bindings = [];
        $responses = Http::sequence();
        Http::fake(['storage.googleapis.com/*' => $responses]);
        foreach ($sites as $index => $site) {
            $unit = (string) (70001 + $index);
            $this->google->units = [['id' => $unit, 'name' => 'Unit '.$index, 'adUnitCode' => 'unit_'.$index]];
            $binding = app(SiteGamReportingService::class)->bind($site, $gam->id, $unit, $admin);
            $bindings[] = $binding;
            // A newly serving unit may have requests/impressions but no revenue.
            $revenue = $index === 2 ? '0' : 'US$ 12000000';
            $responses->push($this->csv([
                ['2026-09-20', $unit, 30, 20, 20, 0, $revenue],
            ], hostname: $site->primary_domain));
            $job = $this->import($binding);
            $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
            $row = DailyReport::withoutGlobalScopes()->where('report_source_connection_id', $binding->connection->id)->sole();
            $this->assertSame($site->id, $row->dimension->site_id);
            $this->assertSame(20, (int) $row->impressions);
            $this->assertSame($index === 2 ? 0 : 1200, (int) $row->gross_revenue_minor);
            $this->assertSame('ACTIVE', app(ReportingHealthService::class)->forSite($site)['status']);
        }
        $this->assertCount(3, array_unique(array_map(fn ($binding) => $binding->connection->id, $bindings)));
        $this->assertSame(2400, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));

        // The normal scheduled refresh recovers an earlier error, importing a
        // mixed zero/paid report without reconnecting or touching the other sites.
        $third = $bindings[2];
        $third->connection->update(['status' => 'ERROR', 'last_error' => 'Earlier currency validation failure']);
        $responses
            ->push($this->csv([
                ['2026-09-19', '70003', 5, 0, 0, 0, '0'],
                ['2026-09-20', '70003', 30, 20, 20, 0, 'US$ 2500000'],
            ], hostname: $third->site->primary_domain))
            ->push($this->csv([['2026-09-21', '70003', 8, 2, 2, 0, '0']], hostname: $third->site->primary_domain));
        $results = app(SiteGamReportSynchronizer::class)->sync($third->fresh());
        $this->assertCount(2, $results);
        foreach ($results as $job) {
            $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        }
        $this->assertNull($third->connection->fresh()->last_error);
        $this->assertSame('ACTIVE', $third->connection->fresh()->status->value);
        $this->assertSame(2650, (int) DailyReport::withoutGlobalScopes()->where('finality', 'FINALIZED')->sum('gross_revenue_minor'));
        $this->assertSame([], app(SiteGamReportSynchronizer::class)->sync($third->fresh()));
    }

    public function test_google_confirmed_currency_survives_pending_resume_but_does_not_authorize_a_different_job(): void
    {
        $context = $this->context();
        $this->google->currency = 'AED';
        $this->google->reportCurrency = 'USD';
        $binding = $this->bind($context);
        $this->google->status = 'IN_PROGRESS';
        $this->assertSame(ReportImportStatus::Pending, $this->import($binding)->status);
        $checkpoint = array_values($binding->connection->fresh()->configuration['google_jobs'])[0];
        $this->assertSame('USD', $checkpoint['confirmed_report_currency']);
        $this->google->status = 'COMPLETED';
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv([
            ['2026-09-20', '12345', 120, 100, 95, 3, '123450000'],
        ]))]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $this->assertSame(1, $this->google->jobs);
        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sole()->gross_revenue_minor);
        $before = DailyReport::withoutGlobalScopes()->sole()->getAttributes();

        $this->google->reportCurrency = null;
        $failed = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $failed->status);
        $this->assertStringContainsString('did not prove', $failed->error_message);
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->sole()->getAttributes());
        $this->assertEmpty($binding->connection->fresh()->configuration['google_jobs']);

        $this->google->reportCurrency = 'USD';
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $this->assertSame(ReportImportStatus::Duplicate, $failed->fresh()->status);
        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
    }

    public function test_conflicting_google_currency_is_rejected_before_downloading_or_importing(): void
    {
        $context = $this->context();
        $this->google->currency = 'AED';
        $this->google->reportCurrency = 'AED';
        $binding = $this->bind($context);
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        $this->assertStringContainsString('unexpected currency', $job->error_message);
        Http::assertNothingSent();
        $this->assertDatabaseCount('daily_reports', 0);
    }

    public function test_converted_google_usd_flows_through_finalization_invoice_and_settlement_without_network_currency_leaking(): void
    {
        Storage::fake('local');
        [$admin, $publisher, $publisherUser, $site] = $context = $this->context();
        $finance = $this->makeUser($admin->organization, RoleName::FinanceAdmin);
        $this->google->currency = 'AED';
        $this->google->reportCurrency = 'USD';
        $binding = $this->bind($context);
        $contract = PublisherContract::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'publisher_id' => $publisher->id,
            'contract_reference' => 'USD-GAM-FLOW', 'starts_at' => '2026-09-01', 'auto_renews' => false,
            'revenue_share_percent' => 80, 'payment_threshold' => 100, 'currency' => 'USD',
            'payment_terms' => 'Net 30', 'status' => 'ACTIVE', 'created_by' => $admin->id,
        ]);
        app(RevenueRuleService::class)->createRule([
            'name' => 'USD website split', 'scope_type' => 'WEBSITE', 'scope_id' => $site->id,
            'effective_from' => '2026-09-01', 'currency' => 'USD', 'publisher_share_bp' => 8000,
            'horus_share_bp' => 2000, 'mcm_partner_share_bp' => 0,
        ], $admin);
        Http::fake(['storage.googleapis.com/*' => Http::sequence()
            ->push($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, '999000000']]))
            ->push($this->csv([['2026-09-20', '12345', 120, 100, 95, 3, '200000000']]))
            ->push($this->csv([
                ['2026-09-19', '12345', 20, 0, 0, 0, '0'],
                ['2026-09-20', '12345', 120, 100, 95, 3, '200000000'],
            ]))]);
        $day = CarbonImmutable::parse('2026-09-21', $binding->connection->timezone);
        $estimated = app(ReportImportService::class)->runConnection($binding->connection, $day, $day,
            ReportGranularity::Daily, ReportFinality::Estimated);
        $this->assertSame(ReportImportStatus::Completed, $estimated->status);
        $this->assertFalse(DailyReport::withoutGlobalScopes()->sole()->settlement_eligible);
        $this->assertDatabaseCount('publisher_statements', 0);

        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00', 'UTC'));
        $periods = app(FinancialPeriodService::class);
        $period = $periods->periodFor('2026-09-01', 'USD');
        $this->google->reportCurrency = null;
        $failed = $this->import($binding, '2026-09-01', '2026-09-30');
        $this->assertSame(ReportImportStatus::Failed, $failed->status);
        $this->assertFalse($periods->readiness($period)['ready']);
        $this->google->reportCurrency = 'USD';
        $finalized = $this->import($binding, '2026-09-01', '2026-09-30');
        $this->assertSame(ReportImportStatus::Completed, $finalized->status, $finalized->error_message ?? '');
        $this->assertSame(ReportImportStatus::Duplicate, $failed->fresh()->status);
        $this->assertSame(20000, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $this->assertSame(16000, (int) DailyReport::withoutGlobalScopes()->sum('publisher_earnings_minor'));
        $this->assertSame(['USD'], DailyReport::withoutGlobalScopes()->pluck('currency')->unique()->values()->all());
        $readiness = $periods->readiness($period);
        $this->assertTrue($readiness['ready'], json_encode($readiness));

        // A contract amount in another currency must never silently become a
        // USD threshold or let a partial financial close persist.
        $contract->update(['currency' => 'AED']);
        try {
            $periods->close($period, $admin);
            $this->fail('A foreign-currency payment threshold must not be relabelled as USD.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment_threshold', $exception->errors());
        }
        $this->assertSame('OPEN', $period->fresh()->status->value);
        $this->assertDatabaseCount('monthly_reports', 0);
        $this->assertDatabaseCount('publisher_statements', 0);
        $contract->update(['currency' => 'USD']);
        $periods->close($period->fresh(), $admin);
        $statement = PublisherStatement::withoutGlobalScopes()->sole();
        $this->assertSame('USD', $statement->currency);
        $this->assertSame(20000, (int) $statement->gross_revenue_minor);
        $this->assertSame(16000, (int) $statement->balance_due_minor);
        $this->assertSame(10000, (int) $statement->payment_threshold_minor);
        $this->assertSame(PublisherInvoiceStatus::Required, $statement->publisher_invoice_status);
        $snapshot = $statement->snapshot_hash;
        // The existing scheduler skips the closed month; closing twice does not
        // regenerate invoices or money. No actual payment provider is contacted.
        $periods->close($period->fresh(), $admin);
        $this->assertSame($snapshot, $statement->fresh()->snapshot_hash);
        $statements = app(PublisherStatementService::class);
        $statements->uploadInvoice($statement, UploadedFile::fake()->create('invoice.pdf', 10, 'application/pdf'),
            'PUB-USD-001', $publisherUser);
        $statements->reviewInvoice($statement->fresh(), PublisherInvoiceStatus::Accepted, $finance);
        $profile = app(PublisherPaymentProfileService::class)->save($publisher, [
            'beneficiary_name' => 'Publisher', 'payment_method' => 'BANK_TRANSFER', 'currency' => 'USD',
            'country' => 'US', 'account_reference' => 'USD-TEST-ACCOUNT',
        ], $publisherUser);
        app(PublisherPaymentProfileService::class)->review($profile, PublisherPaymentProfileStatus::Verified, $admin);
        $payments = app(PublisherPaymentService::class);
        $payment = $payments->create($statement->fresh(), 16000, ['payment_method' => 'BANK_TRANSFER'], $admin);
        $payments->approve($payment, $finance);
        $payments->markPaid($payment->fresh(), 'USD-GAM-SETTLEMENT', $admin);
        $this->assertSame('USD', $payment->fresh()->currency);
        $this->assertSame(16000, (int) $payment->fresh()->settled_amount_minor);
        $this->assertSame('PAID', $statement->fresh()->status->value);
        $this->assertSame(0, (int) $statement->fresh()->balance_due_minor);
        $this->assertSame($snapshot, $statement->fresh()->snapshot_hash);
    }

    public function test_pending_google_job_is_resumed_without_duplicate_submission_or_false_zero_revenue(): void
    {
        $binding = $this->bind($this->context());
        $this->google->status = 'IN_PROGRESS';
        $pending = $this->import($binding);
        $this->assertSame(ReportImportStatus::Pending, $pending->status);
        $this->import($binding);
        $this->assertSame(1, $this->google->jobs);
        $this->assertDatabaseCount('daily_reports', 0);
        $this->google->status = 'COMPLETED';
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $this->assertSame(ReportImportStatus::Duplicate, $pending->fresh()->status);
        $this->assertSame(1, $this->google->jobs);
        $this->assertEmpty($binding->connection->fresh()->configuration['google_jobs']);
    }

    public function test_repeat_and_corrected_empty_snapshots_replace_rows_instead_of_adding_revenue(): void
    {
        $binding = $this->bind($this->context());
        Http::fake(['storage.googleapis.com/*' => Http::sequence()->push($this->csv())->push($this->csv())->push($this->csv([]))]);
        $this->import($binding, '2026-09-19', '2026-09-20');
        $again = $this->import($binding, '2026-09-19', '2026-09-20');
        $this->assertSame(ReportImportStatus::Completed, $again->status, json_encode($again->toArray()));
        $this->assertSame(2, $again->duplicate_count, json_encode($again->toArray()));
        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $corrected = $this->import($binding, '2026-09-19', '2026-09-20');
        $this->assertSame(ReportImportStatus::Completed, $corrected->status);
        $run = $corrected->reconciliations()->sole();
        $this->assertSame('MATCHED', $run->status->value);
        $this->assertSame(0, $run->source_totals['gross_revenue_minor']);
        $this->assertSame(0, $run->differences['gross_revenue_minor']['difference']);
        $this->assertDatabaseCount('daily_reports', 2);
        $this->assertSame(0, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
    }

    public function test_wrong_unit_and_malformed_downloads_fail_atomically_and_do_not_become_zero_reports(): void
    {
        $binding = $this->bind($this->context());
        Http::fake([
            'storage.googleapis.com/*' => Http::sequence()
                ->push($this->csv([['2026-09-20', '999', 1, 1, 1, 0, 10000]]))
                ->push('<html>Error</html>')
                ->push($this->csv([['2026-09-20', '12345', 1, 1, 1, 0, 'AED 10000']])),
        ]);

        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        $this->assertStringContainsString('outside the selected ad unit', strtolower((string) $job->error_message));
        $this->assertDatabaseCount('daily_reports', 0);

        $malformed = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $malformed->status);
        $this->assertDatabaseCount('daily_reports', 0);

        $wrongCurrency = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $wrongCurrency->status);
        $this->assertStringContainsString('unexpected currency', strtolower((string) $wrongCurrency->error_message));
        $this->assertDatabaseCount('daily_reports', 0);

        $this->assertSame(3, $this->google->jobs, 'Each terminal bad artifact must force a fresh Google report job on retry.');
    }

    public function test_download_url_is_restricted_to_google_without_exposing_temporary_credentials(): void
    {
        $binding = $this->bind($this->context());
        $this->google->url = 'https://attacker.invalid/report?signature=private-download';
        $job = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $job->status);
        Http::assertNothingSent();
        $this->assertStringNotContainsString('private-download', $job->error_message);
        $this->assertDatabaseCount('daily_reports', 0);
    }

    public function test_csv_overlap_is_excluded_only_for_this_site_and_previous_days_are_preserved(): void
    {
        [$admin, $publisher, $user, $site] = $context = $this->context();
        $csv = ReportSourceConnection::withoutGlobalScopes()->create(['organization_id' => $publisher->organization_id,
            'report_source_id' => ReportSource::where('code', ReportSourceCode::CustomCsv->value)->value('id'), 'name' => 'Existing CSV',
            'connection_type' => 'CSV', 'currency' => 'USD', 'timezone' => 'UTC', 'is_enabled' => true, 'status' => 'ACTIVE']);
        $imports = app(ReportImportService::class);
        $oldDay = CarbonImmutable::parse('2026-09-10');
        $imports->importRows($csv, [['date' => '2026-09-10', 'site_id' => $site->id, 'gross_revenue_minor' => 1000]], ReportGranularity::Daily, ReportFinality::Finalized, $oldDay, $oldDay, $admin, importType: 'CSV');
        $binding = $this->bind($context);
        $this->assertSame('2026-09-11', $binding->starts_on->toDateString());
        $otherSite = $this->makeSiteFor($publisher, $user);
        $day = CarbonImmutable::parse('2026-09-20');
        $job = $imports->importRows($csv, [
            ['date' => '2026-09-20', 'site_id' => $site->id, 'gross_revenue_minor' => 2000],
            ['date' => '2026-09-20', 'site_id' => $otherSite->id, 'gross_revenue_minor' => 3000],
        ], ReportGranularity::Daily, ReportFinality::Finalized, $day, $day, $admin, importType: 'CSV', sourceTotals: ['gross_revenue_minor' => 5000]);
        $this->assertSame(ReportImportStatus::Completed, $job->status);
        $this->assertSame(1, $job->row_count);
        $this->assertSame('MATCHED', $job->reconciliations()->sole()->status->value);
        $this->assertSame(4000, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $this->assertSame('SITE_REPORTING_SOURCE_EXCLUDED_ROWS', $job->warnings[0]['code']);
        $this->expectException(ValidationException::class);
        $imports->importRows($binding->connection, [], ReportGranularity::Daily, ReportFinality::Finalized, $day, $day, $admin, importType: 'CSV');
    }

    public function test_complete_month_reaches_financial_close_and_incomplete_month_blocks_close(): void
    {
        [$admin] = $context = $this->context();
        $binding = $this->bind($context);
        $period = app(FinancialPeriodService::class)->periodFor('2026-09-20', 'USD');
        $this->assertCount(1, app(SiteGamFinancialCoverage::class)->blockers($period));
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00'));
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $job = $this->import($binding, '2026-09-01', '2026-09-30');
        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertCount(0, app(SiteGamFinancialCoverage::class)->blockers($period));
        $readiness = app(FinancialPeriodService::class)->readiness($period);
        $this->assertTrue($readiness['ready'], json_encode($readiness['blockers']));
        app(FinancialPeriodService::class)->close($period, $admin);
        $this->assertSame('CLOSED', $period->fresh()->status->value);
        $this->assertDatabaseCount('publisher_statements', 1);
        $blocked = $this->import($binding);
        $this->assertSame(ReportImportStatus::BlockedClosedPeriod, $blocked->status, $blocked->error_message ?? '');
        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('multiNetworkClocks')]
    public function test_london_and_dubai_sources_keep_independent_days_currency_and_publisher_totals(string $instant, string $londonDay, string $dubaiDay): void
    {
        [$admin, $publisher, $user, $londonSite, $londonGam] = $this->context();
        $this->travelTo(CarbonImmutable::parse($instant, 'UTC'));
        $dubaiSite = $this->makeSiteFor($publisher, $user);
        $dubaiGam = $this->makeGamConnection($admin->organization, $admin);
        $this->google->reportCurrency = 'USD';
        $this->google->networks = [
            $londonGam->id => ['networkCode' => $londonGam->network_code, 'currencyCode' => 'GBP', 'timeZone' => 'Europe/London'],
            $dubaiGam->id => ['networkCode' => $dubaiGam->network_code, 'currencyCode' => 'AED', 'timeZone' => 'Asia/Dubai'],
        ];
        $london = app(SiteGamReportingService::class)->bind($londonSite, $londonGam->id, '12345', $admin);
        $dubai = app(SiteGamReportingService::class)->bind($dubaiSite, $dubaiGam->id, '12345', $admin);
        $byConnection = [$londonGam->id => [$londonSite, 1000000, 95], $dubaiGam->id => [$dubaiSite, 2000000, 190]];
        Http::fake(['storage.googleapis.com/*' => function () use ($byConnection) {
            $call = collect($this->google->calls)->last(fn ($call) => $call['method'] === 'runReportJob');
            [$site, $micros, $impressions] = $byConnection[$call['connection_id']];
            $end = $call['payload']['reportJob']['reportQuery']['endDate'];
            $date = sprintf('%04d-%02d-%02d', $end['year'], $end['month'], $end['day']);
            return Http::response($this->csv([[$date, '12345', 240, 200, $impressions, 3, $micros]], hostname: $site->primary_domain));
        }]);
        foreach ([$london, $dubai] as $binding) {
            $jobs = app(SiteGamReportSynchronizer::class)->sync($binding);
            $this->assertCount(2, $jobs);
            foreach ($jobs as $job) $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        }
        foreach ([[$london, $londonDay, 'GBP', 100, 95], [$dubai, $dubaiDay, 'AED', 200, 190]] as [$binding, $day, $sourceCurrency, $gross, $impressions]) {
            $source = $binding->connection->fresh();
            $this->assertSame('USD', $source->currency);
            $this->assertSame($sourceCurrency, data_get($source->configuration, 'source_network_currency'));
            $fact = DailyReport::withoutGlobalScopes()->where('report_source_connection_id', $source->id)->where('finality', ReportFinality::Estimated)->sole();
            $this->assertSame($day, $fact->report_date->toDateString());
            $this->assertSame($gross, (int) $fact->gross_revenue_minor);
            $this->assertSame($impressions, (int) $fact->impressions);
            $this->assertSame($binding->gam_connection_id, $fact->dimension->gam_connection_id);
            $this->assertSame($binding->site_id, $fact->dimension->site_id);
            $this->assertSame($binding->site->primary_domain, data_get($fact->dimension->external_dimensions, 'gam_report_site'));
            $this->assertSame($day, app(SiteGamTodayReport::class)->forSite($binding->site)['date']);
        }
        $publisherSummary = app(\App\Services\Reporting\PublisherPerformanceService::class)->summary($publisher, '2026-10-01', '2026-10-31');
        $this->assertSame(570, $publisherSummary['impressions']);
        $this->assertSame((int) DailyReport::withoutGlobalScopes()->sum('publisher_earnings_minor'), $publisherSummary['earnings_minor']);
        $this->assertArrayNotHasKey('gross_revenue_minor', $publisherSummary);
        $this->assertCount(2, $publisherSummary['websites']);
        foreach (collect($this->google->calls)->where('method', 'runReportJob') as $call) {
            $query = $call['payload']['reportJob']['reportQuery'];
            $this->assertSame('USD', $query['reportCurrency']);
            $this->assertSame('PUBLISHER', $query['timeZoneType']);
        }
    }

    public static function multiNetworkClocks(): array
    {
        return [
            'before UK daylight saving ends' => ['2026-10-24 23:30:00', '2026-10-25', '2026-10-25'],
            'after UK daylight saving ends' => ['2026-10-25 23:30:00', '2026-10-25', '2026-10-26'],
        ];
    }

    public function test_scheduler_refreshes_daily_estimates_hourly_without_incompatible_hour_dimensions(): void
    {
        $context = $this->context();
        $this->google->timezone = 'Asia/Tokyo';
        $this->travelTo(CarbonImmutable::parse('2026-09-20 16:00:00', 'UTC'));
        $binding = $this->bind($context);
        $this->google->status = 'IN_PROGRESS';
        app(SiteGamReportSynchronizer::class)->sync($binding);
        $queries = collect($this->google->calls)->where('method', 'runReportJob')->values();
        $this->assertCount(2, $queries);
        $this->assertSame(20, $queries[0]['payload']['reportJob']['reportQuery']['endDate']['day']);
        $this->assertSame(21, $queries[1]['payload']['reportJob']['reportQuery']['startDate']['day']);
        $this->assertSame(['DATE', 'AD_UNIT_ID', 'SITE_NAME'], $queries[1]['payload']['reportJob']['reportQuery']['dimensions']);
        $this->assertSame(array_keys(GamAdUnitReportConnector::COLUMNS), $queries[1]['payload']['reportJob']['reportQuery']['columns']);
        $this->travel(5)->minutes();
        app(SiteGamReportSynchronizer::class)->sync($binding->fresh());
        $this->assertSame(2, $this->google->jobs);
        $this->assertDatabaseCount('hourly_reports', 0);
        $this->assertDatabaseCount('daily_reports', 0);
        $this->google->status = 'COMPLETED';
        Http::fake(['storage.googleapis.com/*' => function () {
            $id = collect($this->google->calls)->where('method', 'getReportDownloadUrlWithOptions')->last()['payload']['reportJobId'];

            return Http::response($id === '2'
                ? $this->csv([['2026-09-21', '12345', 10, 9, 8, 1, 1250000]]) : $this->csv());
        }]);
        $this->travel(5)->minutes();
        app(SiteGamReportSynchronizer::class)->sync($binding->fresh());
        $this->assertSame(2, $this->google->jobs);
        $this->assertSame(21, DailyReport::withoutGlobalScopes()->count());
        $this->assertSame(0, HourlyReport::withoutGlobalScopes()->count());
        $today = DailyReport::withoutGlobalScopes()->whereDate('report_date', '2026-09-21')->sole();
        $this->assertSame(125, (int) $today->gross_revenue_minor);
        $this->assertFalse((bool) $today->settlement_eligible);
        $this->assertSame('ESTIMATED', $today->finality->value);
        $this->assertSame(0, $binding->connection->imports()->where('status', 'PENDING')->count());
        $before = count($this->google->calls);
        app(SiteGamReportSynchronizer::class)->sync($binding->fresh());
        $this->assertSame($before, count($this->google->calls));
    }

    public function test_legacy_hourly_retry_becomes_one_daily_snapshot_and_keeps_all_metrics_and_financial_finality(): void
    {
        $binding = $this->bind($this->context());
        $day = CarbonImmutable::parse('2026-09-21', 'Africa/Cairo');
        $legacy = ReportImportJob::withoutGlobalScopes()->create([
            'organization_id' => $binding->organization_id, 'report_source_connection_id' => $binding->connection->id,
            'import_type' => 'API', 'granularity' => 'HOURLY', 'finality' => 'ESTIMATED', 'status' => 'FAILED',
            'period_start' => $day, 'period_end' => $day->endOfDay(), 'idempotency_key' => hash('sha256', 'legacy-hourly'),
            'error_message' => 'ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS', 'next_retry_at' => now()->subMinute(),
        ]);
        $legacyKey = hash('sha256', 'HOURLY|2026-09-21|2026-09-21');
        $binding->connection->update(['status' => 'ERROR', 'last_error' => $legacy->error_message,
            'configuration' => array_replace($binding->connection->configuration, ['google_jobs' => [$legacyKey => ['id' => '999', 'requested_at' => now()->toIso8601String()]]])]);
        Http::fake(['storage.googleapis.com/*' => Http::sequence()
            ->push($this->csv([['2026-09-21', '12345', 120, 100, 95, 3, 123450000]]))
            ->push($this->csv([['2026-09-21', '12345', 130, 108, 101, 4, 135000000]]))
            ->push($this->csv([['2026-09-21', '12345', 130, 108, 101, 4, 140000000]]))]);
        $imports = app(ReportImportService::class);
        $run = fn () => $imports->runConnection($binding->connection->fresh(), $day, $day->endOfDay(), ReportGranularity::Hourly, ReportFinality::Estimated);
        $first = $run();
        $this->assertSame(ReportImportStatus::Completed, $first->status, $first->error_message ?? '');
        $this->assertSame(ReportGranularity::Daily, $first->granularity);
        $this->assertSame(ReportImportStatus::Duplicate, $legacy->fresh()->status);
        $this->assertArrayNotHasKey($legacyKey, $binding->connection->fresh()->configuration['google_jobs']);
        $this->assertSame('ACTIVE', $binding->connection->fresh()->status->value);
        $this->assertNull($binding->connection->fresh()->last_error);
        $this->assertNull($binding->connection->fresh()->last_finalized_import_at);
        $this->assertSame(ReportImportStatus::Completed, $run()->status);
        $this->assertDatabaseCount('hourly_reports', 0);
        $row = DailyReport::withoutGlobalScopes()->sole();
        $this->assertSame([130, 108, 22, 101, 4, 13500], array_map('intval', [$row->ad_requests, $row->matched_requests,
            $row->unfilled_requests, $row->impressions, $row->clicks, $row->gross_revenue_minor]));
        $this->assertFalse($row->settlement_eligible);
        $this->travelTo($day->addDay()->addHours(10));
        $final = $this->import($binding, '2026-09-21', '2026-09-21');
        $this->assertSame(ReportImportStatus::Completed, $final->status, $final->error_message ?? '');
        $row = $row->fresh();
        $this->assertSame('FINALIZED', $row->finality->value);
        $this->assertTrue($row->settlement_eligible);
        $this->assertSame(14000, (int) $row->gross_revenue_minor);
        $this->assertDatabaseCount('daily_reports', 1);
    }

    public function test_scheduler_recovers_a_previous_day_legacy_hourly_failure_as_finalized_daily_data(): void
    {
        $binding = $this->bind($this->context());
        $day = CarbonImmutable::parse('2026-09-20', 'Africa/Cairo');
        $legacy = ReportImportJob::withoutGlobalScopes()->create([
            'organization_id' => $binding->organization_id, 'report_source_connection_id' => $binding->connection->id,
            'import_type' => 'API', 'granularity' => 'HOURLY', 'finality' => 'ESTIMATED', 'status' => 'FAILED',
            'period_start' => $day, 'period_end' => $day->endOfDay(), 'idempotency_key' => hash('sha256', 'yesterday-hourly'),
            'error_message' => 'ReportError.COLUMNS_NOT_SUPPORTED_FOR_REQUESTED_DIMENSIONS', 'next_retry_at' => now()->subMinute(),
        ]);
        $binding->connection->update(['configuration' => array_replace($binding->connection->configuration, ['sync_due' => [
            'www_v1_daily_2026-09-01_2026-09-20' => now()->addHours(6)->toIso8601String(),
            'www_v1_intraday_2026-09-21' => now()->addHour()->toIso8601String(),
        ]])]);
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $results = app(SiteGamReportSynchronizer::class)->sync($binding->fresh());
        $this->assertCount(1, $results);
        $this->assertSame(ReportImportStatus::Completed, $results[0]->status, $results[0]->error_message ?? '');
        $this->assertSame(ReportGranularity::Daily, $results[0]->granularity);
        $this->assertSame(ReportFinality::Finalized, $results[0]->finality);
        $this->assertSame(ReportImportStatus::Duplicate, $legacy->fresh()->status);
        $this->assertDatabaseCount('hourly_reports', 0);
        $this->assertTrue(DailyReport::withoutGlobalScopes()->sole()->settlement_eligible);
        $this->assertSame([], app(SiteGamReportSynchronizer::class)->sync($binding->fresh()));
        $this->assertSame(1, $this->google->jobs);
    }

    public function test_expired_google_jobs_are_replaced_and_a_success_clears_prior_failures(): void
    {
        $binding = $this->bind($this->context());
        $this->google->status = 'IN_PROGRESS';
        $this->import($binding);
        $this->travel(7)->hours();
        $failed = $this->import($binding);
        $this->assertSame(ReportImportStatus::Failed, $failed->status);
        $this->assertSame(0, $binding->connection->imports()->where('status', 'PENDING')->count());
        $this->google->status = 'COMPLETED';
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $this->assertSame(2, $this->google->jobs);
        $this->assertSame(ReportImportStatus::Duplicate, $failed->fresh()->status);
        $this->assertSame('ACTIVE', $binding->connection->fresh()->status->value);
    }

    public function test_changing_unit_preserves_old_reports_and_versions_the_effective_dates(): void
    {
        $context = $this->context();
        $first = $this->bind($context);
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->import($first);
        $this->google->units = [['id' => '67890', 'name' => 'Replacement', 'adUnitCode' => 'replacement']];
        $second = $this->bind($context);
        $this->assertSame('2026-09-21', $second->starts_on->toDateString());
        $this->assertSame('2026-09-20', $first->fresh()->ends_on->toDateString());
        $this->assertNull($first->fresh()->active_site_id);
        $this->assertSame($context[3]->id, $second->active_site_id);
        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $this->assertNotSame($first->report_source_connection_id, $second->report_source_connection_id);
        $this->assertSame(ReportImportStatus::Failed, $this->import($second)->status);
    }

    public function test_generic_reporting_endpoint_cannot_create_an_unverified_ad_unit_source(): void
    {
        [$admin] = $this->context();
        $source = ReportSource::query()->where('code', 'GAM_AD_UNIT')->sole();
        $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.reporting.connections.store'), ['report_source_id' => $source->id, 'name' => 'Forged',
                'connection_type' => 'CUSTOM', 'currency' => 'USD', 'timezone' => 'UTC'])
            ->assertSessionHasErrors('report_source_id');
        $this->assertDatabaseCount('site_gam_report_bindings', 0);
        $this->assertDatabaseCount('report_source_connections', 0);
    }

    public function test_site_source_satisfies_direct_account_coverage_without_hiding_an_uncovered_second_site(): void
    {
        [$admin, $publisher, $user, $site] = $context = $this->context();
        $this->seed(DemandNetworkSeeder::class);
        $network = DemandNetwork::where('code', 'CUSTOM')->first() ?? DemandNetwork::firstOrFail();
        $account = DemandAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id, 'demand_network_id' => $network->id, 'name' => 'Site demand',
            'scope' => 'HORUS_MEDIA', 'integration_mode' => 'DIRECT_JS', 'approval_status' => 'APPROVED', 'is_enabled' => true,
        ]);
        $mapping = ['organization_id' => $site->organization_id, 'demand_account_id' => $account->id,
            'approval_status' => 'APPROVED', 'is_enabled' => true, 'integration_mode' => 'DIRECT_JS'];
        DemandSite::withoutGlobalScopes()->create($mapping + ['site_id' => $site->id]);
        $binding = $this->bind($context);
        $period = app(FinancialPeriodService::class)->periodFor('2026-09-01', 'USD');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00'));
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding, '2026-09-01', '2026-09-30')->status);
        $readiness = app(MonetizationFinancialReadinessService::class);
        $this->assertCount(1, $readiness->blockersForPeriod($period), 'Site GAM must not silently cover independent provider revenue.');

        $financialBinding = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $admin,
            [
                'site_gam_included' => true,
                'site_gam_inclusion_reason' => 'Provider contract confirms revenue is included in the bound Site GAM unit.',
            ],
        );
        $this->assertCount(0, $readiness->blockersForPeriod($period));
        $configuration = $financialBinding->configuration + ['site_gam_included_period' => '2026-09'];
        $financialBinding = app(MonetizationFinancialBindingService::class)->bind($account, $financialBinding->source,
            FinancialReportingMethod::Csv, 'USD', 'UTC', $admin, $configuration);
        $this->assertCount(0, $readiness->blockersForPeriod($period));
        $october = app(FinancialPeriodService::class)->periodFor('2026-10-01', 'USD');
        $this->assertTrue($readiness->blockersForPeriod($october)->contains('subject_id', $account->id), 'September approval must not cover October.');

        try {
            app(ReportImportService::class)->importRows(
                $financialBinding->connection,
                [[
                    'date' => '2026-09-20',
                    'publisher_id' => $publisher->id,
                    'site_id' => $site->id,
                    'gross_revenue_minor' => 9999,
                    'currency' => 'USD',
                ]],
                ReportGranularity::Daily,
                ReportFinality::Finalized,
                CarbonImmutable::parse('2026-09-20'),
                CarbonImmutable::parse('2026-09-20'),
                $admin,
                'must-not-double-count-provider-revenue',
                importType: 'CSV',
            );
            $this->fail('Provider revenue must not be imported separately when Site GAM is declared canonical.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source', $exception->errors());
        }

        $other = $this->makeSiteFor($publisher, $user);
        DemandSite::withoutGlobalScopes()->create($mapping + ['site_id' => $other->id]);
        $this->assertCount(0, $readiness->blockersForPeriod($period), 'An October site cannot invalidate verified September coverage.');
        $other->forceFill(['created_at' => '2026-09-21 00:00:00'])->save();
        $this->assertCount(1, $readiness->blockersForPeriod($period));

        // The website was submitted in September, but could only serve in October.
        $other->update(['approved_at' => now()]);
        $this->assertCount(1, $readiness->blockersForPeriod($period), 'Approval time alone cannot rule out reactivation.');
        $other->statusHistory()->create(['organization_id' => $other->organization_id,
            'previous_status' => 'PENDING_REVIEW', 'new_status' => 'APPROVED', 'changed_by' => $admin->id]);
        $this->assertCount(0, $readiness->blockersForPeriod($period));
        $other->statusHistory()->create(['organization_id' => $other->organization_id,
            'previous_status' => 'ACTIVE', 'new_status' => 'SUSPENDED', 'changed_by' => $admin->id,
            'created_at' => '2026-09-30 23:59:59']);
        $this->assertCount(1, $readiness->blockersForPeriod($period), 'Reapproval cannot hide earlier service.');
    }

    public function test_declared_site_gam_coverage_is_exclusive_and_cannot_fallback_to_duplicate_provider_rows(): void
    {
        [$admin, $publisher, , $site] = $context = $this->context();
        $this->seed(DemandNetworkSeeder::class);
        $network = DemandNetwork::where('code', 'CUSTOM')->first() ?? DemandNetwork::firstOrFail();
        $account = DemandAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'demand_network_id' => $network->id,
            'name' => 'Attested Site GAM demand',
            'scope' => 'HORUS_MEDIA',
            'integration_mode' => 'DIRECT_JS',
            'approval_status' => 'APPROVED',
            'is_enabled' => true,
        ]);
        DemandSite::withoutGlobalScopes()->create([
            'organization_id' => $site->organization_id,
            'demand_account_id' => $account->id,
            'site_id' => $site->id,
            'approval_status' => 'APPROVED',
            'is_enabled' => true,
            'integration_mode' => 'DIRECT_JS',
        ]);

        $siteBinding = $this->bind($context);
        $period = app(FinancialPeriodService::class)->periodFor('2026-09-01', 'USD');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00'));
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $siteJob = $this->import($siteBinding, '2026-09-01', '2026-09-30');
        $this->assertSame(ReportImportStatus::Completed, $siteJob->status, $siteJob->error_message ?? '');

        $financial = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $admin,
            [
                'site_gam_included' => true,
                'site_gam_inclusion_reason' => 'Provider settlement is contractually included in the bound Site GAM reporting unit.',
            ],
        );

        $providerDay = CarbonImmutable::parse('2026-09-20');
        try {
            app(ReportImportService::class)->importRows(
                $financial->connection,
                [[
                    'date' => $providerDay->toDateString(),
                    'publisher_id' => $publisher->id,
                    'site_id' => $site->id,
                    'impressions' => 95,
                    'gross_revenue_minor' => 99999,
                    'currency' => 'USD',
                ]],
                ReportGranularity::Daily,
                ReportFinality::Finalized,
                $providerDay,
                $providerDay,
                $admin,
                importType: 'CSV',
                sourceTotals: ['impressions' => 95, 'gross_revenue_minor' => 99999],
            );
            $this->fail('Provider-specific revenue must not import while Site GAM is the declared canonical source.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source', $exception->errors());
            $this->assertStringContainsString('Site GAM', $exception->errors()['source'][0]);
        }

        $this->assertSame(12345, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
        $this->assertCount(0, app(MonetizationFinancialReadinessService::class)->blockersForPeriod($period));

        DailyReport::withoutGlobalScopes()
            ->where('report_source_connection_id', $siteBinding->report_source_connection_id)
            ->whereDate('report_date', '2026-09-25')
            ->delete();

        $blockers = app(MonetizationFinancialReadinessService::class)->blockersForPeriod($period);
        $providerBlocker = $blockers->firstWhere('subject_id', $account->id);
        $this->assertNotNull($providerBlocker);
        $this->assertSame('SITE_GAM_DECLARED_COVERAGE_INCOMPLETE', $providerBlocker['reasons'][0]['code']);
    }

    public function test_full_network_import_cannot_duplicate_the_bound_google_unit_even_without_a_site_mapping(): void
    {
        [$admin, , , , $gam] = $context = $this->context();
        $this->bind($context);
        $network = app(ReportingBridge::class)->connectionForGam($gam, $admin);
        $day = CarbonImmutable::parse('2026-09-20');
        $job = app(ReportImportService::class)->importRows($network, [
            ['date' => '2026-09-20', 'ad_unit_id' => '12345', 'gross_revenue_minor' => 1000],
            ['date' => '2026-09-20', 'ad_unit_id' => '67890', 'gross_revenue_minor' => 2000],
        ], ReportGranularity::Daily, ReportFinality::Finalized, $day, $day, $admin, importType: 'API');
        $this->assertSame(ReportImportStatus::Completed, $job->status);
        $this->assertSame(1, $job->row_count);
        $this->assertSame(2000, (int) DailyReport::withoutGlobalScopes()->sum('gross_revenue_minor'));
    }

    public function test_site_gam_ownership_does_not_suppress_independent_provider_financial_rows(): void
    {
        [$admin, , , $site] = $context = $this->context();
        $this->bind($context);
        $this->seed(DemandNetworkSeeder::class);

        $network = DemandNetwork::where('code', 'CUSTOM')->first() ?? DemandNetwork::firstOrFail();
        $account = DemandAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id,
            'demand_network_id' => $network->id,
            'name' => 'Independent Direct Provider',
            'scope' => 'HORUS_MEDIA',
            'integration_mode' => 'DIRECT_JS',
            'approval_status' => 'APPROVED',
            'is_enabled' => true,
        ]);
        DemandSite::withoutGlobalScopes()->create([
            'organization_id' => $site->organization_id,
            'demand_account_id' => $account->id,
            'site_id' => $site->id,
            'approval_status' => 'APPROVED',
            'is_enabled' => true,
            'integration_mode' => 'DIRECT_JS',
        ]);
        $financial = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $admin,
        );

        $day = CarbonImmutable::parse('2026-09-20');
        $job = app(ReportImportService::class)->importRows(
            $financial->connection,
            [[
                'date' => $day->toDateString(),
                'publisher_id' => $site->publisher_id,
                'site_id' => $site->id,
                'impressions' => 25,
                'gross_revenue_minor' => 2500,
                'currency' => 'USD',
            ]],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $day,
            $day,
            $admin,
            'independent-provider-row',
            importType: 'CSV',
        );

        $this->assertSame(ReportImportStatus::Completed, $job->status, $job->error_message ?? '');
        $this->assertSame(1, $job->row_count);
        $this->assertDatabaseHas('daily_reports', [
            'report_source_connection_id' => $financial->report_source_connection_id,
            'gross_revenue_minor' => 2500,
        ]);
    }

    public function test_site_health_tracks_the_reporting_unit_independently_of_the_serving_engines(): void
    {
        $context = $this->context();
        $binding = $this->bind($context);
        $health = app(ReportingHealthService::class);
        $this->assertSame('PENDING', $health->forSite($context[3])['status']);
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->import($binding);
        $result = $health->forSite($context[3]);
        $this->assertSame('ACTIVE', $result['status']);
        $this->assertSame('GAM_AD_UNIT', $result['sources'][0]['report_source']);
        $this->assertSame('REPORTING', $result['sources'][0]['engine']);
        $this->assertNull($context[3]->fresh()->gam_connection_id);
        $binding->connection->update(['status' => 'ERROR']);
        $this->assertSame('DEGRADED', $health->forSite($context[3])['status']);
    }

    public function test_network_currency_is_metadata_while_usd_drives_site_gam_financial_coverage(): void
    {
        [$admin, , , $site] = $context = $this->context();
        $this->seed(DemandNetworkSeeder::class);
        $account = DemandAccount::withoutGlobalScopes()->create([
            'organization_id' => $admin->organization_id, 'demand_network_id' => DemandNetwork::firstOrFail()->id,
            'name' => 'Demand account with canonical USD reporting', 'scope' => 'HORUS_MEDIA', 'integration_mode' => 'DIRECT_JS',
            'approval_status' => 'APPROVED', 'is_enabled' => true,
        ]);
        DemandSite::withoutGlobalScopes()->create(['organization_id' => $site->organization_id,
            'demand_account_id' => $account->id, 'site_id' => $site->id, 'is_enabled' => true,
            'approval_status' => 'APPROVED', 'integration_mode' => 'DIRECT_JS']);
        $this->google->currency = 'EGP';
        $binding = $this->bind($context);
        $this->assertSame('USD', $binding->connection->currency);
        $this->assertSame('EGP', data_get($binding->connection->configuration, 'source_network_currency'));

        app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'Africa/Cairo',
            $admin,
            [
                'site_gam_included' => true,
                'site_gam_inclusion_reason' => 'Provider settlement is explicitly included in the canonical USD Site GAM reporting unit.',
            ],
        );

        $usd = app(FinancialPeriodService::class)->periodFor('2026-09-01', 'USD');
        $egp = app(FinancialPeriodService::class)->periodFor('2026-09-01', 'EGP');
        $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00:00'));
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response($this->csv())]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding, '2026-09-01', '2026-09-30')->status);

        $query = collect($this->google->calls)->firstWhere('method', 'runReportJob')['payload']['reportJob']['reportQuery'];
        $this->assertSame('USD', $query['reportCurrency']);
        $this->assertSame(['USD'], DailyReport::withoutGlobalScopes()->pluck('currency')->unique()->values()->all());

        $readiness = app(MonetizationFinancialReadinessService::class);
        $this->assertCount(0, $readiness->blockersForPeriod($usd));
        $this->assertCount(0, $readiness->blockersForPeriod($egp), 'The Google network currency must not create an EGP Site GAM liability.');

        DailyReport::withoutGlobalScopes()
            ->where('report_source_connection_id', $binding->report_source_connection_id)
            ->whereDate('report_date', '2026-09-25')
            ->delete();
        $this->assertCount(1, $readiness->blockersForPeriod($usd));
        $this->assertCount(0, $readiness->blockersForPeriod($egp));
    }
    public function test_original_unit_unfilled_sync_is_independent_and_preserves_financial_rows(): void
    {
        $binding = $this->bind($this->context());
        $csv = $this->csv();
        Http::fake(['storage.googleapis.com/*' => function () use (&$csv) { return Http::response($csv); }]);
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $before = DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $dimensions = \App\Models\ReportDimension::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
        $csv = "Dimension.DATE,Dimension.AD_UNIT_ID,Column.TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS\n2026-09-20,12345,37\n";

        $sync = app(\App\Services\Reporting\SiteGamUnfilledSynchronizer::class);
        $result = $sync->sync($binding);
        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame(1, $result['stored_days']);
        $counter = \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole();
        $this->assertSame(37, $counter->unfilled_impressions);
        $this->assertSame($binding->id, $counter->site_gam_report_binding_id);
        $this->assertSame('Africa/Cairo', $counter->timezone);
        $query = collect($this->google->calls)->where('method', 'runReportJob')->last()['payload']['reportJob']['reportQuery'];
        $this->assertSame(['DATE', 'AD_UNIT_ID'], $query['dimensions']);
        $this->assertSame(['TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS'], $query['columns']);
        $this->assertArrayNotHasKey('reportCurrency', $query);
        $this->assertSame('PUBLISHER', $query['timeZoneType']);
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame($dimensions, \App\Models\ReportDimension::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
        $row = DailyReport::withoutGlobalScopes()->sole();
        $totals = app(\App\Services\Reporting\PerformanceMetrics::class)->summarize(collect([$row]), 'gross_revenue_minor');
        $this->assertSame(37, $totals['unfilled_impressions']);
        $this->assertSame(20, $totals['ad_exchange_unmatched_requests']);
        $this->assertSame(95, $totals['impressions']);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('reporting:sync-unit-unfilled', ['--wait' => 0]));
        $verification = json_decode(\Illuminate\Support\Facades\Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $verification['observed_days']);
        $this->assertSame(1, $verification['projected_days']);
        $this->assertSame(['PASS'], $verification['projection_checks']);
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());
        // Another ordinary financial refresh must not erase the independently stored counter.
        $csv = $this->csv();
        $this->assertSame(ReportImportStatus::Completed, $this->import($binding)->status);
        $this->assertSame(37, \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole()->unfilled_impressions);
    }

    public function test_unit_unfilled_pending_resumes_and_failed_csv_preserves_last_verified_value(): void
    {
        $binding = $this->bind($this->context());
        $sync = app(\App\Services\Reporting\SiteGamUnfilledSynchronizer::class);
        $this->google->status = 'IN_PROGRESS';
        $this->assertSame('PENDING', $sync->sync($binding)['status']);
        $jobs = $this->google->jobs;
        $this->google->status = 'COMPLETED';
        $csv = "Dimension.DATE,Dimension.AD_UNIT_ID,Column.TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS\n2026-09-20,12345,0\n";
        Http::fake(['storage.googleapis.com/*' => function () use (&$csv) { return Http::response($csv); }]);
        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $this->assertSame($jobs, $this->google->jobs);
        $this->assertSame(0, \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole()->unfilled_impressions);
        $csv = "Dimension.DATE,Dimension.AD_UNIT_ID,Column.TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS\n2026-09-20,99999,555\n";
        $this->assertSame('SOURCE_UNAVAILABLE', $sync->sync($binding)['status']);
        $this->assertSame(0, \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole()->unfilled_impressions);
        $this->assertNull($binding->connection->fresh()->last_error);
        $this->assertDatabaseCount('daily_reports', 0);
        $this->assertDatabaseCount('hourly_reports', 0);
    }

    public function test_unit_unfilled_transient_status_and_download_errors_resume_same_job(): void
    {
        $binding = $this->bind($this->context());
        $sync = app(\App\Services\Reporting\SiteGamUnfilledSynchronizer::class);
        $this->google->failStatus = true;
        $this->assertSame('SOURCE_UNAVAILABLE', $sync->sync($binding)['status']);
        $jobs = $this->google->jobs;
        $this->assertNotNull(data_get($binding->connection->fresh()->configuration, 'unit_unfilled.pending.id'));
        $this->google->failStatus = false;
        $status = 503;
        Http::fake(['storage.googleapis.com/*' => function () use (&$status) {
            return Http::response("Dimension.DATE,Dimension.AD_UNIT_ID,Column.TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS\n2026-09-20,12345,17\n", $status);
        }]);
        $this->assertSame('SOURCE_UNAVAILABLE', $sync->sync($binding)['status']);
        $this->assertSame($jobs, $this->google->jobs);
        $status = 200;
        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $this->assertSame($jobs, $this->google->jobs);
        $this->assertSame(17, \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole()->unfilled_impressions);
    }

    public function test_unit_unfilled_storage_rollback_keeps_the_original_job_and_history_cursor(): void
    {
        $binding = $this->bind($this->context());
        Http::fake(['storage.googleapis.com/*' => fn () => Http::response("Dimension.DATE,Dimension.AD_UNIT_ID,Column.TOTAL_INVENTORY_LEVEL_UNFILLED_IMPRESSIONS\n2026-09-20,12345,17\n")]);
        $fail = true;
        \App\Models\AuditLog::creating(function ($log) use (&$fail): void {
            if ($fail && $log->event === 'reporting.site_gam.unit_unfilled_synced') throw new \RuntimeException('Storage unavailable');
        });
        $sync = app(\App\Services\Reporting\SiteGamUnfilledSynchronizer::class);
        $this->assertSame('SOURCE_UNAVAILABLE', $sync->sync($binding)['status']);
        $jobs = $this->google->jobs;
        $state = data_get($binding->connection->fresh()->configuration, 'unit_unfilled');
        $this->assertNotNull($state['pending']['id']);
        $this->assertArrayNotHasKey('history_next', $state);
        $this->assertDatabaseCount('site_gam_unfilled_reports', 0);
        $fail = false;
        $this->assertSame('COMPLETED', $sync->sync($binding)['status']);
        $this->assertSame($jobs, $this->google->jobs);
        $this->assertSame(17, \App\Models\SiteGamUnfilledReport::withoutGlobalScopes()->sole()->unfilled_impressions);
    }

}
