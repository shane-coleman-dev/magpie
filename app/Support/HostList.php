<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Config lists of hostnames ("jobleads.com,flexjobs.com") and matching a
 * URL against them: the host itself or any subdomain of it.
 */
final class HostList
{
    /**
     * @return array<int, string> lowercase, trimmed, no blanks; the config value may be an array or a comma-separated string
     */
    public static function fromConfig(string $key): array
    {
        $hosts = config($key);
        $hosts = is_array($hosts) ? $hosts : explode(',', (string) $hosts);

        return array_values(array_filter(array_map(fn ($host) => strtolower(trim((string) $host)), $hosts)));
    }

    /**
     * The listed host this URL is on (subdomains included), or null.
     *
     * @param  array<int, string>  $hosts  as from fromConfig()
     */
    public static function match(?string $url, array $hosts): ?string
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));

        foreach ($hosts as $listed) {
            if ($host === $listed || str_ends_with($host, '.'.$listed)) {
                return $listed;
            }
        }

        return null;
    }
}
