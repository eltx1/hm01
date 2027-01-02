<?php

namespace App\Services\Reporting;

use App\Services\Gam\GamInteractiveReportException as Invalid;

/** One network and one completed publisher day. Integer micros only. */
final class GamParityRows
{
    private array $rows = [];

    public function rest(array $dimensions, array $metrics): void
    {
        $values = [];
        foreach ($metrics as $i => $value) {
            $raw = $value['intValue'] ?? null;
            if ($i === 4 && isset($value['doubleValue'])) {
                $amount = $value['doubleValue'];
                if (! is_float($amount) && ! is_int($amount)) throw new Invalid('REST_MONEY_TYPE');
                $raw = number_format($amount, 6, '.', '');
                if ((float) $raw !== (float) $amount) throw new Invalid('REST_MONEY_PRECISION');
                $raw = str_replace('.', '', $raw);
            }
            $values[] = $raw;
        }
        $this->add($dimensions[0]['intValue'] ?? '', $dimensions[1]['stringValue'] ?? '', $values);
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
                if (count($data) !== count($headers)) throw new Invalid('SOAP_INCOMPLETE');
                $row = array_combine($headers, $data);
                if ($row['Dimension.DATE'] !== $day) throw new Invalid('SOAP_DAY');
                $values = array_map(fn ($column) => $row[$column], $columns);
                $values[4] = (string) (new GamReportMoneyParser)->parse($values[4], 'USD', $currency, $confirmed);
                $this->add($row['Dimension.AD_UNIT_ID'], $row['Dimension.SITE_NAME'], $values);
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
        foreach ($aliases as $label) {
            $a = $this->rows[$unit][$label] ?? null;
            $b = $rest->rows[$unit][$label] ?? null;
            if ($a === null && $b === null) continue;
            $found = true;
            if ($a === null || $b === null) {
                $diff[] = $label.($a === null ? ' missing SOAP' : ' missing REST');
                continue;
            }
            foreach ($a as $metric => $value) {
                if ($value !== $b[$metric]) $diff[] = "$label $metric $value / ".$b[$metric];
            }
            if ($a['active_view_viewable_impressions'] > $a['active_view_measurable_impressions']) $diff[] = 'Invalid Active View';
        }
        return ['status' => ! $found ? 'NO ROW ON EITHER' : ($diff ? 'DIFFERENCE' : 'MATCH'), 'details' => implode(', ', $diff)];
    }
}
