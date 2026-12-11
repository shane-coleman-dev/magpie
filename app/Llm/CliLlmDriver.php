<?php

declare(strict_types=1);

namespace App\Llm;

use App\Contracts\LlmDriver;
use App\Models\Listing;
use App\Models\Preference;

/**
 * Spec section 2/7: Claude Code headless on the owner's existing plan
 * (no API key, no per-token billing) — shells out to the `claude` CLI
 * in print mode. `--restricted` strips Bash/code-execution/WebFetch
 * tools (this is a pure text-judgment call, it needs none of them) and
 * `--permission-prompts none` guarantees it never hangs waiting for an
 * approval that can't come in an unattended run.
 */
final class CliLlmDriver implements LlmDriver
{
    public function __construct(
        private readonly ScoringPromptBuilder $promptBuilder,
        private readonly ClaudeCli $cli,
    ) {}

    public function score(Listing $listing, Preference $preferences): ScoreResult
    {
        $prompt = $this->promptBuilder->build($listing, $preferences);
        $model = config('magpie.llm.scoring_model');

        $call = $this->invoke($prompt, $model, "listing:{$listing->id}");
        $parsed = $this->parseScoreJson($call['result']);

        return new ScoreResult(
            rating: $parsed['rating'],
            reasons: $parsed['reasons'],
            flags: $parsed['flags'],
            commentary: $parsed['commentary'],
            model: $model,
            durationMs: $call['duration_ms'],
            promptChars: strlen($prompt),
            fit: $parsed['fit'],
        );
    }

    public function complete(string $prompt, string $model): string
    {
        return $this->invoke($prompt, $model, 'generic')['result'];
    }

    /**
     * @return array{result: string, duration_ms: int, cost_usd: ?float}
     */
    private function invoke(string $prompt, string $model, string $context): array
    {
        return $this->cli->run($prompt, $model, $context, (int) config('magpie.llm.cli_timeout'));
    }

    /**
     * @return array{rating: string, fit: ?int, reasons: array<int, string>, flags: array<int, string>, commentary: ?string}
     */
    private function parseScoreJson(string $text): array
    {
        $json = json_decode($this->stripCodeFence($text), true);

        if (! is_array($json) || ! isset($json['rating']) || ! in_array($json['rating'], ScoreResult::RATINGS, true)) {
            throw new LlmDriverException("Model did not return a valid score JSON: {$text}");
        }

        $rating = $json['rating'];
        $commentary = $json['commentary'] ?? null;

        if ($rating !== 'Strong') {
            $commentary = null;
        }

        // Optional: an older or terse answer without it still parses.
        $fit = isset($json['fit']) && is_numeric($json['fit']) ? max(0, min(100, (int) round((float) $json['fit']))) : null;

        return [
            'rating' => $rating,
            'fit' => $fit,
            'reasons' => array_values((array) ($json['reasons'] ?? [])),
            'flags' => array_values((array) ($json['flags'] ?? [])),
            'commentary' => $commentary,
        ];
    }

    /**
     * The prompt explicitly asks for no markdown code fence, but models
     * don't always comply — strip a leading/trailing ```json ... ```
     * or ``` ... ``` wrapper if the model added one anyway.
     */
    private function stripCodeFence(string $text): string
    {
        $trimmed = trim($text);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        return $trimmed;
    }
}
