<?php

declare(strict_types=1);

use App\Browser\ApplicationScoutException;
use App\Browser\SshApplicationScout;
use App\Contracts\ApplicationScout;
use App\Contracts\LlmDriver;
use App\Contracts\Notifier;
use App\Contracts\OriginalPostingSearcher;
use App\Llm\LlmRateLimitedException;
use App\Models\Listing;
use App\Models\ListingComment;
use App\Models\ListingScore;
use App\Models\Preference;
use App\Models\User;
use App\Services\ApplicationPrepService;
use App\Support\ApplicationProfile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeApplicationScout;
use Tests\Support\FakeLlmDriver;
use Tests\Support\FakeNotifier;
use Tests\Support\FakeOriginalPostingSearcher;

const GH_FORM = 'https://job-boards.greenhouse.io/acme/jobs/123';

const RESUME_TEXT = "Pat Example\nChicago, IL | pat@example.com | (312) 555-0142 | linkedin.com/in/patexample\n\nSenior PHP developer, 10 years of Laravel and Vue.";

beforeEach(function () {
    config(['magpie.application_prep.enabled' => true, 'magpie.application_prep.max_attempts' => 2]);
    $this->user = User::factory()->create();
    $this->prefs = Preference::forUser($this->user);
    $this->prefs->update(['resume_text' => RESUME_TEXT]);

    $this->scout = new FakeApplicationScout;
    $this->searcher = new FakeOriginalPostingSearcher;
    $this->llm = new FakeLlmDriver;
    $this->notifier = new FakeNotifier;
    app()->instance(ApplicationScout::class, $this->scout);
    app()->instance(OriginalPostingSearcher::class, $this->searcher);
    app()->instance(LlmDriver::class, $this->llm);
    app()->instance(Notifier::class, $this->notifier);
});

function ratedListing(User $user, string $rating = 'Strong', string $url = GH_FORM, array $extra = [], int $fit = 80): Listing
{
    // Listing URLs are unique per user: number repeats.
    $taken = Listing::where('user_id', $user->id)->where('canonical_url', 'like', $url.'%')->count();
    $listing = Listing::factory()->for($user)->create([
        'canonical_url' => $taken > 0 ? $url.'?n='.$taken : $url,
        'company' => 'Acme',
        'title' => 'Senior Laravel Engineer',
        'state' => 'scored',
        'status' => 'new',
        ...$extra,
    ]);
    ListingScore::factory()->create(['listing_id' => $listing->id, 'rating' => $rating, 'fit_percent' => $fit]);

    return $listing;
}

function formSteps(): array
{
    return [
        ['step' => 1, 'url' => GH_FORM, 'questions' => [
            ['label' => 'First Name', 'type' => 'text', 'required' => true, 'options' => []],
            ['label' => 'Email', 'type' => 'email', 'required' => true, 'options' => []],
            ['label' => 'Resume/CV', 'type' => 'file', 'required' => true, 'options' => []],
            ['label' => 'Name of your current employer', 'type' => 'text', 'required' => false, 'options' => []],
        ]],
        ['step' => 2, 'url' => GH_FORM.'#2', 'questions' => [
            ['label' => 'Why do you want to work at Acme?', 'type' => 'textarea', 'required' => true, 'options' => []],
            ['label' => 'Will you now or in the future require sponsorship?', 'type' => 'select', 'required' => true, 'options' => ['Yes', 'No']],
        ]],
    ];
}

function prep(): ApplicationPrepService
{
    return app(ApplicationPrepService::class);
}

test('Strong and Moderate listings still new and not yet prepped are eligible, Strong first', function () {
    $moderate = ratedListing($this->user, 'Moderate', fit: 90);
    $strong = ratedListing($this->user, 'Strong', fit: 70);
    ratedListing($this->user, 'Weak');
    ratedListing($this->user, 'Strong', extra: ['status' => 'applied']);
    ratedListing($this->user, 'Strong', extra: ['apply_prep_status' => 'drafted']);
    ratedListing($this->user, 'Strong', extra: ['apply_prep_status' => 'failed', 'apply_prep_attempts' => 2]);
    $retry = ratedListing($this->user, 'Moderate', extra: ['apply_prep_status' => 'failed', 'apply_prep_attempts' => 1]);

    $ids = prep()->eligible($this->user)->pluck('id')->all();

    expect($ids[0])->toBe($strong->id)
        ->and($ids)->toEqualCanonicalizing([$strong->id, $moderate->id, $retry->id]);
});

test('applicant tracking systems are recognised by host', function (string $url, bool $ats) {
    expect(ApplicationPrepService::isAts($url))->toBe($ats);
})->with([
    ['https://job-boards.greenhouse.io/acme/jobs/1', true],
    ['https://jobs.lever.co/acme/abc', true],
    ['https://jobs.ashbyhq.com/acme/x', true],
    ['https://ats.rippling.com/acme/jobs/1', true],
    ['https://acme.wd5.myworkdayjobs.com/x', true],
    ['https://weworkremotely.com/remote-jobs/x', false],
    ['https://notgreenhouse.io/x', false],
]);

test('an ATS form is scouted directly; identity questions are skipped and the rest drafted into one comment', function () {
    Storage::fake('local');
    Storage::disk('local')->put('resumes/1/r.docx', 'DOCX-BYTES');
    $this->prefs->update(['resume_path' => 'resumes/1/r.docx', 'resume_filename' => 'Pat.docx']);

    $listing = ratedListing($this->user);
    $this->scout->result = ['steps' => formSteps(), 'filled' => ['email', 'first_name', 'resume'], 'stopped' => 'Last step: only a submit button remains.'];
    $this->llm->completeResponse = json_encode(['answers' => [
        ['question' => 'Name of your current employer', 'answer' => 'Example Corp', 'needs_you' => false],
        ['question' => 'Why do you want to work at Acme?', 'answer' => 'I have built Laravel APIs for ten years.', 'needs_you' => false],
        ['question' => 'Will you now or in the future require sponsorship?', 'answer' => '[Your call: likely No]', 'needs_you' => true],
    ]]);

    expect(prep()->prepare($listing, $this->prefs->refresh()))->toBe('drafted');

    expect($this->searcher->applicationSearched)->toBe([])
        ->and($this->scout->calls[0]['url'])->toBe(GH_FORM)
        ->and($this->scout->calls[0]['resume'])->toBe('DOCX-BYTES')
        ->and($this->scout->calls[0]['resume_name'])->toBe('Pat.docx')
        ->and($this->scout->calls[0]['profile'])->toMatchArray([
            'first_name' => 'Pat', 'last_name' => 'Example', 'full_name' => 'Pat Example',
            'email' => 'pat@example.com', 'linkedin' => 'https://linkedin.com/in/patexample',
        ]);

    $prompt = $this->llm->completePrompts[0];
    expect($prompt)->toContain('Why do you want to work at Acme?')
        ->toContain('Name of your current employer')
        ->not->toContain('"First Name"')
        ->not->toContain('Resume/CV');

    $listing->refresh();
    expect($listing->apply_prep_status)->toBe('drafted')
        ->and($listing->apply_prep_url)->toBe(GH_FORM)
        ->and($listing->apply_prep_attempts)->toBe(1);

    $comment = ListingComment::where('listing_id', $listing->id)->sole();
    expect($comment->kind)->toBe('application_questions')
        ->and($comment->body)->toContain('Filled in to reach later steps: email, first_name, resume. Nothing was submitted.')
        ->toContain('2. Why do you want to work at Acme? (required)')
        ->toContain('Options: Yes / No')
        ->toContain('→ [Your call: likely No]')
        ->and($comment->meta['answers'])->toHaveCount(3);
});

test('a job-board listing uses the employer page the search finds, or falls back to the listing when unsure', function () {
    $board = 'https://weworkremotely.com/remote-jobs/acme-senior-laravel';
    $found = ratedListing($this->user, url: $board);
    $this->searcher->applicationAnswer = ['url' => 'https://jobs.lever.co/acme/1', 'employer' => 'Acme', 'title_there' => 'Senior Laravel Engineer', 'confidence' => 'high', 'note' => null];
    prep()->prepare($found, $this->prefs);

    $unsure = ratedListing($this->user, url: $board.'-2');
    $this->searcher->applicationAnswer = ['url' => 'https://jobs.lever.co/acme/2', 'employer' => 'Acme', 'title_there' => 'x', 'confidence' => 'low', 'note' => null];
    prep()->prepare($unsure, $this->prefs);

    expect(array_column($this->scout->calls, 'url'))->toBe(['https://jobs.lever.co/acme/1', $board.'-2'])
        ->and($found->refresh()->apply_prep_status)->toBe('stopped');
});

test('a free original on an ATS is used without searching', function () {
    $listing = ratedListing($this->user, url: 'https://www.jobleads.com/us/job/x', extra: ['original_url' => 'https://ats.rippling.com/acme/jobs/9']);

    prep()->prepare($listing, $this->prefs);

    expect($this->scout->calls[0]['url'])->toBe('https://ats.rippling.com/acme/jobs/9')
        ->and($this->searcher->applicationSearched)->toBe([]);
});

test('a form with only identity fields leaves a note and drafts nothing', function () {
    $listing = ratedListing($this->user);
    $this->scout->result = ['steps' => [['step' => 1, 'url' => GH_FORM, 'questions' => array_slice(formSteps()[0]['questions'], 0, 3)]]];

    expect(prep()->prepare($listing, $this->prefs))->toBe('no_questions')
        ->and($this->llm->completeCalls)->toBe(0)
        ->and(ListingComment::sole()->body)->toContain('nothing to draft');
});

test('a page saying an application was received is flagged loudly and pushed to the owner', function () {
    $listing = ratedListing($this->user);
    $this->scout->result = ['steps' => formSteps(), 'possibly_submitted' => true, 'stopped' => 'A page says an application was received. Check this job yourself.'];

    expect(prep()->prepare($listing, $this->prefs))->toBe('possibly_submitted')
        ->and($this->notifier->notifications)->toHaveCount(1)
        ->and(ListingComment::sole()->body)->toStartWith('⚠ CHECK THIS JOB')
        ->and($this->llm->completeCalls)->toBe(0);
});

test('a blocked host is recorded without retrying', function () {
    $listing = ratedListing($this->user, url: 'https://www.linkedin.com/jobs/view/1');
    $this->searcher->applicationAnswer = null;
    $this->scout->throw = new ApplicationScoutException('Browser: host blocked: linkedin.com', true);

    expect(prep()->prepare($listing, $this->prefs))->toBe('blocked')
        ->and(ListingComment::sole()->body)->toContain('Open the application yourself');
    expect(prep()->eligible($this->user)->pluck('id'))->not->toContain($listing->id);
});

test('a scout failure is retried once, then noted', function () {
    $listing = ratedListing($this->user);
    $this->scout->throw = new ApplicationScoutException('Browser: timeout');

    expect(prep()->prepare($listing, $this->prefs))->toBe('failed')
        ->and(ListingComment::count())->toBe(0)
        ->and(prep()->eligible($this->user)->pluck('id')->all())->toBe([$listing->id]);

    prep()->prepare($listing->refresh(), $this->prefs);

    expect(ListingComment::sole()->body)->toContain("Couldn't read the application")
        ->and(prep()->eligible($this->user))->toHaveCount(0);
});

test('a Claude usage limit records nothing so the next run retries', function () {
    $listing = ratedListing($this->user);
    $this->scout->result = ['steps' => formSteps()];
    $this->llm = new class extends FakeLlmDriver
    {
        public function complete(string $prompt, string $model): string
        {
            throw new LlmRateLimitedException('usage limit');
        }
    };
    app()->instance(LlmDriver::class, $this->llm);

    expect(fn () => prep()->prepare($listing, $this->prefs))->toThrow(LlmRateLimitedException::class);
    expect($listing->refresh()->apply_prep_status)->toBeNull()
        ->and(ListingComment::count())->toBe(0);
});

test('draft answers must be the JSON asked for', function () {
    expect(ApplicationPrepService::parseAnswers("Here you go:\n{\"answers\":[{\"question\":\"Q\",\"answer\":\"A\"}]}"))
        ->toBe([['question' => 'Q', 'answer' => 'A', 'needs_you' => false]]);
    ApplicationPrepService::parseAnswers('no json');
})->throws(RuntimeException::class);

test('the profile reads the resume header and saved values win', function () {
    expect(ApplicationProfile::fromResume(RESUME_TEXT))->toBe([
        'email' => 'pat@example.com',
        'phone' => '(312) 555-0142',
        'linkedin' => 'https://linkedin.com/in/patexample',
        'first_name' => 'Pat',
        'last_name' => 'Example',
    ]);

    $this->prefs->update(['application_profile' => ['first_name' => 'Patricia', 'location' => 'Chicago, IL', 'email' => '']]);

    expect(ApplicationProfile::resolve($this->prefs->refresh()))->toMatchArray([
        'first_name' => 'Patricia', 'full_name' => 'Patricia Example', 'email' => 'pat@example.com', 'location' => 'Chicago, IL',
    ]);
});

test('the preferences API saves the profile and shows what the resume suggests', function () {
    $this->actingAs($this->user)
        ->putJson('/api/preferences', ['application_profile' => ['phone' => '312-555-0100', 'website' => 'not a url']])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('application_profile.website');

    $this->actingAs($this->user)
        ->putJson('/api/preferences', ['application_profile' => ['phone' => '312-555-0100', 'first_name' => null]])
        ->assertOk()
        ->assertJsonPath('data.application_profile', ['phone' => '312-555-0100'])
        ->assertJsonPath('data.application_profile_from_resume.email', 'pat@example.com');
});

test('the listings API includes the comment', function () {
    $listing = ratedListing($this->user, extra: ['apply_prep_status' => 'drafted']);
    ListingComment::create(['listing_id' => $listing->id, 'kind' => 'application_questions', 'body' => 'Draft answers']);

    $this->actingAs($this->user)->getJson('/api/listings')->assertOk()
        ->assertJsonPath('data.0.apply_prep_status', 'drafted')
        ->assertJsonPath('data.0.comments.0.body', 'Draft answers');
});

test('the SSH scout pipes the profile and resume to `apply-questions <url>`', function () {
    config(['magpie.browser.ssh_binary' => 'ssh', 'magpie.browser.ssh_host' => 'chrome', 'magpie.application_prep.timeout' => 450]);
    Process::fake(['*' => Process::result(json_encode(['url' => GH_FORM, 'final_url' => GH_FORM, 'steps' => formSteps(), 'filled' => ['email'], 'stopped' => 'x', 'possibly_submitted' => false]))]);

    $result = (new SshApplicationScout)->scout(GH_FORM, ['email' => 'pat@example.com'], 'BYTES', 'r.docx');

    expect($result['steps'])->toHaveCount(2)->and($result['filled'])->toBe(['email']);
    Process::assertRan(function (PendingProcess $process) {
        $input = json_decode((string) $process->input, true);

        return $process->command === ['ssh', 'chrome', 'apply-questions', GH_FORM]
            && $process->timeout === 450
            && $input['profile'] === ['email' => 'pat@example.com']
            && base64_decode($input['resume_b64']) === 'BYTES';
    });

    Process::fake(['*' => Process::result('{"error":"host blocked: linkedin.com"}', '', 1)]);
    try {
        (new SshApplicationScout)->scout('https://www.linkedin.com/jobs/view/1', [], null, null);
        $this->fail('expected an exception');
    } catch (ApplicationScoutException $e) {
        expect($e->hostBlocked)->toBeTrue();
    }

    expect(fn () => (new SshApplicationScout)->scout('https://x.com/a b', [], null, null))->toThrow(ApplicationScoutException::class);
});
