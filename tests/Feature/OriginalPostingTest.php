<?php

declare(strict_types=1);

use App\Contracts\OriginalPostingSearcher;
use App\Llm\CliOriginalPostingSearcher;
use App\Llm\LlmDriverException;
use App\Llm\LlmRateLimitedException;
use App\Models\Listing;
use App\Models\ListingScore;
use App\Models\User;
use App\Services\OriginalPostingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeOriginalPostingSearcher;

beforeEach(function () {
    $this->user = User::factory()->create();
});

function paidListing(User $user, string $rating = 'Strong', string $url = 'https://www.jobleads.com/us/job/senior-laravel-backend-engineer--e1', array $extra = []): Listing
{
    $listing = Listing::factory()->for($user)->create([
        'canonical_url' => $url,
        'company' => 'MD Integrations',
        'title' => 'Senior Laravel Backend Engineer — Remote & API-Driven',
        'state' => 'scored',
        ...$extra,
    ]);
    ListingScore::factory()->create(['listing_id' => $listing->id, 'rating' => $rating, 'fit_percent' => 80]);

    return $listing;
}

function useSearcher(?array $answer = null, bool $rateLimited = false): FakeOriginalPostingSearcher
{
    $fake = new FakeOriginalPostingSearcher($answer, $rateLimited);
    app()->instance(OriginalPostingSearcher::class, $fake);

    return $fake;
}

function answer(string $url, string $confidence = 'high', ?string $note = null): array
{
    return ['url' => $url, 'employer' => 'MD Integrations', 'title_there' => 'Senior Backend Engineer', 'confidence' => $confidence, 'note' => $note];
}

const RIPPLING = 'https://ats.rippling.com/mdintegrations/jobs/5728cf10';

function readablePosting(string $body = '', string $title = 'Senior Backend Engineer'): string
{
    $body = $body !== '' ? $body : 'MD Integrations is hiring a Senior Backend Engineer to build Laravel APIs for telehealth. '.str_repeat('You will design, build and maintain scalable server-side applications. ', 12);

    return "<html><head><title>{$title}</title></head><body><main>{$body}</main></body></html>";
}

test('paid hosts are recognised, subdomains included, and nothing else', function (string $url, ?string $expected) {
    expect(OriginalPostingService::paidHost($url))->toBe($expected);
})->with([
    ['https://www.jobleads.com/us/job/x', 'jobleads.com'],
    ['https://jobleads.com/x', 'jobleads.com'],
    ['https://www.flexjobs.com/publicjobs/x', 'flexjobs.com'],
    ['https://notjobleads.com/x', null],
    ['https://ats.rippling.com/x', null],
]);

test('only Strong and Moderate paid-source listings not yet looked up are eligible, Strong first', function () {
    $moderate = paidListing($this->user, 'Moderate', 'https://www.jobleads.com/us/job/a');
    $strong = paidListing($this->user, 'Strong', 'https://www.flexjobs.com/publicjobs/b');
    paidListing($this->user, 'Weak', 'https://www.jobleads.com/us/job/c');
    paidListing($this->user, 'Strong', 'https://boards.greenhouse.io/acme/jobs/1');
    paidListing($this->user, 'Strong', 'https://www.jobleads.com/us/job/d', ['original_status' => 'not_found']);
    paidListing($this->user, 'Strong', 'https://www.jobleads.com/us/job/e', ['original_status' => 'failed', 'original_attempts' => 2]);
    $retry = paidListing($this->user, 'Moderate', 'https://www.jobleads.com/us/job/f', ['original_status' => 'failed', 'original_attempts' => 1]);

    $ids = app(OriginalPostingService::class)->eligible($this->user)->pluck('id')->all();

    expect($ids[0])->toBe($strong->id)
        ->and($ids)->toEqualCanonicalizing([$strong->id, $moderate->id, $retry->id]);
});

test('a found posting that loads and names the job becomes the link', function () {
    useSearcher(answer(RIPPLING, 'medium', 'Title differs from the JobLeads wording.'));
    Http::fake([RIPPLING => Http::response(readablePosting(), 200)]);
    $listing = paidListing($this->user);

    expect(app(OriginalPostingService::class)->lookUp($listing))->toBe('found');

    $listing->refresh();
    expect($listing->original_url)->toBe(RIPPLING)
        ->and($listing->original_status)->toBe('found')
        ->and($listing->original_attempts)->toBe(1)
        ->and($listing->original_note)->toBe('Title differs from the JobLeads wording.');
});

test('suggestions that cannot be used are not linked', function (array $answer, ?int $status, string $noteContains) {
    useSearcher($answer);
    if ($status !== null) {
        Http::fake(['*' => Http::response($status === 200 ? readablePosting('An unrelated page about gardening tools and seasonal planting. '.str_repeat('Soil, seeds and sun. ', 20), 'Garden supplies') : 'gone', $status)]);
    } else {
        Http::preventStrayRequests();
    }
    $listing = paidListing($this->user);

    expect(app(OriginalPostingService::class)->lookUp($listing))->toBe('not_found');

    $listing->refresh();
    expect($listing->original_url)->toBeNull()
        ->and($listing->original_note)->toContain($noteContains);
})->with([
    'nothing found' => [['url' => null, 'employer' => null, 'title_there' => null, 'confidence' => 'low', 'note' => 'Employer name is hidden.'], null, 'Employer name is hidden.'],
    'another paid board' => [answer('https://www.flexjobs.com/publicjobs/x'), null, 'paid boards'],
    'low confidence' => [answer(RIPPLING, 'low'), null, 'not confident enough'],
    'gone' => [answer(RIPPLING), 404, 'gone'],
    'page about something else, medium confidence' => [answer(RIPPLING, 'medium'), 200, "didn't mention"],
]);

test('a page that needs a browser is kept on medium or high confidence, noted as unchecked', function () {
    useSearcher(answer(RIPPLING, 'medium'));
    Http::fake([RIPPLING => Http::response('<html><head><title>Jobs</title></head><body><div id="app"></div></body></html>', 200)]);
    $listing = paidListing($this->user);

    expect(app(OriginalPostingService::class)->lookUp($listing))->toBe('found')
        ->and($listing->refresh()->original_note)->toContain('Not checked');
});

test('a search error is recorded as failed and retried; a usage limit records nothing', function () {
    $listing = paidListing($this->user);

    app()->instance(OriginalPostingSearcher::class, new class implements OriginalPostingSearcher
    {
        public function search(Listing $listing): array
        {
            throw new LlmDriverException('CLI broke');
        }

        public function findApplicationPage(Listing $listing): array
        {
            throw new LlmDriverException('CLI broke');
        }
    });
    expect(app(OriginalPostingService::class)->lookUp($listing))->toBe('failed')
        ->and($listing->refresh()->original_status)->toBe('failed');

    $other = paidListing($this->user, 'Strong', 'https://www.jobleads.com/us/job/other');
    useSearcher(rateLimited: true);
    expect(fn () => app(OriginalPostingService::class)->lookUp($other))->toThrow(LlmRateLimitedException::class);
    expect($other->refresh()->original_status)->toBeNull()
        ->and($other->original_attempts)->toBe(0);
});

test('the listing API links to the original when there is one', function () {
    $listing = paidListing($this->user, extra: ['original_url' => RIPPLING, 'original_status' => 'found']);
    $plain = Listing::factory()->for($this->user)->create(['canonical_url' => 'https://boards.greenhouse.io/acme/jobs/1']);

    $rows = collect($this->actingAs($this->user)->getJson('/api/listings')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$listing->id])->toMatchArray(['apply_url' => RIPPLING, 'paid_source' => 'jobleads.com', 'original_status' => 'found'])
        ->and($rows[$plain->id])->toMatchArray(['apply_url' => 'https://boards.greenhouse.io/acme/jobs/1', 'paid_source' => null]);
});

test('the CLI search runs claude with web search as its only tool and parses the answer', function () {
    Process::fake(['*' => Process::result(json_encode(['result' => "```json\n".json_encode(answer(RIPPLING))."\n```", 'total_cost_usd' => 0.03]))]);
    $listing = paidListing($this->user);

    $result = app(CliOriginalPostingSearcher::class)->search($listing);

    expect($result['url'])->toBe(RIPPLING)->and($result['confidence'])->toBe('high');
    Process::assertRan(function ($process) {
        $command = $process->command;

        return in_array('--restricted', $command, true)
            && $command[array_search('--tools', $command, true) + 1] === 'WebSearch'
            && $command[array_search('--allowedTools', $command, true) + 1] === 'WebSearch'
            && ! in_array('WebFetch', $command, true);
    });
});

test('the CLI search reports a usage limit as rate limited', function () {
    Process::fake(['*' => Process::result(json_encode(['is_error' => true, 'result' => 'Claude usage limit reached']), exitCode: 1)]);

    app(CliOriginalPostingSearcher::class)->search(paidListing($this->user));
})->throws(LlmRateLimitedException::class);

test('confidence outside high/medium/low counts as low', function () {
    expect(CliOriginalPostingSearcher::parse('{"url": "https://x.test", "confidence": "certain"}')['confidence'])->toBe('low');
});
