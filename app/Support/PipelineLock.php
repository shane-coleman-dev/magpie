<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;

/**
 * The lock a full pipeline run holds, and that anything else using the
 * shared Chrome VM (the application-prep command) takes too, so the two
 * never run at once.
 */
final class PipelineLock
{
    public const KEY = 'magpie:run-lock';

    /**
     * The held lock (release it when done), or null when another run has it.
     */
    public static function acquire(int $seconds): ?Lock
    {
        $lock = Cache::lock(self::KEY, $seconds);

        return $lock->get() ? $lock : null;
    }
}
