<?php

namespace App\Services\Gam;

use App\Models\GamConnection;
use App\Services\Gam\Exceptions\GamTransportException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Check an existing Interactive report without changing its definition,
 * importing financial data or guessing a mapping from SOAP SavedQuery IDs.
 *
 * https://developers.google.com/ad-manager/api/reports
 */
final class GamInteractiveReportRunner
{
    /** Only additive integer counts. Money, rates and other values stay in the ordered digest. */
    public const COUNTERS = [
        'IMPRESSIONS', 'CLICKS', 'AD_SERVER_IMPRESSIONS', 'AD_SERVER_CLICKS',
        'AD_EXCHANGE_IMPRESSIONS', 'AD_EXCHANGE_CLICKS', 'ADSENSE_IMPRESSIONS', 'ADSENSE_CLICKS',
    ];

    public function __construct(
        private readonly GamConnectorManager $connectors,
        private readonly GamOAuthTokenProvider $tokens,
    ) {}

    public function run(GamConnection $connection, string $reportId, bool $execute = false): array
    {
        if (! $connection->is_enabled || $connection->trashed() || ! in_array($connection->driver, ['HYBRID', 'REST'], true)
            || ! preg_match('/^[1-9][0-9]*$/D', (string) $connection->network_code)
            || ! preg_match('/^[1-9][0-9]*$/D', $reportId)) {
            throw new GamInteractiveReportException('INVALID_CONNECTION_OR_REPORT');
        }
        try {
            GamRestConnector::baseUrl();
        } catch (GamTransportException) {
            throw new GamInteractiveReportException('INVALID_REST_ENDPOINT');
        }
        if (! $execute) {
            return ['status' => 'DRY_RUN', 'source' => 'INTERACTIVE_REPORT'];
        }

        $name = "networks/{$connection->network_code}/reports/{$reportId}";
        $definition = $this->definition($connection, $name);
        $start = $this->connectors->for($connection)->runReport(['name' => $name], ['dry_run' => false, 'max_attempts' => 1]);
        if (! $start->success || $start->dryRun || $start->duplicate) {
            throw new GamInteractiveReportException('REPORT_START_FAILED');
        }

        // Bound the entire read loop independently of the request timeout.
        $deadline = hrtime(true) + 300_000_000_000;
        $result = $this->waitForResult($connection, $name, $start->data, $deadline);
        $summary = $this->summarize($connection, $result, $definition, $deadline);
        if ($this->definition($connection, $name) !== $definition) {
            throw new GamInteractiveReportException('REPORT_DEFINITION_CHANGED');
        }

        return ['status' => 'COMPLETED', 'source' => 'INTERACTIVE_REPORT'] + $summary;
    }

    public function compareRows(GamConnection $connection, string $name, array $operation, string $day, callable $accept): void
    {
        if (! preg_match('~^networks/[1-9][0-9]*/reports/[1-9][0-9]*$~D', $name)
            || ! str_starts_with($name, "networks/{$connection->network_code}/reports/")) {
            throw new GamInteractiveReportException('REPORT_MISMATCH');
        }
        $definition = $this->definition($connection, $name);
        $expected = GamRestConnector::comparisonRequest($connection)['body']['reportDefinition'];
        $definition['timeZoneSource'] ??= 'PUBLISHER';
        $definition['reportType'] ??= 'HISTORICAL';
        foreach ($expected as $field => $value) {
            if (($definition[$field] ?? null) !== $value) throw new GamInteractiveReportException('COMPARISON_SCHEMA_CHANGED');
        }
        foreach (['filters', 'flags', 'timeZone', 'comparisonDateRange', 'customDimensionKeyIds'] as $field) {
            if (! empty($definition[$field])) throw new GamInteractiveReportException('COMPARISON_SCOPE_CHANGED');
        }
        $deadline = hrtime(true) + 25_000_000_000;
        $result = $this->waitForResult($connection, $name, $operation, $deadline);
        $summary = $this->summarize($connection, $result, $definition, $deadline, $accept);
        if ($summary['range'] !== ['from' => $day, 'to' => $day]) throw new GamInteractiveReportException('REPORT_RANGE_MISMATCH');
        $after = $this->definition($connection, $name);
        $after['timeZoneSource'] ??= 'PUBLISHER';
        $after['reportType'] ??= 'HISTORICAL';
        if ($after !== $definition) throw new GamInteractiveReportException('REPORT_DEFINITION_CHANGED');
    }

    private function definition(GamConnection $connection, string $name): array
    {
        $report = $this->read($connection, $name);
        $definition = $report['reportDefinition'] ?? null;
        if (($report['name'] ?? null) !== $name || ! is_array($definition)
            || ! is_array($definition['dateRange'] ?? null) || empty($definition['metrics'])
            || ! is_array($definition['metrics']) || ! array_is_list($definition['metrics'])
            || ! is_array($definition['dimensions'] ?? []) || ! array_is_list($definition['dimensions'] ?? [])
            || ! empty($definition['comparisonDateRange'])) {
            throw new GamInteractiveReportException('UNSUPPORTED_REPORT_DEFINITION');
        }
        foreach (array_merge($definition['dimensions'] ?? [], $definition['metrics']) as $column) {
            if (! is_string($column) || ! preg_match('/^[A-Z][A-Z0-9_]*$/D', $column)) {
                throw new GamInteractiveReportException('INVALID_COLUMN');
            }
        }
        if (count(array_unique($definition['metrics'])) !== count($definition['metrics'])) {
            throw new GamInteractiveReportException('AMBIGUOUS_METRICS');
        }

        // Google may return JSON object properties in a different order.
        return $this->canonical($definition);
    }

    private function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->canonical($value);
            }
        }

        return $data;
    }

    private function waitForResult(GamConnection $connection, string $report, array $operation, int $deadline): string
    {
        $name = $operation['name'] ?? null;
        if (! is_string($name) || ! preg_match("~^networks/{$connection->network_code}/operations/reports/runs/[A-Za-z0-9_-]+$~D", $name)) {
            throw new GamInteractiveReportException('INVALID_OPERATION');
        }

        for ($attempt = 0; $attempt <= 30; $attempt++) {
            if (($operation['name'] ?? null) !== $name || data_get($operation, 'metadata.report', $report) !== $report
                || ! is_bool($operation['done'] ?? false)) {
                throw new GamInteractiveReportException('OPERATION_MISMATCH');
            }
            if (isset($operation['error'])) {
                throw new GamInteractiveReportException('REPORT_FAILED');
            }
            if ($operation['done'] ?? false) {
                $result = data_get($operation, 'response.reportResult');
                if (! is_string($result) || ! preg_match("~^{$report}/results/[A-Za-z0-9_-]+$~D", $result)) {
                    throw new GamInteractiveReportException('RESULT_MISMATCH');
                }

                return $result;
            }
            if ($attempt === 30 || hrtime(true) >= $deadline) {
                break;
            }
            Sleep::for(min(5, 1 + $attempt))->seconds();
            $operation = $this->read($connection, $name);
        }

        throw new GamInteractiveReportException('REPORT_TIMEOUT');
    }

    private function summarize(GamConnection $connection, string $result, array $definition, int $deadline, ?callable $accept = null): array
    {
        $digest = hash_init('sha256');
        $indexes = array_intersect($definition['metrics'], self::COUNTERS);
        $totals = array_fill_keys($indexes, 0);
        $seenTokens = [];
        $query = ['pageSize' => 1000];
        $count = 0;
        $pages = 0;

        do {
            if (hrtime(true) >= $deadline) {
                throw new GamInteractiveReportException('REPORT_TIMEOUT');
            }
            if (++$pages > 1000) {
                throw new GamInteractiveReportException('PAGE_LIMIT_REACHED');
            }
            $page = $this->read($connection, $result.':fetchRows', $query);
            if ($pages === 1) {
                $total = $page['totalRowCount'] ?? null;
                if (! is_int($total) || $total < 0) {
                    throw new GamInteractiveReportException('MISSING_ROW_COUNT');
                }
                $range = $this->range($page['dateRanges'] ?? null);
                if (isset($definition['dateRange']['fixed']) && $range !== $this->range([$definition['dateRange']['fixed']])) {
                    throw new GamInteractiveReportException('REPORT_RANGE_MISMATCH');
                }
                hash_update($digest, json_encode([$definition, $range], JSON_THROW_ON_ERROR)."\n");
            }
            if ((array_key_exists('totalRowCount', $page) && $page['totalRowCount'] !== $total)
                || (array_key_exists('dateRanges', $page) && $this->range($page['dateRanges']) !== $range)
                || ! empty($page['comparisonDateRanges'])) {
                throw new GamInteractiveReportException('INCONSISTENT_PAGE');
            }
            $rows = array_key_exists('rows', $page) ? $page['rows'] : [];
            if (! is_array($rows) || ! array_is_list($rows) || count($rows) > $query['pageSize']) {
                throw new GamInteractiveReportException('INVALID_REPORT_PAGE');
            }
            foreach ($rows as $row) {
                $dimensions = $row['dimensionValues'] ?? [];
                $groups = $row['metricValueGroups'] ?? null;
                $primary = $groups[0]['primaryValues'] ?? null;
                if (! is_array($dimensions) || ! array_is_list($dimensions) || count($dimensions) !== count($definition['dimensions'] ?? [])
                    || ! is_array($groups) || count($groups) !== 1 || ! is_array($primary)
                    || ! array_is_list($primary) || count($primary) !== count($definition['metrics'])) {
                    throw new GamInteractiveReportException('INVALID_ROW_SHAPE');
                }
                foreach (array_merge($dimensions, $primary) as $value) {
                    if (! is_array($value) || count($value) !== 1 || current($value) === null
                        || ! in_array(array_key_first($value), ['intValue', 'doubleValue', 'stringValue', 'boolValue',
                            'bytesValue', 'intListValue', 'doubleListValue', 'stringListValue'], true)) {
                        throw new GamInteractiveReportException('MISSING_REPORT_VALUE');
                    }
                }
                foreach ($indexes as $index => $metric) {
                    $raw = $primary[$index]['intValue'] ?? null;
                    if (! is_string($raw) || ! preg_match('/^(0|[1-9][0-9]*)$/D', $raw)
                        || (string) (int) $raw !== $raw || (int) $raw > PHP_INT_MAX - $totals[$metric]) {
                        throw new GamInteractiveReportException('INVALID_COUNTER');
                    }
                    $totals[$metric] += (int) $raw;
                }
                hash_update($digest, json_encode([$dimensions, $primary], JSON_THROW_ON_ERROR)."\n");
                if ($accept) $accept($dimensions, $primary);
                $count++;
            }

            $token = array_key_exists('nextPageToken', $page) ? $page['nextPageToken'] : '';
            if (! is_string($token) || strlen($token) > 8192 || isset($seenTokens[$token]) || $count > $total) {
                throw new GamInteractiveReportException('INVALID_PAGINATION');
            }
            $seenTokens[$token] = true;
            $query['pageToken'] = $token;
        } while ($token !== '');

        if ($count !== $total) {
            throw new GamInteractiveReportException('INCOMPLETE_REPORT');
        }

        // An empty result gives no evidence for a zero counter.
        return [
            'range' => $range, 'rows' => $count, 'pages' => $pages,
            'counter_sums' => $count ? $totals : [], 'ordered_sha256' => hash_final($digest),
        ];
    }

    private function range(mixed $ranges): array
    {
        if (! is_array($ranges) || count($ranges) !== 1 || ! is_array($ranges[0] ?? null)) {
            throw new GamInteractiveReportException('SINGLE_RANGE_REQUIRED');
        }
        $range = [];
        foreach (['startDate' => 'from', 'endDate' => 'to'] as $key => $label) {
            $date = $ranges[0][$key] ?? [];
            if (! is_int($date['month'] ?? null) || ! is_int($date['day'] ?? null) || ! is_int($date['year'] ?? null)
                || ! checkdate($date['month'], $date['day'], $date['year'])) {
                throw new GamInteractiveReportException('INVALID_REPORT_DATE');
            }
            $range[$label] = sprintf('%04d-%02d-%02d', $date['year'], $date['month'], $date['day']);
        }
        if ($range['from'] > $range['to']) {
            throw new GamInteractiveReportException('INVALID_REPORT_DATE');
        }

        return $range;
    }

    private function read(GamConnection $connection, string $path, array $query = []): array
    {
        $token = $this->tokens->accessToken($connection);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(5)
                    ->timeout(max(1, min(30, (int) config('gam.rest.timeout'))))
                    ->get(GamRestConnector::baseUrl().'/'.$path, $query);
                if ($response->successful()) {
                    $body = $response->json();
                    if (! is_array($body) || array_is_list($body)) {
                        throw new GamInteractiveReportException('INVALID_REPORT_RESPONSE');
                    }

                    return $body;
                }
                if ($response->status() !== 429 && ! $response->serverError()) {
                    throw new GamInteractiveReportException('REPORT_HTTP_'.$response->status());
                }
            } catch (ConnectionException) {
                // Only GETs may be replayed. Never repeat the report start.
            }
            if ($attempt < 2) {
                Sleep::for(1 << $attempt)->seconds();
            }
        }

        throw new GamInteractiveReportException('REPORT_READ_FAILED');
    }
}
