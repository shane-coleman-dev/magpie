<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Yeti;

use App\Models\Listing;
use App\Models\Run;
use Illuminate\Http\JsonResponse;

/** GET /api/yeti/summary: counts and the last run, for "how's the job search going?". */
final class YetiSummaryAction
{
    public function __invoke(): JsonResponse
    {
        $user = YetiListingView::owner();
        $minFit = YetiListingView::minFit($user);
        $base = fn () => Listing::where('listings.user_id', $user->id)
            ->leftJoin('listing_scores', 'listing_scores.listing_id', '=', 'listings.id');

        $shown = YetiListingView::onlyShown($base(), $minFit);
        $byRating = (clone $shown)->where('listings.status', 'new')
            ->selectRaw("coalesce(listing_scores.rating, 'Unscored') as rating, count(*) as n")
            ->groupBy('rating')->pluck('n', 'rating');

        $run = Run::latest('started_at')->first();

        return response()->json([
            'total_tracked' => $base()->count(),
            'shown_on_dashboard' => (clone $shown)->count(),
            'by_status' => $base()->selectRaw('listings.status, count(*) as n')->groupBy('listings.status')->pluck('n', 'status'),
            'new_shown_by_rating' => $byRating,
            'found_this_week' => (clone $shown)->where('listings.first_seen_at', '>=', now()->subDays(7))->count(),
            'min_fit_percent' => $minFit,
            'last_applied' => $base()->whereNotNull('listings.applied_at')->max('listings.applied_at'),
            'last_run' => $run === null ? null : [
                'status' => $run->status,
                'trigger' => $run->trigger,
                'started_at' => $run->started_at->toIso8601String(),
                'ended_at' => $run->ended_at?->toIso8601String(),
            ],
        ]);
    }
}
