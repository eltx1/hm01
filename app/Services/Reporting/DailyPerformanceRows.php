<?php

namespace App\Services\Reporting;

use App\Models\DailyReport;
use App\Models\Site;
use Illuminate\Support\Collection;

/** Build the chart and the optional website table from the same authorized, non-video facts. */
final class DailyPerformanceRows
{
    /** @return array{Collection, Collection} One point per date, then the rows for the table and CSV. */
    public static function build(Collection $rows, string $dateKey, callable $totals, bool $byWebsite): array
    {
        $basis = app(ReportMetricBasis::class);
        $project = static fn (Collection $group, string $date) => [
            $dateKey => $date, ...$totals($group), ...$basis->dailyAdExchange($group),
        ];
        $days = collect();
        $details = collect();
        foreach ($rows->groupBy(fn ($row) => $row->report_date->toDateString())->sortKeys() as $date => $day) {
            $point = $project($day, $date);
            $days->push($point);
            if (! $byWebsite) continue;

            // Group by stable IDs, never by a display name or hostname shared by different publishers.
            $groups = $day->groupBy(static function (DailyReport $row): string {
                $dimension = $row->dimension;
                if ($dimension?->mobile_app_id) return 'app:'.$dimension->mobile_app_id;
                if ($dimension?->site_id) return 'site:'.$dimension->site_id;

                return 'unassigned';
            });

            $split = $groups->map(static fn (Collection $group) => [
                'website' => self::label($group->first()),
                ...($groups->count() === 1 ? $point : $project($group, $date)),
            ])->sortBy('website', SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($split as $detail) $details->push($detail);
        }

        return [$days, $byWebsite ? $details : $days];
    }

    public static function website(Site $site): string
    {
        return $site->primary_domain ?: $site->display_name;
    }

    private static function label(DailyReport $row): string
    {
        $dimension = $row->dimension;
        $property = $dimension?->mobile_app_id ? $dimension->mobileApp : $dimension?->site;
        if (! $property || $property->organization_id !== $row->organization_id
            || $property->publisher_id !== $dimension->publisher_id) {
            return __('Unassigned');
        }

        return $property instanceof Site ? self::website($property) : __('App · :name', ['name' => $property->name]);
    }
}
