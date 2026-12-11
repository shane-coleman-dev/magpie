<?php

declare(strict_types=1);

namespace App\Llm;

use App\Contracts\OriginalPostingSearcher;
use App\Models\Listing;
use App\Services\OriginalPostingService;

/**
 * The claude CLI with exactly one tool, WebSearch: --restricted removes
 * everything that runs code or fetches pages, and --tools/--allowedTools
 * name WebSearch alone, so the call can search the web and nothing else.
 * Tested 2026-12-11: the scoring model found MD Integrations' official
 * Rippling posting with high confidence; the triage model settled for
 * an aggregator copy, so this uses the scoring model.
 */
final class CliOriginalPostingSearcher implements OriginalPostingSearcher
{
    public function __construct(private readonly ClaudeCli $cli) {}

    public function search(Listing $listing): array
    {
        return $this->ask($this->prompt($listing), "original:{$listing->id}");
    }

    public function findApplicationPage(Listing $listing): array
    {
        return $this->ask($this->applicationPrompt($listing), "apply-page:{$listing->id}");
    }

    /**
     * @return array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}
     */
    private function ask(string $prompt, string $context): array
    {
        $call = $this->cli->run(
            $prompt,
            (string) config('magpie.llm.scoring_model'),
            $context,
            (int) config('magpie.original_lookup.timeout'),
            ['--tools', 'WebSearch', '--allowedTools', 'WebSearch'],
        );

        return self::parse($call['result']);
    }

    /**
     * @return array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}
     */
    public static function parse(string $text): array
    {
        $text = trim($text);
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }

        $data = json_decode($text, true);
        if (! is_array($data)) {
            throw new LlmDriverException('Original-posting search did not return JSON');
        }

        $string = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;
        $confidence = strtolower((string) ($data['confidence'] ?? 'low'));

        return [
            'url' => $string($data['url'] ?? null),
            'employer' => $string($data['employer'] ?? null),
            'title_there' => $string($data['title_there'] ?? null),
            'confidence' => in_array($confidence, ['high', 'medium', 'low'], true) ? $confidence : 'low',
            'note' => $string($data['note'] ?? null),
        ];
    }

    private function prompt(Listing $listing): string
    {
        $host = OriginalPostingService::paidHost($listing->canonical_url) ?? 'a paid job board';
        $summary = $listing->summary(1500);

        return <<<PROMPT
        Find where this job is posted for free. It was seen on {$host}, which charges job seekers. Use web search.
        Prefer the employer's own careers page or applicant-tracking system (Greenhouse, Lever, Ashby, Workday, Rippling, SmartRecruiters, BambooHR, etc.); otherwise a free job board.
        Never return a URL on {$host}, and return null rather than a different job: same employer and same role, even if the title is worded differently.

        Title: {$listing->title}
        Employer: {$this->orUnknown($listing->company)}
        Location: {$this->orUnknown($listing->location_text)}
        Text from the paid listing: {$summary}

        Respond with ONLY JSON, no prose: {"url": "https://..." or null, "employer": "...", "title_there": "the title as the original posting words it", "confidence": "high"|"medium"|"low", "note": "one short sentence, e.g. the location differs or the employer name is hidden"}
        PROMPT;
    }

    private function applicationPrompt(Listing $listing): string
    {
        $summary = $listing->summary(1500);
        $seen = (string) ($listing->original_url ?? $listing->canonical_url);

        return <<<PROMPT
        Find the page where a candidate applies for this job directly with the employer. Use web search.
        Prefer the employer's applicant-tracking system posting (Greenhouse, Lever, Ashby, Workday, Rippling, SmartRecruiters, BambooHR, Workable, etc.) or their own careers page for this exact role. Not a job board (We Work Remotely, Built In, Himalayas, Indeed, LinkedIn and the like).
        Return null rather than a different job: same employer and same role, even if the title is worded differently.

        Title: {$listing->title}
        Employer: {$this->orUnknown($listing->company)}
        Location: {$this->orUnknown($listing->location_text)}
        Seen at: {$seen}
        Text from the listing: {$summary}

        Respond with ONLY JSON, no prose: {"url": "https://..." or null, "employer": "...", "title_there": "the title as the employer's posting words it", "confidence": "high"|"medium"|"low", "note": "one short sentence"}
        PROMPT;
    }

    private function orUnknown(?string $value): string
    {
        return $value !== null && trim($value) !== '' ? $value : 'unknown';
    }
}
