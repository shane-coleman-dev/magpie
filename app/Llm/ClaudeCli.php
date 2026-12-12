<?php

declare(strict_types=1);

namespace App\Llm;

use App\Models\LlmCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * The one place Magpie shells out to the `claude` CLI in print mode: it
 * builds the command, reads the JSON envelope, tells a usage limit from
 * any other failure, and records every call (success or not) as an
 * LlmCall so the usage stats see all of them.
 *
 * `--restricted` strips Bash/code-execution/WebFetch tools and
 * `--permission-prompts none` guarantees an unattended run never hangs
 * on an approval that can't come. Callers that need a tool (web search)
 * pass `--tools`/`--allowedTools` as $extraArgs.
 */
final class ClaudeCli
{
    private const RATE_LIMIT_PATTERN = '/\b(rate.?limit|usage.?limit|quota\s*exceeded|too\s*many\s*requests|429|overloaded)\b/i';

    /**
     * @param  array<int, string>  $extraArgs
     * @return array{result: string, duration_ms: int, cost_usd: ?float}
     *
     * @throws LlmRateLimitedException
     * @throws LlmDriverException
     */
    public function run(string $prompt, string $model, string $context, int $timeout, array $extraArgs = []): array
    {
        $started = microtime(true);

        $process = Process::timeout($timeout)->run([
            config('magpie.llm.cli_binary'),
            '-p', $prompt,
            '--output-format', 'json',
            '--model', $model,
            '--restricted',
            ...$extraArgs,
            '--strict-mcp-config',
            '--disable-slash-commands',
            '--permission-prompts', 'none',
        ]);

        $durationMs = (int) round((microtime(true) - $started) * 1000);
        $decoded = json_decode($process->output(), true);
        $envelope = is_array($decoded) ? $decoded : null;
        $usage = is_array($envelope['usage'] ?? null) ? $envelope['usage'] : [];
        $costUsd = isset($envelope['total_cost_usd']) ? (float) $envelope['total_cost_usd'] : null;
        $promptChars = strlen($prompt);

        if (! $process->successful() || $envelope === null || ($envelope['is_error'] ?? false)) {
            // No envelope and a bad exit: the CLI never got as far as answering.
            $neverAnswered = ! $process->successful() && $envelope === null;

            $this->record($context, $model, $durationMs, $promptChars, $costUsd, $usage, $neverAnswered ? 'process_failed' : 'cli_error');

            $text = is_string($envelope['result'] ?? null) && $envelope['result'] !== '' ? $envelope['result'] : $process->errorOutput();

            if (preg_match(self::RATE_LIMIT_PATTERN, $text) === 1) {
                throw new LlmRateLimitedException("claude CLI reported a rate/usage limit: {$text}");
            }

            throw new LlmDriverException($neverAnswered
                ? "claude CLI exited {$process->exitCode()}: {$process->errorOutput()}"
                : 'claude CLI returned an error envelope: '.mb_substr($process->output(), 0, 500));
        }

        $this->record($context, $model, $durationMs, $promptChars, $costUsd, $usage, 'ok');

        return [
            'result' => (string) ($envelope['result'] ?? ''),
            'duration_ms' => $durationMs,
            'cost_usd' => $costUsd,
        ];
    }

    /**
     * @param  array<string, mixed>  $usage  the envelope's "usage" object (input_tokens,
     *                                       output_tokens, cache_creation_input_tokens,
     *                                       cache_read_input_tokens, ...), empty when
     *                                       the process failed before an envelope existed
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
