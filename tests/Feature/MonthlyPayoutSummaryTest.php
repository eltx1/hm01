<?php

namespace Tests\Feature;

use App\Enums\{OrganizationType, PublisherStatementStatus, ReportFinality, ReportGranularity, ReportImportStatus, ReportSourceCode, RoleName};
use App\Models\{DailyReport, FinancialPeriod, Publisher, PublisherStatement, ReportDimension, ReportImportJob, ReportSource, ReportSourceConnection, Site, SiteGamReportBinding, SiteGamVideoReportBinding};
use App\Services\Reporting\{MonthlyPayoutSummaryService, PublisherPerformanceService, SiteGamReportMetrics};
use Carbon\CarbonImmutable;
use Database\Seeders\{InventoryDeliverySeeder, ReportingSeeder};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\{InteractsWithGam, InteractsWithIdentity, InteractsWithPublisherSites};
use Tests\TestCase;

final class MonthlyPayoutSummaryTest extends TestCase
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
        ReportFinality $finality = ReportFinality::Finalized, ReportImportStatus $status = ReportImportStatus::Completed): DailyReport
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
            'impressions' => 1000, 'clicks' => 0, 'ad_requests' => 1000, 'matched_requests' => 1000,
            'active_view_viewable_impressions' => 0, 'active_view_measurable_impressions' => 0,
            'source_row_hash' => hash('sha256', (string) str()->ulid()),
        ]);
    }

    public function test_one_month_only_and_the_three_amounts_reconcile_per_publisher(): void
    {
        $context = $this->context();
        [, $nile, $nileSite] = $this->publisher('Nile Media');
        $main = $this->binding($context, $nile, $nileSite);
        // Neighbouring months must never leak into October.
        $this->fact($nile, $nileSite, $main, '2026-09-30', 99999, 70000, 29999);
        $this->fact($nile, $nileSite, $main, '2026-10-01', 10000, 7000, 2500);
        $this->fact($nile, $nileSite, $main, '2026-10-31', 20000, 14000, 5000);
        $this->fact($nile, $nileSite, $main, '2026-11-01', 88888, 60000, 28888);
        // A failed import never counts.
        $this->fact($nile, $nileSite, $main, '2026-10-15', 50000, 35000, 15000, ReportFinality::Finalized, ReportImportStatus::Failed);

        $summary = app(MonthlyPayoutSummaryService::class)->summary('2026-10');
        $row = $summary['rows']->sole();

        $this->assertSame('Nile Media', $row['publisher']);
        $this->assertSame([30000, 21000, 7500, 1500], [$row['gross_minor'], $row['publisher_minor'], $row['horus_minor'], $row['other_minor']]);
        $this->assertSame($row['gross_minor'], $row['publisher_minor'] + $row['horus_minor'] + $row['other_minor']);
        $this->assertSame(2, $row['days']);
        $this->assertTrue($row['final']);
        $this->assertSame(['2026-10-01', '2026-10-31'], [$summary['from'], $summary['to']]);
        $this->assertTrue($summary['complete']);
    }

    public function test_payout_matches_what_the_publisher_sees_including_video_and_estimates(): void
    {
        $context = $this->context();
        [, $nile, $site] = $this->publisher('Nile Media');
        $main = $this->binding($context, $nile, $site);
        $video = $this->binding($context, $nile, $site, true);
        $this->fact($nile, $site, $main, '2026-10-05', 10000, 7000, 3000);
        $this->fact($nile, $site, $main, '2026-10-06', 4000, 2800, 1200, ReportFinality::Estimated);
        $this->fact($nile, $site, $video, '2026-10-07', 5000, 3500, 1500);

        $row = app(MonthlyPayoutSummaryService::class)->summary('2026-10')['rows']->sole();
        $own = app(PublisherPerformanceService::class)->summary($nile, '2026-10-01', '2026-10-31');

        // Publisher page: display earnings + its separate Video section.
        $this->assertSame($own['earnings_minor'] + $own['video']['revenue_minor'], $row['publisher_minor']);
        $this->assertSame(13300, $row['publisher_minor']);
        $this->assertSame(3500, $row['video_publisher_minor']);
        $this->assertSame(2800, $row['estimated_publisher_minor']);
        $this->assertFalse($row['final']);
    }

    public function test_publishers_are_separated_and_totals_add_up(): void
    {
        $context = $this->context();
        [, $nile, $nileSite] = $this->publisher('Nile Media');
        [, $delta, $deltaSite] = $this->publisher('Delta News');
        $this->fact($nile, $nileSite, $this->binding($context, $nile, $nileSite), '2026-10-10', 10000, 7000, 3000);
        $this->fact($delta, $deltaSite, $this->binding($context, $delta, $deltaSite), '2026-10-11', 30000, 21000, 9000);

        $summary = app(MonthlyPayoutSummaryService::class)->summary('2026-10');

        $this->assertSame(['Delta News', 'Nile Media'], $summary['rows']->pluck('publisher')->all());
        $total = $summary['totals']->sole();
        $this->assertSame(['USD', 2, 40000, 28000, 12000], [$total['currency'], $total['publishers'], $total['gross_minor'], $total['publisher_minor'], $total['horus_minor']]);
    }

    public function test_only_selected_month_credits_and_its_recorded_settlements_are_shown(): void
    {
        $context = $this->context();
        [, $nile, $site] = $this->publisher('Nile Media');
        $this->fact($nile, $site, $this->binding($context, $nile, $site), '2026-10-10', 10000, 7000, 3000);
        $period = FinancialPeriod::query()->create(['organization_id' => null, 'period_key' => '2026-10', 'currency' => 'USD',
            'starts_on' => '2026-10-01', 'ends_on' => '2026-10-31', 'status' => 'OPEN']);
        PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $nile->organization_id, 'publisher_id' => $nile->id, 'financial_period_id' => $period->id,
            'statement_number' => 'HM-PS-2026-10-TEST', 'currency' => 'USD', 'status' => PublisherStatementStatus::PendingInvoice,
            'opening_balance_minor' => 0, 'gross_revenue_minor' => 9000, 'deductions_minor' => 0, 'net_revenue_minor' => 9000,
            'publisher_earnings_minor' => 6300, 'affiliate_earnings_minor' => 100, 'paid_minor' => 2100, 'balance_due_minor' => 4300,
            'carry_forward_minor' => 0, 'payment_threshold_minor' => 5000, 'line_items' => [], 'snapshot' => [], 'snapshot_hash' => str_repeat('a', 64),
        ]);

        $summary = app(MonthlyPayoutSummaryService::class)->summary('2026-10');
        $row = $summary['rows']->sole();

        $this->assertSame(7000, $row['publisher_minor'], 'the carried-in balance is not part of October');
        $this->assertArrayNotHasKey('carried_in_minor', $row['statement']);
        $this->assertSame(4300, $row['statement']['balance_due_minor']);
        $this->assertSame(4300, $summary['totals']->sole()['remaining_minor']);
        $this->assertSame(2100, $summary['totals']->sole()['paid_minor']);
        $this->assertFalse($row['statement']['matches_ledger']);
        $this->assertSame(1, $summary['mismatches']);
    }

    public function test_admin_page_csv_default_month_and_permissions(): void
    {
        $context = $this->context();
        [$publisherUser, $nile, $site] = $this->publisher('Nile Media');
        $this->fact($nile, $site, $this->binding($context, $nile, $site), '2026-10-10', 123456, 86419, 30864);
        $admin = $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp]);

        // Default: the last complete month (October while it is November).
        $html = $admin->get(route('admin.finance.monthly-payouts'))->assertOk()->getContent();
        $this->assertStringContainsString('October 2026', $html);
        $this->assertStringContainsString('Nile Media', $html);
        $this->assertStringContainsString('1,234.56', $html);
        $this->assertStringContainsString('864.19', $html);
        $this->assertStringContainsString('308.64', $html);
        $this->assertStringContainsString('aria-current="page" class="active">Monthly payouts</a>', $html);
        $admin->get(route('admin.finance.monthly-payouts', ['month' => '1999-01']))->assertOk()->assertSee('October 2026');
        $admin->get(route('admin.finance.monthly-payouts', ['month' => '2026-09']))->assertOk()->assertSee('No publisher earnings for this month');

        $csv = $admin->get(route('admin.finance.monthly-payouts.csv', ['month' => '2026-10']))->assertOk()->streamedContent();
        $lines = array_map('str_getcsv', array_filter(explode("\n", trim($csv))));
        $this->assertSame(['Month', 'Publisher', 'Currency', 'Gross revenue', 'Publisher net earnings', 'Horus commission'], array_slice($lines[0], 0, 6));
        $this->assertSame(['2026-10', 'Nile Media', 'USD', '1234.56', '864.19', '308.64'], array_slice($lines[1], 0, 6));
        $this->assertSame(['2026-10', 'TOTAL', 'USD', '1234.56', '864.19', '308.64'], array_slice($lines[2], 0, 6));

        $this->actingAs($publisherUser)->get(route('admin.finance.monthly-payouts'))->assertForbidden();
    }

    public function test_affiliate_report_shows_scheduled_then_waiting_then_first_eligible_report(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Referral partner');
        [, $child, $site] = $this->publisher('New referral');
        $binding = $this->binding($context, $child, $site);
        $this->fact($child, $site, $binding, '2026-11-25', 20000, 17500, 2500, ReportFinality::Estimated);
        $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.publisher-affiliates.publishers.update', $parent), [
                'referral_code' => $parent->referral_code, 'new_referral_id' => $child->id, 'commission_percent' => '10',
            ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $url = route('publisher.affiliate.index');
        $this->actingAs($owner)->get($url)->assertOk()
            ->assertSeeTextInOrder(['Estimated referral earnings', 'Net revenue', 'Your commission', 'New referral', 'Starts 2026-11-26 UTC', '10.00%'])
            ->assertDontSee('No pending earnings')->assertDontSee('USD 175.00')->assertDontSee('USD 0.00')
            ->assertViewHas('preview', fn ($rows) => count($rows) === 1 && $rows[0]['basis'] === null && $rows[0]['commission'] === null);
        $this->get(route('publisher.affiliate.index', ['month' => '2026-10']))->assertViewHas('preview', []);

        $this->travelTo('2026-11-26 00:00:00');
        $this->fact($child, $site, $binding, '2026-11-26', 45000, 33000, 12000, ReportFinality::Estimated, ReportImportStatus::Failed);
        $this->get($url)->assertOk()->assertSee('Awaiting first report')->assertDontSee('USD 175.00')
            ->assertDontSee('USD 330.00')->assertDontSee('USD 0.00')->assertDontSee('Starts 2026-11-26 UTC');
        $this->fact($child, $site, $binding, '2026-11-26', 10000, 8000, 2000, ReportFinality::Estimated);
        $this->get($url)->assertOk()->assertDontSee('Awaiting first report')->assertDontSee('USD 175.00')
            ->assertDontSee('USD 330.00')->assertDontSee($site->primary_domain)
            ->assertSeeTextInOrder(['New referral', 'Latest report 2026-11-26', 'USD 80.00', '10.00%', 'USD 8.00'])
            ->assertViewHas('preview', fn ($rows) => count($rows) === 1 && $rows[0]['basis'] === 8000 && $rows[0]['commission'] === 800);
        $this->assertDatabaseCount('publisher_affiliate_commissions', 0);
        $this->assertDatabaseCount('publisher_statements', 0);
    }

    public function test_affiliate_includes_current_day_zero_reports_and_keeps_pending_rows_out_of_currency_totals(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Referral partner');
        [, $child, $site] = $this->publisher('Reporting publisher');
        [, $waiting] = $this->publisher('Waiting publisher');
        $service = app(\App\Services\Reporting\PublisherAffiliateService::class);
        $service->attribute($child, $parent->referral_code);
        $service->attribute($waiting, $parent->referral_code);
        $binding = $this->binding($context, $child, $site);
        $this->fact($child, $site, $binding, '2026-11-25', 0, 0, 0, ReportFinality::Estimated);
        $this->fact($child, $site, $binding, '2026-11-26', 12000, 9800, 2200, ReportFinality::Estimated);
        $this->actingAs($owner)->get(route('publisher.affiliate.index'))->assertOk()
            ->assertSeeTextInOrder(['Reporting publisher', 'Latest report 2026-11-25', 'USD 0.00', '5.00%', 'USD 0.00'])
            ->assertSee('Awaiting first report')->assertDontSee('USD 98.00')
            ->assertViewHas('preview', fn ($rows) => count($rows) === 2 && array_column($rows, 'basis', 'name') === [
                'Reporting publisher' => 0, 'Waiting publisher' => null,
            ]);
    }

    public function test_month_end_referral_shows_next_start_in_arabic_without_moving_revenue_between_months(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Referral partner');
        [, $child, $site] = $this->publisher('New referral');
        $binding = $this->binding($context, $child, $site);
        $this->travelTo('2026-11-30 23:55:00');
        $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.publisher-affiliates.assign'), [
                'referrer_id' => $parent->id, 'publisher_ids' => [$child->id],
            ])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->fact($child, $site, $binding, '2026-11-30', 10000, 7500, 2500, ReportFinality::Estimated);
        $this->actingAs($owner)->post(route('account.language'), ['locale' => 'ar'])->assertRedirect();
        $this->get(route('publisher.affiliate.index'))->assertOk()
            ->assertSee('تبدأ الإحالة يوم 2026-12-01 بالتوقيت العالمي')->assertDontSee('USD 75.00');
        $this->travelTo('2026-12-01 00:01:00');
        $this->get(route('publisher.affiliate.index'))->assertOk()->assertSee('في انتظار أول تقرير لهذا الشهر');
        $this->fact($child, $site, $binding, '2026-12-01', 2000, 1600, 400, ReportFinality::Estimated);
        $this->get(route('publisher.affiliate.index'))->assertOk()->assertSee('آخر تقرير بتاريخ 2026-12-01')
            ->assertSee('USD 16.00')->assertSee('USD 0.80')->assertDontSee('USD 75.00');
        $this->get(route('publisher.affiliate.index', ['month' => '2026-11']))->assertViewHas('preview', []);
    }

    public function test_referral_breakdown_conserves_fractional_cents_across_rates_weeks_and_currencies(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Partner');
        [, $child, $site] = $this->publisher('Publisher');
        $binding = $this->binding($context, $child, $site);
        $child->update(['referred_by_publisher_id' => $parent->id, 'referred_at' => '2026-11-01']);
        // 9 cents at 5% and 7 cents at 10% round to a single cent, not a cent per day.
        foreach ([22 => 9, 23 => 1, 24 => 6] as $day => $net) {
            $this->fact($child, $site, $binding, '2026-11-'.$day, 12, $net, 12 - $net, ReportFinality::Estimated);
        }
        \Illuminate\Support\Facades\DB::table('affiliate_terms')->insert([
            'subject' => $parent->id, 'effective_on' => '2026-11-23', 'rate_bp' => 1000,
        ]);
        $this->fact($child, $site, $binding, '2026-11-24', 2500, 2000, 500, ReportFinality::Estimated)
            ->update(['currency' => 'EUR', 'impressions' => 0]);
        $this->fact($child, $site, $binding, '2026-10-31', 90000, 81000, 9000, ReportFinality::Estimated);
        $this->fact($child, $site, $binding, '2026-11-25', 90000, 81000, 9000, ReportFinality::Estimated, ReportImportStatus::Failed);
        $this->fact($child, $site, $binding, '2026-11-26', 90000, 81000, 9000, ReportFinality::Estimated);
        $this->actingAs($owner);
        $initial = $this->get(route('publisher.affiliate.index'))->assertOk();
        $days = $initial->viewData('activity')['rows']->getCollection()->where('currency', 'USD');
        $this->assertSame(['2026-11-24' => 0, '2026-11-23' => 1, '2026-11-22' => 0], $days->pluck('commission', 'from')->all());
        $months = collect($initial->viewData('preview'))->where('currency', 'USD');
        $this->assertSame($months->sum('commission'), $days->sum('commission'));
        $this->assertSame($months->sum('basis'), $days->sum('basis'));
        $activity = $this->get(route('publisher.affiliate.index', ['interval' => 'weekly']))->assertOk()->viewData('activity');
        $this->assertSame(3, $activity['rows']->total());
        $this->assertSame(1, $activity['totals']->where('currency', 'USD')->sole()['commission']);
        $eur = $activity['totals']->where('currency', 'EUR')->sole();
        $this->assertSame([200, 0, null, null], [$eur['commission'], $eur['impressions'], $eur['ctr_bp'], $eur['ecpm_minor']]);
        $this->assertDatabaseCount('publisher_affiliate_commissions', 0);
    }

    public function test_incomplete_referral_counters_never_create_partial_weekly_ratios_or_expose_other_publishers(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Partner');
        [, $child, $site] = $this->publisher('Referral');
        [, $private, $otherSite] = $this->publisher('Private unrelated publisher');
        $child->update(['referred_by_publisher_id' => $parent->id, 'referred_at' => '2026-11-01']);
        $binding = $this->binding($context, $child, $site);
        $this->fact($child, $site, $binding, '2026-11-23', 10000, 7000, 3000, ReportFinality::Estimated);
        $missing = $this->fact($child, $site, $binding, '2026-11-24', 3000, 2000, 1000, ReportFinality::Estimated);
        $missing->dimension()->withoutGlobalScopes()->firstOrFail()->update(['external_dimensions' => []]);
        $this->fact($private, $otherSite, $this->binding($context, $private, $otherSite), '2026-11-23',
            90000, 81000, 9000, ReportFinality::Estimated);
        $this->fact($child, $site, $binding, '2026-11-23', 90000, 81000, 9000, ReportFinality::Estimated)
            ->update(['organization_id' => $private->organization_id]);
        $response = $this->actingAs($owner)->get(route('publisher.affiliate.index',
            ['referral' => $private->id, 'interval' => 'weekly']))->assertOk()
            ->assertDontSee('Private unrelated publisher')->assertDontSee($private->id)->assertDontSee($site->primary_domain);
        $activity = $response->viewData('activity');
        $this->assertNull($activity['selected']);
        $week = $activity['rows']->getCollection()->sole();
        $this->assertSame([9000, 450, null, null, null, null], [
            $week['basis'], $week['commission'], $week['impressions'], $week['clicks'], $week['ecpm_minor'], $week['ctr_bp'],
        ]);
        $this->assertDatabaseCount('publisher_statements', 0);
    }

    public function test_referral_pagination_keeps_full_totals_and_same_name_publishers_separate(): void
    {
        $context = $this->context();
        [$owner, $parent] = $this->publisher('Partner');
        $ids = [];
        foreach ([100, 200] as $net) {
            [, $child, $site] = $this->publisher('Twin');
            $ids[] = $child->id;
            $child->update(['referred_by_publisher_id' => $parent->id, 'referred_at' => '2026-10-30']);
            $binding = $this->binding($context, $child, $site);
            foreach (range(1, 16) as $day) {
                $this->fact($child, $site, $binding, sprintf('2026-11-%02d', $day), 300, $net, 300 - $net, ReportFinality::Estimated);
            }
            $this->fact($child, $site, $binding, '2026-10-31', 300, 250, 50, ReportFinality::Estimated);
        }
        $this->actingAs($owner);
        $activity = $this->get(route('publisher.affiliate.index', ['performance_page' => 2]))->assertOk()
            ->assertSee('#referral-performance')->viewData('activity');
        $this->assertSame(32, $activity['rows']->total());
        $this->assertSame(1, $activity['rows']->count());
        $this->assertSame(4800, $activity['totals']->sole()['basis']);
        $this->assertSame(2, $activity['options']->unique()->count());
        $filtered = $this->get(route('publisher.affiliate.index', ['referral' => $ids[1], 'interval' => 'weekly']))
            ->assertOk()->viewData('activity');
        $this->assertSame(3200, $filtered['totals']->sole()['basis']);
        $this->assertSame(160, $filtered['totals']->sole()['commission']);
        // Sunday November 1 is the last day of a week that started in October.
        $this->assertSame(200, $filtered['rows']->last()['basis']);
        $this->assertSame('2026-11-01', $filtered['rows']->last()['from']);
    }

    public function test_daily_affiliate_dates_preview_transfer_close_and_payout_totals(): void
    {
        $context = $this->context();
        [$firstUser, $first] = $this->publisher('First Partner');
        [$secondUser, $second] = $this->publisher('Second Partner');
        [, $child, $site] = $this->publisher('Nile Media');
        [, $other] = $this->publisher('Another Media');
        $binding = $this->binding($context, $child, $site);
        $finance = app(\App\Services\Reporting\FinancialPeriodService::class);
        $period = $finance->periodFor('2026-11-01', 'USD');
        foreach ([24, 26, 27, 28, 29] as $day) {
            $this->fact($child, $site, $binding, '2026-11-'.$day, 12500, 10000, 2500)
                ->update(['financial_period_id' => $period->id, 'settlement_eligible' => true]);
        }
        $admin = $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp]);
        $admin->get(route('admin.publisher-affiliates.index'))->assertOk()->assertSee('Assign selected publishers');
        $batch = ['referrer_id' => $first->id, 'publisher_ids' => [$child->id, $other->id]];
        $admin->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.publisher-affiliates.assign'), $batch)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame($first->id, $other->fresh()->referred_by_publisher_id);
        $this->travelTo('2026-11-26 12:00:00');
        $admin->withSession(['two_factor_passed_at' => now()->timestamp])->post(route('admin.publisher-affiliates.assign'), $batch)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('2026-11-26', $child->fresh()->referred_at->toDateString());
        $admin->withSession(['two_factor_passed_at' => now()->timestamp])->put(route('admin.publisher-affiliates.settings.update'), ['commission_percent' => '6.25'])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->travelTo('2026-11-27 12:00:00');
        $admin->withSession(['two_factor_passed_at' => now()->timestamp])->put(route('admin.publisher-affiliates.publishers.update', $first), [
            'referral_code' => $first->referral_code, 'commission_percent' => '8',
        ])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->travelTo('2026-11-28 12:00:00');
        $admin->withSession(['two_factor_passed_at' => now()->timestamp])->put(route('admin.publisher-affiliates.publishers.update', $child), [
            'referral_code' => $child->referral_code, 'referred_by_publisher_id' => $second->id,
        ])->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->travelTo('2026-11-30 12:00:00');
        $this->actingAs($firstUser)->get(route('publisher.affiliate.index'))->assertOk()
            ->assertSee('USD 19.25')->assertSee('USD 300.00')->assertDontSee($site->primary_domain);
        $this->actingAs($secondUser)->get(route('publisher.affiliate.index'))->assertOk()
            ->assertSee('USD 6.25')->assertDontSee('USD 300.00');
        $this->assertSame(0, PublisherStatement::withoutGlobalScopes()->count());

        $this->travelTo('2026-12-02 12:00:00');
        $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp])
            ->put(route('admin.publisher-affiliates.settings.update'), ['commission_percent' => 25])->assertSessionHasNoErrors();
        $closed = $finance->close($period, $context['admin'], 'Test closing with seeded reporting facts');
        $this->assertSame(2550, $closed->totals['affiliate_commissions_minor']);
        $this->assertSame(52550, $closed->totals['publisher_credits_minor']);
        $this->assertSame(9950, $closed->totals['horus_after_affiliates_minor']);
        $finance->close($period, $context['admin']);
        $this->assertDatabaseCount('publisher_affiliate_commissions', 4);
        foreach ([[$first, 1925], [$second, 625], [$child, 50000]] as [$recipient, $balance]) {
            $this->assertDatabaseHas('publisher_statements', ['publisher_id' => $recipient->id, 'balance_due_minor' => $balance]);
        }
        $summary = app(MonthlyPayoutSummaryService::class)->summary('2026-11');
        $total = $summary['totals']->sole();
        $this->assertSame([2550, 52550, 9950], [$total['affiliate_minor'], $total['credited_minor'], $total['horus_after_affiliates_minor']]);
        $csv = $this->get(route('admin.finance.monthly-payouts.csv', ['month' => '2026-11']))->assertOk()->streamedContent();
        $this->assertStringContainsString('25.50,525.50,99.50', $csv);
        $this->actingAs($firstUser)->get(route('publisher.affiliate.index', ['month' => '2026-11']))->assertOk()
            ->assertSee('Nile Media')->assertSee('USD 19.25')->assertViewHas('preview', [])
            ->assertViewHas('activity', fn ($data) => $data['rows']->pluck('from')->all() === ['2026-11-28', '2026-11-27', '2026-11-26']);
        $weekly = $this->get(route('publisher.affiliate.index', ['month' => '2026-11', 'interval' => 'weekly']))
            ->assertOk()->assertViewHas('missingDetails', false)->viewData('activity')['rows']->getCollection()->sole();
        $this->assertSame([3000, 30000, 1925, [500, 625, 800], true], [
            $weekly['impressions'], $weekly['basis'], $weekly['commission'], $weekly['rates'], $weekly['final'],
        ]);
        $this->actingAs($secondUser)->get(route('publisher.affiliate.index', ['month' => '2026-11']))
            ->assertViewHas('activity', fn ($data) => $data['rows']->pluck('from')->all() === ['2026-11-29']);
        $this->assertDatabaseCount('publisher_affiliate_commissions', 4);
    }

    public function test_affiliate_batch_is_admin_only_atomic_and_rejects_cycles(): void
    {
        $context = $this->context();
        [$user, $first] = $this->publisher('First Partner');
        [, $second] = $this->publisher('Second Partner');
        [, $third] = $this->publisher('Third Partner');
        $url = route('admin.publisher-affiliates.assign');
        $batch = ['referrer_id' => $first->id, 'publisher_ids' => [$second->id]];
        $this->actingAs($user)->post($url, $batch)->assertForbidden();
        $admin = $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp]);
        $admin->post($url, $batch)->assertSessionHasNoErrors();
        $admin->post($url, ['referrer_id' => $second->id, 'publisher_ids' => [$third->id, $first->id]])
            ->assertSessionHasErrors('referred_by_publisher_id');
        $admin->post($url, ['referrer_id' => $first->id, 'publisher_ids' => [$third->id, $third->id]])
            ->assertSessionHasErrors('publisher_ids.0');
        $admin->post($url, ['referrer_id' => $third->id, 'publisher_ids' => [$second->id]])
            ->assertSessionHasErrors('publisher_ids');
        $this->assertNull($third->fresh()->referred_by_publisher_id);
        $this->assertNull($first->fresh()->referred_by_publisher_id);
        $this->assertSame($first->id, $second->fresh()->referred_by_publisher_id);
    }

    public function test_signup_adjustment_zero_rate_and_horus_cost_reconcile(): void
    {
        $context = $this->context();
        [$user, $parent] = $this->publisher('Partner');
        [, $child, $site] = $this->publisher('Publisher');
        $binding = $this->binding($context, $child, $site);
        $finance = app(\App\Services\Reporting\FinancialPeriodService::class);
        $period = $finance->periodFor('2026-11-01', 'USD');
        app(\App\Services\Reporting\PublisherAffiliateService::class)->attribute($child, $parent->referral_code);
        foreach ([25, 26] as $day) {
            $this->fact($child, $site, $binding, '2026-11-'.$day, 10000, 7000, 3000)
                ->update(['financial_period_id' => $period->id, 'settlement_eligible' => true]);
        }
        $this->actingAs($context['admin'])->withSession(['two_factor_passed_at' => now()->timestamp])
            ->put(route('admin.publisher-affiliates.publishers.update', $parent), [
                'referral_code' => $parent->referral_code, 'commission_percent' => '0.00',
            ])->assertSessionHas('status');
        $adjustments = app(\App\Services\Reporting\RevenueAdjustmentService::class);
        $deduction = $adjustments->create([
            'financial_period_id' => $period->id, 'publisher_id' => $child->id, 'site_id' => $site->id,
            'effective_on' => '2026-11-25', 'type' => 'INVALID_TRAFFIC', 'amount_minor' => 1000,
            'currency' => 'USD', 'reason' => 'Approved correction for November 25',
        ], $context['admin']);
        $approved = $adjustments->approve($deduction, $this->makeUser($context['admin']->organization, RoleName::FinanceAdmin));
        $this->travelTo('2026-12-03 12:00:00');
        $closed = $finance->close($period, $context['admin'], 'Closing fixture for referral deduction');
        $basis = 7000 - $approved->metadata['publisher_impact_minor'];
        $earned = intdiv($basis * 500 + 5000, 10000);
        $this->assertDatabaseHas('publisher_affiliate_commissions', ['basis_minor' => $basis, 'commission_minor' => $earned]);
        $this->assertDatabaseHas('publisher_affiliate_commissions', ['basis_minor' => 7000, 'commission_rate_bp' => 0, 'commission_minor' => 0]);
        $this->assertDatabaseHas('publisher_statements', ['publisher_id' => $child->id, 'balance_due_minor' => 7000 + $basis]);
        $this->assertDatabaseHas('publisher_statements', ['publisher_id' => $parent->id, 'balance_due_minor' => $earned]);
        $total = app(MonthlyPayoutSummaryService::class)->summary('2026-11')['totals']->sole();
        $this->assertSame($closed->totals['horus_earnings_minor'] - $earned, $total['horus_after_affiliates_minor']);
        $this->assertSame(0, $total['ready_minor']);
        $this->actingAs($user)->get(route('publisher.affiliate.index'))->assertOk()->assertSee('0.00%');
        $closedUrl = route('publisher.affiliate.index', ['month' => '2026-11']);
        $rows = $this->get($closedUrl)->assertOk()->assertViewHas('missingDetails', false)
            ->viewData('activity')['rows']->getCollection();
        $this->assertSame([$basis, $earned], [$rows->last()['basis'], $rows->last()['commission']]);
        $this->assertSame([7000, 0], [$rows->first()['basis'], $rows->first()['commission']]);
        // A damaged historical snapshot must not be replaced with fresh estimates.
        DailyReport::withoutGlobalScopes()->where('financial_period_id', $period->id)->increment('publisher_earnings_minor');
        $this->get($closedUrl)->assertOk()->assertViewHas('missingDetails', true)
            ->assertViewHas('activity', fn ($data) => $data['rows']->isEmpty())
            ->assertSee('Some finalized earnings have no matching daily breakdown.');
        $this->assertDatabaseHas('publisher_affiliate_commissions', ['basis_minor' => $basis, 'commission_minor' => $earned]);
    }
}
