<?php

declare(strict_types=1);

namespace App\Browser;

use App\Contracts\BrowserFetcher;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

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
        // ssh joins remote arguments with spaces; the forced command
        // rejects anything that isn't one plain URL, so refuse early here
        // too rather than send something it will only bounce.
        if (! preg_match('#^https?://[^\s\'"`\\\\]+$#', $url) || strlen($url) > 2048) {
            throw new BrowserFetchException('URL not accepted by the browser tier');
        }

        $result = Process::timeout((int) config('magpie.browser.timeout'))->run([
            (string) config('magpie.browser.ssh_binary'),
            (string) config('magpie.browser.ssh_host'),
            'fetch',
            $url,
        ]);

        $payload = json_decode(trim($result->output()), true);

        if (! is_array($payload)) {
            Log::warning('Browser fetch gave no JSON', ['exit' => $result->exitCode(), 'stderr' => mb_substr($result->errorOutput(), 0, 300)]);

            throw new BrowserFetchException("Browser fetch failed (exit {$result->exitCode()})");
        }

        if (isset($payload['error'])) {
            $error = mb_substr((string) $payload['error'], 0, 300);

            throw new BrowserFetchException("Browser: {$error}", str_starts_with($error, 'host blocked'));
        }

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
