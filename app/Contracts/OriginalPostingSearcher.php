<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Llm\LlmRateLimitedException;
use App\Models\Listing;

/**
 * Looks on the web for where a job seen on a paid board is posted for
 * free, ideally the employer's own careers page or applicant-tracking
 * system. Only searches: the URL it suggests is checked by Magpie itself.
 */
interface OriginalPostingSearcher
{
    /**
     * @return array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}
     *
     * @throws LlmRateLimitedException
     */
    public function search(Listing $listing): array;

    /**
     * The employer's own application page for this job (careers site or
     * applicant-tracking system), for application prep. Same shape.
     *
     * @return array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}
     *
     * @throws LlmRateLimitedException
     */
    public function findApplicationPage(Listing $listing): array;
}
