<?php

namespace App\Services\Sites;

use InvalidArgumentException;

final class RegistrableDomain
{
    public static function forHost(string $host): string
    {
        static $rules;
        $rules ??= array_flip(file(resource_path('domains/public-suffixes.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $labels = explode('.', $host);
        $suffix = 1;
        foreach ($labels as $i => $label) {
            $tail = implode('.', array_slice($labels, $i));
            $length = count($labels) - $i;
            if (isset($rules['!'.$tail])) {
                $suffix = $length - 1;
                break;
            }
            if (isset($rules[$tail])) {
                $suffix = max($suffix, $length);
            }
            if ($i > 0 && isset($rules['*.'.$tail])) {
                $suffix = max($suffix, $length + 1);
            }
        }
        if (count($labels) <= $suffix) {
            throw new InvalidArgumentException('The site must include a domain above its public suffix.');
        }

        return implode('.', array_slice($labels, -($suffix + 1)));
    }
}
