<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Browser\BrowserFetchException;
use App\Browser\BrowserPage;
use App\Contracts\BrowserFetcher;

class FakeBrowserFetcher implements BrowserFetcher
{
    /** @var array<int, string> */
    public array $fetchedUrls = [];

    /**
     * @param  array<string, BrowserPage|BrowserFetchException>  $responses  keyed by URL; anything else gets $default
     */
    public function __construct(
        public array $responses = [],
        public ?BrowserPage $default = null,
    ) {}

    public static function readablePage(string $url, string $text = ''): BrowserPage
    {
        $text = $text !== '' ? $text : 'Senior Project Manager. '.str_repeat('Lead delivery of construction projects across the Midwest. ', 20);

        return new BrowserPage($url, $url, 200, 'Senior Project Manager', $text);
    }

    public function fetch(string $url): BrowserPage
    {
        $this->fetchedUrls[] = $url;
        $response = $this->responses[$url] ?? $this->default ?? self::readablePage($url);

        if ($response instanceof BrowserFetchException) {
            throw $response;
        }

        return $response;
    }
}
