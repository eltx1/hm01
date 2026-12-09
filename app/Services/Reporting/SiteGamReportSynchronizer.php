<?php

namespace App\Services\Reporting;

use App\Enums\ReportFinality;
use App\Enums\ReportGranularity;
use App\Enums\ReportImportStatus;
use App\Models\FinancialPeriod;
use App\Models\ReportImportJob;
use App\Models\SiteGamReportBinding;
use Carbon\CarbonImmutable;

final class SiteGamReportSynchronizer
{
    public function __construct(private readonly ReportImportService $imports, private readonly SiteGamReportScope $scopes) {}

    public function sync(SiteGamReportBinding $binding): array
    {
        $binding->loadMissing('connection.source', 'gamConnection');
        $connection = $binding->connection;
        if (! $connection?->is_enabled || ! $connection->source->is_enabled || $connection->status->value === 'DISABLED'
            || ! $binding->gamConnection?->is_enabled) {
            return [];
        }
        $now = CarbonImmutable::now($connection->timezone);
        $scope = $this->scopes->ensure($binding);
        if ($binding instanceof \App\Models\SiteGamVideoReportBinding) app(SiteGamVideoJobWindow::class)->retire($binding);
        $connection->refresh();
        $results = [];
        // Finish yesterday's in-flight request even when the calendar range has moved on.
        $pending = $connection->imports()->whereIn('status', ['PENDING', 'FAILED'])
            ->whereDate('period_start', '>=', $scope['effective_from'])
            ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->orderBy('created_at')->limit(2)->get();
        foreach ($pending as $job) {
            if (! in_array($job->fresh()->status, [ReportImportStatus::Pending, ReportImportStatus::Failed], true)) {
                continue;
            }
            if (! $this->open($job->period_start->toDateString(), $connection->currency)) {
                continue;
            }
            $intraday = $job->period_end->toDateString() >= $now->toDateString();
            $finality = $job->granularity === ReportGranularity::Hourly
                ? ($intraday ? ReportFinality::Estimated : ReportFinality::Finalized) : $job->finality;
            $result = $this->imports->runConnection($connection,
                CarbonImmutable::parse($job->period_start), CarbonImmutable::parse($job->period_end), ReportGranularity::Daily, $finality);
            $key = $intraday ? 'intraday_'.$job->period_start->toDateString()
                : 'daily_'.$job->period_start->toDateString().'_'.$job->period_end->toDateString();
            // A completed pre-midnight estimate is not the finalized refresh.
            // Release its daily window immediately, after the importer clears
            // the old Google job. Pending and failed retries keep their backoff.
            $minutes = $intraday ? 60 : ($finality === ReportFinality::Estimated ? 0 : 360);
            $this->next($connection, $key, $result, $minutes);
            $results[] = $result;
        }
        $first = CarbonImmutable::parse($scope['effective_from'], $connection->timezone);
        $last = $binding->ends_on ? $now->subDay()->min(CarbonImmutable::parse($binding->ends_on->toDateString(), $connection->timezone)) : $now->subDay();
        for ($month = $first->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
            if (! $this->open($month->toDateString(), $connection->currency)) {
                continue;
            }
            $from = $first->max($month)->startOfDay();
            $to = $last->min($month->endOfMonth())->endOfDay();
            if ($to->lt($from)) {
                continue;
            }
            $key = 'daily_'.$from->toDateString().'_'.$to->toDateString();
            if ($this->due($connection->fresh()->configuration ?? [], $key)) {
                $job = $this->imports->runConnection($connection, $from, $to, ReportGranularity::Daily, ReportFinality::Finalized);
                $this->next($connection, $key, $job, 360);
                $results[] = $job;
            }
        }
        if ($first->lte($now) && (! $binding->ends_on || $binding->ends_on->toDateString() >= $now->toDateString())
            && $this->open($now->toDateString(), $connection->currency)) {
            $key = 'intraday_'.$now->toDateString();
            if ($this->due($connection->fresh()->configuration ?? [], $key)) {
                $job = $this->imports->runConnection($connection, $now->startOfDay(), $now->endOfDay(), ReportGranularity::Daily, ReportFinality::Estimated);
                $this->next($connection, $key, $job, 60);
                $results[] = $job;
            }
        }

        return $results;
    }

    private function open(string $day, string $currency): bool
    {
        return ! FinancialPeriod::query()->where('currency', $currency)->whereDate('starts_on', '<=', $day)
            ->whereDate('ends_on', '>=', $day)->where('status', '!=', 'OPEN')->exists();
    }

    private function due(array $configuration, string $key): bool
    {
        $key = 'www_v1_'.$key;
        return empty($configuration['sync_due'][$key]) || CarbonImmutable::parse($configuration['sync_due'][$key])->lte(now());
    }

    private function next($connection, string $key, ReportImportJob $job, int $minutes): void
    {
        $configuration = $connection->fresh()->configuration ?? [];
        $delay = match ($job->status) {
            ReportImportStatus::Completed => $minutes,
            ReportImportStatus::Pending => 1,
            default => (int) config('reporting.retry_delay_minutes', 30),
        };
        $configuration['sync_due']['www_v1_'.$key] = now()->addMinutes($delay)->toIso8601String();
        // Keep a bounded operational checkpoint, not an ever-growing request history.
        $configuration['sync_due'] = array_slice($configuration['sync_due'], -70, null, true);
        $connection->update(['configuration' => $configuration]);
    }
}
