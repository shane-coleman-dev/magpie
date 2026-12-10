<?php

declare(strict_types=1);

namespace App\Llm;

use App\Contracts\LlmDriver;
use App\Models\Listing;
use App\Models\LlmCall;
use App\Models\Preference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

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
        $started = microtime(true);

        $result = Process::timeout(config('magpie.llm.cli_timeout'))->run([
            config('magpie.llm.cli_binary'),
            '-p', $prompt,
            '--output-format', 'json',
            '--model', $model,
            '--restricted',
            '--strict-mcp-config',
            '--disable-slash-commands',
            '--permission-prompts', 'none',
        ]);

        $durationMs = (int) round((microtime(true) - $started) * 1000);

        if (! $result->successful()) {
            $this->record($context, $model, $durationMs, strlen($prompt), null, [], 'process_failed');

            if ($this->looksRateLimited($result->errorOutput())) {
                throw new LlmRateLimitedException("claude CLI reported a rate/usage limit: {$result->errorOutput()}");
            }

            throw new LlmDriverException("claude CLI exited {$result->exitCode()}: {$result->errorOutput()}");
        }

        $envelope = json_decode($result->output(), true);

        if (! is_array($envelope) || ($envelope['is_error'] ?? true)) {
            $this->record($context, $model, $durationMs, strlen($prompt), $envelope['total_cost_usd'] ?? null, $envelope['usage'] ?? [], 'cli_error');

            $errorText = is_array($envelope) ? (string) ($envelope['result'] ?? '') : $result->output();

            if ($this->looksRateLimited($errorText)) {
                throw new LlmRateLimitedException("claude CLI reported a rate/usage limit: {$errorText}");
            }

            throw new LlmDriverException('claude CLI returned an error envelope: '.$result->output());
        }

        $this->record($context, $model, $durationMs, strlen($prompt), $envelope['total_cost_usd'] ?? null, $envelope['usage'] ?? [], 'ok');

        return [
            'result' => $envelope['result'] ?? '',
            'duration_ms' => $durationMs,
            'cost_usd' => $envelope['total_cost_usd'] ?? null,
        ];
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

    private function looksRateLimited(string $text): bool
    {
        return (bool) preg_match('/\b(rate.?limit|usage.?limit|quota\s*exceeded|too\s*many\s*requests|429|overloaded)\b/i', $text);
    }

    /**
     * @param  array<string, mixed>  $usage  the envelope's "usage" object (input_tokens,
     *                                       output_tokens, cache_creation_input_tokens,
     *                                       cache_read_input_tokens, ...), empty on a
     *                                       process-level failure where no envelope exists
     */
    private function record(string $context, string $model, int $durationMs, int $promptChars, ?float $costUsd, array $usage, string $outcome): void
    {
        Log::channel('llm')->info('cli call', [
            'context' => $context,
            'model' => $model,
            'duration_ms' => $durationMs,
            'prompt_chars' => $promptChars,
            'cost_usd' => $costUsd,
            'outcome' => $outcome,
        ]);

        LlmCall::create([
            'run_id' => Context::get('run_id'),
            'context' => $context,
            'model' => $model,
            'input_tokens' => $usage['input_tokens'] ?? null,
            'output_tokens' => $usage['output_tokens'] ?? null,
            'cache_creation_input_tokens' => $usage['cache_creation_input_tokens'] ?? null,
            'cache_read_input_tokens' => $usage['cache_read_input_tokens'] ?? null,
            'cost_usd' => $costUsd,
            'duration_ms' => $durationMs,
            'outcome' => $outcome,
            'created_at' => Carbon::now(),
        ]);
    }
}
