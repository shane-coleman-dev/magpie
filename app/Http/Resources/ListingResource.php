<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Listing;
use App\Models\ListingComment;
use App\Models\ListingSource;
use App\Services\OriginalPostingService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Listing
 */
final class ListingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'canonical_url' => $this->canonical_url,
            // Where the title links: the free original when one was found
            // for a listing seen on a paid board, else the listing itself.
            'apply_url' => $this->original_url ?? $this->canonical_url,
            'paid_source' => OriginalPostingService::paidHost($this->canonical_url),
            'original_url' => $this->original_url,
            'original_status' => $this->original_status,
            'original_note' => $this->original_note,
            'apply_prep_status' => $this->apply_prep_status,
            'apply_prep_url' => $this->apply_prep_url,
            'comments' => $this->whenLoaded('comments', fn () => $this->comments->map(fn (ListingComment $comment) => [
                'id' => $comment->id,
                'kind' => $comment->kind,
                'author' => $comment->author,
                'body' => $comment->body,
                'updated_at' => $comment->updated_at,
            ])->values()),
            'company' => $this->company,
            'title' => $this->title,
            'location_text' => $this->location_text,
            'remote_type' => $this->remote_type,
            'state' => $this->state,
            'status' => $this->status,
            'status_reason' => $this->status_reason,
            'applied_at' => $this->applied_at,
            'first_seen_at' => $this->first_seen_at,
            'filter_reason' => $this->filter_reason,
            'filter_flags' => $this->filter_flags,
            'match_percent' => $this->match_percent,
            'hidden_reason' => $this->hiddenReason($request),
            'score' => $this->whenLoaded('score', fn () => $this->score ? [
                'rating' => $this->score->rating,
                'fit_percent' => $this->score->fit_percent,
                'reasons' => $this->score->reasons,
                'commentary' => $this->score->commentary,
            ] : null),
            'salary' => $this->whenLoaded('salary', fn () => $this->salary ? [
                'tiers' => $this->salary->tiers,
                'snippet' => $this->salary->snippet,
                'status' => $this->salary->status,
                'tiered' => $this->salary->tiered,
                'parse_confidence' => $this->salary->parse_confidence,
            ] : null),
            'sources' => $this->whenLoaded(
                'sources',
                // No site means email intake (site_id is also nulled if a site is deleted).
                fn () => $this->sources->map(fn (ListingSource $source) => $source->site_id === null ? 'email' : $source->site->name)->unique()->values(),
            ),
        ];
    }

    /**
     * Why the dashboard hides this listing by default (null = shown):
     * a filter rejected it, the posting is gone, or Claude's fit came in
     * under the owner's minimum. Hidden listings stay in the database so
     * they're recognised (and skipped) when they turn up again.
     */
    private function hiddenReason(Request $request): ?string
    {
        if (in_array($this->state, ['filtered_out', 'enrichment_failed'], true)) {
            return $this->filter_reason ?? ($this->state === 'filtered_out' ? 'Filtered out' : 'Posting could not be fetched');
        }

        $minFit = $request->attributes->get('min_fit_percent');
        $fit = $this->relationLoaded('score') ? $this->score?->fit_percent : null;

        if ($fit !== null && $minFit !== null && $fit < $minFit) {
            return "Claude fit {$fit}% is below your {$minFit}% minimum";
        }

        return null;
    }
}
