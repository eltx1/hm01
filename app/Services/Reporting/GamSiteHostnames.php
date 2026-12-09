<?php

namespace App\Services\Reporting;

use App\Models\SiteGamReportBinding;
use App\Models\SiteGamVideoReportBinding;

final class GamSiteHostnames
{
    /** Keep untrusted Google Site labels literal, including URLs and placeholders. */
    public static function normalize(string $label): string
    {
        return strtolower(preg_replace('/\\.$/D', '', trim($label)));
    }

    public static function counterpart(string $hostname): string
    {
        return str_starts_with($hostname, 'www.') ? substr($hostname, 4) : 'www.'.$hostname;
    }

    /** When another binding owns the alternate spelling, each keeps its exact Site rows. */
    public static function exactOnlyWindows(SiteGamReportBinding $owner, string $hostname, string $from, string $to): array
    {
        $alternate = self::counterpart($hostname);
        $windows = [];
        foreach ([SiteGamReportBinding::class, SiteGamVideoReportBinding::class] as $model) {
            $query = $model::withoutGlobalScopes()->where('network_code', $owner->network_code)
                ->where('ad_unit_id', $owner->ad_unit_id)->whereDate('starts_on', '<=', $to)
                ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', $from));
            if ($model === get_class($owner)) $query->where('id', '!=', $owner->id);
            if ($model === SiteGamVideoReportBinding::class) $query->whereNull('cancelled_at');
            foreach ($query->with(['site' => fn ($q) => $q->withoutGlobalScopes(), 'connection' => fn ($q) => $q->withoutGlobalScopes()])->get() as $peer) {
                $domain = $peer->site?->primary_domain;
                $begin = max($from, $peer->starts_on->toDateString());
                $end = min($to, $peer->ends_on?->toDateString() ?? $to);
                $config = $peer->connection?->configuration ?? [];
                $scopes = $config['site_report_scope_history'] ?? [];
                if (isset($config['site_report_scope'])) $scopes[] = $config['site_report_scope'];
                if (! $domain || app(SiteGamReportScope::class)->hostname($domain) === $alternate) {
                    $windows[] = [$begin, $end];
                    continue;
                }
                foreach ($scopes as $index => $scope) {
                    if (($scope['hostname'] ?? null) !== $alternate) continue;
                    $start = max($begin, $scope['effective_from'] ?? $begin);
                    $next = $scopes[$index + 1]['effective_from'] ?? null;
                    $last = $next ? min($end, \Carbon\CarbonImmutable::parse($next)->subDay()->toDateString()) : $end;
                    if ($start <= $last) $windows[] = [$start, $last];
                }
            }
        }
        sort($windows);
        return $windows;
    }

    public static function matches(string $label, string $hostname, string $day, array $exactOnly): bool
    {
        if ($label === $hostname) return true;
        if ($label !== self::counterpart($hostname) || self::counterpart($label) !== $hostname) return false;
        foreach ($exactOnly as [$from, $to]) {
            if ($day >= $from && $day <= $to) return false;
        }
        return true;
    }

    /** Aggregate micros before currency rounding. Missing optional counters remain unavailable. */
    public static function add(array $total, array $row): array
    {
        if ($total === []) return $row;
        foreach ($row as $key => $value) {
            $total[$key] = $total[$key] === null || $value === null ? null : $total[$key] + $value;
        }
        return $total;
    }
}
