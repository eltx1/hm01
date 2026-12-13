<?php

namespace Tests\Feature;

use App\Enums\{OrganizationType, ReportFinality, ReportGranularity, ReportImportStatus, ReportSourceCode, RoleName};
use App\Models\{DailyReport, Publisher, ReportDimension, ReportImportJob, ReportSource, ReportSourceConnection, Site, SiteGamReportBinding, SiteGamVideoReportBinding};
use App\Services\Reporting\{AdminHomeService, SiteGamReportMetrics};
use Carbon\CarbonImmutable;
use Database\Seeders\{InventoryDeliverySeeder, ReportingSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\{InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites};
use Tests\TestCase;

final class AdminHomeServiceTest extends TestCase
{
    use InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private function context(): array
    {
        config(['app.timezone' => 'UTC', 'reporting.canonical_currency' => 'USD']);
        $this->travelTo(CarbonImmutable::parse('2026-11-25 12:00:00', 'UTC'));
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, ReportingSeeder::class]);
        $admin = $this->makeUser($this->makeOrganization(OrganizationType::HorusMedia), RoleName::SuperAdmin);
        $gam = $this->makeGamConnection($admin->organization, $admin);

        return compact('admin', 'gam');
    }

    /** @return array{0: \App\Models\User, 1: Publisher, 2: Site} */
    private function publisher(string $name): array
    {
        $user = $this->makeUser($this->makeOrganization(OrganizationType::Publisher, $name.' Org'), RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($user, ['display_name' => $name]);
        $site = $this->makeSiteFor($publisher, $user, ['display_name' => $name.' site']);

        return [$user, $publisher, $site];
    }

    private function binding(array $context, Publisher $publisher, Site $site, bool $video = false): SiteGamReportBinding|SiteGamVideoReportBinding
    {
        $connection = ReportSourceConnection::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id,
            'report_source_id' => ReportSource::where('code', ($video ? ReportSourceCode::GamVideoAdUnit : ReportSourceCode::GamAdUnit)->value)->firstOrFail()->id,
            'name' => 'Source', 'connection_type' => $video ? 'SITE_GAM_VIDEO_AD_UNIT' : 'SITE_GAM_AD_UNIT',
            'connection_id' => (string) str()->ulid(), 'currency' => 'USD', 'timezone' => 'UTC', 'status' => 'ACTIVE', 'is_enabled' => true,
        ]);
        $class = $video ? SiteGamVideoReportBinding::class : SiteGamReportBinding::class;
        $binding = $class::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'site_id' => $site->id,
            'gam_connection_id' => $context['gam']->id, 'report_source_connection_id' => $connection->id,
            'active_site_id' => $site->id, 'network_code' => $context['gam']->network_code,
            'ad_unit_id' => (string) fake()->unique()->numberBetween(100000, 999999), 'ad_unit_name' => 'Unit',
            'ad_unit_code' => $video ? 'video' : 'main', 'starts_on' => '2026-09-01', 'created_by' => $context['admin']->id,
        ]);
        $connection->update(['connection_id' => $binding->id]);

        return $binding->load('connection');
    }

    private function fact(Publisher $publisher, Site $site, $binding, string $date, int $gross, int $publisherShare, int $horusShare,
        ReportFinality $finality = ReportFinality::Finalized, ReportImportStatus $status = ReportImportStatus::Completed, int $impressions = 1000): DailyReport
    {
        $job = ReportImportJob::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'report_source_connection_id' => $binding->report_source_connection_id,
            'import_type' => 'API', 'granularity' => ReportGranularity::Daily, 'finality' => $finality, 'status' => $status,
            'period_start' => $date.' 00:00:00', 'period_end' => $date.' 23:59:59',
            'idempotency_key' => hash('sha256', (string) str()->ulid()), 'row_count' => 1,
            'completed_at' => $status === ReportImportStatus::Completed ? now() : null,
        ]);
        $dimension = ReportDimension::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'gam_connection_id' => $binding->gam_connection_id, 'dimension_hash' => hash('sha256', (string) str()->ulid()),
            'external_dimensions' => ['gam_report_basis' => SiteGamReportMetrics::BASIS, 'gam_report_site' => $site->primary_domain,
                'gam_ad_unit_id' => $binding->ad_unit_id, 'gam_report_scope' => 'EXACT_SITE_V1'],
        ]);

        return DailyReport::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'report_source_connection_id' => $binding->report_source_connection_id,
            'report_import_job_id' => $job->id, 'report_dimension_id' => $dimension->id,
            'report_date' => $date, 'finality' => $finality, 'currency' => 'USD',
            'gross_revenue_minor' => $gross, 'net_revenue_minor' => $gross,
            'publisher_earnings_minor' => $publisherShare, 'horus_earnings_minor' => $horusShare,
            'impressions' => $impressions, 'clicks' => 0, 'ad_requests' => 1000, 'matched_requests' => 1000,
            'active_view_viewable_impressions' => 0, 'active_view_measurable_impressions' => 0,
            'source_row_hash' => hash('sha256', (string) str()->ulid()),
        ]);
    }

    public function test_network_totals_compare_windows_and_rank_publishers(): void
    {
        $context = $this->context();
        [, $nile, $nileSite] = $this->publisher('Nile Media');
        [, $delta, $deltaSite] = $this->publisher('Delta News');
        $nileMain = $this->binding($context, $nile, $nileSite);
        $deltaMain = $this->binding($context, $delta, $deltaSite);
        // Window: 2026-10-27 .. 2026-11-25. Previous: 2026-09-27 .. 2026-10-26.
        $this->fact($nile, $nileSite, $nileMain, '2026-10-20', 10000, 7000, 3000);
        $this->fact($nile, $nileSite, $nileMain, '2026-11-20', 20000, 14000, 6000);
        $this->fact($delta, $deltaSite, $deltaMain, '2026-11-21', 5000, 3500, 1500, ReportFinality::Estimated);
        $this->fact($delta, $deltaSite, $deltaMain, '2026-11-22', 70000, 49000, 21000, ReportFinality::Finalized, ReportImportStatus::Failed);

        $home = app(AdminHomeService::class)->overview();

        $this->assertSame([25000, 7500, 17500], [$home['gross_minor'], $home['horus_minor'], $home['publisher_minor']]);
        $this->assertSame([150.0, 150.0, 150.0], [$home['gross_change'], $home['horus_change'], $home['publisher_change']]);
        $this->assertTrue($home['has_estimates']);
        $this->assertSame(2000, $home['impressions']);
        $this->assertSame(12500, $home['ecpm_minor']);
        $this->assertCount(30, $home['series']);
        $this->assertSame(20000, collect($home['series'])->firstWhere('date', '2026-11-20')['earnings_minor']);
        $this->assertSame(['Nile Media', 'Delta News'], array_column($home['publishers'], 'name'));
        $this->assertSame([20000, 6000, 14000, 100.0], [
            $home['publishers'][0]['gross_minor'], $home['publishers'][0]['horus_minor'],
            $home['publishers'][0]['publisher_minor'], $home['publishers'][0]['change'],
        ]);
        $this->assertNull($home['publishers'][1]['change'], 'A publisher without history has nothing to compare with.');
    }

    public function test_dashboard_shows_commission_only_to_roles_that_may_see_margins(): void
    {
        $context = $this->context();
        [, $nile, $site] = $this->publisher('Nile Media');
        $this->fact($nile, $site, $this->binding($context, $nile, $site), '2026-11-20', 20000, 14000, 6000);
        $session = ['two_factor_passed_at' => now()->timestamp];

        $owner = $this->actingAs($context['admin'])->withSession($session)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Gross revenue · 30 days', $owner);
        $this->assertStringContainsString('<strong class="stat-value is-money"><bdi>$60.00</bdi></strong>', $owner);
        $this->assertStringContainsString('30.0% of gross', $owner);
        $this->assertStringContainsString('href="'.route('admin.publishers.show', $nile).'">Nile Media</a>', $owner);
        $this->assertStringContainsString('data-earnings-chart', $owner);
        $this->assertStringContainsString('id="dashboard-performance-heading">Network performance', $owner);
        $this->assertStringContainsString('command-page-nav', $owner);
        $this->assertStringContainsString('command-attention', $owner);
        $this->assertStringContainsString('command-settlement', $owner);
        $this->assertStringContainsString('datetime="2026-10-27"', $owner);
        $this->assertStringContainsString('datetime="2026-11-25"', $owner);
        $this->assertStringContainsString('from=2026-10-27&amp;to=2026-11-25', $owner);
        $this->assertStringContainsString('Outstanding on latest statements, not limited to this month', $owner);
        $this->assertStringContainsString('View daily values', $owner);
        $this->assertSame(1, substr_count($owner, 'class="earnings-chart-point"'), 'Only the imported nonadjacent day gets a dot.');
        $this->assertStringNotContainsString('hide-phone', $owner);
        if (getenv('HORUS_UI_FIXTURES') === '1') {
            $directory = storage_path('framework/testing/dashboard-workspace');
            if (! is_dir($directory)) mkdir($directory, 0755, true);
            file_put_contents($directory.'/admin-en.html', $owner);
            $reports = $this->get(route('admin.reporting.index', ['from' => '2026-10-27', 'to' => '2026-11-25']))->assertOk()->getContent();
            file_put_contents($directory.'/admin-reports.html', $reports);
        }


        $support = $this->makeUser($context['admin']->organization, RoleName::SupportAgent);
        $limited = $this->actingAs($support)->withSession($session)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('Gross revenue · 30 days', $limited);
        $this->assertStringNotContainsString('Horus commission', $limited);
        $this->assertStringNotContainsString('$60.00', $limited);
    }
}
