<?php

declare(strict_types=1);

namespace App\Intake;

use App\Browser\BrowserPage;
use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use RuntimeException;

/**
 * Search-result pages read through the Chrome VM (driver "browser"):
 * one stub per link whose URL matches site.config.link_pattern. Only
 * the link is read; the posting itself is fetched later by enrichment,
 * like every other source.
 *
 * site.config:
 *   link_pattern  regex a job link's URL must match (required)
 *   text_pattern  optional regex with named groups "title" and
 *                 optionally "company", for link text that carries both
 *                 (Jobright: "Acme · 3 minutes ago Senior Engineer",
 *                 "Acme · just now Senior Engineer")
 */
final class BrowserListDriver
{
    private const NOT_A_TITLE = '/^(apply|easy apply|save|saved|view|view job|see more|learn more|details|more|share|new)\b/i';

    /**
     * @return array<int, array{url: string, company: ?string, title: string, location_text: ?string, remote_type: ?string, raw_text: ?string}>
     */
    public function parse(Site $site, BrowserPage $page): array
    {
        $linkPattern = (string) ($site->config['link_pattern'] ?? '');
        $textPattern = (string) ($site->config['text_pattern'] ?? '');

        if ($linkPattern === '' || @preg_match($linkPattern, '') === false) {
            throw new RuntimeException("Site \"{$site->name}\" needs a valid config.link_pattern (a regex for its job links)");
        }

        if ($textPattern !== '' && @preg_match($textPattern, '') === false) {
            throw new RuntimeException("Site \"{$site->name}\" has an invalid config.text_pattern");
        }

        $stubs = [];
        $seen = [];

        foreach ($page->links as $link) {
            $href = $link['href'];
            $text = trim((string) preg_replace('/\s+/', ' ', $link['text']));

            if (! preg_match($linkPattern, $href) || isset($seen[$href])) {
                continue;
            }

            $company = null;
            if ($textPattern !== '' && preg_match($textPattern, $text, $m) && trim($m['title'] ?? '') !== '') {
                $company = trim($m['company'] ?? '') ?: null;
                $text = trim($m['title']);
            }

            if (mb_strlen($text) < 4 || preg_match(self::NOT_A_TITLE, $text)) {
                continue;
            }

            $seen[$href] = true;

            $stubs[] = [
                'url' => $href,
                'company' => $company,
                'title' => mb_substr($text, 0, 200),
                'location_text' => null,
                'remote_type' => RemoteTypeGuesser::guess($text),
                'raw_text' => null,
            ];
        }

        return $stubs;
    }
}
