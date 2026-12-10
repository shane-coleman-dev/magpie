<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Stats;

use App\Models\Listing;
use App\Services\BrowserEnrichmentService;
use App\Support\StatsRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The browser tier (shared Chrome VM) for the dashboard's "Claude in
 * Chrome" tile: listings opened in the browser in the given range
 * (by browser_attempted_at), how many of those got through (no longer
 * needs_browser or enrichment_failed) vs. are still blocked, and how
 * many are waiting for the browser right now (not range-bound).
 */
final class BrowserStatsAction
{
    public function __invoke(Request $request): JsonResponse
    {
        $range = StatsRange::fromRequest($request);
        $userId = $request->user()->id;

        $opened = $range->apply(Listing::query()->where('user_id', $userId)->whereNotNull('browser_attempted_at'), 'browser_attempted_at');

        $gotThrough = (clone $opened)->whereNotIn('state', ['needs_browser', 'enrichment_failed'])->count();
        $stillBlocked = (clone $opened)->where('state', 'needs_browser')->count();
        $total = (clone $opened)->count();

        $waiting = Listing::query()
            ->where('user_id', $userId)
            ->where('state', 'needs_browser')
            ->where('browser_attempts', '<', (int) config('magpie.browser.max_attempts'))
            ->count();

        return response()->json([
            'data' => [
                'enabled' => BrowserEnrichmentService::enabled(),
                'opened' => $total,
                'got_through' => $gotThrough,
                'still_blocked' => $stillBlocked,
                'waiting' => $waiting,
            ],
            'meta' => $range->meta(),
        ]);
    }
}
