<?php

namespace App\Services\Reporting;

use App\Enums\ReportFinality;
use App\Models\DailyReport;
use App\Models\Publisher;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Figures for the publisher home page: the last 30 days against the 30 days
 * before, a daily series and the top websites.
 *
 * Reads the same ledger facts as the publisher's "Reports & earnings" page
 * (completed imports, estimates included, canonical currency, publisher share
 * only) and includes video, so the 30-day total equals that page's display
 * earnings plus its Video section for the same dates.
 */
final class PublisherHomeService
{
    public const DAYS = 30;

    /** @return array<string, mixed> */
    public function overview(Publisher $publisher, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $currency = strtoupper((string) config('reporting.canonical_currency', 'USD'));
        $from = $today->subDays(self::DAYS - 1);
        $previousFrom = $from->subDays(self::DAYS);
        $previousTo = $from->subDay();

        $daily = $this->daily($publisher, $currency, $previousFrom, $today);
        $current = $this->window($daily, $from, $today);
        $previous = $this->window($daily, $previousFrom, $previousTo);

        $series = collect(range(0, self::DAYS - 1))->map(function (int $offset) use ($from, $daily): array {
            $date = $from->addDays($offset)->toDateString();
            $day = $daily->get($date);

            return [
                'date' => $date,
                'earnings_minor' => $day ? (int) $day['earnings_minor'] : null,
                'impressions' => $day['impressions'] ?? null,
                'estimated' => $day ? $day['estimated'] : false,
            ];
        });

        return [
            'currency' => $currency,
            'from' => $from->toDateString(),
            'to' => $today->toDateString(),
            'previous_from' => $previousFrom->toDateString(),
            'previous_to' => $previousTo->toDateString(),
            'available' => $current['facts'] > 0,
            'has_estimates' => $current['estimated'],
            'earnings_minor' => $current['earnings_minor'],
            'earnings_change' => $this->change($current['earnings_minor'], $previous['earnings_minor'], $previous['facts'] > 0),
            'impressions' => $current['impressions'],
            'impressions_change' => $current['impressions'] === null || $previous['impressions'] === null
                ? null : $this->change($current['impressions'], $previous['impressions'], $previous['facts'] > 0),
            'ecpm_minor' => $current['ecpm_minor'],
            'ecpm_change' => $current['ecpm_minor'] === null || $previous['ecpm_minor'] === null
                ? null : $this->change($current['ecpm_minor'], $previous['ecpm_minor'], true),
            'series' => $series->values()->all(),
            'sites' => $this->sites($publisher, $currency, $previousFrom, $from, $today),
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

    private function base(Publisher $publisher, string $currency, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return ReportDisplayQuery::constrain(DailyReport::withoutGlobalScopes(), true)
            ->join('report_dimensions', 'report_dimensions.id', '=', 'daily_reports.report_dimension_id')
            ->where('daily_reports.organization_id', $publisher->organization_id)
            ->where('report_dimensions.organization_id', $publisher->organization_id)
            ->where('report_dimensions.publisher_id', $publisher->id)
            ->where('daily_reports.currency', $currency)
            ->whereDate('daily_reports.report_date', '>=', $from->toDateString())
            ->whereDate('daily_reports.report_date', '<=', $to->toDateString());
    }

    /** @return Collection<string, array{earnings_minor: int, impressions: ?int, estimated: bool, facts: int}> keyed Y-m-d */
    private function daily(Publisher $publisher, string $currency, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $query = $this->base($publisher, $currency, $from, $to)
            ->groupByRaw('DATE(daily_reports.report_date)')
            ->selectRaw('DATE(daily_reports.report_date) as day')
            ->selectRaw('COUNT(*) as facts')
            ->selectRaw('SUM(daily_reports.publisher_earnings_minor) as earnings_minor')
            ->selectRaw("SUM(CASE WHEN daily_reports.finality = '".ReportFinality::Estimated->value."' THEN 1 ELSE 0 END) as estimated_rows");
        app(ReportMetricBasis::class)->selectCounters($query, ['impressions']);

        return $query->toBase()->get()->mapWithKeys(fn (object $row): array => [
            CarbonImmutable::parse((string) $row->day)->toDateString() => [
                'earnings_minor' => (int) $row->earnings_minor,
                'impressions' => $row->impressions === null ? null : (int) $row->impressions,
                'estimated' => (int) $row->estimated_rows > 0,
                'facts' => (int) $row->facts,
            ],
        ]);
    }

    /** @return array{earnings_minor: int, impressions: ?int, ecpm_minor: ?int, estimated: bool, facts: int} */
    private function window(Collection $daily, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $daily->filter(fn (array $day, string $date): bool => $date >= $from->toDateString() && $date <= $to->toDateString());
        $earnings = (int) $days->sum('earnings_minor');
        // An impression total is only shown when every day in the window has a complete counter.
        $impressions = $days->isEmpty() || $days->contains(fn (array $day): bool => $day['impressions'] === null)
            ? null : (int) $days->sum('impressions');

        return [
            'earnings_minor' => $earnings,
            'impressions' => $impressions,
            'ecpm_minor' => $impressions ? (int) round($earnings * 1000 / $impressions) : null,
            'estimated' => $days->contains('estimated', true),
            'facts' => (int) $days->sum('facts'),
        ];
    }

    /** @return list<array<string, mixed>> Websites with earnings in either window, best first. */
    private function sites(Publisher $publisher, string $currency, CarbonImmutable $previousFrom, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $boundary = $from->toDateString();
        $rows = $this->base($publisher, $currency, $previousFrom, $to)
            ->whereNotNull('report_dimensions.site_id')
            ->groupBy('report_dimensions.site_id')
            ->select('report_dimensions.site_id')
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) >= ? THEN daily_reports.publisher_earnings_minor ELSE 0 END) as current_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) < ? THEN daily_reports.publisher_earnings_minor ELSE 0 END) as previous_minor', [$boundary])
            ->selectRaw('SUM(CASE WHEN DATE(daily_reports.report_date) < ? THEN 1 ELSE 0 END) as previous_facts', [$boundary])
            ->toBase()->get();

        $sites = Site::withoutGlobalScopes()
            ->where('organization_id', $publisher->organization_id)
            ->where('publisher_id', $publisher->id)
            ->whereIn('id', $rows->pluck('site_id'))
            ->get(['id', 'display_name', 'primary_domain', 'status'])
            ->keyBy('id');

        return $rows->map(function (object $row) use ($sites): ?array {
            $site = $sites->get($row->site_id);
            if (! $site) {
                return null;
            }

            return [
                'site_id' => $site->id,
                'domain' => (string) $site->primary_domain,
                'name' => (string) $site->display_name,
                'status' => $site->status->value,
                'earnings_minor' => (int) $row->current_minor,
                'change' => $this->change((int) $row->current_minor, (int) $row->previous_minor, (int) $row->previous_facts > 0),
            ];
        })->filter()->sortByDesc('earnings_minor')->values()->all();
    }
}
