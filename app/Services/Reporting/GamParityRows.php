<?php

namespace App\Services\Reporting;

use App\Services\Gam\GamInteractiveReportException as Invalid;

/** One network and one completed publisher day. Keep original REST precision alongside the integer comparison. */
final class GamParityRows
{
    private array $rows = [];

    private array $decimalUsd = [];

    private array $issues = [];
    private array $blocked = [];
    private int $seen = 0;

    public function diagnostics(): array
    {
        return ['received' => $this->seen, 'units' => count($this->rows), 'issues' => $this->issues];
    }

    private function reject(string $code, string $unit, string $host): void
    {
        $this->issues[$code] = ($this->issues[$code] ?? 0) + 1;
        if ($unit !== '' && $host !== '') $this->blocked[$unit][$host] = true;
    }

    public function captureRest(array $dimensions, array $metrics): void
    {
        $this->seen++;
        $unit = $dimensions[0]['intValue'] ?? $dimensions[0]['stringValue'] ?? '';
        $host = $dimensions[1]['stringValue'] ?? '';
        $unit = is_int($unit) || is_string($unit) ? (string) $unit : '';
        $host = is_string($host) ? GamSiteHostnames::normalize($host) : '';
        if (! preg_match('/^[1-9][0-9]*$/D', $unit) || $host === '') {
            $kind = ! preg_match('/^[1-9][0-9]*$/D', $unit) ? 'UNIT' : 'SITE';
            $field = $dimensions[$kind === 'UNIT' ? 0 : 1] ?? [];
            $type = is_array($field) ? array_key_first($field) : null;
            $this->reject($kind.'_'.(in_array($type, ['intValue','stringValue','intListValue','doubleValue'], true) ? $type : 'UNKNOWN'), $unit, $host);
            return;
        }
        try {
            $this->rest($dimensions, $metrics);
        } catch (Invalid $e) {
            $this->reject($e->getMessage(), $unit, $host);
        }
    }

    public function rest(array $dimensions, array $metrics): void
    {
        $values = [];
        foreach ($metrics as $i => $value) {
            $raw = $value['intValue'] ?? null;
            if ($i === 4 && isset($value['doubleValue'])) {
                $amount = $value['doubleValue'];
                if (! is_float($amount) && ! is_int($amount)) throw new Invalid('REST_MONEY_TYPE');
                if (! is_finite($amount) || abs($amount) >= 1_000_000_000) throw new Invalid('REST_MONEY_RANGE');
                // CSV_DUMP is integral micros. Keep the original value independently
                // so rounding cannot hide a difference or change a ledger cent.
                $raw = number_format($amount, 6, '.', '');
                $raw = str_replace('.', '', $raw);
            }
            $values[] = $raw;
        }
        $unit = (string) ($dimensions[0]['intValue'] ?? $dimensions[0]['stringValue'] ?? '');
        $host = GamSiteHostnames::normalize($dimensions[1]['stringValue'] ?? '');
        $this->add($unit, $host, $values);
        if (isset($amount)) $this->decimalUsd[$unit][$host] = $amount;
    }

    public function soap(string $csv, string $day, string $currency, ?string $confirmed): void
    {
        $stream = fopen('php://temp', 'w+');
        try {
            fwrite($stream, $csv);
            rewind($stream);
            $headers = fgetcsv($stream, escape: '') ?: [];
            $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', $headers[0] ?? '');
            $columns = array_map(fn ($column) => 'Column.'.$column, array_keys(SiteGamReportMetrics::COLUMNS));
            if (count(array_unique($headers)) !== count($headers)
                || array_diff(['Dimension.DATE', 'Dimension.AD_UNIT_ID', 'Dimension.SITE_NAME', ...$columns], $headers)) {
                throw new Invalid('SOAP_SCHEMA');
            }
            while (($data = fgetcsv($stream, escape: '')) !== false) {
                if ($data === [null]) continue;
                $this->seen++;
                if (count($data) !== count($headers)) throw new Invalid('SOAP_INCOMPLETE');
                $row = array_combine($headers, $data);
                if ($row['Dimension.DATE'] !== $day) throw new Invalid('SOAP_DAY');
                $values = array_map(fn ($column) => $row[$column], $columns);
                $unit = (string) $row['Dimension.AD_UNIT_ID'];
                $host = GamSiteHostnames::normalize((string) $row['Dimension.SITE_NAME']);
                if (! preg_match('/^[1-9][0-9]*$/D', $unit) || $host === '') {
                    $this->reject($host === '' ? 'SITE_EMPTY' : 'UNIT_INVALID', $unit, $host);
                    continue;
                }
                try {
                    $values[4] = (string) (new GamReportMoneyParser)->parse($values[4], 'USD', $currency, $confirmed);
                    $this->add($unit, $host, $values);
                } catch (Invalid $e) {
                    $this->reject($e->getMessage(), $unit, $host);
                } catch (\RuntimeException) {
                    $this->reject('UNPROVEN_MONEY', $unit, $host);
                }
            }
        } finally {
            fclose($stream);
        }
    }

    private function add(string $unit, string $host, array $values): void
    {
        $host = GamSiteHostnames::normalize($host);
        if (! preg_match('/^[0-9]+$/D', $unit) || $host === '' || count($values) !== 7) throw new Invalid('ROW_SHAPE');
        if (isset($this->rows[$unit][$host])) throw new Invalid('DUPLICATE_UNIT_SITE');
        foreach ($values as $i => $n) {
            if (! is_string($n) || ! preg_match($i === 4 ? '/^-?\d{1,15}$/D' : '/^\d{1,15}$/D', $n)) {
                throw new Invalid('INVALID_METRIC_'.$i);
            }
        }
        $this->rows[$unit][$host] = array_combine(array_values(SiteGamReportMetrics::COLUMNS), array_map('intval', $values));
    }

    public function compare(self $rest, string $unit, string $host, string $day, array $windows): array
    {
        $aliases = [$host];
        $alternate = GamSiteHostnames::counterpart($host);
        if (GamSiteHostnames::matches($alternate, $host, $day, $windows)) $aliases[] = $alternate;
        $diff = [];
        $found = false;
        $precision = [];
        $missing = false;
        $soapMicros = $restMicros = 0;
        $restUsd = 0.0;
        $evidence = [];
        foreach ($aliases as $label) {
            if (isset($this->blocked[$unit][$label]) || isset($rest->blocked[$unit][$label])) {
                return ['status' => 'INVALID ROW', 'details' => 'Ambiguous or invalid metrics for '.$label];
            }
            $a = $this->rows[$unit][$label] ?? null;
            $b = $rest->rows[$unit][$label] ?? null;
            if ($a === null && $b === null) continue;
            $found = true;
            $evidence[] = $label.' SOAP ['.($a === null ? 'absent' : implode(', ', $a)).'] REST ['.($b === null ? 'absent' : implode(', ', $b)).']';
            if ($a === null || $b === null) {
                $missing = true;
                $diff[] = $label.($a === null ? ' missing SOAP' : ' missing REST');
                continue;
            }
            $soapMicros += $a['revenue_micros'];
            $restMicros += $b['revenue_micros'];
            $amount = $rest->decimalUsd[$unit][$label] ?? ($b['revenue_micros'] / 1000000);
            $restUsd += $amount;
            if ((float) $amount !== (float) ($b['revenue_micros'] / 1000000)) {
                $precision[] = $label.' REST USD '.json_encode($amount, JSON_THROW_ON_ERROR);
            }
            foreach ($a as $metric => $value) {
                if ($value !== $b[$metric]) $diff[] = "$label $metric $value / ".$b[$metric];
            }
            if ($a['active_view_viewable_impressions'] > $a['active_view_measurable_impressions']) $diff[] = 'Invalid Active View';
        }
        $cents = static fn (int $n): int => ($n < 0 ? -1 : 1) * intdiv(abs($n) + 5000, 10000);
        if ($found && ! $missing) {
            $a = $cents($soapMicros);
            $b = $cents($restMicros);
            $raw = (int) round($restUsd * 100, 0, PHP_ROUND_HALF_UP);
            if ($a !== $b || $a !== $raw) $diff[] = "USD cents (SOAP / REST micros / REST raw) $a / $b / $raw";
        }
        if (! $found) {
            $diff[] = 'Other labels for unit (SOAP / REST) '.count($this->rows[$unit] ?? []).' / '.count($rest->rows[$unit] ?? []);
        }
        return [
            'status' => ! $found ? 'NO ROW ON EITHER' : ($diff ? 'DIFFERENCE' : ($precision ? 'SUBMICRO' : 'MATCH')),
            'details' => implode(', ', [...$diff, ...$precision]),
            'evidence' => implode(' · ', $evidence),
        ];
    }
}
