<?php

declare(strict_types=1);

namespace App\Browser;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * The SSH call to the Chrome VM, shared by SshBrowserFetcher and
 * SshApplicationScout. The key Magpie uses is locked on that VM to a
 * forced command that accepts one verb and one plain http(s) URL
 * (`fetch <url>`, `apply-questions <url>`) and prints one JSON object,
 * or {error} on failure.
 *
 * The SSH host alias (and its key, user and pinned host key) lives in
 * the app user's ~/.ssh/config, not in Magpie.
 */
final class SshBrowserTier
{
    /**
     * @param  string  $label  names the caller in messages ("Browser fetch", "Application scout")
     * @param  callable(string, bool): BrowserTierException  $makeException  builds the caller's own exception type
     * @return array<mixed> the decoded JSON reply, with no {error} in it
     *
     * @throws BrowserTierException
     */
    public static function call(string $verb, string $url, int $timeout, string $label, callable $makeException, ?string $input = null): array
    {
        // ssh joins remote arguments with spaces; the forced command
        // rejects anything that isn't one plain URL, so refuse early here
        // too rather than send something it will only bounce.
        if (! preg_match('#^https?://[^\s\'"`\\\\]+$#', $url) || strlen($url) > 2048) {
            throw $makeException('URL not accepted by the browser tier', false);
        }

        $process = Process::timeout($timeout);

        if ($input !== null) {
            $process = $process->input($input);
        }

        $result = $process->run([
            (string) config('magpie.browser.ssh_binary'),
            (string) config('magpie.browser.ssh_host'),
            $verb,
            $url,
        ]);

        $payload = json_decode(trim($result->output()), true);

        if (! is_array($payload)) {
            Log::warning("{$label} gave no JSON", ['exit' => $result->exitCode(), 'stderr' => mb_substr($result->errorOutput(), 0, 300)]);

            throw $makeException("{$label} failed (exit {$result->exitCode()})", false);
        }

        if (isset($payload['error'])) {
            $error = mb_substr((string) $payload['error'], 0, 300);

            throw $makeException("Browser: {$error}", str_starts_with($error, 'host blocked'));
        }

        return $payload;
    }
}
