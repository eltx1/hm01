<?php

namespace Tests\Feature;

use App\Enums\FinancialPeriodStatus;
use App\Enums\OrganizationType;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportSourceCode;
use App\Enums\RoleName;
use App\Models\DailyReport;
use App\Models\FinancialPeriod;
use App\Models\PublisherContract;
use App\Models\PublisherStatement;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Models\RevenueAdjustment;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\PublisherStatementService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\RevenueAdjustmentService;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class FinancialPeriodSafeguardsTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;

    private function fixture(): object
    {
        Storage::fake('local');
        [$admin, $publisher, , $site] = $this->reportingContext();
        $approver = $this->makeUser($admin->organization, RoleName::FinanceAdmin);
        PublisherContract::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id, 'publisher_id' => $publisher->id,
            'contract_reference' => 'REPORTING-TEST', 'starts_at' => now()->subYear(), 'auto_renews' => false,
            'revenue_share_percent' => 70, 'payment_threshold' => 100, 'currency' => 'USD',
            'payment_terms' => 'Net 30', 'status' => 'ACTIVE', 'created_by' => $admin->id,
        ]);
        $connection = $this->connection(ReportSourceCode::HorusGam, $admin->organization_id, 'Horus GAM');
        $imports = app(ReportImportService::class);
        $periods = app(FinancialPeriodService::class);

        $firstDate = now()->subMonthsNoOverflow(2)->startOfMonth()->addDay()->toImmutable();
        $imports->importRows($connection, [[
            'date' => $firstDate->toDateString(), 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 1000, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $firstDate, $firstDate, $admin, 'close-one', sourceTotals: ['gross_revenue_minor' => 10000]);
        $periodOne = FinancialPeriod::query()->where('period_key', $firstDate->format('Y-m'))->firstOrFail();

        return (object) compact('publisher', 'admin', 'site', 'approver', 'connection', 'firstDate', 'periodOne', 'periods', 'imports');
    }

    private function assertRejected(callable $operation, string $field, ?string $code = null): void
    {
        try {
            $operation();
            $this->fail('Expected the financial safeguard to reject this operation.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey($field, $error->errors());
            if ($code) {
                $this->assertStringContainsString($code, implode(' ', $error->errors()[$field]));
            }
        }
    }

    private function adjustment(object $f, array $values): RevenueAdjustment
    {
        return app(RevenueAdjustmentService::class)->create($values + [
            'financial_period_id' => $f->periodOne->id, 'effective_on' => $f->firstDate,
            'type' => 'INVALID_TRAFFIC', 'amount_minor' => 1000, 'currency' => 'USD', 'reason' => 'Verified IVT correction',
        ], $f->admin);
    }

    private function importMonth(object $f, int $months): FinancialPeriod
    {
        $date = $f->firstDate->addMonths($months);
        $f->imports->importRows($f->connection, [[
            'date' => $date->toDateString(), 'publisher_id' => $f->publisher->id, 'site_id' => $f->site->id,
            'impressions' => 1000, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $f->admin, 'month-'.$months, sourceTotals: ['gross_revenue_minor' => 10000]);

        return $f->periods->periodFor($date, 'USD');
    }

    public function test_manual_close_cannot_skip_activity_and_each_month_retains_its_own_balance(): void
    {
        $f = $this->fixture();
        $two = $this->importMonth($f, 1);
        $placeholder = $f->periods->periodFor($f->firstDate->subMonth(), 'USD');
        $this->assertFalse($f->periods->readiness($two)['can_override']);
        foreach ([null, 'Documented source exception'] as $reason) {
            $this->assertRejected(fn () => $f->periods->close($two, $f->admin, $reason), 'readiness', 'EARLIER_PERIOD_OPEN');
        }
        $this->assertDatabaseCount('publisher_statements', 0);
        $f->periods->close($f->periodOne, $f->admin);
        $closed = $f->periods->close($two, $f->admin);
        $this->assertSame($closed->snapshot_hash, $f->periods->close($two, null)->snapshot_hash);
        $this->assertDatabaseCount('publisher_statements', 2);
        $this->assertSame(14000, (int) PublisherStatement::withoutGlobalScopes()->outstandingBalances()->sum('balance_due_minor'));
        foreach ([$f->periodOne, $two] as $month) {
            $this->assertDatabaseHas('publisher_statements', ['financial_period_id' => $month->id, 'opening_balance_minor' => 0,
                'carry_forward_minor' => 0, 'balance_due_minor' => 7000, 'status' => 'BELOW_THRESHOLD']);
            $summary = app(\App\Services\Reporting\MonthlyPayoutSummaryService::class)->summary($month->period_key);
            $this->assertSame(7000, $summary['totals']->sole()['remaining_minor']);
            $this->assertSame(0, $summary['totals']->sole()['ready_minor']);
        }
        $this->assertFalse($placeholder->fresh()->isClosed());
    }

    public function test_late_backfill_cannot_silently_change_the_chain_of_issued_statements(): void
    {
        $f = $this->fixture();
        $f->periods->close($f->periodOne, $f->admin);
        $older = $this->importMonth($f, -1);
        $this->assertRejected(fn () => $f->periods->close($older, $f->admin, 'Documented source exception'), 'readiness', 'LATER_STATEMENTS_ISSUED');
        $this->assertDatabaseCount('publisher_statements', 1);
    }

    public function test_current_and_future_months_cannot_be_closed_even_with_an_override(): void
    {
        $f = $this->fixture();
        foreach ([today(), today()->addMonthNoOverflow()] as $date) {
            $period = $f->periods->periodFor($date, 'USD');
            $this->assertRejected(fn () => $f->periods->close($period, $f->admin, 'Documented emergency exception'), 'readiness', 'PERIOD_NOT_ENDED');
            $this->assertSame(FinancialPeriodStatus::Open, $period->fresh()->status);
            $this->assertNull($period->fresh()->close_override_at);
        }
        $this->assertDatabaseCount('publisher_statements', 0);
    }

    public function test_global_period_is_unique_without_disallowing_separate_organizations_or_currencies(): void
    {
        $f = $this->fixture();
        $this->assertTrue($f->periodOne->is($f->periods->periodFor($f->firstDate, 'usd')));
        $f->periods->periodFor($f->firstDate, 'USD', $f->publisher->organization_id);
        $f->periods->periodFor($f->firstDate, 'USD', $f->admin->organization_id);
        $f->periods->periodFor($f->firstDate, 'EUR');
        $this->assertDatabaseCount('financial_periods', 4);
        $this->expectException(UniqueConstraintViolationException::class);
        FinancialPeriod::create($f->periodOne->only(['period_key', 'starts_on', 'ends_on', 'organization_id', 'currency', 'status']));
    }

    public function test_distinct_statement_numbers_and_balances_per_currency(): void
    {
        $f = $this->fixture();
        $f->periods->close($f->periodOne, $f->admin);
        $usd = PublisherStatement::withoutGlobalScopes()->sole();
        $this->assertStringContainsString('-USD-', $usd->statement_number);
        $euroPeriod = $f->periods->periodFor($f->firstDate, 'EUR');
        PublisherContract::withoutGlobalScopes()->where('publisher_id', $f->publisher->id)->update(['status' => 'EXPIRED']);
        $eur = app(PublisherStatementService::class)->generate($euroPeriod, $f->publisher, $f->admin, 100);
        $this->assertStringContainsString('-EUR-', $eur->statement_number);
        $this->assertSame(0, (int) $eur->opening_balance_minor);
        $this->assertSame($usd->statement_number, $usd->fresh()->statement_number);
        $this->assertDatabaseCount('publisher_statements', 2);
    }

    public function test_stale_period_instance_cannot_regenerate_a_settled_statement(): void
    {
        $f = $this->fixture();
        $f->periods->close($f->periodOne, $f->admin);
        $issued = PublisherStatement::withoutGlobalScopes()->sole();
        $issued->update(['statement_number' => 'PREVIOUS-ISSUE', 'status' => 'PAID', 'paid_minor' => 7000,
            'carry_forward_minor' => 0, 'balance_due_minor' => 0]);
        $before = $issued->fresh()->getAttributes();
        $retry = app(PublisherStatementService::class)->generate($f->periodOne, $f->publisher, $f->admin);
        $this->assertSame($before, $retry->getAttributes());
    }

    public function test_unmatched_statement_totals_roll_back_the_entire_close(): void
    {
        $f = $this->fixture();
        $id = DailyReport::withoutGlobalScopes()->sole()->report_dimension_id;
        DB::table('report_dimensions')->where('id', $id)->update(['publisher_id' => null]);
        $this->assertRejected(fn () => $f->periods->close($f->periodOne, $f->admin), 'period', 'Publisher statement earnings');
        $this->assertSame(FinancialPeriodStatus::Open, $f->periodOne->fresh()->status);
        $this->assertDatabaseCount('publisher_statements', 0);
        $this->assertDatabaseCount('monthly_reports', 0);
    }

    public function test_unallocated_deductions_are_rejected_and_a_website_supplies_its_owner(): void
    {
        $f = $this->fixture();
        $this->assertRejected(fn () => $this->adjustment($f, []), 'publisher_id');
        $this->assertDatabaseCount('revenue_adjustments', 0);
        $item = $this->adjustment($f, ['site_id' => $f->site->id]);
        $this->assertSame($f->publisher->id, $item->publisher_id);
        $this->assertRejected(fn () => $f->periods->close($f->periodOne, $f->admin, 'Documented source exception'), 'readiness', 'PENDING_ADJUSTMENTS');
        app(RevenueAdjustmentService::class)->approve($item, $f->approver);
        $closed = $f->periods->close($f->periodOne, $f->admin);
        $statement = PublisherStatement::withoutGlobalScopes()->sole();
        $this->assertSame(6300, (int) $statement->publisher_earnings_minor);
        $this->assertSame(6300, $closed->totals['publisher_earnings_minor']);
        $this->assertSame(6300, $closed->totals['publisher_credits_minor']);
        $this->assertSame(6300, (int) collect($statement->line_items)->sum('publisher_earnings_minor'));
    }

    public function test_deductions_cannot_exceed_website_or_combined_publisher_budget(): void
    {
        $f = $this->fixture();
        $service = app(RevenueAdjustmentService::class);
        $large = $this->adjustment($f, ['publisher_id' => $f->publisher->id, 'amount_minor' => 15000]);
        $this->assertRejected(fn () => $service->approve($large, $f->approver), 'amount_minor');
        $this->assertSame('PENDING', $large->fresh()->status->value);
        $service->reject($large, $f->approver, 'Amount too large');
        $site = $this->adjustment($f, ['site_id' => $f->site->id, 'amount_minor' => 7500]);
        $service->approve($site, $f->approver);
        $other = $this->adjustment($f, ['publisher_id' => $f->publisher->id, 'amount_minor' => 2501]);
        $this->assertRejected(fn () => $service->approve($other, $f->approver), 'amount_minor');
        $service->reject($other, $f->approver, 'One cent too much');
        $exact = $this->adjustment($f, ['publisher_id' => $f->publisher->id, 'amount_minor' => 2500]);
        $service->approve($exact, $f->approver);
        $closed = $f->periods->close($f->periodOne, $f->admin);
        $this->assertSame(0, $closed->totals['publisher_earnings_minor']);
        $this->assertSame(0, (int) PublisherStatement::withoutGlobalScopes()->sole()->balance_due_minor);
    }

    public function test_approval_checks_individual_site_and_each_revenue_share(): void
    {
        $f = $this->fixture();
        $service = app(RevenueAdjustmentService::class);
        $user = $this->makeUser($f->publisher->organization, RoleName::PublisherAdmin);
        $emptySite = $this->makeSiteFor($f->publisher, $user);
        $item = $this->adjustment($f, ['site_id' => $emptySite->id]);
        $this->assertRejected(fn () => $service->approve($item, $f->approver), 'amount_minor');
        DailyReport::withoutGlobalScopes()->where('financial_period_id', $f->periodOne->id)
            ->update(['horus_earnings_minor' => 100, 'publisher_earnings_minor' => 9900]);
        $item = $this->adjustment($f, ['site_id' => $f->site->id]);
        $this->assertRejected(fn () => $service->approve($item, $f->approver), 'amount_minor');
    }

    public function test_close_rechecks_approved_deductions_after_correction_and_rejects_legacy_missing_scope(): void
    {
        $f = $this->fixture();
        $item = $this->adjustment($f, ['site_id' => $f->site->id, 'amount_minor' => 5000]);
        $service = app(RevenueAdjustmentService::class);
        $approved = $service->approve($item, $f->approver);
        $approved->update(['publisher_id' => null]);
        $this->assertRejected(fn () => $f->periods->close($f->periodOne, $f->admin), 'readiness', 'INVALID_ADJUSTMENTS');
        $approved->update(['publisher_id' => $f->publisher->id]);
        $this->assertTrue($f->periods->readiness($f->periodOne)['ready']);
        DailyReport::withoutGlobalScopes()->where('financial_period_id', $f->periodOne->id)
            ->update(['net_revenue_minor' => 4000, 'publisher_earnings_minor' => 2800, 'horus_earnings_minor' => 1200]);
        $this->assertRejected(fn () => $f->periods->close($f->periodOne, $f->admin, 'Documented source exception'), 'readiness', 'INVALID_ADJUSTMENTS');
        $this->assertSame(FinancialPeriodStatus::Open, $f->periodOne->fresh()->status);
        $this->assertDatabaseCount('publisher_statements', 0);
        $this->assertDatabaseCount('monthly_reports', 0);
    }

    private function reportingContext(): array
    {
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, ReportingSeeder::class]);
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $admin = $this->makeUser($horus, RoleName::SuperAdmin);
        $publisherOrg = $this->makeOrganization(OrganizationType::Publisher, 'Publisher');
        $publisherUser = $this->makeUser($publisherOrg, RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser, ['display_name' => 'Publisher']);
        $site = $this->makeSiteFor($publisher, $publisherUser, ['display_name' => 'Publisher Site']);

        return [$admin, $publisher, $publisherUser, $site];
    }

    private function connection(ReportSourceCode $code, string $organizationId, string $name): ReportSourceConnection
    {
        $source = ReportSource::query()->where('code', $code->value)->firstOrFail();

        return ReportSourceConnection::withoutGlobalScopes()->create([
            'organization_id' => $organizationId, 'report_source_id' => $source->id,
            'name' => $name, 'connection_type' => 'TEST', 'connection_id' => strtolower($code->value).'-test',
            'currency' => 'USD', 'timezone' => 'UTC', 'status' => 'ACTIVE', 'is_enabled' => true,
        ]);
    }
}
