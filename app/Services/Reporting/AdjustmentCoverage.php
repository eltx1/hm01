<?php

namespace App\Services\Reporting;

use App\Enums\AdjustmentStatus;
use App\Enums\ReportFinality;
use App\Models\DailyReport;
use App\Models\FinancialPeriod;
use App\Models\RevenueAdjustment;
use Illuminate\Validation\ValidationException;

/** Check both the individual website and the combined publisher budget in minor units. */
final class AdjustmentCoverage
{
    private const IMPACTS = [
        'publisher_impact_minor' => 'publisher_earnings_minor',
        'horus_impact_minor' => 'horus_earnings_minor',
        'mcm_partner_impact_minor' => 'mcm_partner_earnings_minor',
    ];

    // Both approval and close hold the period lock. Recheck at close because
    // finalized imports can be corrected after a deduction has been approved.
    public function validate(FinancialPeriod $period, ?RevenueAdjustment $candidate = null): void
    {
        $adjustments = RevenueAdjustment::withoutGlobalScopes()
            ->where('financial_period_id', $period->id)
            ->where('status', AdjustmentStatus::Approved->value)
            ->get();
        if ($candidate) {
            $adjustments->push($candidate);
        }
        if ($adjustments->isEmpty()) {
            return;
        }

        $required = [];
        foreach ($adjustments as $adjustment) {
            if (! $adjustment->publisher_id || ! $adjustment->organization_id
                || $adjustment->currency !== $period->currency
                || ($period->organization_id && $adjustment->organization_id !== $period->organization_id)) {
                throw ValidationException::withMessages(['publisher_id' => 'Every deduction must identify a publisher in this period and currency.']);
            }

            $amount = (int) $adjustment->amount_minor;
            $shares = [];
            foreach (self::IMPACTS as $key => $column) {
                $impact = $adjustment->metadata[$key] ?? null;
                if (! is_int($impact) || $impact < 0) {
                    throw ValidationException::withMessages(['amount_minor' => 'A deduction has missing or invalid revenue shares.']);
                }
                $shares[$column] = $impact;
            }
            if ($amount <= 0 || array_sum($shares) !== $amount) {
                throw ValidationException::withMessages(['amount_minor' => 'The deduction must match its allocated shares.']);
            }

            $prefix = $adjustment->organization_id.'|'.$adjustment->publisher_id;
            $keys = [$prefix];
            if ($adjustment->site_id) {
                $keys[] = $prefix.'|'.$adjustment->site_id;
            }
            foreach ($keys as $key) {
                foreach ($shares + ['net_revenue_minor' => $amount] as $column => $value) {
                    $required[$key][$column] = ($required[$key][$column] ?? 0) + $value;
                }
            }
        }

        $totals = DailyReport::withoutGlobalScopes()
            ->join('report_dimensions as dim', 'dim.id', '=', 'daily_reports.report_dimension_id')
            ->whereColumn('dim.organization_id', 'daily_reports.organization_id')
            ->where('daily_reports.financial_period_id', $period->id)
            ->where('daily_reports.currency', $period->currency)
            ->where('daily_reports.finality', ReportFinality::Finalized->value)
            ->where('daily_reports.settlement_eligible', true)
            ->whereIn('dim.publisher_id', $adjustments->pluck('publisher_id')->unique())
            ->select('dim.organization_id', 'dim.publisher_id', 'dim.site_id')
            ->selectRaw('SUM(daily_reports.net_revenue_minor) AS net_revenue_minor,
                SUM(daily_reports.publisher_earnings_minor) AS publisher_earnings_minor,
                SUM(daily_reports.horus_earnings_minor) AS horus_earnings_minor,
                SUM(daily_reports.mcm_partner_earnings_minor) AS mcm_partner_earnings_minor')
            ->groupBy('dim.organization_id', 'dim.publisher_id', 'dim.site_id')
            ->toBase()->get();

        foreach ($totals as $row) {
            $prefix = $row->organization_id.'|'.$row->publisher_id;
            foreach ([$prefix, $prefix.'|'.$row->site_id] as $key) {
                foreach (array_keys($required[$key] ?? []) as $column) {
                    $required[$key][$column] -= (int) $row->{$column};
                }
            }
        }
        foreach ($required as $remaining) {
            if (max($remaining) > 0) {
                throw ValidationException::withMessages(['amount_minor' => 'Combined deductions exceed finalized net revenue or a revenue share for the publisher or website. Review the deductions and finalized imports.']);
            }
        }
    }
}
