<?php

declare(strict_types=1);

namespace App\Browser;

use RuntimeException;

final class ApplicationScoutException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $hostBlocked = false)
    {
        parent::__construct($message);
    }
}
