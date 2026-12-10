<?php

declare(strict_types=1);

namespace App\Browser;

use RuntimeException;

/**
 * The browser couldn't load the page at all (timeout, SSH failure, the
 * browser host refusing the request). $hostBlocked marks a refusal by
 * the browser host's own block list: that's policy, not a failed
 * attempt, so it doesn't count against the listing's retries.
 */
final class BrowserFetchException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $hostBlocked = false)
    {
        parent::__construct($message);
    }
}
