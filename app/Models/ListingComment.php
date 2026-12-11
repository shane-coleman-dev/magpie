<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note attached to a listing. Kind "application_questions" is the one
 * application prep writes: the form's questions and draft answers.
 *
 * @property int $id
 * @property int $listing_id
 * @property string $kind
 * @property string $author
 * @property string $body
 * @property array<string, mixed>|null $meta
 */
#[Fillable(['listing_id', 'kind', 'author', 'body', 'meta'])]
class ListingComment extends Model
{
    public const APPLICATION_QUESTIONS = 'application_questions';

    /**
     * @return BelongsTo<Listing, $this>
     */
    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['meta' => 'array'];
    }
}
