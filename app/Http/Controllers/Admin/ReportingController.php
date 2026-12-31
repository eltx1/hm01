<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportConnectionStatus;
use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Enums\RevenueRuleScope;
use App\Enums\ReportSourceCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReportPeriodRequest;
use App\Models\FinancialPeriod;
use App\Models\PublisherPayment;
use App\Models\PublisherStatement;
use App\Models\ReportImportJob;
use App\Models\ReportSource;
use App\Models\ReportSourceConnection;
use App\Models\RevenueAdjustment;
use App\Models\RevenueRule;
use App\Services\Reporting\FinancialPeriodService;
use App\Services\Reporting\PublisherPaymentService;
use App\Services\Reporting\PublisherStatementService;
use App\Services\Reporting\ReportImportService;
use App\Services\Reporting\RevenueAdjustmentService;
use App\Services\Reporting\RevenueRuleService;
use App\Services\Reporting\UnifiedReportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReportingController extends Controller
{
    public function index(ReportPeriodRequest $request, UnifiedReportService $reports): View|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        $from = CarbonImmutable::parse($request->validated('from'));
        $to = CarbonImmutable::parse($request->validated('to'));

        $canonicalCurrency = strtoupper((string) config('reporting.canonical_currency', 'USD'));

        $summary = $reports->adminSummary($from, $to, $canonicalCurrency, includeEstimates: true, byWebsite: $request->byWebsite());
        $summary['coverage'] = app(\App\Services\Reporting\ReportCoverageService::class)->forPeriod($from->toDateString(), $to->toDateString(), $canonicalCurrency);
        if ($request->validated('export') === 'video_csv') {
            return app(\App\Services\Reporting\VideoReportCsv::class)->download($summary['video'], false);
        }
        if ($request->validated('export') === 'csv') {
            return app(\App\Services\Reporting\PerformanceReportCsv::class)->download($summary['daily_details'], $request->selectedMetrics($summary['performance']), $canonicalCurrency, false, includeFinality: true);
        }

        return view('admin.reporting.index', [
            'summary' => $summary,
            'reportMetrics' => $request->selectedMetrics($summary['performance']),
            'sources' => ReportSource::query()->withCount('connections')->orderByDesc('is_primary')->orderBy('name')->get(),
            'connections' => ReportSourceConnection::withoutGlobalScopes()->with('source')->latest()->limit(100)->get(),
            'imports' => ReportImportJob::withoutGlobalScopes()->with('connection.source')->latest()->limit(100)->get(),
            'granularities' => ReportGranularity::cases(),
            'finalities' => ReportFinality::cases(),
        ]);
    }

    public function storeConnection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'report_source_id' => ['required', 'ulid', 'exists:report_sources,id'],
            'organization_id' => ['nullable', 'ulid', 'exists:organizations,id'],
            'name' => ['required', 'string', 'max:255'],
            'connection_type' => ['required', 'string', 'max:80'],
            'connection_id' => ['nullable', 'string', 'max:64'],
            'account_identifier' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'timezone' => ['required', 'timezone'],
            'configuration_json' => ['nullable', 'json'],
        ]);

        $source = ReportSource::query()->findOrFail($data['report_source_id']);
        if (in_array($data['connection_type'], ['SITE_GAM_AD_UNIT', 'SITE_GAM_VIDEO_AD_UNIT'], true)
            || in_array($source->code, [ReportSourceCode::GamAdUnit, ReportSourceCode::GamVideoAdUnit], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['report_source_id' => 'Connect ad-unit reporting from the website Reports section so the Google unit and publisher are verified.']);
        }

        $gamSources = [
            ReportSourceCode::HorusGam,
            ReportSourceCode::McmPartnerGam,
            ReportSourceCode::PublisherGam,
        ];
        $currency = in_array($source->code, $gamSources, true)
            ? strtoupper((string) config('reporting.canonical_currency', 'USD'))
            : strtoupper($data['currency']);

        ReportSourceConnection::withoutGlobalScopes()->updateOrCreate(
            [
                'report_source_id' => $data['report_source_id'],
                'connection_type' => $data['connection_type'],
                'connection_id' => $data['connection_id'] ?? null,
            ],
            [
                'organization_id' => $data['organization_id'] ?? $request->user()->organization_id,
                'name' => $data['name'],
                'account_identifier' => $data['account_identifier'] ?? null,
                'currency' => $currency,
                'timezone' => $data['timezone'],
                'status' => ReportConnectionStatus::Active,
                'is_enabled' => true,
                'configuration' => isset($data['configuration_json']) ? json_decode($data['configuration_json'], true) : null,
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ],
        );

        return back()->with('status', 'Report source connection saved.');
    }

    public function connectionStatus(Request $request, ReportSourceConnection $reportSourceConnection): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(ReportConnectionStatus::class)],
            'is_enabled' => ['required', 'boolean'],
        ]);
        $reportSourceConnection->update($data + ['updated_by' => $request->user()->id]);

        return back()->with('status', 'Report source status updated.');
    }

    public function importCsv(Request $request, ReportSourceConnection $reportSourceConnection, ReportImportService $imports): RedirectResponse
    {
        $data = $request->validate([
            'report' => ['required', 'file', 'mimes:csv,txt'],
            'granularity' => ['required', Rule::enum(ReportGranularity::class)],
            'finality' => ['required', Rule::enum(ReportFinality::class)],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
        $job = $imports->importCsv(
            $reportSourceConnection,
            $data['report'],
            ReportGranularity::from($data['granularity']),
            ReportFinality::from($data['finality']),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
            $request->user(),
        );

        if ($job->status !== ReportImportStatus::Completed) {
            return back()->withErrors(['report' => $job->status === ReportImportStatus::BlockedClosedPeriod
                ? 'The financial period is closed. No rows imported.'
                : 'CSV import did not complete. Check the import log for conflicting or invalid records.']);
        }
        $warnings = collect($job->warnings)->keyBy('code');
        $repeated = (int) data_get($warnings->get('DUPLICATE_INPUT_ROWS'), 'count', 0);
        $excluded = (int) data_get($warnings->get('SITE_REPORTING_SOURCE_EXCLUDED_ROWS'), 'count', 0);
        $count = $job->row_count - $repeated;
        $message = "Import completed. {$count} distinct row(s) accepted.";
        if ($repeated || $excluded) {
            $message .= " {$repeated} repeated, {$excluded} excluded by source selection.";
        }

        return back()->with('status', $message.' No separate source total was supplied. Check Finance reconciliation.');
    }

    public function manualImport(Request $request, ReportSourceConnection $reportSourceConnection, ReportImportService $imports): RedirectResponse
    {
        $data = $request->validate([
            'rows_json' => ['required', 'json'],
            'granularity' => ['required', Rule::enum(ReportGranularity::class)],
            'finality' => ['required', Rule::enum(ReportFinality::class)],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
            'external_report_id' => ['nullable', 'string', 'max:255'],
            'manual_reason' => ['required', 'string', 'min:12', 'max:10000'],
        ]);
        $rows = json_decode($data['rows_json'], true, 512, JSON_THROW_ON_ERROR);
        $job = $imports->importRows(
            $reportSourceConnection,
            is_array($rows) ? $rows : [],
            ReportGranularity::from($data['granularity']),
            ReportFinality::from($data['finality']),
            CarbonImmutable::parse($data['from']),
            CarbonImmutable::parse($data['to']),
            $request->user(),
            $data['external_report_id'] ?? null,
            importType: 'MANUAL',
            manualReason: $data['manual_reason'],
        );

        return back()->with($job->status->value === 'COMPLETED' ? 'status' : 'error', "Manual import {$job->status->value}.");
    }

    public function retry(Request $request, ReportImportJob $reportImportJob, ReportImportService $imports): RedirectResponse
    {
        $job = $imports->retry($reportImportJob, $request->user());

        return back()->with($job->status->value === 'COMPLETED' ? 'status' : 'error', "Retry {$job->status->value}.");
    }

    public function storeRule(Request $request, RevenueRuleService $rules): RedirectResponse
    {
        $data = $this->ruleData($request);
        $rules->createRule($data, $request->user());

        return back()->with('status', 'Revenue-share rule created with version 1.');
    }

    public function versionRule(Request $request, RevenueRule $revenueRule, RevenueRuleService $rules): RedirectResponse
    {
        $data = $this->ruleData($request, false);
        $rules->changeRule($revenueRule, $data, $request->user());

        return back()->with('status', 'A new immutable revenue-share version was created.');
    }

    public function storeAdjustment(Request $request, RevenueAdjustmentService $adjustments): RedirectResponse
    {
        $data = $request->validate([
            'financial_period_id' => ['required', 'ulid', 'exists:financial_periods,id'],
            'publisher_id' => ['nullable', 'ulid', 'exists:publishers,id'],
            'site_id' => ['nullable', 'ulid', 'exists:sites,id'],
            'campaign_id' => ['nullable', 'ulid', 'exists:campaigns,id'],
            'report_source_connection_id' => ['nullable', 'ulid', 'exists:report_source_connections,id'],
            'effective_on' => ['required', 'date'],
            'type' => ['required', Rule::in(['DEMAND_PARTNER_DEDUCTION', 'INVALID_TRAFFIC', 'OTHER_APPROVED'])],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['required', 'string', 'size:3'],
            'reason' => ['required', 'string', 'max:10000'],
        ]);
        $adjustments->create($data, $request->user());

        return back()->with('status', 'Adjustment created and awaits separate approval.');
    }

    public function approveAdjustment(Request $request, RevenueAdjustment $revenueAdjustment, RevenueAdjustmentService $adjustments): RedirectResponse
    {
        $adjustments->approve($revenueAdjustment, $request->user());

        return back()->with('status', 'Adjustment approved and audited.');
    }

    public function rejectAdjustment(Request $request, RevenueAdjustment $revenueAdjustment, RevenueAdjustmentService $adjustments): RedirectResponse
    {
        $data = $request->validate(['decision_reason' => ['required', 'string', 'max:2000']]);
        $adjustments->reject($revenueAdjustment, $request->user(), $data['decision_reason']);

        return back()->with('status', 'Adjustment rejected.');
    }

    public function closePeriod(Request $request, FinancialPeriod $financialPeriod, FinancialPeriodService $periods): RedirectResponse
    {
        $request->validate(['confirm_close' => ['required', 'accepted']]);
        $periods->close($financialPeriod, $request->user());

        return back()->with('status', "Financial period {$financialPeriod->period_key} closed.");
    }

    public function statement(PublisherStatement $publisherStatement): View
    {
        return view('admin.reporting.statement', ['statement' => $publisherStatement->load(['publisher', 'period', 'payments.settlements'])]);
    }

    public function statementCsv(PublisherStatement $publisherStatement, PublisherStatementService $statements)
    {
        return $statements->csv($publisherStatement);
    }

    public function storePayment(Request $request, PublisherStatement $publisherStatement, PublisherPaymentService $payments): RedirectResponse
    {
        $data = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1'],
            'payment_method' => ['nullable', 'string', 'max:48'],
            'scheduled_on' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'idempotency_key' => ['required', 'string', 'max:64'],
        ]);
        $payments->create($publisherStatement, (int) $data['amount_minor'], $data, $request->user());

        return back()->with('status', 'Publisher payment created.');
    }

    public function approvePayment(Request $request, PublisherPayment $publisherPayment, PublisherPaymentService $payments): RedirectResponse
    {
        $payments->approve($publisherPayment, $request->user());

        return back()->with('status', 'Publisher payment approved.');
    }

    public function markPaymentPaid(Request $request, PublisherPayment $publisherPayment, PublisherPaymentService $payments): RedirectResponse
    {
        $data = $request->validate([
            'horus_payment_reference' => ['required', 'string', 'max:255'],
            'settled_amount_minor' => ['nullable', 'integer', 'min:1'],
        ]);
        $payments->markPaid(
            $publisherPayment,
            $data['horus_payment_reference'],
            $request->user(),
            isset($data['settled_amount_minor']) ? (int) $data['settled_amount_minor'] : null,
        );

        return back()->with('status', 'Payment settlement recorded.');
    }

    private function ruleData(Request $request, bool $includeScope = true): array
    {
        $rules = [
            'name' => [$includeScope ? 'required' : 'sometimes', 'string', 'max:255'],
            'scope_type' => [$includeScope ? 'required' : 'sometimes', Rule::enum(RevenueRuleScope::class)],
            'scope_id' => ['nullable', 'string', 'max:64'],
            'effective_from' => ['required', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
            'publisher_share_bp' => ['required', 'integer', 'between:0,10000'],
            'horus_share_bp' => ['required', 'integer', 'between:0,10000'],
            'mcm_partner_share_bp' => ['nullable', 'integer', 'between:0,10000'],
            'priority' => ['nullable', 'integer', 'between:0,100000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'reason' => ['nullable', 'string', 'max:10000'],
        ];

        return $request->validate($rules);
    }
}
