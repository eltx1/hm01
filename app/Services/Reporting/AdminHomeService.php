<?php

namespace App\Services\Reporting;

use App\Enums\ReportFinality;
use App\Models\DailyReport;
use App\Models\Publisher;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Figures for the staff home page: the whole network's last 30 days against
 * the 30 days before, a daily series and the top publishers.
 *
 * Reads the daily ledger with the same display policy as the reports
 * (completed imports, estimates included and flagged, canonical currency).
 * Approved revenue adjustments are applied in Reports and statements, not here.
 */
final class AdminHomeService
{
    public const DAYS = 30;

    /** @return array<string, mixed> */
    public function overview(?CarbonImmutable $today = null, int $topPublishers = 8): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $currency = strtoupper((string) config('reporting.canonical_currency', 'USD'));
        $from = $today->subDays(self::DAYS - 1);
        $previousFrom = $from->subDays(self::DAYS);
        $previousTo = $from->subDay();

        $daily = $this->daily($currency, $previousFrom, $today);
        $current = $this->window($daily, $from, $today);
        $previous = $this->window($daily, $previousFrom, $previousTo);
        $comparable = $previous['facts'] > 0;

        $series = collect(range(0, self::DAYS - 1))->map(function (int $offset) use ($from, $daily): array {
            $date = $from->addDays($offset)->toDateString();
            $day = $daily->get($date);

            return [
                'date' => $date,
                'earnings_minor' => $day ? $day['gross_minor'] : null,
                'horus_minor' => $day ? $day['horus_minor'] : null,
                'estimated' => $day ? $day['estimated'] : false,
            ];
        });

        return [
            'currency' => $currency,
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'available' => $current['facts'] > 0,
            'has_estimates' => $current['estimated'],
            'gross_minor' => $current['gross_minor'],
            'gross_change' => $this->change($current['gross_minor'], $previous['gross_minor'], $comparable),
            'horus_minor' => $current['horus_minor'],
            'horus_change' => $this->change($current['horus_minor'], $previous['horus_minor'], $comparable),
            'publisher_minor' => $current['publisher_minor'],
            'publisher_change' => $this->change($current['publisher_minor'], $previous['publisher_minor'], $comparable),
            'impressions' => $current['impressions'],
            'impressions_change' => $current['impressions'] === null || $previous['impressions'] === null
                ? null : $this->change($current['impressions'], $previous['impressions'], $comparable),
            'ecpm_minor' => $current['impressions'] ? (int) round($current['gross_minor'] * 1000 / $current['impressions']) : null,
            'series' => $series->values()->all(),
            'publishers' => $this->publishers($currency, $previousFrom, $from, $today, $topPublishers),
        ];
    }

    /** Percentage change, one decimal; null when there is nothing to compare with. */
    private function change(int $current, int $previous, bool $comparable): ?float
    {
        if (! $comparable || $previous <= 0) {
            return null;
        }

        return round(($current - $previous) * 100 / $previous, 1);
    }

    private function base(string $currency, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return ReportDisplayQuery::constrain(DailyReport::withoutGlobalScopes(), true)
            ->join('report_dimensions', 'report_dimensions.id', '=', 'daily_reports.report_dimension_id')
            ->whereColumn('report_dimensions.organization_id', 'daily_reports.organization_id')
            ->where('daily_reports.currency', $currency)
            ->whereDate('daily_reports.report_date', '>=', $from->toDateString())
            ->whereDate('daily_reports.report_date', '<=', $to->toDateString());
    }

    /** @return Collection<string, array<string, mixed>> keyed Y-m-d */
    private function daily(string $currency, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $query = $this->base($currency, $from, $to)
            ->groupByRaw('DATE(daily_reports.report_date)')
            ->selectRaw('DATE(daily_reports.report_date) as day')
            ->selectRaw('COUNT(*) as facts')
            ->selectRaw('SUM(daily_reports.gross_revenue_minor) as gross_minor')
            ->selectRaw('SUM(daily_reports.horus_earnings_minor) as horus_minor')
            ->selectRaw('SUM(daily_reports.publisher_earnings_minor) as publisher_minor')
            ->selectRaw("SUM(CASE WHEN daily_reports.finality = '".ReportFinality::Estimated->value."' THEN 1 ELSE 0 END) as estimated_rows");
        app(ReportMetricBasis::class)->selectCounters($query, ['impressions']);

        return $query->toBase()->get()->mapWithKeys(fn (object $row): array => [
            CarbonImmutable::parse((string) $row->day)->toDateString() => [
                'gross_minor' => (int) $row->gross_minor,
                'horus_minor' => (int) $row->horus_minor,
                'publisher_minor' => (int) $row->publisher_minor,
                'impressions' => $row->impressions === null ? null : (int) $row->impressions,
                'estimated' => (int) $row->estimated_rows > 0,
                'facts' => (int) $row->facts,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function window(Collection $daily, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $daily->filter(fn (array $day, string $date): bool => $date >= $from->toDateString() && $date <= $to->toDateString());

        return [
            'gross_minor' => (int) $days->sum('gross_minor'),
            'horus_minor' => (int) $days->sum('horus_minor'),
            'publisher_minor' => (int) $days->sum('publisher_minor'),
            // A total is only shown when every day in the window has a complete counter.
            'impressions' => $days->isEmpty() || $days->contains(fn (array $day): bool => $day['impressions'] === null)
                ? null : (int) $days->sum('impressions'),
            'estimated' => $days->contains('estimated', true),
            'facts' => (int) $days->sum('facts'),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function publishers(string $currency, CarbonImmutable $previousFrom, CarbonImmutable $from, CarbonImmutable $to, int $limit): array
    {
        $boundary = $from->toDateString();
        $rows = $this->base($currency, $previousFrom, $to)
            ->whereNotNull('report_dimensions.publisher_id')
            ->groupBy('report_dimensions.publisher_id')
            ->select('report_dimensions.publisher_id')
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) >= ? THEN daily_reports.gross_revenue_minor ELSE 0 END) as gross_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) >= ? THEN daily_reports.horus_earnings_minor ELSE 0 END) as horus_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) >= ? THEN daily_reports.publisher_earnings_minor ELSE 0 END) as publisher_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) < ? THEN daily_reports.gross_revenue_minor ELSE 0 END) as previous_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) < ? THEN 1 ELSE 0 END) as previous_facts', [$boundary])
            ->toBase()->get()
            ->filter(fn (object $row): bool => (int) $row->gross_minor !== 0 || (int) $row->previous_minor !== 0)
            ->sortByDesc(fn (object $row): int => (int) $row->gross_minor)
            ->take($limit)
            ->values();

        $names = Publisher::withoutGlobalScopes()->whereIn('id', $rows->pluck('publisher_id'))->get(['id', 'display_name', 'legal_name'])->keyBy('id');

        return $rows->map(function (object $row) use ($names): ?array {
            $publisher = $names->get($row->publisher_id);
            if (! $publisher) {
                return null;
            }

            return [
                'publisher_id' => $publisher->id,
                'name' => (string) ($publisher->display_name ?: $publisher->legal_name),
                'gross_minor' => (int) $row->gross_minor,
                'horus_minor' => (int) $row->horus_minor,
                'publisher_minor' => (int) $row->publisher_minor,
                'change' => $this->change((int) $row->gross_minor, (int) $row->previous_minor, (int) $row->previous_facts > 0),
            ];
        })->filter()->values()->all();
    }
}
