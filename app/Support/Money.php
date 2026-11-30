<?php

namespace App\Support;

use InvalidArgumentException;

final class Money
{
    public static function formatMinor(int $minor): string
    {
        $raw = (string) $minor;
        $negative = str_starts_with($raw, '-');
        $digits = ltrim($raw, '-');
        $digits = str_pad($digits, 3, '0', STR_PAD_LEFT);
        $whole = ltrim(substr($digits, 0, -2), '0');
        $whole = $whole === '' ? '0' : $whole;
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $fraction = substr($digits, -2);

        return ($negative ? '-' : '').$whole.'.'.$fraction;
    }

    /** Short display form: "$1,284.50" for US dollars, "EUR 1,284.50" otherwise. */
    public static function display(int $minor, string $currency = 'USD'): string
    {
        $currency = strtoupper($currency);
        $amount = self::formatMinor($minor);
        if ($currency !== 'USD') {
            return $currency.' '.$amount;
        }

        return str_starts_with($amount, '-') ? '-$'.substr($amount, 1) : '$'.$amount;
    }

    /** Compact count: 950, 12.4K, 3.2M. */
    public static function compactCount(int $value): string
    {
        $abs = abs($value);
        foreach ([[1_000_000_000, 'B'], [1_000_000, 'M'], [1_000, 'K']] as [$size, $suffix]) {
            if ($abs >= $size) {
                $scaled = $value / $size;
                $text = number_format($scaled, abs($scaled) >= 100 ? 0 : 1, '.', '');
                // Only drop a ".0" decimal; zeros in the whole number are significant.
                if (str_contains($text, '.')) {
                    $text = rtrim(rtrim($text, '0'), '.');
                }

                return $text.$suffix;
            }
        }

        return number_format($value);
    }

    public static function decimalToMinor(string|int $value): int
    {
        $normalized = trim((string) $value);
        if (! preg_match('/^(?<sign>-?)(?<whole>\d+)(?:\.(?<fraction>\d{1,2}))?$/', $normalized, $matches)) {
            throw new InvalidArgumentException('Money must be a decimal value with no more than two fractional digits.');
        }

        $whole = (int) $matches['whole'];
        $fraction = str_pad((string) ($matches['fraction'] ?? ''), 2, '0');
        $minor = ($whole * 100) + (int) $fraction;

        return ($matches['sign'] ?? '') === '-' ? -$minor : $minor;
    }
}
