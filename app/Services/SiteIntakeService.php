<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\BrowserFetcher;
use App\Intake\BrowserListDriver;
use App\Intake\IntakeDriver;
use App\Intake\IntakeDriverRegistry;
use App\Intake\ResolvesRequestUrl;
use App\Models\Site;
use App\Support\PageAccess;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Runs site intake drivers and feeds every stub they return through the
 * dedupe/create logic (ListingIntakeService), recording the outcome on
 * each site itself so the dashboard/admin panel can show per-site
 * status (spec sections 5 and 10).
 *
 * Sites with driver "browser" are search-result pages read through the
 * Chrome VM instead of a plain fetch, one at a time (the VM serializes
 * fetches anyway), after the pooled HTTP sites.
 */
final class SiteIntakeService
{
    public function __construct(
        private readonly IntakeDriverRegistry $registry,
        private readonly ListingIntakeService $listingIntake,
        private readonly PageAccess $pageAccess,
        private readonly BrowserFetcher $browser,
        private readonly BrowserListDriver $browserList,
    ) {}

    /**
     * @return int number of stubs processed (new or already-existing)
     */
    public function run(Site $site): int
    {
        if ($site->driver === 'browser') {
            return $this->runBrowser($site);
        }

        try {
            $driver = $this->registry->resolve($site);
            $url = $this->requestUrl($site, $driver);
        } catch (Throwable $e) {
            $this->markFailed($site, $e);

            return 0;
        }

        // Same fetch the pooled path makes, so a single "Run now" and a
        // scheduled run judge the response identically.
        try {
            $response = Http::withHeaders($driver->headers())
                ->timeout((int) config('magpie.run.intake_timeout_seconds'))
                ->get($url);
        } catch (Throwable $e) {
            $response = $e;
        }

        return $this->processPooledResponse($site, $driver, $response);
    }

    /**
     * Fetches every given site concurrently via Http::pool() (spec
     * section 8: pooled intake with a per-site timeout, one site's
     * failure never blocking another's) and feeds each site's stubs
     * through the same dedupe/create logic as run(). Used by the run
     * orchestrator's intake stage; run() (above) stays for the single-
     * site "run now" admin action, where pooling buys nothing.
     *
     * @param  Collection<int, Site>  $sites
     * @return array<int, int> site id => stub count processed
     */
    public function runMany(Collection $sites): array
    {
        $results = [];
        $drivers = [];
        $urls = [];

        $browserSites = $sites->filter(fn (Site $site) => $site->driver === 'browser');
        $sites = $sites->reject(fn (Site $site) => $site->driver === 'browser');

        foreach ($sites as $site) {
            try {
                $drivers[$site->id] = $this->registry->resolve($site);
                $urls[$site->id] = $this->requestUrl($site, $drivers[$site->id]);
            } catch (Throwable $e) {
                unset($drivers[$site->id]);
                $this->markFailed($site, $e);
                $results[$site->id] = 0;
            }
        }

        $poolable = $sites->filter(fn (Site $site) => isset($drivers[$site->id]));

        if ($poolable->isNotEmpty()) {
            $timeout = (int) config('magpie.run.intake_timeout_seconds');

            // Pool::as() keys are plain PHP array keys, so a numeric-looking
            // key like (string) $site->id is auto-cast back to an int by PHP
            // itself — the array Http::pool() returns is really keyed by int.
            /** @var array<int, Response|Throwable> $responses */
            $responses = Http::pool(function (Pool $pool) use ($poolable, $drivers, $urls, $timeout) {
                foreach ($poolable as $site) {
                    $pool->as((string) $site->id)
                        ->withHeaders($drivers[$site->id]->headers())
                        ->timeout($timeout)
                        ->get($urls[$site->id]);
                }
            });

            foreach ($poolable as $site) {
                $response = $responses[$site->id] ?? throw new RuntimeException("Pooled fetch produced no response for site {$site->id}");
                $results[$site->id] = $this->processPooledResponse($site, $drivers[$site->id], $response);
            }
        }

        foreach ($browserSites as $site) {
            $results[$site->id] = $this->runBrowser($site);
        }

        return $results;
    }

    private function requestUrl(Site $site, IntakeDriver $driver): string
    {
        return $driver instanceof ResolvesRequestUrl ? $driver->requestUrl($site) : $site->url;
    }

    /**
     * A search-result page loaded in Chrome: one stub per job link. Zero
     * job links on a page that loaded means the owner isn't logged in
     * there (or the page changed), which the Sites page shows as
     * "needs login" rather than a quiet "ok, nothing new".
     */
    private function runBrowser(Site $site): int
    {
        if (! (bool) config('magpie.browser.enabled')) {
            $this->markFailed($site, new RuntimeException('The browser tier is turned off (MAGPIE_BROWSER_ENABLED)'));

            return 0;
        }

        try {
            $page = $this->browser->fetch($site->url);
            $stubs = $this->browserList->parse($site, $page);

            // Job links found means the page worked, however short its
            // text; only an empty result needs explaining.
            if ($stubs === []) {
                $access = $this->pageAccess->assessRendered($page->text, $page->title);

                $this->markNeedsLogin($site, $access['verdict'] === PageAccess::NEEDS_BROWSER
                    ? $access['reason']
                    : 'No job links on the page — log in to the site in Chrome, or its layout changed');

                return 0;
            }

            foreach ($stubs as $stub) {
                $this->listingIntake->firstOrCreateFromStub($site->user_id, $stub, $site->id);
            }

            $this->markOk($site);

            return count($stubs);
        } catch (Throwable $e) {
            $this->markFailed($site, $e);

            return 0;
        }
    }

    private function processPooledResponse(Site $site, IntakeDriver $driver, Response|Throwable $response): int
    {
        try {
            if ($response instanceof Throwable) {
                throw $response;
            }

            // An html page that has grown a login wall, bot check or
            // JS-only rendering since it was added would otherwise just
            // parse to zero listings, indistinguishable from "no jobs
            // today". Feeds and APIs aren't pages, so they're not judged.
            if ($site->driver === 'html') {
                $access = $this->pageAccess->assess($response);

                if ($access['verdict'] === PageAccess::NEEDS_BROWSER) {
                    $this->markNeedsLogin($site, $access['reason']);

                    return 0;
                }
            }

            $response->throw();

            $stubs = $driver->parse($site, $response);

            foreach ($stubs as $stub) {
                $this->listingIntake->firstOrCreateFromStub($site->user_id, $stub, $site->id);
            }

            $this->markOk($site);

            return count($stubs);
        } catch (Throwable $e) {
            $this->markFailed($site, $e);

            return 0;
        }
    }

    private function markOk(Site $site): void
    {
        $site->update(['last_run_at' => Carbon::now(), 'last_status' => 'ok']);
    }

    private function markNeedsLogin(Site $site, ?string $reason): void
    {
        Log::warning('Site now needs a browser', ['site_id' => $site->id, 'site' => $site->name, 'reason' => $reason]);

        $site->update(['last_run_at' => Carbon::now(), 'last_status' => 'needs_login']);
    }

    private function markFailed(Site $site, Throwable $e): void
    {
        Log::error('Site intake failed', ['site_id' => $site->id, 'site' => $site->name, 'error' => $e->getMessage()]);

        $site->update(['last_run_at' => Carbon::now(), 'last_status' => 'error']);
    }
}
