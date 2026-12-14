<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Yeti;

use App\Models\Listing;
use Illuminate\Http\JsonResponse;

/** GET /api/yeti/listings/{id}: one listing in full (Claude's reasons, posting text, prep notes). */
final class YetiListingAction
{
    public function __invoke(int $id): JsonResponse
    {
        $user = YetiListingView::owner();
        $listing = Listing::where('user_id', $user->id)
            ->with(['score', 'salary', 'sources.site', 'comments'])
            ->find($id);
        abort_if($listing === null, 404, "No listing {$id}.");

        return response()->json(YetiListingView::full($listing, YetiListingView::minFit($user)));
    }
}
