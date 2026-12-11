<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Contracts\OriginalPostingSearcher;
use App\Llm\LlmRateLimitedException;
use App\Models\Listing;

class FakeOriginalPostingSearcher implements OriginalPostingSearcher
{
    /** @var array<int, int> listing ids searched */
    public array $searched = [];

    /**
     * @param  array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}|null  $answer
     */
    public function __construct(
        public ?array $answer = null,
        public bool $rateLimited = false,
    ) {}

    public function search(Listing $listing): array
    {
        $this->searched[] = $listing->id;

        if ($this->rateLimited) {
            throw new LlmRateLimitedException('usage limit');
        }

        return $this->answer ?? ['url' => null, 'employer' => null, 'title_there' => null, 'confidence' => 'low', 'note' => 'Nothing found.'];
    }

    /** @var array<int, int> listing ids searched for an application page */
    public array $applicationSearched = [];

    /** @var array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}|null */
    public ?array $applicationAnswer = null;

    public function findApplicationPage(Listing $listing): array
    {
        $this->applicationSearched[] = $listing->id;

        if ($this->rateLimited) {
            throw new LlmRateLimitedException('usage limit');
        }

        return $this->applicationAnswer ?? ['url' => null, 'employer' => null, 'title_there' => null, 'confidence' => 'low', 'note' => 'Nothing found.'];
    }
}
