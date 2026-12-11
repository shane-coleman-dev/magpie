<?php

declare(strict_types=1);

use App\Contracts\LlmDriver;
use App\Llm\CliLlmDriver;
use App\Llm\ScoringPromptBuilder;
use App\Models\Listing;
use App\Models\ListingScore;
use App\Models\Preference;
use App\Models\User;
use App\Services\ListingFilterService;
use App\Services\ListingScoringService;
use App\Support\MatchScorer;
use Illuminate\Support\Facades\Process;
use Tests\Support\FakeLlmDriver;

const PHP_RESUME = 'Senior PHP developer, 9 years. Laravel, Symfony, MySQL, PostgreSQL, Redis, REST APIs, Vue.js, '
    .'TypeScript, Docker, AWS, CI/CD, PHPUnit, queues, payments integrations, code review, mentoring backend engineers.';

const PHP_POSTING = 'Senior Laravel Developer. We are hiring a senior PHP engineer to build our Laravel platform. '
    .'You will design REST APIs, work with MySQL and Redis, write PHPUnit tests, ship Vue.js and TypeScript features, '
    .'run Docker on AWS, and review code. Laravel queues, payments integrations and PostgreSQL a plus. PHP 8, Laravel 11.';

const NURSE_POSTING = 'Registered Nurse - ICU. Provide direct patient care in our intensive care unit. Administer medications, '
    .'monitor vital signs, chart in Epic, coordinate with physicians. Active RN license, BLS and ACLS certification, '
    .'ventilator and telemetry experience. Rotating night shifts, weekends, holidays. Nursing patient advocacy and triage.';

function profile(array $attributes = []): Preference
{
    return Preference::factory()->create(array_merge(['resume_text' => PHP_RESUME], $attributes));
}

// ---------- MatchScorer ----------

test('a matching posting clears the 20% bar and a clear mismatch does not', function () {
    $scorer = app(MatchScorer::class);
    $prefs = profile();

    $good = $scorer->score('Senior Laravel Developer', PHP_POSTING, $prefs);
    $bad = $scorer->score('Registered Nurse - ICU', NURSE_POSTING, $prefs);

    expect($good)->toBeGreaterThanOrEqual(20);
    expect($bad)->toBeLessThan(20);
    expect($good)->toBeGreaterThan($bad);
});

test('a target-title pattern in the title raises the match', function () {
    $scorer = app(MatchScorer::class);

    $without = $scorer->score('Registered Nurse - ICU', NURSE_POSTING, profile());
    $with = $scorer->score('Registered Nurse - ICU', NURSE_POSTING, profile(['include_titles' => ['nurse']]));

    expect($with)->toBeGreaterThan($without);
});

test('with no resume, titles or stack there is nothing to compare, so no score', function () {
    expect(app(MatchScorer::class)->score('Anything', PHP_POSTING, profile(['resume_text' => null])))->toBeNull();
});

test('the match stays within 0-100', function () {
    $score = app(MatchScorer::class)->score('Senior Laravel Developer', PHP_RESUME, profile());

    expect($score)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
});

// ---------- Gate 1 in the hard filters ----------

function fetchedListing(Preference $prefs, string $title, string $text): Listing
{
    return Listing::factory()->create([
        'user_id' => $prefs->user_id,
        'state' => 'fetched',
        'title' => $title,
        'raw_text' => $text,
        'remote_type' => 'remote',
        'location_text' => null,
    ]);
}

test('a listing under the match minimum is filtered out before scoring, with the reason and its match', function () {
    $prefs = profile();
    $listing = fetchedListing($prefs, 'Registered Nurse - ICU', NURSE_POSTING.' PHP');

    $result = app(ListingFilterService::class)->runHardFilters($listing, $prefs);

    expect($result->isFail())->toBeTrue();
    $listing->refresh();
    expect($listing->state)->toBe('filtered_out');
    expect($listing->filter_reason)->toContain('below your 20% minimum');
    expect($listing->match_percent)->toBeLessThan(20);
});

test('a listing at or over the match minimum goes on to scoring with its match stored', function () {
    $prefs = profile();
    $listing = fetchedListing($prefs, 'Senior Laravel Developer', PHP_POSTING);

    app(ListingFilterService::class)->runHardFilters($listing, $prefs);

    $listing->refresh();
    expect($listing->state)->toBe('filtered_in');
    expect($listing->match_percent)->toBeGreaterThanOrEqual(20);
});

test('the match minimum is the owner setting, and 0 turns the gate off', function () {
    $prefs = profile(['min_match_percent' => 0]);
    $listing = fetchedListing($prefs, 'Registered Nurse - ICU', NURSE_POSTING.' PHP');

    app(ListingFilterService::class)->runHardFilters($listing, $prefs);

    expect($listing->refresh()->state)->toBe('filtered_in');
});

test('with no profile yet the gate lets listings through', function () {
    $prefs = profile(['resume_text' => null]);
    $listing = fetchedListing($prefs, 'Registered Nurse - ICU', NURSE_POSTING.' PHP');

    app(ListingFilterService::class)->runHardFilters($listing, $prefs);

    $listing->refresh();
    expect($listing->state)->toBe('filtered_in');
    expect($listing->match_percent)->toBeNull();
});

// ---------- Gate 2: Claude's fit ----------

function fakeClaudeAnswer(array $answer): void
{
    Process::fake(['*' => Process::result(output: json_encode(['is_error' => false, 'result' => json_encode($answer)]), exitCode: 0)]);
}

test('the scoring prompt asks Claude for a 0-100 fit', function () {
    $prefs = profile();
    $listing = Listing::factory()->create(['user_id' => $prefs->user_id]);

    expect(app(ScoringPromptBuilder::class)->build($listing, $prefs))->toContain('"fit": 0-100');
});

test('the fit Claude returns is parsed, clamped to 0-100, and optional', function (mixed $fit, ?int $expected) {
    $answer = ['rating' => 'Moderate', 'reasons' => ['ok'], 'flags' => [], 'commentary' => null];
    if ($fit !== 'absent') {
        $answer['fit'] = $fit;
    }
    fakeClaudeAnswer($answer);

    $prefs = profile();
    $result = app(CliLlmDriver::class)->score(Listing::factory()->create(['user_id' => $prefs->user_id]), $prefs);

    expect($result->fit)->toBe($expected);
})->with([
    [62, 62],
    ['45', 45],
    [140, 100],
    [-5, 0],
    ['absent', null],
    ['high', null],
]);

test('scoring stores the fit on the listing score', function () {
    $driver = new FakeLlmDriver('Moderate');
    $driver->fit = 37;
    $this->app->instance(LlmDriver::class, $driver);
    $prefs = profile();
    $listing = Listing::factory()->create(['user_id' => $prefs->user_id, 'state' => 'filtered_in']);

    $score = app(ListingScoringService::class)->score($listing, $prefs);

    expect($score->fit_percent)->toBe(37);
});

// ---------- Dashboard visibility ----------

test('the listing API says why a listing is hidden: filtered out, gone, or under the fit minimum', function () {
    $user = User::factory()->create();
    Preference::factory()->create(['user_id' => $user->id, 'min_fit_percent' => 30]);

    $filtered = Listing::factory()->for($user)->create(['state' => 'filtered_out', 'filter_reason' => 'Match 8% is below your 20% minimum', 'match_percent' => 8]);
    $gone = Listing::factory()->for($user)->create(['state' => 'enrichment_failed', 'filter_reason' => 'HTTP 404 in browser']);
    $lowFit = Listing::factory()->for($user)->create(['state' => 'scored']);
    ListingScore::factory()->create(['listing_id' => $lowFit->id, 'rating' => 'Weak', 'fit_percent' => 12]);
    $goodFit = Listing::factory()->for($user)->create(['state' => 'scored', 'match_percent' => 41]);
    ListingScore::factory()->create(['listing_id' => $goodFit->id, 'rating' => 'Strong', 'fit_percent' => 81]);
    $oldScore = Listing::factory()->for($user)->create(['state' => 'scored']);
    ListingScore::factory()->create(['listing_id' => $oldScore->id, 'rating' => 'Weak', 'fit_percent' => null]);
    $waiting = Listing::factory()->for($user)->create(['state' => 'needs_browser']);

    $rows = collect($this->actingAs($user)->getJson('/api/listings')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$filtered->id]['hidden_reason'])->toBe('Match 8% is below your 20% minimum');
    expect($rows[$filtered->id]['match_percent'])->toBe(8);
    expect($rows[$gone->id]['hidden_reason'])->toBe('HTTP 404 in browser');
    expect($rows[$lowFit->id]['hidden_reason'])->toBe('Claude fit 12% is below your 30% minimum');
    expect($rows[$goodFit->id]['hidden_reason'])->toBeNull();
    expect($rows[$goodFit->id]['score']['fit_percent'])->toBe(81);
    expect($rows[$oldScore->id]['hidden_reason'])->toBeNull();
    expect($rows[$waiting->id]['hidden_reason'])->toBeNull();
});

test('the two minimums are saved, returned, and validated as 0-100', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->putJson('/api/preferences', ['min_match_percent' => 25, 'min_fit_percent' => 35])
        ->assertOk()
        ->assertJsonPath('data.min_match_percent', 25)
        ->assertJsonPath('data.min_fit_percent', 35);

    $this->actingAs($user)->putJson('/api/preferences', ['min_match_percent' => 101])->assertUnprocessable();
    $this->actingAs($user)->putJson('/api/preferences', ['min_fit_percent' => -1])->assertUnprocessable();
});

test('new preferences default both minimums to 20%', function () {
    $this->actingAs(User::factory()->create())->getJson('/api/preferences')
        ->assertOk()
        ->assertJsonPath('data.min_match_percent', 20)
        ->assertJsonPath('data.min_fit_percent', 20);
});

test('with target titles and stack set, the match is built from those criteria', function () {
    $preferences = Preference::factory()->make([
        'resume_text' => 'Senior PHP developer. Laravel, Vue, MySQL, AWS.',
        'include_titles' => ['PHP', 'Laravel', 'Full[- ]?Stack'],
        'include_stack' => ['PHP', 'Laravel', 'Vue', 'MySQL', 'Postgres'],
    ]);
    $scorer = new MatchScorer;

    $laravel = $scorer->score('Senior Laravel Developer', 'We build with Laravel, PHP8, Vue.js and PostgreSQL on AWS. Our product helps clinics book patients.', $preferences);
    $sales = $scorer->score('Senior Sales Engineer', 'Own a quota, run demos for enterprise accounts, partner with account executives on deals.', $preferences);

    // stack 4/5 (Vue.js and PostgreSQL count), title matched, plus a share of resume overlap
    expect($laravel)->toBeGreaterThanOrEqual(70)
        ->and($sales)->toBeLessThan(20);
});

test('a criteria part the owner has not set is left out and the rest re-weighted', function () {
    $scorer = new MatchScorer;
    $text = 'Laravel and PHP with Vue.';

    $titlesOnly = Preference::factory()->make(['resume_text' => null, 'include_titles' => ['Laravel'], 'include_stack' => []]);
    $stackOnly = Preference::factory()->make(['resume_text' => null, 'include_titles' => [], 'include_stack' => ['PHP', 'Go']]);

    // title 1.0 (0.3) + resume share 1/4 (0.2 x 0.25; only "laravel" is in the profile), over 0.5
    expect($scorer->score('Laravel Developer', $text, $titlesOnly))->toBe(70)
        // stack 1/2 (0.5 x 0.5) + resume share (0.2 x s), over 0.7
        ->and($scorer->score('Developer', $text, $stackOnly))->toBeBetween(35, 65);
});
