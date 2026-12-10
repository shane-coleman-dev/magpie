<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Browser\BrowserFetchException;
use App\Browser\BrowserPage;

/**
 * The browser tier: loads a posting in a real browser (JavaScript, the
 * owner's logged-in sessions, a home connection that bot checks let
 * through) and returns the rendered text. Read-only by contract — an
 * implementation only ever loads the URL; it never clicks, types or
 * submits anything.
 */
interface BrowserFetcher
{
    /**
     * @throws BrowserFetchException when the page could not be loaded at all
     */
    public function fetch(string $url): BrowserPage;
}
