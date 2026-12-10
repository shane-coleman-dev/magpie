<?php

declare(strict_types=1);

use App\Browser\BrowserFetchException;
use App\Browser\BrowserPage;
use App\Contracts\BrowserFetcher;
use App\Models\Listing;
use App\Services\BrowserEnrichmentService;
use Tests\Support\FakeBrowserFetcher;

beforeEach(function () {
    config(['magpie.browser.enabled' => true, 'magpie.browser.max_attempts' => 2, 'magpie.browser.skip_hosts' => ['linkedin.com']]);
    $this->fetcher = new FakeBrowserFetcher;
    $this->app->instance(BrowserFetcher::class, $this->fetcher);
    $this->service = app(BrowserEnrichmentService::class);
});

function parkedListing(array $attributes = []): Listing
{
    return Listing::factory()->create(array_merge([
        'canonical_url' => 'https://www.ziprecruiter.com/c/Acme/Job/Project-Manager/-in-Chicago,IL?jid=abc',
        'state' => 'needs_browser',
        'filter_reason' => 'Bot protection challenge (e.g. Cloudflare) — blocks server requests',
        'raw_text' => null,
    ], $attributes));
}

test('a readable page from the browser moves the listing to fetched with the rendered text', function () {
    $listing = parkedListing();

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::FETCHED);

    $listing->refresh();
    expect($listing->state)->toBe('fetched');
    expect($listing->raw_text)->toContain('Senior Project Manager');
    expect($listing->filter_reason)->toBeNull();
    expect($listing->browser_attempts)->toBe(1);
    expect($listing->browser_attempted_at)->not->toBeNull();
    expect($this->fetcher->fetchedUrls)->toBe([$listing->canonical_url]);
});

test('a page still showing a bot challenge in the browser stays needs_browser and counts the attempt', function () {
    $listing = parkedListing();
    $this->fetcher->default = new BrowserPage($listing->canonical_url, $listing->canonical_url, 403, 'Just a moment...', 'Verify you are human by completing the action below.');

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::STILL_BLOCKED);

    $listing->refresh();
    expect($listing->state)->toBe('needs_browser');
    expect($listing->filter_reason)->toStartWith('Browser tier:');
    expect($listing->browser_attempts)->toBe(1);
});

test('a sign-in wall in the rendered page stays needs_browser', function () {
    $listing = parkedListing();
    $this->fetcher->default = new BrowserPage($listing->canonical_url, $listing->canonical_url, 200, 'Job', str_repeat('Please sign in to view this job and its full description. ', 10));

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::STILL_BLOCKED);
    expect($listing->refresh()->state)->toBe('needs_browser');
});

test('an almost empty rendered page stays needs_browser', function () {
    $listing = parkedListing();
    $this->fetcher->default = new BrowserPage($listing->canonical_url, $listing->canonical_url, 200, 'Loading', 'Loading…');

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::STILL_BLOCKED);
});

test('a 404 or 410 in the browser marks the posting enrichment_failed', function (int $status) {
    $listing = parkedListing();
    $this->fetcher->default = new BrowserPage($listing->canonical_url, $listing->canonical_url, $status, 'Not found', 'This job is no longer available.');

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::GONE);

    $listing->refresh();
    expect($listing->state)->toBe('enrichment_failed');
    expect($listing->filter_reason)->toContain((string) $status);
})->with([404, 410]);

test('a fetch failure keeps the listing parked with the reason and counts the attempt', function () {
    $listing = parkedListing();
    $this->fetcher->default = null;
    $this->fetcher->responses[$listing->canonical_url] = new BrowserFetchException('Browser: timeout');

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::FAILED);

    $listing->refresh();
    expect($listing->state)->toBe('needs_browser');
    expect($listing->filter_reason)->toContain('timeout');
    expect($listing->browser_attempts)->toBe(1);
});

test('a refusal by the browser host block list is skipped without counting an attempt', function () {
    $listing = parkedListing(['canonical_url' => 'https://jobs.example.org/1']);
    $this->fetcher->responses[$listing->canonical_url] = new BrowserFetchException('Browser: host blocked: example.org', hostBlocked: true);

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::SKIPPED);
    expect($listing->refresh()->browser_attempts)->toBe(0);
    expect($listing->state)->toBe('needs_browser');
});

test('skip_hosts are never sent to the browser, subdomains included', function (string $url) {
    $listing = parkedListing(['canonical_url' => $url]);

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::SKIPPED);
    expect($this->fetcher->fetchedUrls)->toBe([]);
    expect($listing->refresh()->browser_attempts)->toBe(0);
})->with(['https://linkedin.com/jobs/view/1', 'https://www.linkedin.com/jobs/view/2']);

test('a host that merely ends with a skipped name is still fetched', function () {
    $listing = parkedListing(['canonical_url' => 'https://notlinkedin.com/jobs/1']);

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::FETCHED);
});

test('a listing at the attempt cap is not fetched again', function () {
    $listing = parkedListing(['browser_attempts' => 2]);

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::SKIPPED);
    expect($this->fetcher->fetchedUrls)->toBe([]);
});

test('only needs_browser listings are eligible', function () {
    $listing = parkedListing(['state' => 'new']);

    expect($this->service->enrich($listing))->toBe(BrowserEnrichmentService::SKIPPED);
    expect($this->fetcher->fetchedUrls)->toBe([]);
});
