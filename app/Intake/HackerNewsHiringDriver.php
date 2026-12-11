<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Hacker News' monthly "Ask HN: Who is hiring?" thread, through the
 * Algolia HN API. site.url is the search for the whoishiring account's
 * posts; requestUrl() finds the newest hiring thread and the fetch reads
 * its top-level comments, one job post each. By convention a post starts
 * "Company | Role | Location | Remote | ...", and posts that don't are
 * skipped, since there is no reliable title to give them.
 */
final class HackerNewsHiringDriver implements IntakeDriver, ResolvesRequestUrl
{
    private const ROLE = '/engineer|developer|programmer|architect|full.?stack|back.?end|front.?end|devops|\bsre\b|\bcto\b|\blead\b|manager|designer|scientist|analyst|consultant|specialist|administrator/i';

    private const OTHER = '/full.?time|part.?time|contract|intern|freelance|visa|equity|salary|[$€£]\d|\d+k\b|series [a-e]\b|https?:/i';

    private const PLACE = '/(?i:remote|on.?site|hybrid|in.?office|\b(?:usa?|eu|uk|nyc|sf|bay area|chicago|london|berlin|toronto|anywhere|worldwide)\b)|\b[A-Z][a-z]+,\s?[A-Z]{2}\b/';

    /**
     * The part naming the role: the first that looks like a job title,
     * else the first that isn't a place, a schedule or pay; null when
     * every part is one of those ("Acme | ONSITE | San Francisco").
     *
     * @param  array<int, string>  $parts
     */
    private function titleIndex(array $parts): ?int
    {
        foreach ($parts as $index => $part) {
            if ($index > 0 && preg_match(self::ROLE, $part)) {
                return $index;
            }
        }

        foreach ($parts as $index => $part) {
            if ($index > 0 && ! preg_match(self::PLACE, $part) && ! preg_match(self::OTHER, $part)) {
                return $index;
            }
        }

        return null;
    }

    public function headers(): array
    {
        return [];
    }

    public function requestUrl(Site $site): string
    {
        $hits = Http::timeout((int) config('magpie.run.intake_timeout_seconds'))
            ->get($site->url)
            ->throw()
            ->json('hits') ?? [];

        foreach ($hits as $hit) {
            if (preg_match('/^Ask HN: Who is hiring\?/i', (string) ($hit['title'] ?? '')) && isset($hit['objectID'])) {
                return 'https://hn.algolia.com/api/v1/items/'.rawurlencode((string) $hit['objectID']);
            }
        }

        throw new RuntimeException('No "Ask HN: Who is hiring?" thread in the latest whoishiring posts');
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('children') ?? [] as $post) {
            $text = StubText::fromHtml($post['text'] ?? null);

            if ($text === null || mb_strlen($text) < 80 || ! isset($post['id'])) {
                continue;
            }

            $firstLine = trim(strtok($text, "\n") ?: '');
            $parts = array_values(array_filter(array_map('trim', explode('|', $firstLine)), fn (string $part) => $part !== ''));

            if (count($parts) < 2) {
                continue;
            }

            $company = mb_substr($parts[0], 0, 120);
            $titleIndex = $this->titleIndex($parts);

            $places = [];
            foreach ($parts as $index => $part) {
                if ($index !== 0 && $index !== $titleIndex && preg_match(self::PLACE, $part)) {
                    $places[] = $part;
                }
            }

            $stubs[] = [
                'url' => 'https://news.ycombinator.com/item?id='.(int) $post['id'],
                'company' => $company,
                'title' => $titleIndex !== null ? mb_substr($parts[$titleIndex], 0, 200) : 'Multiple roles (see post)',
                'location_text' => $places !== [] ? mb_substr(implode(' | ', $places), 0, 255) : null,
                'remote_type' => RemoteTypeGuesser::guess($firstLine),
                'raw_text' => $text,
            ];
        }

        return $stubs;
    }
}
