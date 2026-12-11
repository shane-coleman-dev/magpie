<?php

declare(strict_types=1);

namespace App\Browser;

use App\Contracts\BrowserFetcher;

/**
 * Fetches through the shared Chrome VM over SSH. The key Magpie uses is
 * locked on that VM to a forced command that accepts only
 * `fetch <http(s) url>`: it opens the URL in a new tab, reads the text,
 * closes the tab and prints one JSON object
 * {url, final_url, status, title, text} — or {error} on failure. It runs
 * one fetch at a time with a gap between fetches, so calls here simply
 * wait their turn.
 *
 * The SSH host alias (and its key, user and pinned host key) lives in
 * the app user's ~/.ssh/config, not in Magpie.
 */
final class SshBrowserFetcher implements BrowserFetcher
{
    public function fetch(string $url): BrowserPage
    {
        $payload = SshBrowserTier::call(
            'fetch',
            $url,
            (int) config('magpie.browser.timeout'),
            'Browser fetch',
            fn (string $message, bool $hostBlocked) => new BrowserFetchException($message, $hostBlocked),
        );

        return new BrowserPage(
            url: (string) ($payload['url'] ?? $url),
            finalUrl: (string) ($payload['final_url'] ?? $url),
            status: isset($payload['status']) ? (int) $payload['status'] : null,
            title: (string) ($payload['title'] ?? ''),
            text: (string) ($payload['text'] ?? ''),
            links: self::links($payload['links'] ?? []),
        );
    }

    /**
     * @return array<int, array{text: string, href: string}>
     */
    private static function links(mixed $links): array
    {
        $clean = [];

        foreach (is_array($links) ? $links : [] as $link) {
            if (is_array($link) && is_string($link['href'] ?? null) && preg_match('#^https?://#', $link['href'])) {
                $clean[] = ['text' => (string) ($link['text'] ?? ''), 'href' => $link['href']];
            }
        }

        return $clean;
    }
}
