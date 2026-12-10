<?php

declare(strict_types=1);

namespace App\Services;

use App\Browser\BrowserFetchException;
use App\Contracts\BrowserFetcher;
use App\Models\Listing;
use App\Support\PageAccess;
use Illuminate\Support\Carbon;

/**
 * Spec section 5's browser tier: the second rung of enrichment
 * escalation. A listing the plain fetch parked as needs_browser is
 * loaded in a real browser; if the rendered page is readable it moves
 * to fetched and continues through hard filters and scoring like any
 * other listing.
 *
 * Each listing gets at most magpie.browser.max_attempts tries. A page
 * that's still walled or a fetch that fails leaves it in needs_browser
 * (visible in the dashboard) with the reason, so nothing is lost and a
 * later run can retry until the cap. Hosts in skip_hosts are never sent
 * (they stay needs_browser for the owner to open by hand).
 */
final class BrowserEnrichmentService
{
    public const FETCHED = 'fetched';

    public const STILL_BLOCKED = 'still_blocked';

    public const FAILED = 'failed';

    public const GONE = 'enrichment_failed';

    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly BrowserFetcher $fetcher,
        private readonly PageAccess $pageAccess,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('magpie.browser.enabled');
    }

    /**
     * True when this listing should go to the browser at all: still
     * parked, under the retry cap, and not on a skipped host.
     */
    public function eligible(Listing $listing): bool
    {
        return $listing->state === 'needs_browser'
            && $listing->browser_attempts < (int) config('magpie.browser.max_attempts')
            && ! $this->isSkippedHost($listing->canonical_url);
    }

    public function enrich(Listing $listing): string
    {
        if (! $this->eligible($listing)) {
            return self::SKIPPED;
        }

        try {
            $page = $this->fetcher->fetch($listing->canonical_url);
        } catch (BrowserFetchException $e) {
            if ($e->hostBlocked) {
                // The browser host's own block list: policy, not a try.
                return self::SKIPPED;
            }

            $this->recordAttempt($listing, 'needs_browser', "Browser tier: {$e->getMessage()}");

            return self::FAILED;
        }

        // The posting is gone; a browser won't change that.
        if (in_array($page->status, [404, 410], true)) {
            $this->recordAttempt($listing, 'enrichment_failed', "HTTP {$page->status} in browser");

            return self::GONE;
        }

        $access = $this->pageAccess->assessRendered($page->text, $page->title);

        if ($access['verdict'] !== PageAccess::READABLE) {
            $this->recordAttempt($listing, 'needs_browser', "Browser tier: {$access['reason']}");

            return self::STILL_BLOCKED;
        }

        $this->recordAttempt($listing, 'fetched', null, $page->text);

        return self::FETCHED;
    }

    private function recordAttempt(Listing $listing, string $state, ?string $reason, ?string $text = null): void
    {
        $changes = [
            'state' => $state,
            'filter_reason' => $reason,
            'browser_attempts' => $listing->browser_attempts + 1,
            'browser_attempted_at' => Carbon::now(),
        ];

        if ($text !== null) {
            $changes['raw_text'] = $text;
        }

        $listing->update($changes);
    }

    private function isSkippedHost(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        foreach ((array) config('magpie.browser.skip_hosts') as $skip) {
            $skip = strtolower(trim((string) $skip));

            if ($skip !== '' && ($host === $skip || str_ends_with($host, '.'.$skip))) {
                return true;
            }
        }

        return false;
    }
}
