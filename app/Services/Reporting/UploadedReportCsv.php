<?php

namespace App\Services\Reporting;

use Illuminate\Validation\ValidationException;

/** Validate the entire upload before either importer can persist any part of it. */
final class UploadedReportCsv
{
    // A quote starts a field or is doubled inside a quoted field. Otherwise
    // stray quotes in separate records could join them into one valid width.
    private const FIELD = '(?:[ \t]*"(?:[^"]++|"")*+"[ \t]*|[^",\r\n]*+)';

    private const REVENUE = ['gross_revenue_minor', 'revenue_minor', 'revenue', 'earnings', 'ad_server_cpm_and_cpc_revenue'];

    private const OTHER_MONEY = [
        'demand_partner_deductions_minor', 'invalid_traffic_adjustments_minor', 'ivt_adjustments_minor',
        'other_adjustments_minor', 'spend_minor', 'remaining_budget_minor',
    ];

    /** @return list<array<string, string>> */
    public static function read(string $path, bool $requireRevenue, bool $demand = false): array
    {
        $stream = fopen($path, 'rb');
        if (! $stream) {
            self::reject('Could not open the CSV report.');
        }

        try {
            // Strip a BOM before parsing, including when the first header is quoted.
            if (fread($stream, 3) !== "\xEF\xBB\xBF") {
                rewind($stream);
            }
            $headers = null;
            $rows = [];
            $line = 0;
            while (($record = fgets($stream)) !== false) {
                $start = ++$line;
                if (trim($record) === '') {
                    continue;
                }

                // A CSV decoder can silently consume the remaining file when a
                // quote never closes. Count doubled quotes in pairs and preserve
                // genuine line breaks inside quoted fields.
                $quotes = substr_count($record, '"');
                while ($quotes % 2 !== 0) {
                    $next = fgets($stream);
                    if ($next === false) {
                        self::reject("CSV row {$start} has an unclosed quoted field.");
                    }
                    ++$line;
                    $record .= $next;
                    $quotes += substr_count($next, '"');
                }
                if (! mb_check_encoding($record, 'UTF-8') || str_contains($record, "\0")) {
                    self::reject("CSV row {$start} is not valid UTF-8 text.");
                }
                if ($quotes && ! preg_match('/^'.self::FIELD.'(?:,'.self::FIELD.')*+$/D', rtrim($record, "\r\n"))) {
                    self::reject("CSV row {$start} has a misplaced quote.");
                }
                $values = str_getcsv($record, escape: '');
                if ($headers === null) {
                    $headers = array_map(static fn ($name) => strtolower(trim((string) $name)), $values);
                    if (in_array('', $headers, true) || count(array_unique($headers)) !== count($headers)) {
                        self::reject("CSV row {$start} must have unique, non-empty column names.");
                    }
                    if ($requireRevenue && ! array_intersect(self::REVENUE, $headers)) {
                        self::reject("CSV row {$start} requires a revenue column such as revenue or revenue_minor.");
                    }
                    if (count(array_intersect(self::REVENUE, $headers)) > 1) {
                        self::reject("CSV row {$start} has multiple revenue columns. Keep one amount per record.");
                    }
                    if (! $demand && count(array_intersect(['ivt_adjustments_minor', 'invalid_traffic_adjustments_minor'], $headers)) > 1) {
                        self::reject("CSV row {$start} has multiple invalid traffic adjustment columns.");
                    }

                    continue;
                }

                if (count($values) !== count($headers)) {
                    self::reject("CSV row {$start} has ".count($values).' columns. Expected '.count($headers).'.');
                }
                $row = array_combine($headers, $values);
                self::validateRow($row, $start, $demand);
                $rows[] = $row;
            }
            if (! feof($stream)) {
                self::reject('Could not read the entire CSV file.');
            }
            if ($rows === []) {
                self::reject('The CSV report needs a header and at least one data row.');
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    private static function validateRow(array &$row, int $line, bool $demand): void
    {
        $date = $demand
            ? ($row['date'] ?? $row['day'] ?? $row['report_date'] ?? '')
            : ($row['date'] ?? $row['report_date'] ?? $row['day'] ?? '');
        if (! $demand && ! isset($row['hour']) && ! isset($row['report_hour']) && isset($row['date_hour'])) {
            $date = $row['date_hour'];
        }
        $parsed = date_parse($date);
        if ($parsed['error_count'] || $parsed['warning_count'] || ! $parsed['year'] || ! $parsed['month']
            || ! $parsed['day'] || isset($parsed['relative']) || strtotime($date) === false) {
            self::reject("CSV row {$line} needs a valid calendar date.");
        }

        foreach (self::REVENUE as $field) {
            if (! isset($row[$field])) {
                continue;
            }
            $minor = self::minorUnits($row[$field], str_ends_with($field, '_minor'), $demand);
            if ($minor === null || ($demand && $minor < 0)) {
                self::reject("CSV row {$line} needs a valid {$field} value. Use 0 for zero revenue.");
            }
            // Feed exact integer cents to both importers, bypassing the legacy
            // floating-point conversion used by other, non-upload connectors.
            $row[$demand ? 'revenue_minor' : 'gross_revenue_minor'] = (string) $minor;
            break;
        }
        if (! $demand) {
            foreach (self::OTHER_MONEY as $field) {
                if (isset($row[$field]) && trim($row[$field]) !== '' && self::minorUnits($row[$field], true) === null) {
                    self::reject("CSV row {$line} needs an integer {$field} value.");
                }
            }
        }
    }

    private static function minorUnits(string $input, bool $minor, bool $demand = false): ?int
    {
        $amount = trim($input);
        if (! $minor) {
            $amount = preg_replace('/^([+-]?)(?:[$€£]|EGP)\s*|\s*(?:[$€£]|EGP)$/u', '$1', $amount, 1);
        }
        $pattern = $minor
            ? '/^[+-]?(?:\d+|\d{1,3}(?:[, ]\d{3})+)$/D'
            : '/^[+-]?(?:(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d*)?|\.\d+)$/D';
        if (! preg_match($pattern, $amount)) {
            return null;
        }

        // Demand's established integer-only fallback uses minor units. Decimal
        // amounts round half away from zero, preserving the existing cent rule.
        $minor = $minor || ($demand && ! str_contains($amount, '.'));
        $parts = explode('.', str_replace([',', ' '], '', ltrim($amount, '+-')));
        $fraction = ($parts[1] ?? '').'000';
        $digits = ltrim($parts[0].($minor ? '' : substr($fraction, 0, 2)), '0');
        // RevenueCalculator multiplies minor units by up to 10,000 basis points.
        $maximum = intdiv(PHP_INT_MAX, 10000);
        if (strlen($digits) > strlen((string) $maximum)) {
            return null;
        }
        $value = (int) $digits + (int) (! $minor && $fraction[2] >= '5');

        return $value > $maximum ? null : (str_starts_with($amount, '-') ? -$value : $value);
    }

    private static function reject(string $message): never
    {
        throw ValidationException::withMessages(['report' => $message.' No rows imported.']);
    }
}
