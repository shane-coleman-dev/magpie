<?php

declare(strict_types=1);

namespace App\Browser;

/**
 * A page as the browser rendered it: visible text only (no markup).
 * status is null when the browser didn't report one (e.g. a page
 * served from cache or a client-side redirect).
 */
final readonly class BrowserPage
{
    public function __construct(
        public string $url,
        public string $finalUrl,
        public ?int $status,
        public string $title,
        public string $text,
    ) {}
}
