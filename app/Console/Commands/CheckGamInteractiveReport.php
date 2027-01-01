<?php

namespace App\Console\Commands;

use App\Models\GamConnection;
use App\Services\Gam\GamInteractiveReportException;
use App\Services\Gam\GamInteractiveReportRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final class CheckGamInteractiveReport extends Command
{
    protected $signature = 'gam:interactive-report
        {organization : Organization ULID}
        {connection : Enabled GAM connection ULID in that organization}
        {report : Existing numeric Interactive report ID, never a SOAP saved query}
        {--run : Start the report once and read its results without importing}
        {--expect-rows= : Compare the source row count}
        {--expect-range= : Compare YYYY-MM-DD..YYYY-MM-DD inclusive}
        {--expect-sum=* : Compare an integer column sum e.g. IMPRESSIONS=150}
        {--expect-digest= : Compare the ordered SHA-256 for the same definition and dates}';

    protected $description = 'Check a single-range GAM Interactive report. Defaults to an offline preview.';

    public function handle(GamInteractiveReportRunner $runner): int
    {
        try {
            $organization = (string) $this->argument('organization');
            $connectionId = (string) $this->argument('connection');
            $reportId = (string) $this->argument('report');
            if (! Str::isUlid($organization) || ! Str::isUlid($connectionId)) {
                throw new GamInteractiveReportException('INVALID_SCOPE');
            }
            $connection = GamConnection::query()->where('organization_id', $organization)
                ->where('is_enabled', true)->find($connectionId);
            if (! $connection) {
                throw new GamInteractiveReportException('CONNECTION_UNAVAILABLE');
            }
            $expected = $this->expectations();
            $preview = $runner->run($connection, $reportId);
            if (! $this->option('run')) {
                if ($expected) {
                    throw new GamInteractiveReportException('COMPARISON_REQUIRES_RUN');
                }
                $this->line(json_encode($preview, JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }

            $lock = Cache::lock('gam:interactive:'.$connection->id.':'.$reportId, 900);
            if (! $lock->get()) {
                throw new GamInteractiveReportException('REPORT_ALREADY_RUNNING');
            }
            try {
                $result = $runner->run($connection, $reportId, true);
            } finally {
                $lock->release();
            }

            $differences = [];
            foreach ($expected as $key => $value) {
                if (data_get($result, $key) !== $value) {
                    $differences[] = $key;
                }
            }
            if ($expected) {
                $result['comparison'] = $differences ? 'MISMATCH' : 'MATCH';
                $result['differences'] = $differences;
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return $differences ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $reason = $error instanceof GamInteractiveReportException ? $error->getMessage() : 'REPORT_CHECK_FAILED';
            $this->line(json_encode(['status' => 'FAILED', 'reason' => $reason], JSON_THROW_ON_ERROR));

            return self::FAILURE;
        }
    }

    private function expectations(): array
    {
        $expected = [];
        if (($rows = $this->option('expect-rows')) !== null) {
            $expected['rows'] = $this->countValue($rows);
        }
        if (($range = $this->option('expect-range')) !== null) {
            if (! preg_match('/^(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2})$/D', $range, $dates) || $dates[1] > $dates[2]) {
                throw new GamInteractiveReportException('INVALID_EXPECTED_RANGE');
            }
            foreach ([$dates[1], $dates[2]] as $date) {
                [$year, $month, $day] = array_map('intval', explode('-', $date));
                if (! checkdate($month, $day, $year)) {
                    throw new GamInteractiveReportException('INVALID_EXPECTED_RANGE');
                }
            }
            $expected['range'] = ['from' => $dates[1], 'to' => $dates[2]];
        }
        if (($digest = $this->option('expect-digest')) !== null) {
            if (! preg_match('/^[0-9a-f]{64}$/D', $digest)) {
                throw new GamInteractiveReportException('INVALID_EXPECTED_DIGEST');
            }
            $expected['ordered_sha256'] = $digest;
        }
        foreach ($this->option('expect-sum') as $sum) {
            [$name, $amount] = array_pad(explode('=', $sum, 2), 2, '');
            if (! in_array($name, GamInteractiveReportRunner::COUNTERS, true) || isset($expected['counter_sums.'.$name])) {
                throw new GamInteractiveReportException('INVALID_EXPECTED_COUNTER');
            }
            $expected['counter_sums.'.$name] = $this->countValue($amount);
        }

        return $expected;
    }

    private function countValue(string $raw): int
    {
        if (! ctype_digit($raw) || (string) (int) $raw !== $raw) {
            throw new GamInteractiveReportException('INVALID_EXPECTED_COUNT');
        }

        return (int) $raw;
    }
}
