<?php

declare(strict_types=1);

namespace App\Browser;

use App\Contracts\ApplicationScout;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Runs apply-scout on the Chrome VM through the same SSH key as
 * SshBrowserFetcher. That key's forced command accepts
 * `apply-questions <url>` and pipes stdin (the identity profile and the
 * resume, as JSON) to apply-scout; the resume is written to a temp file
 * there and deleted after the upload.
 */
final class SshApplicationScout implements ApplicationScout
{
    public function scout(string $url, array $profile, ?string $resumeBytes, ?string $resumeName): array
    {
        if (! preg_match('#^https?://[^\s\'"`\\\\]+$#', $url) || strlen($url) > 2048) {
            throw new ApplicationScoutException('URL not accepted by the browser tier');
        }

        $input = json_encode([
            'profile' => $profile,
            'resume_b64' => $resumeBytes !== null ? base64_encode($resumeBytes) : null,
            'resume_name' => $resumeName,
        ], JSON_THROW_ON_ERROR);

        $result = Process::timeout((int) config('magpie.application_prep.timeout'))
            ->input($input)
            ->run([
                (string) config('magpie.browser.ssh_binary'),
                (string) config('magpie.browser.ssh_host'),
                'apply-questions',
                $url,
            ]);

        $payload = json_decode(trim($result->output()), true);

        if (! is_array($payload)) {
            Log::warning('Application scout gave no JSON', ['exit' => $result->exitCode(), 'stderr' => mb_substr($result->errorOutput(), 0, 300)]);

            throw new ApplicationScoutException("Application scout failed (exit {$result->exitCode()})");
        }

        if (isset($payload['error'])) {
            $error = mb_substr((string) $payload['error'], 0, 300);

            throw new ApplicationScoutException("Browser: {$error}", str_starts_with($error, 'host blocked'));
        }

        return self::normalise($payload, $url);
    }

    /**
     * @param  array<mixed>  $payload
     * @return array{url: string, final_url: ?string, steps: array<int, array{step: int, url: string, questions: array<int, array{label: string, type: string, required: bool, options: array<int, string>}>}>, filled: array<int, string>, stopped: ?string, possibly_submitted: bool}
     */
    public static function normalise(array $payload, string $url): array
    {
        $steps = [];

        foreach (is_array($payload['steps'] ?? null) ? $payload['steps'] : [] as $i => $step) {
            if (! is_array($step)) {
                continue;
            }

            $questions = [];
            foreach (is_array($step['questions'] ?? null) ? $step['questions'] : [] as $q) {
                if (! is_array($q) || trim((string) ($q['label'] ?? '')) === '') {
                    continue;
                }
                $questions[] = [
                    'label' => mb_substr(trim((string) $q['label']), 0, 500),
                    'type' => (string) ($q['type'] ?? 'text'),
                    'required' => (bool) ($q['required'] ?? false),
                    'options' => array_values(array_map(fn ($o) => mb_substr((string) $o, 0, 200), array_slice(is_array($q['options'] ?? null) ? $q['options'] : [], 0, 60))),
                ];
            }

            $steps[] = ['step' => (int) ($step['step'] ?? $i + 1), 'url' => (string) ($step['url'] ?? $url), 'questions' => $questions];
        }

        return [
            'url' => (string) ($payload['url'] ?? $url),
            'final_url' => isset($payload['final_url']) ? (string) $payload['final_url'] : null,
            'steps' => $steps,
            'filled' => array_values(array_map('strval', is_array($payload['filled'] ?? null) ? $payload['filled'] : [])),
            'stopped' => isset($payload['stopped']) ? (string) $payload['stopped'] : null,
            'possibly_submitted' => (bool) ($payload['possibly_submitted'] ?? false),
        ];
    }
}
