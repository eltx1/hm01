<?php

namespace App\Services\Reporting;

use App\Enums\PublisherInvoiceStatus;
use App\Enums\PublisherStatementStatus;
use App\Models\FinancialPeriod;
use App\Models\MonthlyReport;
use App\Models\Publisher;
use App\Models\PublisherContract;
use App\Models\PublisherStatement;
use App\Models\RevenueAdjustment;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use App\Services\Uploads\SecureUploadService;
use App\Support\Csv;
use App\Support\Money;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class PublisherStatementService
{
    public function __construct(private readonly AuditRecorder $audit, private readonly SecureUploadService $uploads) {}

    /** @param array<int, array<string, mixed>> $affiliateLineItems */
    public function generate(
        FinancialPeriod $period,
        Publisher $publisher,
        ?User $actor,
        int $affiliateEarningsMinor = 0,
        array $affiliateLineItems = [],
    ): PublisherStatement {
        $identity = [
            'publisher_id' => $publisher->id,
            'financial_period_id' => $period->id,
            'currency' => $period->currency,
        ];
        // A retry must never reset paid amounts, invoice status or historical numbers.
        if (FinancialPeriod::query()->findOrFail($period->id)->isClosed()) {
            return PublisherStatement::withoutGlobalScopes()->where($identity)
                ->where('organization_id', $publisher->organization_id)->firstOrFail();
        }

        $rows = MonthlyReport::withoutGlobalScopes()
            ->with(['dimension.site', 'dimension.mobileApp', 'connection.source'])
            ->where('financial_period_id', $period->id)
            ->where('settlement_eligible', true)
            ->whereHas('dimension', fn ($query) => $query->where('publisher_id', $publisher->id))
            ->get();

        $previous = PublisherStatement::withoutGlobalScopes()
            ->where('publisher_id', $publisher->id)
            ->where('currency', $period->currency)
            ->whereNotNull('finalized_at')
            ->where('status', '!=', PublisherStatementStatus::Draft->value)
            ->whereHas('period', fn ($query) => $query->where('ends_on', '<', $period->starts_on))
            ->orderByDesc(FinancialPeriod::select('ends_on')
                ->whereColumn('financial_periods.id', 'publisher_statements.financial_period_id'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        $opening = $previous && in_array($previous->status, [PublisherStatementStatus::BelowThreshold, PublisherStatementStatus::CarriedForward], true)
            ? max(0, (int) $previous->carry_forward_minor) : 0;

        $gross = (int) $rows->sum('gross_revenue_minor');
        $baseDeductions = (int) $rows->sum(fn ($row) => (int) $row->demand_partner_deductions_minor
            + (int) $row->invalid_traffic_adjustments_minor
            + (int) $row->other_adjustments_minor
        );
        $adjustments = RevenueAdjustment::withoutGlobalScopes()
            ->where('financial_period_id', $period->id)
            ->where('currency', $period->currency)
            ->where('status', 'APPROVED')
            ->where('publisher_id', $publisher->id)
            ->where('organization_id', $publisher->organization_id)
            ->get();
        $adjustmentDeductions = (int) $adjustments->sum('amount_minor');
        $publisherAdjustmentImpact = (int) $adjustments->sum(fn ($adjustment) => (int) data_get($adjustment->metadata, 'publisher_impact_minor', 0));
        $deductions = $baseDeductions + $adjustmentDeductions;
        $net = (int) $rows->sum('net_revenue_minor') - $adjustmentDeductions;
        $earnings = (int) $rows->sum('publisher_earnings_minor') - $publisherAdjustmentImpact;
        if ($net < 0 || $earnings < 0) {
            throw ValidationException::withMessages(['period' => 'Deductions exceed this statement’s current earnings.']);
        }
        $affiliateEarnings = max(0, $affiliateEarningsMinor);
        $balance = $opening + $earnings + $affiliateEarnings;

        $contract = PublisherContract::withoutGlobalScopes()
            ->where('publisher_id', $publisher->id)
            ->where('status', 'ACTIVE')
            ->whereDate('starts_at', '<=', $period->ends_on)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhereDate('ends_at', '>=', $period->starts_on))
            ->latest('starts_at')
            ->first();
        if ($contract && strtoupper((string) $contract->currency) !== strtoupper((string) $period->currency)) {
            throw ValidationException::withMessages([
                'payment_threshold' => 'The active contract currency must match the financial period currency before its payment threshold can be applied. Review the publisher commercial terms.',
            ]);
        }
        try {
            $threshold = Money::decimalToMinor((string) ($contract?->payment_threshold ?? '0'));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'payment_threshold' => 'The active contract payment threshold is not a valid two-decimal money value.',
            ]);
        }

        $lineItems = $rows->groupBy(fn ($row) => ($row->connection?->source?->code?->value ?? $row->connection?->source?->code ?? 'UNKNOWN')
            .'|'.($row->dimension?->mobile_app_id ?? $row->dimension?->site_id ?? 'all')
        )->map(function ($group, $key): array {
            [$source, $siteId] = array_pad(explode('|', (string) $key, 2), 2, null);
            $first = $group->first();

            return [
                'source' => $source,
                'site_id' => $first->dimension?->site_id,
                'mobile_app_id' => $first->dimension?->mobile_app_id,
                'site' => $first->dimension?->mobileApp?->name ?? $first->dimension?->site?->display_name,
                'impressions' => (int) $group->sum('impressions'),
                'gross_revenue_minor' => (int) $group->sum('gross_revenue_minor'),
                'net_revenue_minor' => (int) $group->sum('net_revenue_minor'),
                'publisher_earnings_minor' => (int) $group->sum('publisher_earnings_minor'),
                'affiliate_earnings_minor' => 0,
            ];
        })->values()->all();
        foreach ($adjustments as $adjustment) {
            $lineItems[] = [
                'source' => 'ADJUSTMENT',
                'effective_on' => $adjustment->effective_on?->toDateString(),
                'site_id' => $adjustment->site_id,
                'site' => null,
                'description' => $adjustment->reason,
                'type' => $adjustment->type,
                'impressions' => 0,
                'gross_revenue_minor' => 0,
                'net_revenue_minor' => -((int) $adjustment->amount_minor),
                'publisher_earnings_minor' => -((int) data_get($adjustment->metadata, 'publisher_impact_minor', 0)),
                'affiliate_earnings_minor' => 0,
            ];
        }
        foreach ($affiliateLineItems as $affiliateLineItem) {
            $lineItems[] = array_merge([
                'source' => 'AFFILIATE',
                'site_id' => null,
                'site' => null,
                'description' => 'Publisher referral commission',
                'impressions' => 0,
                'gross_revenue_minor' => 0,
                'net_revenue_minor' => 0,
                'publisher_earnings_minor' => 0,
                'affiliate_earnings_minor' => 0,
            ], $affiliateLineItem);
        }

        $snapshot = [
            'period_key' => $period->period_key,
            'publisher_id' => $publisher->id,
            'currency' => $period->currency,
            'opening_balance_minor' => $opening,
            'gross_revenue_minor' => $gross,
            'deductions_minor' => $deductions,
            'net_revenue_minor' => $net,
            'publisher_earnings_minor' => $earnings,
            'affiliate_earnings_minor' => $affiliateEarnings,
            'payment_threshold_minor' => $threshold,
            'approved_adjustment_ids' => $adjustments->pluck('id')->sort()->values()->all(),
            'line_items' => $lineItems,
            'monthly_report_hashes' => $rows->pluck('snapshot_hash')->sort()->values()->all(),
        ];
        $hash = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));

        $status = $balance <= 0
            ? PublisherStatementStatus::Finalized
            : ($balance < $threshold ? PublisherStatementStatus::BelowThreshold : PublisherStatementStatus::PendingInvoice);
        $carryForward = $status === PublisherStatementStatus::BelowThreshold ? $balance : 0;

        $statement = PublisherStatement::withoutGlobalScopes()->updateOrCreate(
            $identity,
            [
                'organization_id' => $publisher->organization_id,
                'statement_number' => 'HM-PS-'.$period->period_key.'-'.$period->currency.'-'.Str::upper(substr(hash('sha256', $publisher->id.'|'.$period->id), 0, 20)),
                'status' => $status,
                'opening_balance_minor' => $opening,
                'gross_revenue_minor' => $gross,
                'deductions_minor' => $deductions,
                'net_revenue_minor' => $net,
                'publisher_earnings_minor' => $earnings,
                'affiliate_earnings_minor' => $affiliateEarnings,
                'paid_minor' => 0,
                'balance_due_minor' => $balance,
                'carry_forward_minor' => $carryForward,
                'payment_threshold_minor' => $threshold,
                'revenue_rule_version_id' => $rows->pluck('revenue_rule_version_id')->filter()->unique()->count() === 1
                    ? $rows->pluck('revenue_rule_version_id')->filter()->first()
                    : null,
                'line_items' => $lineItems,
                'snapshot' => $snapshot,
                'snapshot_hash' => $hash,
                'finalized_at' => now(),
                'finalized_by' => $actor?->id,
                'publisher_invoice_status' => $status === PublisherStatementStatus::PendingInvoice
                    ? PublisherInvoiceStatus::Required
                    : PublisherInvoiceStatus::NotRequired,
            ],
        );

        $this->audit->record('reporting.publisher_statement.generated', $publisher->organization_id, $actor, $statement, newValues: [
            'statement_number' => $statement->statement_number,
            'period_key' => $period->period_key,
            'publisher_earnings_minor' => $earnings,
            'affiliate_earnings_minor' => $affiliateEarnings,
            'balance_due_minor' => $balance,
            'status' => $status->value,
            'snapshot_hash' => $hash,
        ]);

        return $statement->refresh();
    }

    public function uploadInvoice(PublisherStatement $statement, UploadedFile $file, string $invoiceNumber, User $actor): PublisherStatement
    {
        if (! $actor->isHorusAdministrator() && (
            $statement->publisher_id !== $actor->organization?->publisher?->id
            || $statement->organization_id !== $actor->organization_id
        )) {
            abort(403);
        }
        return DB::transaction(function () use ($statement, $file, $invoiceNumber, $actor): PublisherStatement {
            $statement = PublisherStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($statement->id);
            if (! $statement->canUploadInvoice()) {
                throw ValidationException::withMessages(['invoice' => 'This statement does not currently accept an invoice upload.']);
            }
            $stored = $this->uploads->store($file, 'publisher-invoices/'.$statement->publisher_id.'/'.$statement->financial_period_id, [
                'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg',
            ], (int) config('security.uploads.invoice_max_bytes'));
            $checksum = $stored['checksum'];
            $path = $stored['path'];
            $statement->update([
                'publisher_invoice_number' => $invoiceNumber,
                'publisher_invoice_path' => $path,
                'publisher_invoice_uploaded_at' => now(),
                'publisher_invoice_uploaded_by' => $actor->id,
                'publisher_invoice_status' => PublisherInvoiceStatus::Received,
                'publisher_invoice_reviewed_at' => null,
                'publisher_invoice_reviewed_by' => null,
                'publisher_invoice_review_reason' => null,
                'status' => PublisherStatementStatus::PendingInvoice,
            ]);

            $this->audit->record('reporting.publisher_invoice.uploaded', $statement->organization_id, $actor, $statement, newValues: [
                'publisher_invoice_number' => $invoiceNumber,
                'checksum' => $checksum,
                'path' => '[PRIVATE_FILE]',
            ]);

            return $statement->refresh();
        });
    }

    public function reviewInvoice(
        PublisherStatement $statement,
        PublisherInvoiceStatus $status,
        User $actor,
        ?string $reason = null,
    ): PublisherStatement {
        if (! $actor->isHorusAdministrator() || ! $actor->hasPermission('finance.statements.review')) {
            abort(403);
        }
        if (! in_array($status, [PublisherInvoiceStatus::Accepted, PublisherInvoiceStatus::Rejected], true)) {
            throw ValidationException::withMessages(['publisher_invoice_status' => 'Only acceptance or rejection can be recorded.']);
        }
        if ($status === PublisherInvoiceStatus::Rejected && blank($reason)) {
            throw ValidationException::withMessages(['review_reason' => 'A safe Publisher-visible rejection reason is required.']);
        }

        return DB::transaction(function () use ($statement, $status, $actor, $reason): PublisherStatement {
            $statement = PublisherStatement::withoutGlobalScopes()->lockForUpdate()->findOrFail($statement->id);
            if ($statement->publisher_invoice_status === $status) {
                return $statement;
            }
            if (! $statement->hasPayableBalance()) {
                throw ValidationException::withMessages(['publisher_invoice_status' => 'This statement is no longer available for invoice review.']);
            }
            if ($statement->publisher_invoice_status !== PublisherInvoiceStatus::Received) {
                throw ValidationException::withMessages(['publisher_invoice_status' => 'Only a received invoice can be reviewed.']);
            }
            if (! $statement->publisher_invoice_path || ! $statement->publisher_invoice_number) {
                throw ValidationException::withMessages(['publisher_invoice_status' => 'The invoice file and number must exist before review.']);
            }

            $before = $statement->publisher_invoice_status;
            $statement->update([
                'publisher_invoice_status' => $status,
                'publisher_invoice_reviewed_at' => now(),
                'publisher_invoice_reviewed_by' => $actor->id,
                'publisher_invoice_review_reason' => filled($reason) ? trim((string) $reason) : null,
                'status' => $status === PublisherInvoiceStatus::Accepted
                    ? PublisherStatementStatus::Payable
                    : PublisherStatementStatus::PendingInvoice,
            ]);
            $this->audit->record('finance.publisher_invoice.reviewed', $statement->organization_id, $actor, $statement, [
                'publisher_invoice_status' => $before->value,
            ], [
                'publisher_invoice_status' => $status->value,
                'review_reason' => filled($reason) ? trim((string) $reason) : null,
                'statement_status' => $statement->status->value,
            ]);

            return $statement->refresh();
        });
    }

    public function csv(PublisherStatement $statement, bool $publisherSafe = false): StreamedResponse
    {
        return response()->streamDownload(function () use ($statement, $publisherSafe): void {
            $handle = fopen('php://output', 'wb');
            if ($publisherSafe) {
                fputcsv($handle, ['Category', 'Description', 'Amount Minor', 'Currency', 'Impressions']);
                foreach ([
                    ['Opening balance', $statement->opening_balance_minor],
                    ['Publisher earnings', $statement->publisher_earnings_minor],
                    ['Affiliate earnings', $statement->affiliate_earnings_minor],
                    ['Paid', $statement->paid_minor],
                    ['Balance due', $statement->balance_due_minor],
                    ['Carry-forward', $statement->carry_forward_minor],
                    ['Payment threshold', $statement->payment_threshold_minor],
                ] as [$description, $amount]) {
                    fputcsv($handle, ['SUMMARY', $description, $amount, $statement->currency, '']);
                }
                foreach ($statement->line_items ?? [] as $row) {
                    $isAffiliate = ($row['source'] ?? '') === 'AFFILIATE';
                    $description = match ($row['source'] ?? '') {
                        'ADJUSTMENT' => 'Approved adjustment',
                        'AFFILIATE' => 'Publisher referral commission'.(filled($row['referred_publisher'] ?? null) ? ': '.$row['referred_publisher'] : ''),
                        default => $row['site'] ?? 'All Publisher inventory',
                    };
                    fputcsv($handle, [
                        $isAffiliate ? 'AFFILIATE_EARNINGS' : 'PUBLISHER_EARNINGS',
                        Csv::safeCell($description),
                        $isAffiliate ? ($row['affiliate_earnings_minor'] ?? 0) : ($row['publisher_earnings_minor'] ?? 0),
                        $statement->currency,
                        $row['impressions'] ?? 0,
                    ]);
                }
                fclose($handle);

                return;
            }

            fputcsv($handle, ['Source', 'Website', 'Impressions', 'Gross Revenue Minor', 'Net Revenue Minor', 'Publisher Earnings Minor', 'Affiliate Earnings Minor']);
            foreach ($statement->line_items ?? [] as $row) {
                fputcsv($handle, [
                    Csv::safeCell($row['source'] ?? ''),
                    Csv::safeCell($row['site'] ?? ($row['referred_publisher'] ?? '')),
                    $row['impressions'] ?? 0,
                    $row['gross_revenue_minor'] ?? 0,
                    $row['net_revenue_minor'] ?? 0,
                    $row['publisher_earnings_minor'] ?? 0,
                    $row['affiliate_earnings_minor'] ?? 0,
                ]);
            }
            fclose($handle);
        }, $statement->statement_number.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
