<?php

namespace App\Services\Reporting;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Only receives days already attributed to the signed-in referrer. */
final class AffiliatePerformance
{
    public function __construct(private readonly ReportMetricBasis $metrics) {}

    public function breakdown(Collection $days, bool $weekly, mixed $referral): array
    {
        // Filter the authorized set. Never look up a publisher supplied in the URL.
        $options = $days->pluck('name', 'id');
        $counts = $options->countBy();
        $options = $options->map(fn ($name, $id) => $counts[$name] > 1 ? $name.' · '.substr($id, -6) : $name);
        $selected = is_string($referral) && $options->has($referral) ? $referral : null;
        if ($selected !== null) {
            $days = $days->whereStrict('id', $selected);
        }

        // ISO week starts on Monday regardless of the viewer's locale. The input
        // already excludes other months, future dates and other referrers' days.
        $rows = $days->groupBy(function (array $row) use ($weekly) {
            $period = $weekly ? CarbonImmutable::parse($row['date'])->format('o-W') : $row['date'];

            return $row['id'].'|'.$row['currency'].'|'.$period;
        })->map(fn (Collection $group) => [
            'name' => $options[$group->first()['id']],
            'from' => $group->min('date'), 'to' => $group->max('date'),
            ...$this->totals($group),
        ])->sortByDesc('to')->values();

        $totals = $days->groupBy('currency')->map($this->totals(...))->values();

        return compact('options', 'selected', 'rows', 'totals', 'weekly');
    }

    private function totals(Collection $days): array
    {
        $net = (int) $days->sum('basis');
        $impressions = $this->metrics->counter($days, 'impressions');
        $clicks = $this->metrics->counter($days, 'clicks');

        return [
            'currency' => $days->first()['currency'],
            'final' => $days->first()['final'],
            'impressions' => $impressions, 'clicks' => $clicks,
            'ctr_bp' => $impressions > 0 && $clicks !== null ? (int) round($clicks * 10000 / $impressions) : null,
            'ecpm_minor' => $impressions > 0 ? (int) round($net * 1000 / $impressions) : null,
            'basis' => $net, 'commission' => (int) $days->sum('commission'),
            'rates' => $days->pluck('rate')->unique()->values()->all(),
        ];
    }
}
