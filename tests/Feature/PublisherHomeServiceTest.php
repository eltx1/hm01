<?php

namespace Tests\Feature;

use App\Enums\{OrganizationType, ReportFinality, ReportGranularity, ReportImportStatus, ReportSourceCode, RoleName};
use App\Models\{DailyReport, Publisher, ReportDimension, ReportImportJob, ReportSource, ReportSourceConnection, Site, SiteGamReportBinding, SiteGamVideoReportBinding};
use App\Services\Reporting\{PublisherHomeService, PublisherPerformanceService, SiteGamReportMetrics};
use Carbon\CarbonImmutable;
use Database\Seeders\{InventoryDeliverySeeder, ReportingSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\{InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites};
use Tests\TestCase;

final class PublisherHomeServiceTest extends TestCase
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

    public function test_last_30_days_compare_with_the_30_before_and_match_the_reports_page(): void
    {
        $context = $this->context();
        [, $nile, $site] = $this->publisher('Nile Media');
        $main = $this->binding($context, $nile, $site);
        $video = $this->binding($context, $nile, $site, true);
        // Window: 2026-10-27 .. 2026-11-25. Previous: 2026-09-27 .. 2026-10-26.
        $this->fact($nile, $site, $main, '2026-10-26', 10000, 7000, 3000);
        $this->fact($nile, $site, $main, '2026-10-27', 10000, 7000, 3000);
        $this->fact($nile, $site, $main, '2026-11-25', 6000, 4200, 1800, ReportFinality::Estimated);
        $this->fact($nile, $site, $video, '2026-11-10', 5000, 3500, 1500);
        // A failed import and a fact outside both windows never count.
        $this->fact($nile, $site, $main, '2026-11-11', 90000, 63000, 27000, ReportFinality::Finalized, ReportImportStatus::Failed);
        $this->fact($nile, $site, $main, '2026-09-26', 90000, 63000, 27000);

        $home = app(PublisherHomeService::class)->overview($nile);

        $this->assertSame(['2026-10-27', '2026-11-25'], [$home['from'], $home['to']]);
        $this->assertSame(7000 + 4200 + 3500, $home['earnings_minor']);
        $this->assertSame(110.0, $home['earnings_change']);
        $this->assertTrue($home['has_estimates']);
        $this->assertSame(3000, $home['impressions']);
        $this->assertSame(200.0, $home['impressions_change']);
        $this->assertSame((int) round(14700 * 1000 / 3000), $home['ecpm_minor']);

        $series = collect($home['series']);
        $this->assertCount(30, $series);
        $this->assertSame(['2026-10-27', 7000], [$series->first()['date'], $series->first()['earnings_minor']]);
        $this->assertNull($series->firstWhere('date', '2026-11-11')['earnings_minor'], 'Days without data are gaps, not zeros.');
        $this->assertTrue($series->last()['estimated']);

        // Same total as Reports & earnings: display earnings plus the Video section.
        $own = app(PublisherPerformanceService::class)->summary($nile, $home['from'], $home['to']);
        $this->assertSame($own['earnings_minor'] + $own['video']['revenue_minor'], $home['earnings_minor']);

        $this->assertSame([[
            'site_id' => $site->id, 'domain' => $site->primary_domain, 'name' => 'Nile Media site',
            'status' => $site->status->value, 'earnings_minor' => 14700, 'change' => 110.0,
        ]], $home['sites']);
    }

    public function test_publishers_never_see_each_other_and_no_history_means_no_comparison(): void
    {
        $context = $this->context();
        [, $nile, $nileSite] = $this->publisher('Nile Media');
        [, $delta, $deltaSite] = $this->publisher('Delta News');
        $this->fact($nile, $nileSite, $this->binding($context, $nile, $nileSite), '2026-11-20', 10000, 7000, 3000);
        $this->fact($delta, $deltaSite, $this->binding($context, $delta, $deltaSite), '2026-11-20', 99999, 70000, 29999);

        $home = app(PublisherHomeService::class)->overview($nile);

        $this->assertSame(7000, $home['earnings_minor']);
        $this->assertNull($home['earnings_change']);
        $this->assertSame([$nileSite->id], array_column($home['sites'], 'site_id'));
        $this->assertNull($home['sites'][0]['change']);

        $empty = app(PublisherHomeService::class)->overview($this->publisher('Quiet Press')[1]);
        $this->assertFalse($empty['available']);
        $this->assertSame(0, $empty['earnings_minor']);
        $this->assertNull($empty['impressions']);
        $this->assertSame([], $empty['sites']);
        $this->assertSame(30, count(array_filter($empty['series'], fn ($day) => $day['earnings_minor'] === null)));
    }

    public function test_home_page_shows_the_figures_chart_and_websites(): void
    {
        $context = $this->context();
        [$user, $nile, $site] = $this->publisher('Nile Media');
        $main = $this->binding($context, $nile, $site);
        $this->fact($nile, $site, $main, '2026-10-20', 10000, 7000, 3000);
        $this->fact($nile, $site, $main, '2026-11-20', 20000, 14000, 6000);

        $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('Earnings · last 30 days', $html);
        $this->assertStringContainsString('command-metrics', $html);
        $this->assertStringContainsString('href="#dashboard-settlement"', $html);
        $this->assertLessThan(strpos($html, 'class="overview-card command-trend"'), strpos($html, 'class="overview-card command-settlement"'));
        $this->assertStringContainsString('<strong class="stat-value is-money"><bdi>$140.00</bdi></strong>', $html);
        $this->assertStringContainsString('<span class="delta delta-up"><span aria-hidden="true">▲</span> 100%', $html);
        $this->assertStringContainsString('data-earnings-chart data-currency="USD"', $html);
        $this->assertStringContainsString('href="'.route('publisher.sites.show', $site).'">'.$site->primary_domain.'</a>', $html);
        $this->assertStringContainsString('<td class="money">$140.00</td>', $html);
        $this->assertStringNotContainsString('gross', strtolower(strip_tags($html)));
        $this->assertStringContainsString('from=2026-10-27&amp;to=2026-11-25', $html);
        $this->assertStringContainsString('Waiting for today’s report', $html);
        $this->assertStringContainsString('No finalized statement yet', $html);
        $this->assertMatchesRegularExpression('/Today so far<\/span>\s*<strong class="stat-value"><bdi>—<\/bdi><\/strong>/', $html);
        $this->assertStringNotContainsString('hide-phone', $html);

        if (getenv('HORUS_UI_FIXTURES') === '1') {
            $directory = storage_path('framework/testing/dashboard-workspace');
            if (! is_dir($directory)) mkdir($directory, 0755, true);
            file_put_contents($directory.'/publisher-en.html', $html);
            $this->from(route('dashboard'))->post(route('account.language'), ['locale' => 'ar'])->assertRedirect(route('dashboard'));
            $this->assertSame('ar', $user->fresh()->locale);
            $ar = $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk()->getContent();
            $this->assertStringContainsString('dir="rtl"', $ar);
            $this->assertStringContainsString('عرض القيم اليومية', $ar);
            file_put_contents($directory.'/publisher-ar.html', $ar);
            $reports = $this->get(route('publisher.reporting.index', ['from' => '2026-10-27', 'to' => '2026-11-25']))->assertOk()->getContent();
            file_put_contents($directory.'/publisher-reports-ar.html', $reports);
        }

    }
}
