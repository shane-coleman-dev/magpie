<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Yeti;

use App\Models\Listing;
use App\Models\ListingComment;
use App\Models\ListingSource;
use App\Models\Preference;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The shape of a listing for Yeti: short in lists, fuller for one listing.
 * "Shown" means what the dashboard shows by default (ListingResource::hiddenReason):
 * not filtered out, fetched, and Claude's fit at or above the owner's minimum.
 */
final class YetiListingView
{
    public const RATINGS = ['Strong', 'Moderate', 'Weak'];

    public static function owner(): User
    {
        $user = User::admin();
        abort_if($user === null, 503, User::MISSING_ADMIN_MESSAGE);

        return $user;
    }

    public static function minFit(User $user): int
    {
        return (int) Preference::forUser($user)->min_fit_percent;
    }

    /**
     * @param  Builder<Listing>  $query
     * @return Builder<Listing>
     */
    public static function onlyShown(Builder $query, int $minFit): Builder
    {
        return $query
            ->whereNotIn('listings.state', ['filtered_out', 'enrichment_failed'])
            ->where(fn (Builder $q) => $q
                ->whereNull('listing_scores.fit_percent')
                ->orWhere('listing_scores.fit_percent', '>=', $minFit));
    }

    /**
     * @return array<string, mixed>
     */
    public static function brief(Listing $listing, int $minFit): array
    {
        $out = [
            'id' => $listing->id,
            'title' => $listing->title,
            'company' => $listing->company,
            'location' => $listing->location_text,
            'remote' => $listing->remote_type,
            'status' => $listing->status,
            'applied_at' => self::day($listing->applied_at),
            'first_seen' => self::day($listing->first_seen_at),
            'rating' => $listing->score?->rating,
            'fit_percent' => $listing->score?->fit_percent,
            'match_percent' => $listing->match_percent,
            'salary' => $listing->salary?->snippet,
            'sources' => $listing->sources
                ->map(fn (ListingSource $s) => $s->site_id === null ? 'email' : $s->site?->name)
                ->filter()->unique()->values()->all(),
            'apply_url' => $listing->original_url ?? $listing->canonical_url,
        ];

        $hidden = self::hiddenReason($listing, $minFit);
        if ($hidden !== null) {
            $out['hidden_reason'] = $hidden;
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== []);
    }

    /**
     * @return array<string, mixed>
     */
    public static function full(Listing $listing, int $minFit): array
    {
        $out = self::brief($listing, $minFit);
        $out['status_reason'] = $listing->status_reason;
        $out['reasons'] = $listing->score?->reasons;
        $out['commentary'] = $listing->score?->commentary;
        $out['posting'] = $listing->summary(2000);
        $out['application_prep'] = $listing->apply_prep_status;
        $out['notes'] = $listing->comments
            ->map(fn (ListingComment $c) => [
                'kind' => $c->kind,
                'author' => $c->author,
                'text' => mb_substr((string) $c->body, 0, 3000),
            ])->values()->all();

        return array_filter($out, fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /** A date (the model's PHPDoc says string, the casts give Carbon). */
    private static function day(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ($value instanceof \DateTimeInterface ? $value : new \DateTimeImmutable((string) $value))->format('Y-m-d');
    }

    private static function hiddenReason(Listing $listing, int $minFit): ?string
    {
        if (in_array($listing->state, ['filtered_out', 'enrichment_failed'], true)) {
            return $listing->filter_reason ?? ($listing->state === 'filtered_out' ? 'Filtered out' : 'Posting could not be fetched');
        }
        $fit = $listing->score?->fit_percent;

        return $fit !== null && $fit < $minFit ? "Claude fit {$fit}% is below the {$minFit}% minimum" : null;
    }
}
