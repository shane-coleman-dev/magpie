<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use Illuminate\Support\Str;

/**
 * Shared by the per-company ATS drivers (Greenhouse, Lever, Ashby): the
 * company's name, and turning a careers-page link someone pastes into
 * the API URL Magpie reads.
 */
final class CompanyBoard
{
    /**
     * Careers-page host => [adapter, API URL template].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const BOARD_PAGES = [
        'boards.greenhouse.io' => ['greenhouse', 'https://boards-api.greenhouse.io/v1/boards/%s/jobs?content=true'],
        'job-boards.greenhouse.io' => ['greenhouse', 'https://boards-api.greenhouse.io/v1/boards/%s/jobs?content=true'],
        'jobs.lever.co' => ['lever', 'https://api.lever.co/v0/postings/%s?mode=json'],
        'jobs.ashbyhq.com' => ['ashby', 'https://api.ashbyhq.com/posting-api/job-board/%s?includeCompensation=true'],
    ];

    /**
     * site.config.company if set, else the board's slug from the URL
     * ("acme-corp" -> "Acme Corp"), else the site's name.
     */
    public static function companyName(Site $site): ?string
    {
        $configured = trim((string) ($site->config['company'] ?? ''));
        if ($configured !== '') {
            return $configured;
        }

        $slug = self::slug($site->url);

        return $slug !== null ? Str::headline($slug) : ($site->name ?: null);
    }

    public static function workplace(mixed $type): ?string
    {
        $type = strtolower(str_replace(['-', '_', ' '], '', (string) $type));

        return match ($type) {
            'remote' => 'remote',
            'hybrid' => 'hybrid',
            'onsite', 'inoffice', 'inperson' => 'onsite',
            default => null,
        };
    }

    /**
     * The API URL for a pasted careers-page link (boards.greenhouse.io/acme,
     * jobs.lever.co/acme, jobs.ashbyhq.com/acme), or null.
     *
     * @return array{adapter: string, url: string}|null
     */
    public static function apiUrlFor(string $url): ?array
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        $slug = explode('/', $path)[0];

        if (! isset(self::BOARD_PAGES[$host]) || ! preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
            return null;
        }

        [$adapter, $template] = self::BOARD_PAGES[$host];

        return ['adapter' => $adapter, 'url' => sprintf($template, $slug)];
    }

    private static function slug(string $url): ?string
    {
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');

        $slug = match (true) {
            (bool) preg_match('#^v1/boards/([^/]+)#', $path, $m) => $m[1],
            (bool) preg_match('#^v0/postings/([^/]+)#', $path, $m) => $m[1],
            (bool) preg_match('#^posting-api/job-board/([^/]+)#', $path, $m) => $m[1],
            default => null,
        };

        return $slug !== null ? urldecode($slug) : null;
    }
}
