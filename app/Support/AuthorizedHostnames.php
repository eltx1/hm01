<?php

namespace App\Support;

/**
 * A website is served with and without "www." interchangeably, so an
 * authorized domain always authorizes its www counterpart:
 * example.com <-> www.example.com. Both names belong to the same owner, so no
 * other host is authorized; other subdomains still need to be added explicitly.
 */
final class AuthorizedHostnames
{
    /**
     * @param  iterable<mixed>  $domains
     * @return list<string>
     */
    public static function expand(iterable $domains): array
    {
        $hosts = [];
        foreach ($domains as $domain) {
            $host = self::normalize((string) $domain);
            if ($host === '') continue;
            $hosts[] = $host;
            $counterpart = self::counterpart($host);
            if ($counterpart !== null) $hosts[] = $counterpart;
        }

        return array_values(array_unique($hosts));
    }

    public static function normalize(string $domain): string
    {
        $host = strtolower(trim($domain));
        $host = (string) preg_replace('#^https?://#i', '', $host);
        $host = explode('/', $host)[0];
        $host = explode(':', $host)[0];

        return rtrim($host, '.');
    }

    private static function counterpart(string $host): ?string
    {
        if (str_starts_with($host, 'www.')) {
            $apex = substr($host, 4);

            return str_contains($apex, '.') ? $apex : null;
        }

        return str_contains($host, '.') ? 'www.'.$host : null;
    }
}
