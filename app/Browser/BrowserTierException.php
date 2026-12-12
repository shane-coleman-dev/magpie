<?php

declare(strict_types=1);

namespace App\Browser;

use RuntimeException;

/**
 * Base for failures talking to the shared Chrome VM over SSH. $hostBlocked
 * marks a refusal by the browser host's own block list: that's policy,
 * not a failed attempt, so callers don't count it against a retry limit.
 */
abstract class BrowserTierException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $hostBlocked = false)
    {
        parent::__construct($message);
    }
}
