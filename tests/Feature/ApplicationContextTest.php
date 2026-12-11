<?php

declare(strict_types=1);

use App\Contracts\ApplicationScout;
use App\Contracts\LlmDriver;
use App\Models\Listing;
use App\Models\ListingComment;
use App\Models\ListingScore;
use App\Models\Preference;
use App\Models\User;
use App\Services\ApplicationPrepService;
use Tests\Support\FakeApplicationScout;
use Tests\Support\FakeLlmDriver;

beforeEach(function () {
    config(['magpie.application_prep.enabled' => true]);
    $this->user = User::factory()->create(['email' => config('magpie.admin_email')]);
    $this->prefs = Preference::forUser($this->user);
    $this->prefs->update(['resume_text' => "Pat Example\nSenior PHP developer."]);

    $this->scout = new FakeApplicationScout(['steps' => [['step' => 1, 'url' => 'https://jobs.lever.co/acme/1', 'questions' => [
        ['label' => 'Tell us about a hard production incident you handled.', 'type' => 'textarea', 'required' => true, 'options' => []],
    ]]]]);
    $this->llm = new FakeLlmDriver;
    $this->llm->completeResponse = json_encode(['answers' => [['question' => 'Tell us about a hard production incident you handled.', 'answer' => 'First draft', 'needs_you' => false]]]);
    app()->instance(ApplicationScout::class, $this->scout);
    app()->instance(LlmDriver::class, $this->llm);

    $this->listing = Listing::factory()->for($this->user)->create(['canonical_url' => 'https://jobs.lever.co/acme/1', 'state' => 'scored', 'status' => 'new']);
    ListingScore::factory()->create(['listing_id' => $this->listing->id, 'rating' => 'Strong', 'fit_percent' => 80]);
});

test('without context the draft prompt uses the resume alone', function () {
    app(ApplicationPrepService::class)->prepare($this->listing, $this->prefs);

    expect($this->llm->completePrompts[0])->toContain('Use only facts from the resume.')
        ->not->toContain("applicant's own context");
});

test('with context the draft prompt draws on it as well as the resume', function () {
    $this->prefs->update(['application_context' => 'In 2024 I led the recovery from a 3-hour payments outage.']);

    app(ApplicationPrepService::class)->prepare($this->listing, $this->prefs->refresh());

    expect($this->llm->completePrompts[0])
        ->toContain("Use only facts from the resume and the applicant's own context notes.")
        ->toContain('In 2024 I led the recovery from a 3-hour payments outage.');
});

test('the preferences API saves the context, and blank clears it', function () {
    $this->actingAs($this->user)->putJson('/api/preferences', ['application_context' => 'Some notes'])
        ->assertOk()->assertJsonPath('data.application_context', 'Some notes');

    $this->actingAs($this->user)->putJson('/api/preferences', ['application_context' => '   '])
        ->assertOk()->assertJsonPath('data.application_context', null);

    $this->actingAs($this->user)->putJson('/api/preferences', ['application_context' => str_repeat('x', 20001)])
        ->assertUnprocessable()->assertJsonValidationErrors('application_context');
});

test('--redraft drafts again from the saved questions with the new context, without Chrome', function () {
    app(ApplicationPrepService::class)->prepare($this->listing, $this->prefs);
    expect(ListingComment::sole()->body)->toContain('First draft');

    $this->prefs->update(['application_context' => 'The payments outage story.']);
    $this->llm->completeResponse = json_encode(['answers' => [['question' => 'Tell us about a hard production incident you handled.', 'answer' => 'Second draft', 'needs_you' => false]]]);

    $this->artisan('magpie:prep-applications', ['--redraft' => true])->assertSuccessful();

    expect($this->scout->calls)->toHaveCount(1)
        ->and(ListingComment::sole()->body)->toContain('Second draft')->not->toContain('First draft')
        ->and(end($this->llm->completePrompts))->toContain('The payments outage story.');
});
