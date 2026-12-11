<?php

declare(strict_types=1);

namespace App\Llm;

use App\Contracts\OriginalPostingSearcher;
use App\Models\Listing;
use App\Models\LlmCall;
use App\Services\OriginalPostingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Process;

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
    public function search(Listing $listing): array
    {
        return $this->ask($listing, $this->prompt($listing), "original:{$listing->id}");
    }

    public function findApplicationPage(Listing $listing): array
    {
        return $this->ask($listing, $this->applicationPrompt($listing), "apply-page:{$listing->id}");
    }

    /**
     * @return array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}
     */
    private function ask(Listing $listing, string $prompt, string $context): array
    {
        $model = (string) config('magpie.llm.scoring_model');
        $started = microtime(true);

        $result = Process::timeout((int) config('magpie.original_lookup.timeout'))->run([
            config('magpie.llm.cli_binary'),
            '-p', $prompt,
            '--output-format', 'json',
            '--model', $model,
            '--restricted',
            '--tools', 'WebSearch',
            '--allowedTools', 'WebSearch',
            '--strict-mcp-config',
            '--disable-slash-commands',
            '--permission-prompts', 'none',
        ]);

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $envelope = json_decode($result->output(), true);
        $text = is_array($envelope) ? (string) ($envelope['result'] ?? '') : '';
        $failed = ! $result->successful() || ! is_array($envelope) || ($envelope['is_error'] ?? false);

        $this->record($context, $model, $durationMs, is_array($envelope) ? $envelope : [], $failed ? 'cli_error' : 'ok');

        if ($failed) {
            $message = $text !== '' ? $text : $result->errorOutput();

            if (preg_match('/\b(rate.?limit|usage.?limit|quota\s*exceeded|too\s*many\s*requests|429|overloaded)\b/i', $message)) {
                throw new LlmRateLimitedException("claude CLI reported a rate/usage limit: {$message}");
            }

            throw new LlmDriverException('Original-posting search failed: '.mb_substr($message, 0, 300));
        }

        return self::parse($text);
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
        $summary = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $listing->raw_text)), 0, 1500);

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
        $summary = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $listing->raw_text)), 0, 1500);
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

    /**
     * @param  array<string, mixed>  $envelope
     */
    private function record(string $context, string $model, int $durationMs, array $envelope, string $outcome): void
    {
        $usage = is_array($envelope['usage'] ?? null) ? $envelope['usage'] : [];

        LlmCall::create([
            'run_id' => Context::get('run_id'),
            'context' => $context,
            'model' => $model,
            'input_tokens' => $usage['input_tokens'] ?? null,
            'output_tokens' => $usage['output_tokens'] ?? null,
            'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? null,
            'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? null,
            'cost_usd' => $envelope['total_cost_usd'] ?? null,
            'duration_ms' => $durationMs,
            'outcome' => $outcome,
            'created_at' => Carbon::now(),
        ]);
    }
}
