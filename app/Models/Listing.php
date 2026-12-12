<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\ListingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array<string, mixed>|null $filter_flags
 */
#[Fillable([
    'user_id',
    'canonical_url',
    'company',
    'title',
    'location_text',
    'remote_type',
    'raw_text',
    'content_hash',
    'state',
    'status',
    'status_reason',
    'applied_at',
    'first_seen_at',
    'filter_reason',
    'filter_flags',
    'browser_attempts',
    'browser_attempted_at',
    'match_percent',
    'original_url',
    'original_status',
    'original_note',
    'original_attempts',
    'original_checked_at',
    'apply_prep_status',
    'apply_prep_url',
    'apply_prep_attempts',
    'apply_prep_at',
])]
class Listing extends Model
{
    /** @use HasFactory<ListingFactory> */
    use HasFactory;

    /**
     * Pipeline processing states (spec section 4 "state").
     */
    public const STATES = ['new', 'fetched', 'filtered_out', 'filtered_in', 'scored', 'enrichment_failed', 'needs_browser'];

    /**
     * User-facing triage statuses (spec section 4 "listing_status").
     */
    public const STATUSES = ['new', 'applied', 'not_interested'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<ListingStatusHistory, $this>
     */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ListingStatusHistory::class)->latest('created_at');
    }

    /**
     * @return HasOne<ListingSalary, $this>
     */
    public function salary(): HasOne
    {
        return $this->hasOne(ListingSalary::class);
    }

    /**
     * @return HasOne<ListingScore, $this>
     */
    public function score(): HasOne
    {
        return $this->hasOne(ListingScore::class);
    }

    /**
     * @return HasMany<ListingSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(ListingSource::class);
    }

    /**
     * @return HasMany<ListingComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(ListingComment::class);
    }

    /**
     * The posting text on one line, whitespace collapsed and cut to
     * $chars characters: what goes into a prompt as "text from the listing".
     */
    public function summary(int $chars): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $this->raw_text)), 0, $chars);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'browser_attempts' => 'integer',
            'match_percent' => 'integer',
            'browser_attempted_at' => 'datetime',
            'original_attempts' => 'integer',
            'original_checked_at' => 'datetime',
            'apply_prep_attempts' => 'integer',
            'apply_prep_at' => 'datetime',
            'first_seen_at' => 'datetime',
            'applied_at' => 'datetime',
            'filter_flags' => 'array',
        ];
    }
}
