<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Yeti;

use App\Models\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/yeti/listings: the owner's listings, best first (rating, then newest), like
 * the dashboard. Filters: status (new|applied|not_interested|any, default new),
 * rating, q (title/company/location), since (YYYY-MM-DD, first seen), include_hidden,
 * limit (max 50).
 */
final class YetiListingsAction
{
    public function __invoke(Request $request): JsonResponse
    {
        $args = $request->validate([
            'status' => ['nullable', 'in:new,applied,not_interested,any'],
            'rating' => ['nullable', 'in:'.implode(',', YetiListingView::RATINGS)],
            'q' => ['nullable', 'string', 'max:100'],
            'since' => ['nullable', 'date_format:Y-m-d'],
            'include_hidden' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = YetiListingView::owner();
        $minFit = YetiListingView::minFit($user);
        $status = $args['status'] ?? 'new';

        $query = Listing::where('listings.user_id', $user->id)
            ->leftJoin('listing_scores', 'listing_scores.listing_id', '=', 'listings.id')
            ->select('listings.*')
            ->with(['score', 'salary', 'sources.site']);

        if (! ($args['include_hidden'] ?? false)) {
            YetiListingView::onlyShown($query, $minFit);
        }
        if ($status !== 'any') {
            $query->where('listings.status', $status);
        }
        if (isset($args['rating'])) {
            $query->where('listing_scores.rating', $args['rating']);
        }
        if (isset($args['since'])) {
            $query->where('listings.first_seen_at', '>=', $args['since']);
        }
        if (isset($args['q']) && trim($args['q']) !== '') {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower(trim($args['q']))).'%';
            $query->where(fn ($q) => $q
                ->whereRaw("lower(listings.title) like ? escape '\\'", [$like])
                ->orWhereRaw("lower(listings.company) like ? escape '\\'", [$like])
                ->orWhereRaw("lower(coalesce(listings.location_text, '')) like ? escape '\\'", [$like]));
        }

        $total = (clone $query)->count();
        $listings = $query
            ->orderByRaw("CASE listing_scores.rating WHEN 'Strong' THEN 0 WHEN 'Moderate' THEN 1 WHEN 'Weak' THEN 2 ELSE 3 END")
            ->orderByDesc($status === 'applied' ? 'listings.applied_at' : 'listings.first_seen_at')
            ->limit((int) ($args['limit'] ?? 15))
            ->get();

        return response()->json([
            'total' => $total,
            'shown' => $listings->count(),
            'listings' => $listings->map(fn (Listing $l) => YetiListingView::brief($l, $minFit))->values(),
        ]);
    }
}
