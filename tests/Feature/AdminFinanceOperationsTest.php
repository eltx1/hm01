<?php

namespace Tests\Feature;

use App\Enums\FinancialPeriodStatus;
use App\Enums\OrganizationType;
use App\Enums\PublisherInvoiceStatus;
use App\Enums\PublisherPaymentProfileStatus;
use App\Enums\PublisherPaymentStatus;
use App\Enums\PublisherStatementStatus;
use App\Enums\ReconciliationStatus;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportSourceCode;
use App\Enums\RevenueRuleScope;
use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\DailyReport;
use App\Models\FinancialPeriod;
use App\Models\PublisherContract;
use App\Models\PublisherPayment;
use App\Models\PublisherPaymentSettlement;
use App\Models\PublisherStatement;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Services\Reporting\AdminFinanceService;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\PublisherPaymentProfileService;
use App\Services\Reporting\PublisherPaymentService;
use App\Services\Reporting\PublisherStatementService;
use App\Services\Reporting\ReconciliationService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\RevenueAdjustmentService;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Reporting\UnifiedReportService;
use Database\Seeders\InventoryDeliverySeeder;
use Database\Seeders\ReportingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\InteractsWithIdentity;
use Tests\Concerns\InteractsWithPublisherSites;
use Tests\TestCase;

class AdminFinanceOperationsTest extends TestCase
{
    use InteractsWithIdentity, InteractsWithPublisherSites, RefreshDatabase;


    public function test_reconciliation_view_distinguishes_missing_source_from_zero_without_writes(): void
    {
        [$creator, , , $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'GBP', 'missing-source-evidence');
        $job = app(ReportImportService::class)->importRows($connection, [[
            'date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 12345, 'currency' => 'GBP',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'missing-source-import');
        $before = $job->reconciliations()->get()->toJson();
        $financeBefore = DailyReport::withoutGlobalScopes()->get()->toJson();
        $this->actingAs($creator)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.finance.reconciliation.index'))->assertOk()
            ->assertSee('Unavailable')->assertSee('123.45')->assertSee('No comparable source evidence.')
            ->assertSee('Recorded workflow status');
        $this->assertSame($before, $job->reconciliations()->get()->toJson());
        $this->assertSame($financeBefore, DailyReport::withoutGlobalScopes()->get()->toJson());
    }

    public function test_reconciliation_evidence_keeps_real_zero_and_rejects_incomplete_comparisons(): void
    {
        $projection = new \App\Services\Reporting\ReconciliationEvidence;
        $run = new \App\Models\ReconciliationRun([
            'source_totals' => ['gross_revenue_minor' => 0], 'stored_totals' => ['gross_revenue_minor' => 0],
            'differences' => ['gross_revenue_minor' => ['source' => 0, 'stored' => 0, 'difference' => 0]],
        ]);
        $result = $projection->forRun($run);
        $this->assertSame(0, $result['source_gross']);
        $this->assertSame(0, $result['stored_gross']);
        $this->assertSame(0, $result['gross_difference']);
        $this->assertSame(1, $result['compared_count']);
        $run->source_totals = ['impressions' => 100];
        $result = $projection->forRun($run);
        $this->assertNull($result['source_gross']);
        $this->assertNull($result['gross_difference']);
        $this->assertSame(0, $result['compared_count']);
    }

    public function test_only_comparable_financial_totals_can_match_and_legacy_labels_require_review(): void
    {
        [$creator, , , $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'USD', 'legacy-evidence');
        $job = app(ReportImportService::class)->importRows($connection, [[
            'date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 0, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'missing-gross');
        $run = $job->reconciliations()->sole();
        $periods = app(FinancialPeriodService::class);
        $period = $job->period;
        $service = app(ReconciliationService::class);
        $this->assertSame(ReconciliationStatus::Warning, $run->status);
        $this->assertSame('MISSING_SOURCE_TOTALS', $job->warnings[0]['code']);
        $this->assertFalse($periods->readiness($period)['ready']);
        $this->assertNull((new \App\Services\Reporting\ReconciliationEvidence)->forRun($run)['maximum_basis_points']);

        $run->update(['status' => ReconciliationStatus::Matched, 'warnings' => null]);
        $this->assertSame(1, $periods->readiness($period)['counts']['reconciliationIssues']);
        $this->assertSame(1, app(AdminFinanceService::class)->overview()['counts']['reconciliation_discrepancies']);
        $actions = app(\App\Services\ControlPlane\Actions\FinanceActions::class)->actions($creator);
        $this->assertSame(1, collect($actions)->firstWhere('key', 'reconciliation-mismatch')['count']);
        $this->actingAs($creator)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.finance.reconciliation.index', ['status' => 'WARNING']))
            ->assertOk()->assertSee($job->id)->assertSee('Historical label lacks a verified gross comparison.');
        $this->get(route('admin.finance.reconciliation.index', ['status' => 'MATCHED']))
            ->assertOk()->assertDontSee($job->id);
        $this->assertSame(ReconciliationStatus::Matched, $run->fresh()->status);
        $resolved = $service->recordRemediation($run, 'Provider statement #123 confirmed USD 0.00 for this day.', $creator);
        $this->assertSame(ReconciliationStatus::Resolved, $resolved->status);
        $this->assertNull($resolved->source_totals);
        $this->assertTrue($periods->readiness($period)['ready']);

        $stored = ['gross_revenue_minor' => 0, 'impressions' => 100];
        $verified = $service->forImport($job, $stored, ['gross_revenue_minor' => '0']);
        $this->assertSame(ReconciliationStatus::Matched, $verified->status);
        $this->assertSame(0, $verified->differences['gross_revenue_minor']['difference']);
        $this->assertTrue($periods->readiness($period)['ready']);
        foreach ([['impressions' => 100], ['unrelated' => 0], ['gross_revenue_minor' => ''], ['gross_revenue_minor' => null],
            ['gross_revenue_minor' => false], ['gross_revenue_minor' => 'N/A'], ['gross_revenue_minor' => 0.4]] as $invalid) {
            $record = $service->forImport($job, $stored, $invalid);
            $this->assertSame(ReconciliationStatus::Warning, $record->status);
            $this->assertNull($record->differences['gross_revenue_minor'] ?? null);
        }
        $missingStored = $service->forImport($job, [], ['gross_revenue_minor' => 0]);
        $this->assertSame(ReconciliationStatus::Warning, $missingStored->status);
        $this->assertNull($missingStored->differences);
    }

    public function test_same_import_never_counts_two_rows_for_one_ledger_key(): void
    {
        [$creator, , , $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'USD', 'duplicate-evidence');
        $row = ['date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 100, 'currency' => 'USD'];
        $imports = app(ReportImportService::class);
        $job = $imports->importRows($connection, [$row, $row], ReportGranularity::Daily, ReportFinality::Finalized,
            $date, $date, $creator, 'duplicate-input', sourceTotals: ['gross_revenue_minor' => 200]);
        $this->assertSame('COMPLETED', $job->status->value);
        $this->assertSame(1, $job->duplicate_count);
        $this->assertContains('DUPLICATE_INPUT_ROWS', array_column($job->warnings, 'code'));
        $this->assertSame(100, $job->normalized_totals['gross_revenue_minor']);
        $run = $job->reconciliations()->sole();
        $this->assertSame(ReconciliationStatus::Warning, $run->status);
        $this->assertSame(-100, $run->differences['gross_revenue_minor']['difference']);
        $conflict = $imports->importRows($connection, [
            ['gross_revenue_minor' => 125] + $row, ['gross_revenue_minor' => 150] + $row,
        ], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'conflict',
            sourceTotals: ['gross_revenue_minor' => 275]);
        $this->assertSame('FAILED', $conflict->status->value);
        $this->assertStringContainsString('record 2 conflicts', $conflict->error_message);
        $this->assertSame(0, $conflict->reconciliations()->count());
        $this->assertSame(100, (int) DailyReport::withoutGlobalScopes()->sole()->gross_revenue_minor);
        $hourly = $imports->importRows($connection, [['hour' => 1] + $row, ['hour' => 2] + $row],
            ReportGranularity::Hourly, ReportFinality::Estimated, $date, $date, $creator, 'separate-hours',
            sourceTotals: ['gross_revenue_minor' => 200]);
        $this->assertSame(ReconciliationStatus::Matched, $hourly->reconciliations()->sole()->status);
        $this->assertSame(200, $hourly->normalized_totals['gross_revenue_minor']);
    }

    public function test_unverified_estimate_does_not_block_a_validated_final_replacement(): void
    {
        [$creator, , , $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'USD', 'replaced-estimate');
        $row = ['date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 100, 'currency' => 'USD'];
        $imports = app(ReportImportService::class);
        $estimate = $imports->importRows($connection, [$row], ReportGranularity::Daily, ReportFinality::Estimated,
            $date, $date, $creator, 'estimate-no-totals');
        $periods = app(FinancialPeriodService::class);
        $this->assertFalse($periods->readiness($estimate->period)['ready']);
        $final = $imports->importRows($connection, [$row], ReportGranularity::Daily, ReportFinality::Finalized,
            $date, $date, $creator, 'verified-replacement', sourceTotals: ['gross_revenue_minor' => 100]);
        $this->assertSame(ReconciliationStatus::Matched, $final->reconciliations()->sole()->status);
        $this->assertSame(ReconciliationStatus::Warning, $estimate->reconciliations()->sole()->status);
        $this->assertTrue($periods->readiness($estimate->period)['ready']);
    }

    public function test_control_center_renders_real_currency_isolated_totals_and_masked_profiles(): void
    {
        [$creator, $approver, , $publisher, $publisherUser, $site, $otherPublisher, $otherUser] = $this->context();
        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD', '=PRIVATE-USD-1234');
        $this->verifiedProfile($otherPublisher, $otherUser, $approver, 'EUR', 'PRIVATE-EUR-5678');
        $usd = $this->statement($publisher, 'OPS-USD', 'USD', 12345, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $eur = $this->statement($otherPublisher, 'OPS-EUR', 'EUR', 6789, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $historicalCarry = $this->statement($publisher, 'OPS-USD-CARRY', 'USD', 5000, 10000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);

        $overview = app(AdminFinanceService::class)->overview();
        $this->assertSame(17345, $overview['currency_totals']['USD']['outstanding_liability_minor']);
        $this->assertSame(6789, $overview['currency_totals']['EUR']['outstanding_liability_minor']);
        $this->assertSame(12345, $overview['currency_totals']['USD']['ready_for_payout_minor']);
        $this->assertSame(6789, $overview['currency_totals']['EUR']['ready_for_payout_minor']);
        $this->assertSame(5000, $overview['currency_totals']['USD']['below_threshold_minor']);
        $reporting = app(UnifiedReportService::class)->adminSummary(currency: 'USD');
        $this->assertSame('USD', $reporting['currency']);
        $this->assertSame(17345, $reporting['outstanding_publisher_payments_minor']);
        $publisherReporting = app(UnifiedReportService::class)->publisherSummary($publisher, currency: 'USD');
        $this->assertSame(17345, $publisherReporting['payment_balance_minor']);

        $admin = $this->actingAs($creator)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $admin->get(route('admin.finance.overview'))->assertOk()->assertSee('USD')->assertSee('123.45')->assertSee('EUR')->assertSee('67.89');
        $this->get(route('admin.finance.periods.index'))->assertOk();
        $this->get(route('admin.finance.statements.index'))->assertOk()->assertSee($usd->statement_number)->assertSee($eur->statement_number);
        $this->get(route('admin.finance.payouts.index'))->assertOk();
        $profiles = $this->get(route('admin.finance.payment-profiles.index'));
        $profiles->assertOk()->assertSee('••••1234')->assertSee('••••5678')
            ->assertDontSee('=PRIVATE-USD-1234')->assertDontSee('PRIVATE-EUR-5678');
        $this->get(route('admin.finance.revenue-rules.index'))->assertOk();
        $this->get(route('admin.finance.adjustments.index'))->assertOk();
        $this->get(route('admin.finance.reconciliation.index'))->assertOk();

        $this->actingAs($publisherUser)->get(route('admin.finance.overview'))->assertForbidden();
        $this->assertSame($site->publisher_id, $publisher->id);
        $this->assertSame(5000, $historicalCarry->balance_due_minor);
    }

    public function test_statement_eligibility_enforces_threshold_invoice_profile_and_currency(): void
    {
        [, $approver, , $publisher, $publisherUser] = $this->context();
        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD');
        $below = $this->statement($publisher, 'OPS-BELOW', 'USD', 900, 1000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $received = $this->statement($publisher, 'OPS-INVOICE', 'USD', 5000, 1000, PublisherStatementStatus::PendingInvoice, PublisherInvoiceStatus::Received);
        $euro = $this->statement($publisher, 'OPS-CURRENCY', 'EUR', 5000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $finance = app(AdminFinanceService::class);

        $this->assertFalse($finance->isEligible($below));
        $this->assertFalse($finance->isEligible($received));
        $this->assertFalse($finance->isEligible($euro));
        app(PublisherStatementService::class)->reviewInvoice($received, PublisherInvoiceStatus::Accepted, $approver);
        $this->assertTrue($finance->isEligible($received->fresh(['publisher.paymentProfile', 'payments'])));
    }

    public function test_payout_maker_checker_idempotency_partial_settlement_and_replay_safety(): void
    {
        [$creator, $approver, , $publisher, $publisherUser] = $this->context();
        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD');
        $statement = $this->statement($publisher, 'OPS-PAYOUT', 'USD', 20000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $payments = app(PublisherPaymentService::class);

        $payment = $payments->create($statement, 10000, ['idempotency_key' => 'payout-idempotency-1'], $creator);
        $replayedCreate = $payments->create($statement, 10000, ['idempotency_key' => 'payout-idempotency-1'], $creator);
        $this->assertSame($payment->id, $replayedCreate->id);
        $this->assertSame(1, PublisherPayment::withoutGlobalScopes()->count());

        try {
            $payments->approve($payment, $creator);
            $this->fail('A payout creator must not approve the same payout.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        $payments->approve($payment, $approver);
        $payments->schedule($payment->fresh(), now()->addDay(), $creator);
        $payments->beginExternalProcessing($payment->fresh(), $creator);
        $payments->recordSettlement($payment->fresh(), 'BANK-SETTLE-001', 4000, now(), $creator);
        $this->assertSame(PublisherPaymentStatus::PartiallyPaid, $payment->fresh()->status);
        $this->assertSame(16000, $statement->fresh()->balance_due_minor);
        $this->assertSame(4000, $statement->fresh()->paid_minor);

        $payments->recordSettlement($payment->fresh(), 'BANK-SETTLE-001', 4000, now(), $creator);
        $this->assertSame(1, PublisherPaymentSettlement::withoutGlobalScopes()->count());
        try {
            $payments->recordSettlement($payment->fresh(), 'BANK-SETTLE-001', 3000, now(), $creator);
            $this->fail('An immutable settlement reference must reject changed details.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('settlement_reference', $exception->errors());
        }
        try {
            $payments->recordSettlement($payment->fresh(), 'BANK-SETTLE-001', 4000, now()->subDay(), $creator);
            $this->fail('An immutable settlement date must reject changed details.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('settlement_reference', $exception->errors());
        }

        $payments->recordSettlement($payment->fresh(), 'BANK-SETTLE-002', 6000, now(), $creator);
        $this->assertSame(PublisherPaymentStatus::Paid, $payment->fresh()->status);
        $this->assertSame(10000, $payment->fresh()->settled_amount_minor);
        $this->assertSame(10000, $statement->fresh()->balance_due_minor);
        $this->assertSame(2, PublisherPaymentSettlement::withoutGlobalScopes()->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.created', 'auditable_id' => $payment->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.approved', 'auditable_id' => $payment->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.partially_settled', 'auditable_id' => $payment->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.settled', 'auditable_id' => $payment->id]);

        $second = $payments->create($statement->fresh(), 10000, ['idempotency_key' => 'payout-idempotency-2'], $creator);
        $payments->approve($second, $approver);
        try {
            $payments->recordSettlement($second->fresh(), 'BANK-SETTLE-001', 10000, now(), $creator);
            $this->fail('One external settlement reference must not be applied to two payouts.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('settlement_reference', $exception->errors());
        }
        $this->assertSame(2, PublisherPaymentSettlement::withoutGlobalScopes()->count());
        $this->assertSame(10000, $statement->fresh()->balance_due_minor);
    }

    public function test_permissions_hold_failure_and_rollback_preserve_earned_balance(): void
    {
        [$creator, $approver, , $publisher, $publisherUser] = $this->context();
        $support = $this->makeUser($creator->organization, RoleName::SupportAgent);
        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD');
        $statement = $this->statement($publisher, 'OPS-HOLD', 'USD', 20000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $payments = app(PublisherPaymentService::class);
        $payment = $payments->create($statement, 10000, ['idempotency_key' => 'hold-payout-1'], $creator);

        $this->actingAs($support)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.finance.payouts.approve', $payment), ['confirm_approval' => 1])->assertForbidden();
        $payments->approve($payment, $approver);
        $this->actingAs($support)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.finance.payouts.settle', $payment), [
                'settlement_reference' => 'FORBIDDEN', 'amount_minor' => 1, 'settled_on' => now()->toDateString(),
            ])->assertForbidden();

        $payments->recordSettlement($payment->fresh(), 'HOLD-PARTIAL-1', 2000, now(), $creator);
        $payments->hold($payment->fresh(), 'Publisher destination is under review.', $creator);
        $this->assertSame(18000, $statement->fresh()->balance_due_minor);
        try {
            $payments->create($statement->fresh(), 11000, ['idempotency_key' => 'blocked-by-hold'], $creator);
            $this->fail('Held remainder must stay reserved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount_minor', $exception->errors());
        }
        $payments->releaseHold($payment->fresh(), $creator);
        $payments->fail($payment->fresh(), 'External processor rejected the destination.', $creator);
        $this->assertSame(18000, $statement->fresh()->balance_due_minor);
        $replacement = $payments->create($statement->fresh(), 18000, ['idempotency_key' => 'replacement-after-failure'], $creator);
        $this->assertSame(18000, $replacement->amount_minor);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.held', 'auditable_id' => $payment->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.payout.failed', 'auditable_id' => $payment->id]);
        $this->assertStringNotContainsString(
            'External processor rejected the destination.',
            AuditLog::query()->where('auditable_id', $payment->id)->get()->toJson(),
        );

        $beforeSettlements = PublisherPaymentSettlement::withoutGlobalScopes()->count();
        try {
            $payments->recordSettlement($replacement, 'ROLLBACK-OVERPAY', 18001, now(), $creator);
            $this->fail('Over-settlement must roll back.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertSame($beforeSettlements, PublisherPaymentSettlement::withoutGlobalScopes()->count());
        $this->assertSame(18000, $statement->fresh()->balance_due_minor);

        $pendingStatement = $this->statement($publisher, 'OPS-PENDING-HOLD', 'USD', 3000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $pending = $payments->create($pendingStatement, 3000, ['idempotency_key' => 'pending-hold-release'], $creator);
        $payments->hold($pending, 'Pending payout requires temporary review.', $creator);
        $payments->releaseHold($pending->fresh(), $creator);
        $this->assertSame(PublisherPaymentStatus::Pending, $pending->fresh()->status);
    }

    public function test_selected_payout_creation_is_atomic_and_double_payout_is_prevented(): void
    {
        [$creator, $approver, , $publisher, $publisherUser] = $this->context();
        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD');
        $eligible = $this->statement($publisher, 'OPS-BULK-OK', 'USD', 9000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $blocked = $this->statement($publisher, 'OPS-BULK-BLOCKED', 'USD', 8000, 1000, PublisherStatementStatus::PendingInvoice, PublisherInvoiceStatus::Received);

        $this->actingAs($creator)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->post(route('admin.finance.payouts.create-selected'), [
                'statement_ids' => [$eligible->id, $blocked->id],
                'batch_key' => 'atomic-batch-1',
            ])->assertSessionHasErrors('statement_ids');
        $this->assertSame(0, PublisherPayment::withoutGlobalScopes()->count());
        $this->assertSame(0, AuditLog::query()->where('event', 'finance.payout.created')->count());

        $payment = app(PublisherPaymentService::class)->create($eligible, 9000, ['idempotency_key' => 'full-reservation'], $creator);
        try {
            app(PublisherPaymentService::class)->create($eligible, 1, ['idempotency_key' => 'duplicate-reservation'], $creator);
            $this->fail('A second payout cannot reserve the same statement balance.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('amount_minor', $exception->errors());
        }
        $this->assertSame(1, PublisherPayment::withoutGlobalScopes()->where('publisher_statement_id', $eligible->id)->count());
        $this->assertSame('full-reservation', $payment->idempotency_key);
    }

    public function test_period_close_readiness_adjustment_separation_override_and_closed_mutation_block(): void
    {
        [$creator, $approver, $super, $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'USD', 'period-readiness');
        $imports = app(ReportImportService::class);
        $imports->importRows($connection, [[
            'date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'ready-period', sourceTotals: [
            'impressions' => 100, 'gross_revenue_minor' => 10000,
        ]);
        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->where('currency', 'USD')->firstOrFail();
        $periods = app(FinancialPeriodService::class);
        $this->assertTrue($periods->readiness($period)['ready']);

        $adjustment = app(RevenueAdjustmentService::class)->create([
            'financial_period_id' => $period->id, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'effective_on' => $date, 'type' => 'INVALID_TRAFFIC', 'amount_minor' => 1000,
            'currency' => 'USD', 'reason' => 'Confirmed invalid traffic correction',
        ], $creator);
        $this->assertContains('PENDING_ADJUSTMENTS', collect($periods->readiness($period)['blockers'])->pluck('code'));
        try {
            app(RevenueAdjustmentService::class)->approve($adjustment, $creator);
            $this->fail('Adjustment creator must not approve the adjustment.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval', $exception->errors());
        }
        app(RevenueAdjustmentService::class)->approve($adjustment, $approver, 'Evidence reviewed independently.');
        $this->assertTrue($periods->readiness($period)['ready']);
        $periods->close($period, $creator);
        $this->assertSame(FinancialPeriodStatus::Closed, $period->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.financial_period.closed', 'auditable_id' => $period->id]);

        $blockedImport = $imports->importRows($connection, [[
            'date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 1, 'gross_revenue_minor' => 1, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'after-close');
        $this->assertSame('BLOCKED_CLOSED_PERIOD', $blockedImport->status->value);

        $emptyDate = now()->subMonthsNoOverflow(2)->startOfMonth();
        $empty = FinancialPeriod::query()->create([
            'period_key' => $emptyDate->format('Y-m'), 'starts_on' => $emptyDate,
            'ends_on' => $emptyDate->endOfMonth(), 'currency' => 'EUR', 'status' => FinancialPeriodStatus::Open,
        ]);
        try {
            $periods->close($empty, $creator, 'Emergency finance override reason.');
            $this->fail('Normal Finance Admin must not override readiness blockers.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $periods->close($empty, $super, 'Emergency close approved after documented source review.');
        $this->assertSame(FinancialPeriodStatus::Closed, $empty->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.financial_period.close_overridden', 'auditable_id' => $empty->id]);
    }

    public function test_reconciliation_remediation_resolves_blocker_without_mutating_finance(): void
    {
        [$creator, , , $publisher, , $site] = $this->context();
        $date = now()->subMonthNoOverflow()->startOfMonth()->addDay()->toImmutable();
        $connection = $this->connection($creator->organization_id, 'GBP', 'reconciliation-warning');
        $job = app(ReportImportService::class)->importRows($connection, [[
            'date' => $date, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 10000, 'currency' => 'GBP',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $date, $date, $creator, 'warning-import', sourceTotals: [
            'impressions' => 120, 'gross_revenue_minor' => 12000,
        ]);
        $run = $job->reconciliations()->firstOrFail();
        $period = FinancialPeriod::query()->where('period_key', $date->format('Y-m'))->where('currency', 'GBP')->firstOrFail();
        $this->assertSame(ReconciliationStatus::Warning, $run->status);
        $this->assertContains('RECONCILIATION_ISSUES', collect(app(FinancialPeriodService::class)->readiness($period)['blockers'])->pluck('code'));
        $before = DailyReport::withoutGlobalScopes()->where('financial_period_id', $period->id)->pluck('source_row_hash', 'id')->all();

        app(ReconciliationService::class)->recordRemediation($run, 'Source variance accepted after provider statement review.', $creator);
        $this->assertSame(ReconciliationStatus::Resolved, $run->fresh()->status);
        $this->assertSame($before, DailyReport::withoutGlobalScopes()->where('financial_period_id', $period->id)->pluck('source_row_hash', 'id')->all());
        $this->assertTrue(app(FinancialPeriodService::class)->readiness($period)['ready']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'finance.reconciliation.remediation_recorded', 'auditable_id' => $run->id]);
    }

    public function test_revenue_rule_versions_are_locked_to_effective_history_and_export_is_formula_safe(): void
    {
        [$creator, $approver, , $publisher, $publisherUser] = $this->context();
        $service = app(RevenueRuleService::class);
        $rule = $service->createRule([
            'name' => 'Publisher operations share', 'scope_type' => RevenueRuleScope::Publisher,
            'scope_id' => $publisher->id, 'effective_from' => now()->toDateString(),
            'publisher_share_bp' => 7200, 'horus_share_bp' => 2800, 'mcm_partner_share_bp' => 0,
            'reason' => 'Approved commercial baseline',
        ], $creator);
        $firstId = $rule->current_version_id;
        $version = $service->changeRule($rule, [
            'effective_from' => now()->addDay()->toDateString(), 'publisher_share_bp' => 7100,
            'horus_share_bp' => 2900, 'mcm_partner_share_bp' => 0,
            'reason' => 'Future commercial change approved',
        ], $creator);
        $this->assertSame(2, $version->version);
        $this->assertSame(2, $rule->versions()->count());
        $this->assertDatabaseHas('revenue_rule_versions', ['id' => $firstId, 'publisher_share_bp' => 7200]);

        $this->verifiedProfile($publisher, $publisherUser, $approver, 'USD');
        $publisher->update(['display_name' => '=CMD|formula']);
        $statement = $this->statement($publisher->fresh(), 'OPS-CSV', 'USD', 5000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        app(PublisherPaymentService::class)->create($statement, 5000, ['idempotency_key' => 'csv-export'], $creator);
        $response = $this->actingAs($creator)->withSession(['two_factor_passed_at' => now()->timestamp])
            ->get(route('admin.finance.payouts.csv'));
        $response->assertOk();
        ob_start();
        $response->sendContent();
        $csv = (string) ob_get_clean();
        $this->assertStringContainsString("'=CMD|formula", $csv);
        $this->assertStringNotContainsString("\n=CMD|formula", $csv);
    }

    public function test_backlogged_earnings_remain_visible_and_ready_close_is_dry_run_safe_and_idempotent(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-12 12:00:00'));
        [$admin, , , $publisher, $user, $site] = $this->context();
        $connection = $this->connection($admin->organization_id, 'USD', 'finance-catch-up');
        $day = \Carbon\CarbonImmutable::parse('2026-09-15');
        app(ReportImportService::class)->importRows($connection, [[
            'date' => $day, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
            'impressions' => 100, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
        ]], ReportGranularity::Daily, ReportFinality::Finalized, $day, $day, $admin, 'catch-up');
        $fact = DailyReport::withoutGlobalScopes()->firstOrFail();
        $expected = (int) $fact->publisher_earnings_minor;
        $this->assertGreaterThan(0, $expected);
        $this->assertLessThan(10000, $expected);
        $service = app(\App\Services\Reporting\PublisherFinanceService::class);
        $pending = $service->overview($publisher)['unclosed_earnings']->first();
        $this->assertSame('2026-09', $pending['period_key']);
        $this->assertSame($expected, $pending['finalized_earnings_minor']);
        $this->assertSame(0, $pending['estimated_earnings_minor']);
        $this->actingAs($user)->get(route('publisher.finance.overview'))->assertOk()->assertSee('2026-09')->assertSee('Earnings awaiting monthly close');
        $this->artisan('reporting:close-ready-periods --dry-run')->assertSuccessful();
        $this->assertSame(0, PublisherStatement::withoutGlobalScopes()->count());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-01 12:00:00'));
        $this->artisan('reporting:close-ready-periods --force')->assertSuccessful();
        $this->assertSame(0, PublisherStatement::withoutGlobalScopes()->count());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-12 12:00:00'));
        $this->artisan('reporting:close-ready-periods --force')->assertSuccessful();
        $statement = PublisherStatement::withoutGlobalScopes()->sole();
        $this->assertSame($expected, (int) $statement->publisher_earnings_minor);
        $this->assertSame($expected, (int) $statement->balance_due_minor);
        $hash = $statement->snapshot_hash;
        $this->artisan('reporting:close-ready-periods --force')->assertSuccessful();
        $this->assertSame(1, PublisherStatement::withoutGlobalScopes()->count());
        $this->assertSame($hash, $statement->fresh()->snapshot_hash);
        $this->assertCount(0, $service->overview($publisher)['unclosed_earnings']);
        $this->assertSame(0, PublisherPayment::withoutGlobalScopes()->count());
    }

    public function test_catch_up_preserves_blockers_and_diagnostics_do_not_expose_private_data(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-12 12:00:00'));
        [$admin, , , $publisher, , $site, $other] = $this->context();
        $connection = $this->connection($admin->organization_id, 'USD', 'finance-blocked');
        foreach (['2026-08-15' => ReportFinality::Estimated, '2026-09-15' => ReportFinality::Finalized] as $date => $finality) {
            $day = \Carbon\CarbonImmutable::parse($date);
            app(ReportImportService::class)->importRows($connection, [[
                'date' => $day, 'publisher_id' => $publisher->id, 'site_id' => $site->id,
                'impressions' => 100, 'gross_revenue_minor' => 10000, 'currency' => 'USD',
            ]], ReportGranularity::Daily, $finality, $day, $day, $admin, 'blocked-'.$date);
        }
        $this->artisan('reporting:close-ready-periods --force')->assertSuccessful();
        $this->assertSame(0, PublisherStatement::withoutGlobalScopes()->count());
        $this->assertCount(0, app(\App\Services\Reporting\UnclosedPublisherEarnings::class)->periods($other));
        $hydratedFacts = 0;
        DailyReport::retrieved(function () use (&$hydratedFacts): void { $hydratedFacts++; });
        $diagnostics = app(\App\Services\Reporting\FinancePipelineDiagnostics::class)->snapshot();
        $this->assertSame(0, $hydratedFacts, 'The production audit must aggregate facts without hydrating daily report history.');
        $this->assertCount(2, $diagnostics);
        $json = json_encode($diagnostics);
        foreach ([$publisher->id, $publisher->display_name, $site->id, $connection->id, 'gross_revenue_minor', 'publisher_earnings_minor'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
        $this->assertStringContainsString('NON_FINAL_REPORTING', $json);
        $this->assertStringContainsString('FINALIZED|ELIGIBLE', $json);
    }

    public function test_all_unsettled_months_remain_visible_once_including_small_balances(): void
    {
        [$admin, $reviewer, , $publisher, $user] = $this->context();
        $this->verifiedProfile($publisher, $user, $reviewer, 'USD');
        $this->statement($publisher, 'NEWEST-FINANCE', 'USD', 9000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $this->statement($publisher, 'OLDER-UNPAID-FINANCE', 'USD', 5000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $this->statement($publisher, 'OLDER-CARRIED-FINANCE', 'USD', 300, 1000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $totals = app(AdminFinanceService::class)->overview()['currency_totals']['USD'];
        $this->assertSame(14300, $totals['outstanding_liability_minor']);
        $this->assertSame(14000, $totals['ready_for_payout_minor']);
        $this->assertSame(300, $totals['below_threshold_minor']);
        $overview = app(\App\Services\Reporting\PublisherFinanceService::class)->overview($publisher)['currencies']->firstWhere('currency', 'USD');
        $this->assertSame(14300, $overview['outstanding_balance_minor']);
        $this->assertSame(14000, $overview['current_payable_minor']);
        $this->assertSame(14300, app(UnifiedReportService::class)->publisherSummary($publisher, currency: 'USD')['payment_balance_minor']);
    }

    public function test_partial_payment_preserves_affiliate_income_and_never_rolls_payable_debt_into_next_month(): void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-12 12:00:00'));
        [$creator, $approver, , $publisher, $user] = $this->context();
        $this->verifiedProfile($publisher, $user, $approver, 'USD');
        $statement = $this->statement($publisher, 'PARTIAL-AFFILIATE', 'USD', 15000, 10000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $statement->update(['publisher_earnings_minor' => 12000, 'affiliate_earnings_minor' => 3000]);
        $payments = app(PublisherPaymentService::class);
        $payment = $payments->create($statement->fresh(), 11000, ['idempotency_key' => 'partial-affiliate-1'], $creator);
        $payments->approve($payment, $approver);
        $payments->recordSettlement($payment->fresh(), 'PARTIAL-AFFILIATE-1', 11000, now(), $creator);
        $statement->refresh();
        $this->assertSame(4000, (int) $statement->balance_due_minor);
        $this->assertSame(0, (int) $statement->carry_forward_minor);
        $this->assertTrue($statement->hasPayableBalance());
        $this->assertTrue(app(AdminFinanceService::class)->isEligible($statement));
        $next = app(FinancialPeriodService::class)->periodFor('2026-10-01', 'USD');
        $nextStatement = app(PublisherStatementService::class)->generate($next, $publisher, $creator);
        $this->assertSame(0, (int) $nextStatement->opening_balance_minor);
        $this->assertSame(4000, app(AdminFinanceService::class)->overview()['currency_totals']['USD']['outstanding_liability_minor']);
        $remainder = $payments->create($statement, 4000, ['idempotency_key' => 'partial-affiliate-2'], $creator);
        $payments->approve($remainder, $approver);
        $payments->recordSettlement($remainder->fresh(), 'PARTIAL-AFFILIATE-2', 4000, now(), $creator);
        $this->assertSame(0, (int) $statement->fresh()->balance_due_minor);
        $this->assertSame(15000, (int) $statement->fresh()->paid_minor);
        $this->assertSame(PublisherStatementStatus::Paid, $statement->fresh()->status);
    }

    public function test_separating_historical_balances_preserves_the_original_evidence_and_total_for_each_publisher(): void
    {
        [$admin, , , $publisher, $user, , $other] = $this->context();
        // Historical chain from oldest to newest: small, zero activity, payable.
        $recent = $this->statement($publisher, 'LATEST-MONTH', 'USD', 13500, 10000, PublisherStatementStatus::PendingInvoice, PublisherInvoiceStatus::Required, 3000);
        $recent->update(['publisher_earnings_minor' => 10000, 'affiliate_earnings_minor' => 500]);
        $zero = $this->statement($publisher, 'NO-ACTIVITY', 'USD', 3000, 10000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired, 3000);
        $old = $this->statement($publisher, 'SMALL-MONTH', 'USD', 3000, 10000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $old->update(['carry_forward_minor' => 3000]);
        $zero->update(['carry_forward_minor' => 3000]);
        $small = $this->statement($other, 'SMALL-ONLY', 'USD', 51, 10000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $small->update(['carry_forward_minor' => 51]);
        $foreign = $this->statement($publisher, 'UNCHANGED-EUR', 'EUR', 8000, 1000, PublisherStatementStatus::Payable, PublisherInvoiceStatus::NotRequired);
        $before = $foreign->fresh()->getAttributes();
        $migration = require database_path('migrations/2026_12_14_000100_separate_monthly_statement_balances.php');
        $migration->up();
        $migration->up();

        foreach ([[$old, 3000], [$zero, 0], [$recent, 10500], [$small, 51]] as [$record, $amount]) {
            $after = $record->fresh();
            $this->assertSame($amount, (int) $after->balance_due_minor);
            $this->assertSame(0, (int) $after->opening_balance_minor);
            $this->assertSame(0, (int) $after->carry_forward_minor);
            $this->assertSame(0, (int) $after->paid_minor);
            $this->assertTrue($after->isMonthlyBalance());
            $this->assertSame($record->snapshot_hash, $after->snapshot_hash);
            $this->assertSame($record->snapshot, $after->snapshot);
        }
        $this->assertSame(PublisherStatementStatus::Finalized, $zero->fresh()->status);
        $this->assertSame(PublisherStatementStatus::BelowThreshold, $old->fresh()->status);
        $this->assertSame(PublisherStatementStatus::PendingInvoice, $recent->fresh()->status);
        $this->assertSame($before, $foreign->fresh()->getAttributes());
        $this->assertSame(4, AuditLog::where('event', 'finance.statement.month_isolated')->count());
        $this->assertDatabaseCount('publisher_payments', 0);
        $this->assertDatabaseCount('publisher_payment_settlements', 0);
        $this->assertSame(13500, app(UnifiedReportService::class)->publisherSummary($publisher, currency: 'USD')['payment_balance_minor']);
        $this->assertSame(13551, app(AdminFinanceService::class)->overview()['currency_totals']['USD']['outstanding_liability_minor']);
        $month = $recent->period->period_key;
        $adminSession = $this->actingAs($admin)->withSession(['two_factor_passed_at' => now()->timestamp]);
        $adminSession->get(route('admin.finance.monthly-payouts', ['month' => $month]))
            ->assertOk()->assertSee('105.00')->assertDontSee('135.00')->assertSee('No settlement recorded')->assertDontSee('carried in');
        $csv = $this->get(route('admin.finance.monthly-payouts.csv', ['month' => $month]))->assertOk()->streamedContent();
        $this->assertStringContainsString('105.00', $csv);
        $this->assertStringNotContainsString('135.00', $csv);
        $this->assertStringNotContainsString('Carried in', $csv);
        $this->actingAs($user)->get(route('publisher.finance.statements.show', $recent))->assertOk()
            ->assertSee('USD 105.00')->assertDontSee('USD 135.00')->assertDontSee('Carry-forward')->assertDontSee('Opening balance');
    }

    public function test_month_separation_aborts_on_unmatched_openings_invoices_and_prior_payments(): void
    {
        [$admin, , , $publisher] = $this->context();
        $newer = $this->statement($publisher, 'NEWER', 'USD', 12500, 10000, PublisherStatementStatus::PendingInvoice, PublisherInvoiceStatus::Required, 2500);
        $older = $this->statement($publisher, 'OLDER', 'USD', 2500, 10000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $older->update(['carry_forward_minor' => 2500]);
        $migration = require database_path('migrations/2026_12_14_000100_separate_monthly_statement_balances.php');
        foreach (['unmatched', 'invoiced', 'paid', 'reserved'] as $scenario) {
            $newer->update([
                'opening_balance_minor' => $scenario === 'unmatched' ? 2501 : 2500,
                'publisher_invoice_number' => $scenario === 'invoiced' ? 'ALREADY-ISSUED' : null,
                'paid_minor' => $scenario === 'paid' ? 500 : 0,
            ]);
            if ($scenario === 'reserved') {
                PublisherPayment::withoutGlobalScopes()->create([
                    'publisher_statement_id' => $newer->id, 'publisher_id' => $publisher->id,
                    'organization_id' => $publisher->organization_id, 'payment_number' => 'PENDING-PAYOUT',
                    'amount_minor' => 500, 'currency' => 'USD', 'created_by' => $admin->id, 'status' => 'PENDING',
                ]);
            }
            $before = $newer->fresh()->getAttributes();
            try {
                $migration->up();
                $this->fail('Inconsistent balances or existing payment evidence must stop correction.');
            } catch (\RuntimeException $exception) {
                $this->assertMatchesRegularExpression('/preceding statement|manual reconciliation/', $exception->getMessage());
            }
            $this->assertSame($before, $newer->fresh()->getAttributes());
            $this->assertSame(2500, (int) $older->fresh()->carry_forward_minor);
            $this->assertFalse($newer->fresh()->hasPayableBalance());
            $this->assertSame(0, AuditLog::where('event', 'finance.statement.month_isolated')->count());
        }
    }

    public function test_newer_draft_does_not_hide_an_existing_small_balance(): void
    {
        [, , , $publisher] = $this->context();
        $draft = $this->statement($publisher, 'NEW-DRAFT', 'USD', 0, 1000, PublisherStatementStatus::Draft, PublisherInvoiceStatus::NotRequired);
        $draft->update(['finalized_at' => null]);
        $this->statement($publisher, 'OLDER-BELOW', 'USD', 300, 1000, PublisherStatementStatus::BelowThreshold, PublisherInvoiceStatus::NotRequired);
        $this->assertSame(300, app(AdminFinanceService::class)->overview()['currency_totals']['USD']['outstanding_liability_minor']);
        $overview = app(\App\Services\Reporting\PublisherFinanceService::class)->overview($publisher)['currencies']->firstWhere('currency', 'USD');
        $this->assertSame(300, $overview['outstanding_balance_minor']);
        $this->assertSame(300, $overview['statement_balance_due_minor']);
    }

    public function test_current_and_empty_periods_are_not_counted_as_failed_monthly_closes(): void
    {
        $this->context();
        $service = app(\App\Services\Reporting\FinancialPeriodService::class);
        $service->periodFor(now()->startOfMonth(), 'USD');
        $service->periodFor(now()->subMonthsNoOverflow(2)->startOfMonth(), 'AED');
        $overview = app(\App\Services\Reporting\AdminFinanceService::class)->overview();
        $rows = $overview['periods'];
        $this->assertSame('IN_PROGRESS', $rows->first(fn ($row) => $row['period']->period_key === now()->format('Y-m'))['workflow_status']);
        $this->assertSame('EMPTY', $rows->first(fn ($row) => $row['period']->currency === 'AED')['workflow_status']);
        $this->assertSame(0, $overview['counts']['periods_blocked']);
        $this->assertFalse($rows->first(fn ($row) => $row['period']->currency === 'AED')['readiness']['ready']);
    }

    private function context(): array
    {
        $this->seedIdentity();
        $this->seed([InventoryDeliverySeeder::class, ReportingSeeder::class]);
        $horus = $this->makeOrganization(OrganizationType::HorusMedia, 'Horus Media');
        $creator = $this->makeUser($horus, RoleName::FinanceAdmin, ['name' => 'Finance Creator']);
        $approver = $this->makeUser($horus, RoleName::FinanceAdmin, ['name' => 'Finance Approver']);
        $super = $this->makeUser($horus, RoleName::SuperAdmin, ['name' => 'Super Finance']);

        $publisherOrganization = $this->makeOrganization(OrganizationType::Publisher, 'Publisher One');
        $publisherUser = $this->makeUser($publisherOrganization, RoleName::PublisherAdmin);
        $publisher = $this->makePublisherFor($publisherUser, ['display_name' => 'Publisher One']);
        $site = $this->makeSiteFor($publisher, $publisherUser, ['display_name' => 'Publisher One Site']);
        $otherOrganization = $this->makeOrganization(OrganizationType::Publisher, 'Publisher Two');
        $otherUser = $this->makeUser($otherOrganization, RoleName::PublisherAdmin);
        $otherPublisher = $this->makePublisherFor($otherUser, ['display_name' => 'Publisher Two']);

        foreach ([$publisher, $otherPublisher] as $target) {
            PublisherContract::withoutGlobalScopes()->create([
                'organization_id' => $target->organization_id, 'publisher_id' => $target->id,
                'contract_reference' => 'OPS-'.$target->id, 'starts_at' => now()->subYear(),
                'auto_renews' => false, 'revenue_share_percent' => '70.00',
                'payment_threshold' => '10.00', 'currency' => 'USD', 'payment_terms' => 'NET_30',
                'status' => 'ACTIVE', 'created_by' => $creator->id,
            ]);
        }

        return [$creator, $approver, $super, $publisher, $publisherUser, $site, $otherPublisher, $otherUser];
    }

    private function verifiedProfile($publisher, $publisherUser, $reviewer, string $currency, string $account = 'ACCOUNT-1234')
    {
        $profile = app(PublisherPaymentProfileService::class)->save($publisher, [
            'beneficiary_name' => $publisher->display_name, 'payment_method' => 'BANK_TRANSFER',
            'currency' => $currency, 'country' => 'US', 'account_reference' => $account,
        ], $publisherUser);

        return app(PublisherPaymentProfileService::class)->review(
            $profile,
            PublisherPaymentProfileStatus::Verified,
            $reviewer,
        );
    }

    private function statement(
        $publisher,
        string $number,
        string $currency,
        int $balance,
        int $threshold,
        PublisherStatementStatus $status,
        PublisherInvoiceStatus $invoiceStatus,
        int $opening = 0,
    ): PublisherStatement {
        $existingStatements = PublisherStatement::withoutGlobalScopes()
            ->where('publisher_id', $publisher->id)
            ->where('currency', $currency)
            ->count();
        $month = now()->subMonthsNoOverflow($existingStatements + 1);
        $period = FinancialPeriod::query()->firstOrCreate([
            'organization_id' => null, 'period_key' => $month->format('Y-m'), 'currency' => $currency,
        ], [
            'starts_on' => $month->copy()->startOfMonth(), 'ends_on' => $month->copy()->endOfMonth(),
            'status' => FinancialPeriodStatus::Closed,
        ]);

        return PublisherStatement::withoutGlobalScopes()->create([
            'organization_id' => $publisher->organization_id,
            'publisher_id' => $publisher->id,
            'financial_period_id' => $period->id,
            'statement_number' => $number,
            'status' => $status,
            'currency' => $currency,
            'opening_balance_minor' => $opening,
            'publisher_earnings_minor' => $balance - $opening,
            'balance_due_minor' => $balance,
            'carry_forward_minor' => 0,
            'payment_threshold_minor' => $threshold,
            'line_items' => [],
            'snapshot' => ['test' => $number],
            'snapshot_hash' => hash('sha256', $number),
            'finalized_at' => now(),
            'publisher_invoice_status' => $invoiceStatus,
            'publisher_invoice_number' => in_array($invoiceStatus, [PublisherInvoiceStatus::Received, PublisherInvoiceStatus::Accepted], true) ? 'INV-'.$number : null,
            'publisher_invoice_path' => in_array($invoiceStatus, [PublisherInvoiceStatus::Received, PublisherInvoiceStatus::Accepted], true) ? 'publisher-invoices/'.$number.'.pdf' : null,
        ]);
    }

    private function connection(string $organizationId, string $currency, string $key): ReportSourceConnection
    {
        $source = ReportSource::query()->where('code', ReportSourceCode::HorusGam->value)->firstOrFail();

        return ReportSourceConnection::withoutGlobalScopes()->create([
            'organization_id' => $organizationId,
            'report_source_id' => $source->id,
            'name' => 'Horus GAM '.$currency,
            'connection_type' => 'TEST',
            'connection_id' => $key,
            'currency' => $currency,
            'timezone' => 'UTC',
            'status' => 'ACTIVE',
            'is_enabled' => true,
        ]);
    }
}
