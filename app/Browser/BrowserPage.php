<?php

declare(strict_types=1);

namespace App\Browser;

/**
 * A page as the browser rendered it: visible text only (no markup),
 * plus its links (text and absolute URL) for reading search results.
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
        /** @var array<int, array{text: string, href: string}> */
        public array $links = [],
    ) {}
}
