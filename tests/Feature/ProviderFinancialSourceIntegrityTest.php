<?php

namespace Tests\Feature;

use App\Enums\DemandAccountScope;
use App\Enums\DemandApprovalStatus;
use App\Enums\DemandIntegrationMode;
use App\Enums\FinancialReportingMethod;
use App\Enums\OrganizationType;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Enums\ReportSourceCode;
use App\Enums\RoleName;
use App\Models\BidderAccount;
use App\Models\DailyReport;
use App\Models\DemandAccount;
use App\Models\DemandNetwork;
use App\Models\DemandSite;
use App\Models\FinancialPeriod;
use App\Models\PrebidBidder;
use App\Models\PublisherStatement;
use App\Models\ReportImportJob;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Services\Demand\DemandAccountService;
use App\Services\Prebid\PrebidManager;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\MonetizationFinancialBindingService;
use App\Services\Reporting\MonetizationFinancialReadinessService;
use App\Services\Reporting\ReportImportService;
use Database\Seeders\DemandNetworkSeeder;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\PrebidSeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

final class ProviderFinancialSourceIntegrityTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private $admin;

    private $publisher;

    private $publisherUser;

    private $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, DemandNetworkSeeder::class, PrebidSeeder::class, ReportingSeeder::class]);
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $this->admin = $this->makeUser($horus, RoleName::SuperAdmin);
        $publisherOrg = $this->makeOrganization(OrganizationType::Publisher, 'Financial Source Publisher');
        $this->publisherUser = $this->makeUser($publisherOrg, RoleName::PublisherAdmin);
        $this->publisher = $this->makePublisherFor($this->publisherUser, ['display_name' => 'Financial Source Publisher']);
        $this->site = $this->makeSiteFor($this->publisher, $this->publisherUser, ['display_name' => 'Financial Source Site']);
    }

    public function test_ongoing_site_gam_review_tracks_real_source_changes_and_requires_explicit_review(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-09-02 10:00:00'));
        $account = $this->demandAccount('CUSTOM_THIRD_PARTY_TAG', []);
        $this->site->forceFill(['created_at' => '2026-09-01'])->save();
        $payload = ['directDemand' => ['enabled' => true, 'placements' => [[
            'enabled' => true, 'candidates' => [['network' => 'CUSTOM_THIRD_PARTY_TAG', 'mode' => 'DIRECT_JS',
                'tag' => ['container' => ['id' => 'old', 'attributes' => ['data-hm-gpt-ad-unit-path' => '/123/first']]]]],
        ]]]];
        $publish = function (array $data) {
            $config = \App\Models\SiteConfig::withoutGlobalScopes()->firstOrCreate(
                ['site_id' => $this->site->id], ['organization_id' => $this->site->organization_id]);
            return \App\Models\ConfigVersion::withoutGlobalScopes()->create([
                'organization_id' => $this->site->organization_id, 'site_id' => $this->site->id,
                'site_config_id' => $config->id, 'environment' => 'PRODUCTION',
                'version' => \App\Models\ConfigVersion::withoutGlobalScopes()->count() + 1,
                'status' => 'PUBLISHED', 'checksum' => hash('sha256', json_encode($data)),
                'file_path' => 'test.json', 'published_at' => now(), 'payload' => $data,
            ]);
        };
        $publish($payload);
        $this->travel(1)->minutes();
        $source = ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail();
        $configuration = ['site_gam_included' => true, 'site_gam_inclusion_reason' => 'All published sources reviewed against exact Site GAM coverage.',
            'site_gam_coverage_review' => ['sites' => ['forged' => 'client supplied']]];
        $service = app(MonetizationFinancialBindingService::class);
        $binding = $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
        $review = app(\App\Services\Reporting\SiteGamCoverageReview::class);
        $period = app(FinancialPeriodService::class)->periodFor(now()->toImmutable(), 'USD');
        $this->assertSame([$this->site->id], array_keys($binding->configuration['site_gam_coverage_review']['sites']));
        $this->assertFalse($review->changed($account->fresh(), $period));
        $this->travel(1)->minutes();
        $cosmetic = $payload;
        $cosmetic['directDemand']['placements'][0]['candidates'][0]['priority'] = 99;
        $cosmetic['directDemand']['placements'][0]['candidates'][0]['tag']['container']['id'] = 'new';
        $publish($cosmetic);
        $this->assertFalse($review->changed($account->fresh(), $period));
        $this->travel(1)->minutes();
        $changed = $payload;
        $changed['directDemand']['placements'][0]['candidates'][0]['tag']['container']['attributes']['data-hm-gpt-ad-unit-path'] = '/123/second';
        $publish($changed);
        $this->assertTrue($review->changed($account->fresh(), $period));
        $this->travel(1)->minutes();
        $publish($payload); // A reverted source may still have generated revenue.
        $this->assertTrue($review->changed($account->fresh(), $period));
        $blocker = app(MonetizationFinancialReadinessService::class)->blockersForPeriod($period)->firstWhere('subject_id', $account->id);
        $this->assertSame('SITE_GAM_SOURCE_CHANGED', $blocker['reasons'][0]['code']);
        $this->travel(1)->minutes();
        $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
        $this->assertFalse($review->changed($account->fresh(), $period));
        $other = $this->makeSiteFor($this->publisher, $this->publisherUser);
        $account->sites()->create(['organization_id' => $other->organization_id, 'site_id' => $other->id,
            'approval_status' => 'APPROVED', 'is_enabled' => true, 'integration_mode' => 'DIRECT_JS', 'sync_status' => 'IN_SYNC']);
        $this->assertTrue($review->changed($account->fresh(), $period));
        $other->forceFill(['created_at' => '2026-10-01'])->save();
        $this->assertFalse($review->changed($account->fresh(), $period));
    }

    public function test_new_sites_do_not_retroactively_change_provider_coverage_or_hide_unverified_mappings(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-30 23:59:59', 'UTC'));
        $this->site->forceFill(['created_at' => now()])->save();
        $account = $this->demandAccount('CUSTOM_THIRD_PARTY_TAG', []);
        $bidder = $this->oneTagAccount();
        $period = app(FinancialPeriodService::class)->periodFor('2026-11-01', 'USD');
        $source = ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail();
        app(MonetizationFinancialBindingService::class)->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin,
            ['site_gam_included' => true, 'site_gam_inclusion_reason' => 'Verified source coverage for the original site.']);
        $this->travel(1)->seconds();
        $newSite = $this->makeSiteFor($this->publisher, $this->publisherUser);
        $account->sites()->create(['organization_id' => $newSite->organization_id, 'site_id' => $newSite->id,
            'approval_status' => 'APPROVED', 'is_enabled' => true, 'integration_mode' => 'DIRECT_JS', 'sync_status' => 'IN_SYNC']);
        app(PrebidManager::class)->assignToSite($bidder, $newSite, [
            'public_parameters' => ['pubId' => 'TEST_ONLY_PUB_ID'], 'enabled' => true, 'sequence' => 1,
        ], $this->admin);
        $service = app(MonetizationFinancialReadinessService::class);
        $blockers = $service->blockersForPeriod($period);
        $this->assertSame('SITE_GAM_DECLARED_COVERAGE_INCOMPLETE', $blockers->firstWhere('subject_id', $account->id)['reasons'][0]['code']);
        $this->assertNull($blockers->firstWhere('subject_id', $bidder->id));
        $account->sites()->where('site_id', $this->site->id)->update(['is_enabled' => false]);
        $this->assertNull($service->blockersForPeriod($period)->firstWhere('subject_id', $account->id));
        $december = app(FinancialPeriodService::class)->periodFor('2026-12-01', 'USD');
        $current = $service->blockersForPeriod($december);
        $this->assertNotNull($current->firstWhere('subject_id', $bidder->id));
        $this->assertSame('SITE_GAM_SOURCE_CHANGED', $current->firstWhere('subject_id', $account->id)['reasons'][0]['code']);

        // A recent mapping alone cannot prove an older website had no historical revenue.
        $newSite->forceFill(['created_at' => '2026-11-30'])->save();
        $this->assertNotNull($service->blockersForPeriod($period)->firstWhere('subject_id', $bidder->id));
    }

    public function test_bidder_source_fingerprint_detects_parameters_and_delivery_changes(): void
    {
        $account = $this->oneTagAccount();
        $review = app(\App\Services\Reporting\SiteGamCoverageReview::class);
        $payload = ['prebid' => ['enabled' => true, 'delivery' => ['mode' => 'GAM'],
            'adUnits' => [['bids' => [['bidder' => 'onetag', 'params' => ['pubId' => 'first']]]]]]];
        $first = $review->fingerprint($account, $this->site, $payload);
        $payload['prebid']['adUnits'][0]['bids'][0]['params']['pubId'] = 'second';
        $this->assertNotSame($first, $review->fingerprint($account, $this->site, $payload));
        $payload['prebid']['adUnits'][0]['bids'][0]['params']['pubId'] = 'first';
        $payload['prebid']['delivery']['mode'] = 'STANDALONE';
        $this->assertNotSame($first, $review->fingerprint($account, $this->site, $payload));
        $payload['prebid']['delivery']['mode'] = 'GAM';
        $payload['prebid']['adUnits'][0]['bids'][] = ['bidder' => 'unrelated', 'params' => ['pubId' => 'other']];
        $this->assertSame($first, $review->fingerprint($account, $this->site, $payload));
    }

    public function test_one_month_site_gam_declaration_prevents_duplicates_without_attesting_other_months(): void
    {
        $account = $this->oneTagAccount('Scoped Site GAM declaration');
        $source = ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $configuration = ['site_gam_included' => true, 'site_gam_included_period' => $date->format('Y-m'),
            'site_gam_inclusion_reason' => 'Reviewed exact Site GAM units for this completed month only.'];
        $binding = app(MonetizationFinancialBindingService::class)->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
        $this->assertTrue(\App\Services\Reporting\SiteGamRevenueDeclaration::covers($configuration, $date->startOfMonth(), $date->endOfMonth()));
        $this->assertFalse(\App\Services\Reporting\SiteGamRevenueDeclaration::covers($configuration, $date->addMonth(), $date->addMonth()));
        foreach ([[$date, $date], [$date->subMonth(), $date], [$date, $date->addMonth()]] as [$from, $to]) {
            try { app(ReportImportService::class)->importRows($binding->connection->fresh(), [$this->row($date)], ReportGranularity::Daily, ReportFinality::Finalized, $from, $to, $this->admin, importType: 'CSV'); $this->fail('Overlapping provider import must fail.'); }
            catch (ValidationException $e) { $this->assertArrayHasKey('source', $e->errors()); }
        }
        $next = $date->addMonth();
        $job = app(ReportImportService::class)->importRows($binding->connection->fresh(), [$this->row($next)], ReportGranularity::Daily, ReportFinality::Finalized, $next, $next, $this->admin, importType: 'CSV');
        $this->assertSame(ReportImportStatus::Completed, $job->status);
        $this->assertDatabaseCount('daily_reports', 1);
        $this->assertSame($next->toDateString(), DailyReport::withoutGlobalScopes()->first()->report_date->toDateString());
        try {
            app(MonetizationFinancialBindingService::class)->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin,
                array_replace($configuration, ['site_gam_included_period' => $next->format('Y-m')]));
            $this->fail('Existing provider money must not be re-declared as Site GAM.');
        } catch (ValidationException $e) { $this->assertArrayHasKey('site_gam_included_period', $e->errors()); }
    }

    public function test_scoped_declaration_retires_only_fully_covered_jobs_and_rejects_closed_months(): void
    {
        $account = $this->oneTagAccount('Scoped retries');
        $source = ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail();
        $service = app(MonetizationFinancialBindingService::class);
        $binding = $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin);
        $start = now()->subMonthNoOverflow()->startOfMonth()->toImmutable();
        $windows = [[$start, $start], [$start->endOfMonth(), $start->addMonth()->startOfMonth()], [$start->addMonth(), $start->addMonth()]];
        $jobs = [];
        foreach ($windows as $index => [$from, $to]) $jobs[] = ReportImportJob::withoutGlobalScopes()->create([
            'report_source_connection_id' => $binding->connection->id, 'import_type' => 'CSV', 'granularity' => ReportGranularity::Daily,
            'finality' => ReportFinality::Finalized, 'settlement_eligible' => true, 'status' => ReportImportStatus::Failed,
            'period_start' => $from, 'period_end' => $to, 'idempotency_key' => hash('sha256', 'month-retry-'.$index), 'attempt_count' => 1]);
        $configuration = ['site_gam_included' => true, 'site_gam_included_period' => $start->format('Y-m'),
            'site_gam_inclusion_reason' => 'Exact reviewed revenue coverage for this month only.'];
        try {
            $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
            $this->fail('A straddling failed job must retain a usable retry path before declaration.');
        } catch (ValidationException $e) { $this->assertArrayHasKey('site_gam_included_period', $e->errors()); }
        $this->assertFalse((bool) data_get($binding->fresh()->configuration, 'site_gam_included', false));
        $this->assertSame(ReportImportStatus::Failed, $jobs[0]->fresh()->status);
        $this->assertFalse(\App\Services\Reporting\SiteGamRevenueDeclaration::overlaps((array) $binding->connection->fresh()->configuration, $jobs[1]->period_start, $jobs[1]->period_end));
        // A completed retry is terminal and no longer needs the mixed window.
        $jobs[1]->update(['status' => ReportImportStatus::Completed]);
        $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
        $this->assertSame(ReportImportStatus::Duplicate, $jobs[0]->fresh()->status);
        $this->assertSame(ReportImportStatus::Completed, $jobs[1]->fresh()->status);
        $this->assertSame(ReportImportStatus::Failed, $jobs[2]->fresh()->status);
        $period = app(FinancialPeriodService::class)->periodFor($start, 'USD');
        $period->update(['status' => 'CLOSED']);
        $this->expectException(ValidationException::class);
        $service->bind($account, $source, FinancialReportingMethod::Csv, 'USD', 'UTC', $this->admin, $configuration);
    }

    public function test_exoclick_and_onetag_are_first_class_canonical_sources_and_api_is_not_invented(): void
    {
        $this->assertDatabaseHas('report_sources', ['code' => 'EXOCLICK', 'name' => 'ExoClick']);
        $this->assertDatabaseHas('report_sources', ['code' => 'ONETAG', 'name' => 'OneTag']);

        $exoclick = $this->demandAccount('EXOCLICK', []);
        $bindings = app(MonetizationFinancialBindingService::class);
        $api = $bindings->bind(
            $exoclick,
            ReportSource::query()->where('code', ReportSourceCode::ExoClick->value)->firstOrFail(),
            FinancialReportingMethod::Api,
            'USD',
            'UTC',
            $this->admin,
        );
        $this->assertFalse($api->is_finalized_capable);
        $this->assertSame('NOT_CONFIGURED', app(MonetizationFinancialReadinessService::class)->status($exoclick)['status']);

        $csv = $bindings->bind(
            $exoclick,
            ReportSource::query()->where('code', ReportSourceCode::ExoClick->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
            ['operator_note' => 'Approved provider export'],
        );
        $this->assertTrue($csv->is_finalized_capable);
        $this->assertSame('EXOCLICK', $csv->source->code->value);

        $oneTag = $this->oneTagAccount();
        $oneTagBinding = $bindings->bind(
            $oneTag,
            ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );
        $this->assertTrue($oneTagBinding->is_finalized_capable);
        $this->assertSame('BIDDER_ACCOUNT', $oneTagBinding->subject_type->value);
    }

    public function test_existing_horus_mcm_and_publisher_gam_sources_remain_finalized_capable(): void
    {
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        foreach ([
            ReportSourceCode::HorusGam,
            ReportSourceCode::McmPartnerGam,
            ReportSourceCode::PublisherGam,
        ] as $offset => $sourceCode) {
            $rowDate = $date->addDays($offset);
            $job = app(ReportImportService::class)->importRows(
                $this->connection($sourceCode, 'GAM_CONNECTION'),
                [$this->row($rowDate)],
                ReportGranularity::Daily,
                ReportFinality::Finalized,
                $rowDate,
                $rowDate,
                $this->admin,
                'gam-regression-'.$sourceCode->value,
            );
            $this->assertTrue($job->settlement_eligible, $sourceCode->value.' must remain financially finalized capable.');
            $this->assertSame(ReportFinality::Finalized, $job->finality);
        }
    }

    public function test_prebid_estimates_and_onetag_estimate_mode_cannot_become_payout_ready(): void
    {
        $account = $this->oneTagAccount();
        $bindings = app(MonetizationFinancialBindingService::class);
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $oneTagEstimate = $bindings->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail(),
            FinancialReportingMethod::Estimate,
            'USD',
            'UTC',
            $this->admin,
        );
        $oneTagJob = app(ReportImportService::class)->importRows(
            $oneTagEstimate->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'adversarial-onetag-estimate-finalized-claim',
            importType: 'PREBID_ESTIMATE',
        );
        $this->assertFalse($oneTagJob->settlement_eligible);
        $this->assertSame('REPORTING_METHOD_NOT_FINALIZED_CAPABLE', $oneTagJob->settlement_ineligibility_reason);
        $this->assertSame('ESTIMATE_ONLY', app(MonetizationFinancialReadinessService::class)->status($account)['status']);

        $binding = $bindings->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::PrebidEstimates->value)->firstOrFail(),
            FinancialReportingMethod::Estimate,
            'USD',
            'UTC',
            $this->admin,
        );
        $date = $date->addDay();
        $job = app(ReportImportService::class)->importRows(
            $binding->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'adversarial-prebid-finalized-claim',
            importType: 'PREBID_ESTIMATE',
        );

        $this->assertSame(ReportFinality::Estimated, $job->finality);
        $this->assertFalse($job->settlement_eligible);
        $this->assertSame('PREBID_ESTIMATES_NEVER_SETTLEMENT_ELIGIBLE', $job->settlement_ineligibility_reason);
        $this->assertDatabaseHas('daily_reports', [
            'report_import_job_id' => $job->id,
            'finality' => 'ESTIMATED',
            'settlement_eligible' => false,
        ]);
        $template = DailyReport::withoutGlobalScopes()->where('report_import_job_id', $job->id)->firstOrFail();
        $directBypass = DailyReport::withoutGlobalScopes()->create([
            'organization_id' => $template->organization_id,
            'report_source_connection_id' => $template->report_source_connection_id,
            'report_import_job_id' => $template->report_import_job_id,
            'financial_period_id' => $template->financial_period_id,
            'report_dimension_id' => $template->report_dimension_id,
            'report_date' => $date->addDay(),
            'finality' => ReportFinality::Finalized,
            'currency' => 'USD',
            'source_row_hash' => hash('sha256', 'direct-finalized-bypass-attempt'),
        ]);
        $this->assertFalse($directBypass->fresh()->settlement_eligible, 'Database defaults must fail closed outside the canonical import service.');
        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->firstOrFail();
        $readiness = app(FinancialPeriodService::class)->readiness($period);
        $this->assertFalse($readiness['ready']);
        $this->assertContains('MISSING_FINALIZED_DATA', collect($readiness['blockers'])->pluck('code'));
        $this->assertDatabaseMissing('monthly_reports', ['financial_period_id' => $period->id]);
        $this->assertDatabaseMissing('publisher_statements', ['financial_period_id' => $period->id]);
    }

    public function test_approved_provider_csv_is_idempotent_and_needs_finance_review_without_source_totals(): void
    {
        Storage::fake('local');
        $account = $this->oneTagAccount();
        $binding = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $csv = implode(',', ['date', 'publisher_id', 'site_id', 'impressions', 'gross_revenue_minor', 'currency'])."\n"
            .implode(',', [$date->toDateString(), $this->publisher->id, $this->site->id, 1000, 10000, 'USD'])."\n";
        $imports = app(ReportImportService::class);
        $first = $imports->importCsv(
            $binding->connection,
            UploadedFile::fake()->createWithContent('onetag.csv', $csv),
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
        );
        $second = $imports->importCsv(
            $binding->connection,
            UploadedFile::fake()->createWithContent('onetag-duplicate.csv', $csv),
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
        );

        $this->assertSame($first->id, $second->id);
        $this->assertTrue($first->settlement_eligible);
        $this->assertSame(ReportFinality::Finalized, $first->finality);
        $run = $first->reconciliations()->sole();
        $this->assertSame('WARNING', $run->status->value);
        $this->assertSame('MISSING_SOURCE_TOTALS', $run->warnings[0]['code']);
        $this->assertNull($run->differences);
        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->firstOrFail();
        $readiness = app(MonetizationFinancialReadinessService::class);
        $this->assertSame('RECONCILIATION_REQUIRED', $readiness->status($account, 'USD', $period)['status']);
        // A historical import with only a MATCHED label is no more trustworthy.
        $run->update(['status' => 'MATCHED', 'warnings' => null]);
        $legacy = $readiness->status($account, 'USD', $period);
        $this->assertSame('RECONCILIATION_REQUIRED', $legacy['status']);
        $this->assertSame('WARNING', $legacy['reconciliation_status']);
        app(\App\Services\Reporting\ReconciliationService::class)->recordRemediation(
            $run, 'Reviewed OneTag statement #42 against this USD import.', $this->admin,
        );
        $this->assertSame('RESOLVED', $run->fresh()->status->value);
        $this->assertSame('READY', $readiness->status($account, 'USD', $period)['status']);
        $this->assertSame(1, DailyReport::withoutGlobalScopes()->where('settlement_eligible', true)->count());
    }

    public function test_financial_close_requires_complete_provider_import_range_not_one_overlapping_day(): void
    {
        $account = $this->oneTagAccount('OneTag Complete Coverage');
        app(PrebidManager::class)->assignToSite($account, $this->site, [
            'public_parameters' => ['pubId' => 'TEST_ONLY_PUB_ID'],
            'enabled' => true,
            'sequence' => 1,
        ], $this->admin);

        $periodStart = now()->subMonthNoOverflow()->startOfMonth()->startOfDay()->toImmutable();
        $periodEnd = $periodStart->endOfMonth();
        $date = $periodStart->addDay();
        $account->forceFill(['created_at' => $periodStart])->save();
        $account->siteMappings()->where('site_id', $this->site->id)->update(['created_at' => $periodStart]);

        $binding = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );

        $imports = app(ReportImportService::class);
        $first = $imports->importRows(
            $binding->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'onetag-one-day-only',
            importType: 'CSV',
            sourceTotals: ['gross_revenue_minor' => 10000],
        );
        $this->assertSame('COMPLETED', $first->status->value);

        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->where('currency', 'USD')->firstOrFail();
        $readiness = app(MonetizationFinancialReadinessService::class);
        $blocker = $readiness->blockersForPeriod($period)->firstWhere('subject_id', $account->id);
        $this->assertSame('STALE', $blocker['status']);
        $this->assertSame('INCOMPLETE_PERIOD_COVERAGE', data_get($blocker, 'reasons.0.code'));

        $full = $imports->importRows(
            $binding->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $periodStart,
            $periodEnd,
            $this->admin,
            'onetag-complete-month',
            importType: 'CSV',
            sourceTotals: ['gross_revenue_minor' => 10000],
        );
        $this->assertSame('COMPLETED', $full->status->value);
        $this->assertNull($readiness->blockersForPeriod($period)->firstWhere('subject_id', $account->id));
    }

    public function test_switching_provider_financial_source_retires_old_connection_without_rewriting_history(): void
    {
        $account = $this->oneTagAccount('OneTag Source Cutover');
        $bindings = app(MonetizationFinancialBindingService::class);
        $oneTag = ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail();
        $custom = ReportSource::query()->where('code', ReportSourceCode::CustomCsv->value)->firstOrFail();
        $oldBinding = $bindings->bind(
            $account,
            $oneTag,
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );
        $oldConnection = $oldBinding->connection;
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();

        $historical = app(ReportImportService::class)->importRows(
            $oldConnection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'provider-before-source-cutover',
            importType: 'CSV',
        );
        $this->assertSame(ReportImportStatus::Completed, $historical->status);

        ReportImportJob::withoutGlobalScopes()->create([
            'organization_id' => $oldConnection->organization_id,
            'report_source_connection_id' => $oldConnection->id,
            'import_type' => 'CSV',
            'granularity' => ReportGranularity::Daily,
            'finality' => ReportFinality::Finalized,
            'settlement_eligible' => true,
            'status' => ReportImportStatus::Failed,
            'period_start' => $date->addDay(),
            'period_end' => $date->addDay(),
            'idempotency_key' => hash('sha256', 'provider-old-source-failed-cutover'),
            'attempt_count' => 1,
            'next_retry_at' => now()->subMinute(),
            'created_by' => $this->admin->id,
        ]);

        $newBinding = $bindings->bind(
            $account,
            $custom,
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );

        $this->assertNotSame($oldConnection->id, $newBinding->connection->id);
        $this->assertFalse((bool) $oldConnection->fresh()->is_enabled);
        $this->assertSame('DISABLED', $oldConnection->fresh()->status->value);
        $this->assertTrue((bool) $newBinding->connection->is_enabled);
        $this->assertSame(
            ReportImportStatus::Duplicate,
            ReportImportJob::withoutGlobalScopes()
                ->where('idempotency_key', hash('sha256', 'provider-old-source-failed-cutover'))
                ->firstOrFail()
                ->status,
        );
        $this->assertDatabaseHas('daily_reports', [
            'report_import_job_id' => $historical->id,
            'report_source_connection_id' => $oldConnection->id,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'event' => 'finance.monetization_financial_source.connection_retired',
            'auditable_id' => $oldConnection->id,
        ]);
    }

    public function test_site_gam_attestation_supersedes_provider_retries_and_blocks_parallel_financial_imports(): void
    {
        $account = $this->oneTagAccount('OneTag Site GAM Canonical');
        $bindings = app(MonetizationFinancialBindingService::class);
        $source = ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail();
        $binding = $bindings->bind(
            $account,
            $source,
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();

        foreach ([ReportImportStatus::Pending, ReportImportStatus::Failed] as $offset => $status) {
            ReportImportJob::withoutGlobalScopes()->create([
                'organization_id' => $binding->connection->organization_id,
                'report_source_connection_id' => $binding->connection->id,
                'import_type' => 'CSV',
                'granularity' => ReportGranularity::Daily,
                'finality' => ReportFinality::Finalized,
                'settlement_eligible' => true,
                'status' => $status,
                'period_start' => $date,
                'period_end' => $date,
                'idempotency_key' => hash('sha256', 'attested-provider-job-'.$offset),
                'attempt_count' => 1,
                'next_retry_at' => now()->subMinute(),
                'created_by' => $this->admin->id,
            ]);
        }

        $attested = $bindings->bind(
            $account,
            $source,
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
            [
                'site_gam_included' => true,
                'site_gam_inclusion_reason' => 'Provider contract confirms Site GAM is the exclusive realized-revenue source.',
            ],
        );

        $this->assertSame(
            2,
            ReportImportJob::withoutGlobalScopes()
                ->where('report_source_connection_id', $attested->connection->id)
                ->where('status', ReportImportStatus::Duplicate->value)
                ->count(),
        );
        $this->assertSame(
            0,
            ReportImportJob::withoutGlobalScopes()
                ->where('report_source_connection_id', $attested->connection->id)
                ->whereNotNull('next_retry_at')
                ->count(),
        );

        try {
            app(ReportImportService::class)->importRows(
                $attested->connection->fresh(),
                [$this->row($date)],
                ReportGranularity::Daily,
                ReportFinality::Finalized,
                $date,
                $date,
                $this->admin,
                'parallel-provider-import-after-attestation',
                importType: 'CSV',
            );
            $this->fail('Provider import must fail closed while Site GAM is declared canonical.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('source', $exception->errors());
            $this->assertStringContainsString('Site GAM', $exception->errors()['source'][0]);
        }
    }

    public function test_readiness_surfaces_missing_currency_failed_and_stale_states(): void
    {
        $service = app(MonetizationFinancialReadinessService::class);
        $missing = $this->oneTagAccount('OneTag Missing');
        $this->assertSame('NOT_CONFIGURED', $service->status($missing)['status']);

        $account = $this->oneTagAccount('OneTag States');
        $binding = app(MonetizationFinancialBindingService::class)->bind(
            $account,
            ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail(),
            FinancialReportingMethod::Csv,
            'USD',
            'UTC',
            $this->admin,
        );
        $this->assertSame('CURRENCY_MISMATCH', $service->status($account, 'EUR')['status']);
        $currencyDate = now()->subMonthNoOverflow()->startOfMonth()->addDays(3)->toImmutable();
        $currencyRow = $this->row($currencyDate);
        $currencyRow['currency'] = 'EUR';
        $currencyJob = app(ReportImportService::class)->importRows(
            $binding->connection,
            [$currencyRow],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $currencyDate,
            $currencyDate,
            $this->admin,
            'currency-mismatch-attempt',
            importType: 'CSV',
        );
        $this->assertSame('FAILED', $currencyJob->status->value);
        $this->assertFalse($currencyJob->settlement_eligible);
        $binding->connection->update(['status' => 'ERROR']);
        $this->assertSame('FAILED', $service->status($account)['status']);

        $date = now()->subDays(10)->startOfDay()->toImmutable();
        $binding->connection->update(['status' => 'ACTIVE']);
        app(ReportImportService::class)->importRows(
            $binding->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'stale-provider-data',
            importType: 'CSV',
            sourceTotals: ['gross_revenue_minor' => 10000],
        );
        $binding->connection->update([
            'last_successful_import_at' => now()->subDays(10),
            'last_finalized_import_at' => now()->subDays(10),
        ]);
        $this->assertSame('STALE', $service->status($account->fresh())['status']);
    }

    public function test_financial_close_blocks_unconfigured_production_account_and_existing_override_is_permissioned_reasoned_and_audited(): void
    {
        $account = $this->oneTagAccount('OneTag Production');
        app(PrebidManager::class)->assignToSite($account, $this->site, [
            'public_parameters' => ['pubId' => 'TEST_ONLY_PUB_ID'],
            'enabled' => true,
            'sequence' => 1,
        ], $this->admin);
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        BidderAccount::withoutGlobalScopes()->whereKey($account->id)->update(['created_at' => $date->copy()->subDay()]);
        $connection = $this->connection(ReportSourceCode::HorusGam, 'GAM_CONNECTION');
        app(ReportImportService::class)->importRows(
            $connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'gam-finalized-control',
        );
        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->firstOrFail();
        $readiness = app(FinancialPeriodService::class)->readiness($period);
        $coverage = collect($readiness['blockers'])->firstWhere('code', 'MONETIZATION_SOURCE_COVERAGE');
        $this->assertSame(1, $coverage['count']);
        $this->assertSame('NOT_CONFIGURED', data_get($coverage, 'subjects.0.status'));

        $finance = $this->makeUser($this->admin->organization, RoleName::FinanceAdmin);
        try {
            app(FinancialPeriodService::class)->close($period, $finance, 'Override missing provider source for a documented exception');
            $this->fail('Finance Admin must not inherit the exceptional period override permission.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        app(FinancialPeriodService::class)->close(
            $period->fresh(),
            $this->admin,
            'Documented exceptional close while provider reporting is remediated',
        );
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.financial_period.close_overridden', 'auditable_id' => $period->id]);
        $this->assertDatabaseHas('publisher_statements', ['financial_period_id' => $period->id, 'publisher_id' => $this->publisher->id]);
        $this->assertSame(7000, PublisherStatement::withoutGlobalScopes()->where('financial_period_id', $period->id)->firstOrFail()->publisher_earnings_minor);
    }

    public function test_manual_provider_finality_requires_finance_reason_and_explicit_manual_binding(): void
    {
        $account = $this->demandAccount('EXOCLICK', []);
        $source = ReportSource::query()->where('code', ReportSourceCode::ExoClick->value)->firstOrFail();
        $binding = app(MonetizationFinancialBindingService::class)->bind(
            $account, $source, FinancialReportingMethod::Manual, 'USD', 'UTC', $this->admin,
        );
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDays(2)->toImmutable();

        try {
            app(ReportImportService::class)->importRows(
                $binding->connection,
                [$this->row($date)],
                ReportGranularity::Daily,
                ReportFinality::Finalized,
                $date,
                $date,
                $this->admin,
                'manual-without-evidence',
                importType: 'MANUAL',
            );
            $this->fail('Manual finalized revenue must require Finance evidence.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('manual_reason', $exception->errors());
        }

        $job = app(ReportImportService::class)->importRows(
            $binding->connection,
            [$this->row($date)],
            ReportGranularity::Daily,
            ReportFinality::Finalized,
            $date,
            $date,
            $this->admin,
            'manual-with-finance-evidence',
            importType: 'MANUAL',
            manualReason: 'Provider portal outage; Finance approved this signed monthly report.',
        );
        $this->assertTrue($job->settlement_eligible);
        $this->assertDatabaseHas('audit_logs', ['event' => 'reporting.manual_import.completed', 'auditable_id' => $job->id]);
    }

    public function test_financial_source_write_is_horus_only_secrets_are_rejected_and_no_browser_telemetry_route_exists(): void
    {
        $account = $this->oneTagAccount();
        $source = ReportSource::query()->where('code', ReportSourceCode::OneTag->value)->firstOrFail();
        $this->actingAs($this->publisherUser)->put(route('admin.prebid.accounts.financial-source', $account), [
            'report_source_id' => $source->id,
            'reporting_method' => 'CSV',
            'currency' => 'USD',
            'timezone' => 'UTC',
            'is_enabled' => true,
            'configuration_json' => '{}',
        ])->assertNotFound();

        try {
            app(MonetizationFinancialBindingService::class)->bind(
                $account,
                $source,
                FinancialReportingMethod::Csv,
                'USD',
                'UTC',
                $this->admin,
                ['nested' => ['api_token' => 'must-never-be-stored']],
            );
            $this->fail('Sensitive configuration must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('configuration', $exception->errors());
        }
        $this->assertDatabaseMissing('monetization_financial_bindings', ['subject_id' => $account->id]);
        $uris = collect(Route::getRoutes())->map(fn ($route) => $route->uri())->implode("\n");
        $this->assertDoesNotMatchRegularExpression('/prebid\/(raw-?bid|auction|impression|telemetry)/i', $uris);
    }

    public function test_finance_source_probe_distinguishes_future_mappings_and_reads_only_published_month_history(): void
    {
        require_once base_path('ops/audit/finance-source-evidence.php');
        $account = $this->demandAccount('CUSTOM_THIRD_PARTY_TAG', ['quick_monetize_managed' => true]);
        $period = new FinancialPeriod(['starts_on' => '2026-09-01', 'ends_on' => '2026-09-30', 'currency' => 'USD']);
        $mapping = $account->sites()->withoutGlobalScopes()->firstOrFail();
        $mapping->forceFill(['created_at' => '2026-10-01'])->save();
        $config = \App\Models\SiteConfig::withoutGlobalScopes()->firstOrCreate(
            ['site_id' => $this->site->id], ['organization_id' => $this->site->organization_id],
        );
        foreach (['2026-08-01', '2026-08-31', '2026-09-15', '2026-10-01', null] as $i => $published) {
            \App\Models\ConfigVersion::withoutGlobalScopes()->create([
                'organization_id' => $this->site->organization_id, 'site_id' => $this->site->id,
                'site_config_id' => $config->id, 'environment' => 'PRODUCTION', 'version' => $i + 1,
                'status' => $published ? 'PUBLISHED' : 'DRAFT', 'checksum' => str_repeat('a', 64),
                'file_path' => 'test.json', 'published_at' => $published,
                'payload' => ['directDemand' => ['enabled' => true, 'placements' => [
                    ['enabled' => true, 'candidates' => [
                        ['network' => 'CUSTOM_THIRD_PARTY_TAG', 'tag' => ['container' => ['attributes' => ['data-hm-gpt-ad-unit-path' => '/123/private_unit']]]],
                        ['network' => 'MGID', 'tag' => []],
                    ]],
                ]]],
            ]);
        }
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($event) use (&$queries) { $queries[] = $event->sql; });
        $evidence = horusFinanceDemandEvidence($account, $period);
        require_once base_path('ops/audit/finance-private-evidence.php');
        $privateEvidence = horusFinancePrivateSourceEvidence($account, $period);
        $this->assertSame($account->id, $privateEvidence['account_id']);
        $this->assertCount(2, $privateEvidence['sites'][0]['history']);
        $this->assertSame(['/123/private_unit'], $privateEvidence['sites'][0]['history'][0]['candidates'][0]['source']['paths']);
        $this->assertSame(0, $evidence['mappings_before_end']);
        $this->assertSame(1, $evidence['mappings_after_end']);
        $this->assertSame('UNVERIFIED', $evidence['historical_account_attribution']);
        $this->assertSame(2, $evidence['site_provider_snapshots']);
        $this->assertSame(2, $evidence['site_provider_candidates']);
        $this->assertSame(2, $evidence['site_provider_google_paths']);
        $this->assertSame(0, $evidence['site_provider_exact_report_matches']);
        $this->assertStringNotContainsString('private_unit', json_encode($evidence));
        $this->assertStringNotContainsString($account->id, json_encode($evidence));
        foreach ($queries as $sql) $this->assertMatchesRegularExpression('/^select/i', $sql);
        $this->assertNull($account->fresh()->financialBinding);
    }

    public function test_finance_probe_classifies_unparsed_google_patterns_without_executing_or_attesting_them(): void
    {
        require_once base_path('ops/audit/finance-source-evidence.php');
        $tag = '<script src="https://securepubads.g.doubleclick.net/tag/js/gpt.js"></script><script>googletag.defineOutOfPageSlot("/123/unit", googletag.enums.OutOfPageFormat.INTERSTITIAL);</script>';
        $this->assertSame('GOOGLE_OUT_OF_PAGE_EXACT_PATH', horusFinanceOtherTagKind($tag, ['/123/unit']));
        $this->assertSame('GOOGLE_OUT_OF_PAGE_OTHER_PATH', horusFinanceOtherTagKind($tag, ['/123/other']));
        $this->assertSame('OTHER_OR_MIXED_MARKUP', horusFinanceOtherTagKind($tag.'<script src="https://other.example/ad.js"></script>', ['/123/unit']));
        $this->assertSame('GOOGLE_VAST_EXACT_PATH', horusFinanceOtherTagKind('https://pubads.g.doubleclick.net/gampad/ads?iu=%2F123%2Funit', ['/123/unit']));
        $this->assertSame('GOOGLE_VAST_OTHER_PATH', horusFinanceOtherTagKind('https://pubads.g.doubleclick.net/gampad/ads?iu=%2F123%2Fother', ['/123/unit']));
        require_once base_path('ops/audit/finance-private-evidence.php');
        foreach (['HTTPS://PUBADS.G.DOUBLECLICK.NET/gampad/ads?iu=/123/unit', ' \nhttps://securepubads.g.doubleclick.net/gampad/ads?iu=/123/unit&amp;output=vast'] as $url) {
            $url = str_replace('\\n', "\n", $url);
            $this->assertSame('GOOGLE_VAST_EXACT_PATH', horusFinanceOtherTagKind($url, ['/123/unit']));
            $this->assertSame('GOOGLE_VAST', horusFinanceTagMetadata($url)['kind']);
        }
        $encoded = base64_encode($tag);
        $this->assertSame($tag, horusFinanceDecodePayload(['html' => $encoded], 'html'));
        $this->assertSame($tag, horusFinanceDecodePayload(['html-parts' => '2', 'html-0' => substr($encoded, 0, 30), 'html-1' => substr($encoded, 30)], 'html'));
        $this->assertSame('', horusFinanceDecodePayload(['html-parts' => '65'], 'html'));
        $this->assertSame('', horusFinanceDecodePayload(['html-parts' => '2', 'html-0' => 'abc'], 'html'));
    }

    public function test_private_finance_evidence_is_minimized_and_authenticated_encrypted(): void
    {
        require_once base_path('ops/audit/finance-private-evidence.php');
        $metadata = horusFinanceTagMetadata('https://pubads.g.doubleclick.net/gampad/ads?iu=%2F123%2Funit&private_token=DO_NOT_KEEP');
        $this->assertSame(['/123/unit'], $metadata['paths']);
        $this->assertStringNotContainsString('DO_NOT_KEEP', json_encode($metadata));
        $private = openssl_pkey_new(['private_key_bits' => 3072, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $public = openssl_pkey_get_details($private)['key'];
        $evidence = ['account_id' => 'PRIVATE_TEST_IDENTIFIER', 'source' => $metadata];
        $box = horusFinanceSealEvidence($evidence, $public);
        $this->assertStringNotContainsString('PRIVATE_TEST_IDENTIFIER', json_encode($box));
        $this->assertTrue(openssl_private_decrypt(base64_decode($box['wrapped_key']), $secret, $private, OPENSSL_PKCS1_OAEP_PADDING));
        $decoded = openssl_decrypt(base64_decode($box['ciphertext']), 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, base64_decode($box['iv']), base64_decode($box['tag']), 'horus-finance-evidence-v1');
        $this->assertSame($evidence, json_decode($decoded, true));
        $this->assertFalse(openssl_decrypt(base64_decode($box['ciphertext']), 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, base64_decode($box['iv']), str_repeat('x', 16), 'horus-finance-evidence-v1'));
    }

    public function test_private_finance_url_shape_never_retains_credentials_queries_or_arbitrary_paths(): void
    {
        require_once base_path('ops/audit/finance-private-evidence.php');
        $google = " \nhttps://securepubads.g.doubleclick.net/gampad/ads?iu=%2F123%2Funit&amp;token=DO_NOT_KEEP\n";
        $this->assertSame(['/123/unit'], horusFinanceTagMetadata($google)['paths']);
        $this->assertSame('GOOGLE_VAST', horusFinanceTagMetadata($google)['kind']);
        $shape = horusFinanceUrlShape('https://user:DO_NOT_KEEP@other.example/DO_NOT_KEEP?iu=/123/unit&token=DO_NOT_KEEP#DO_NOT_KEEP');
        $this->assertSame(['kind' => 'URL', 'scheme' => 'https', 'host' => 'other.example', 'google_ads_endpoint' => false, 'adsense_video_endpoint' => false, 'public_adsense_client' => null, 'public_adsense_slot' => null, 'unit_path' => '/123/unit'], $shape);
        $this->assertStringNotContainsString('DO_NOT_KEEP', json_encode($shape));
        $this->assertNull(horusFinanceUrlShape('https://other.example/?iu[]=DO_NOT_KEEP')['unit_path']);
        $this->assertNull(horusFinanceUrlShape('https://other.example/?iu=DO_NOT_KEEP')['unit_path']);
        $this->assertSame('UNKNOWN', horusFinanceTagMetadata('https://pubads.g.doubleclick.net.attacker.example/gampad/ads?iu=/123/unit')['kind']);
        $adsense = horusFinanceUrlShape('https://googleads.g.doubleclick.net/pagead/ads?client=ca-video-pub-1234567890123456&slotname=123456&token=DO_NOT_KEEP');
        $this->assertSame('ca-video-pub-1234567890123456', $adsense['public_adsense_client']);
        $this->assertSame('123456', $adsense['public_adsense_slot']);
        $this->assertStringNotContainsString('DO_NOT_KEEP', json_encode($adsense));
        $this->assertNull(horusFinanceUrlShape('https://googleads.g.doubleclick.net/pagead/ads?client=DO_NOT_KEEP&slotname[]=123')['public_adsense_client']);
        $this->assertNull(horusFinanceUrlShape('https://other.example/pagead/ads?client=ca-video-pub-1234567890123456')['public_adsense_client']);
        $this->assertFalse(horusFinanceUrlShape('https://other.example/gampad/ads')['google_ads_endpoint']);
        $this->assertFalse(horusFinanceUrlShape('http://pubads.g.doubleclick.net/gampad/ads')['google_ads_endpoint']);
        $this->assertTrue(horusFinanceUrlShape('https://securepubads.g.doubleclick.net/gampad/ads')['google_ads_endpoint']);
        $this->assertFalse(horusFinanceUrlShape('http://googleads.g.doubleclick.net/pagead/ads')['adsense_video_endpoint']);
        $this->assertSame('ca-video-afvtest', horusFinanceUrlShape('https://googleads.g.doubleclick.net/pagead/ads?client=ca-video-afvtest')['public_adsense_client']);
        $this->assertSame(horusFinanceUrlShape('https://googleads.g.doubleclick.net/pagead/ads?client=ca-video-afvtest'), horusFinanceUrlShape('HTTPS://GOOGLEADS.G.DOUBLECLICK.NET/pagead/ads?client=ca-video-afvtest'));
        $this->assertTrue(horusFinanceUrlShape('HTTPS://PuBads.G.DoubleClick.NET/gampad/ads')['google_ads_endpoint']);
        $this->assertSame(['/123/unit'], horusFinanceTagMetadata('HTTPS://PUBADS.G.DOUBLECLICK.NET/gampad/ads?iu=/123/unit')['paths']);
    }

    public function test_video_preview_allows_api_audit_but_rejects_financial_and_configuration_writes(): void
    {
        require_once base_path('ops/audit/finance-video-preview-helper.php');
        foreach (['select * from `site_gam_video_report_bindings`', 'insert into `gam_api_operations` (`operation`) values (?)', 'update `gam_api_operations` set `status` = ?', 'insert into `gam_errors` (`message`) values (?)'] as $sql) {
            $this->assertTrue(horusFinancePreviewSqlAllowed($sql));
        }
        foreach (['update `daily_reports` set `gross_revenue_minor` = ?', 'delete from `gam_api_operations`', 'insert into `publisher_statements` (`id`) values (?)', 'update `site_gam_video_report_bindings` set `starts_on` = ?', 'update `gam_api_operations_backup` set `value` = ?', 'alter table `daily_reports` add x int'] as $sql) {
            $this->assertFalse(horusFinancePreviewSqlAllowed($sql));
        }
        $binding = $this->financePreviewBinding();
        $identity = horusFinancePreviewIdentity($binding);
        $context = horusFinanceVideoPreviewContext($binding, $identity);
        $query = app(\App\Services\Reporting\GamHistoricalCorrectionReport::class)->query($context);
        $this->assertSame(['year' => 2026, 'month' => 9, 'day' => 30], $query['startDate']);
        $this->assertSame($query['startDate'], $query['endDate']);
        $this->assertSame('456', $query['statement']['values'][0]['value']['value']);
        $binding->ad_unit_id = '789';
        $this->expectException(\RuntimeException::class);
        horusFinanceVideoPreviewContext($binding, $identity);
    }

    public function test_video_preview_rejects_changed_hostname_or_timezone_with_unchanged_ids(): void
    {
        require_once base_path('ops/audit/finance-video-preview-helper.php');
        foreach (['hostname', 'timezone'] as $change) {
            $binding = $this->financePreviewBinding();
            $identity = horusFinancePreviewIdentity($binding);
            $scope = horusFinanceVideoPreviewContext($binding, $identity);
            if ($change === 'hostname') $binding->site->primary_domain = 'other.example';
            else $binding->connection->timezone = 'Asia/Dubai';
            $this->assertSame($identity, horusFinancePreviewIdentity($binding));
            $rejected = false;
            try { horusFinanceVideoPreviewContext($binding, $identity, $scope); }
            catch (\RuntimeException $exception) { $rejected = $exception->getMessage() === 'Preview scope changed'; }
            $this->assertTrue($rejected);
        }
    }

    private function financePreviewBinding(): \App\Models\SiteGamVideoReportBinding
    {
        $binding = new \App\Models\SiteGamVideoReportBinding(['id' => 'binding', 'site_id' => 'site', 'active_site_id' => 'site',
            'organization_id' => 'org', 'gam_connection_id' => 'gam', 'network_code' => '123', 'ad_unit_id' => '456',
            'ad_unit_code' => 'video', 'starts_on' => '2026-10-06', 'ends_on' => null]);
        $binding->setRelation('site', new \App\Models\Site(['organization_id' => 'org', 'primary_domain' => 'site.example']));
        $binding->setRelation('connection', new ReportSourceConnection(['is_enabled' => true, 'currency' => 'USD', 'timezone' => 'UTC']));
        $binding->setRelation('gamConnection', new \App\Models\GamConnection(['is_enabled' => true, 'network_code' => '123']));
        return $binding;
    }

    private function demandAccount(string $networkCode, array $configuration): DemandAccount
    {
        $network = DemandNetwork::query()->where('code', $networkCode)->firstOrFail();
        $account = app(DemandAccountService::class)->create([
            'organization_id' => $this->admin->organization_id,
            'demand_network_id' => $network->id,
            'name' => $network->name.' Finance',
            'scope' => DemandAccountScope::HorusMedia,
            'integration_mode' => DemandIntegrationMode::DirectJs,
            'approval_status' => DemandApprovalStatus::Approved,
            'is_enabled' => true,
            'is_default' => false,
            'revenue_share_percent' => 0,
            'fallback_priority' => 10,
            'account_identifier' => 'TEST_ONLY_PROVIDER_ACCOUNT',
            'configuration' => $configuration,
        ], $this->admin);
        DemandSite::withoutGlobalScopes()->create([
            'organization_id' => $this->site->organization_id,
            'demand_account_id' => $account->id,
            'site_id' => $this->site->id,
            'approval_status' => DemandApprovalStatus::Approved,
            'is_enabled' => true,
            'is_default' => true,
            'integration_mode' => DemandIntegrationMode::DirectJs,
            'fallback_priority' => 10,
            'sync_status' => 'IN_SYNC',
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        return $account;
    }

    private function oneTagAccount(string $name = 'OneTag Finance'): BidderAccount
    {
        return app(PrebidManager::class)->addAccount(
            PrebidBidder::query()->where('code', 'onetag')->firstOrFail(),
            [
                'name' => $name,
                'publisher_id' => 'TEST_ONLY_PUB_ID',
                'public_parameters' => ['pubId' => 'TEST_ONLY_PUB_ID'],
                'enabled' => true,
            ],
            $this->admin,
        );
    }

    private function connection(ReportSourceCode $code, string $type): ReportSourceConnection
    {
        return ReportSourceConnection::withoutGlobalScopes()->create([
            'organization_id' => $this->admin->organization_id,
            'report_source_id' => ReportSource::query()->where('code', $code->value)->firstOrFail()->id,
            'name' => $code->value.' Test',
            'connection_type' => $type,
            'connection_id' => strtolower($code->value).'-'.strtolower($type),
            'currency' => 'USD',
            'timezone' => 'UTC',
            'status' => 'ACTIVE',
            'is_enabled' => true,
        ]);
    }

    private function row($date): array
    {
        return [
            'date' => $date->toDateString(),
            'publisher_id' => $this->publisher->id,
            'site_id' => $this->site->id,
            'impressions' => 1000,
            'gross_revenue_minor' => 10000,
            'currency' => 'USD',
        ];
    }
}
