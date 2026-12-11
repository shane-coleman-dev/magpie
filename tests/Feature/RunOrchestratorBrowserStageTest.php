<?php

declare(strict_types=1);

use App\Browser\BrowserPage;
use App\Contracts\BrowserFetcher;
use App\Contracts\LlmDriver;
use App\Contracts\Notifier;
use App\Inbox\MailSource;
use App\Models\Listing;
use App\Models\Preference;
use App\Models\User;
use App\Services\RunOrchestratorService;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeBrowserFetcher;
use Tests\Support\FakeLlmDriver;
use Tests\Support\FakeMailSource;
use Tests\Support\FakeNotifier;

beforeEach(function () {
    $this->app->instance(MailSource::class, new FakeMailSource);
    $this->app->instance(Notifier::class, new FakeNotifier);
    $this->llm = new FakeLlmDriver('Strong');
    $this->app->instance(LlmDriver::class, $this->llm);
    $this->fetcher = new FakeBrowserFetcher;
    $this->app->instance(BrowserFetcher::class, $this->fetcher);

    $this->user = User::factory()->create(['email' => config('magpie.admin_email')]);
    Preference::factory()->create(['user_id' => $this->user->id]);
    config(['magpie.browser.max_attempts' => 2, 'magpie.browser.max_per_run' => 50, 'magpie.browser.skip_hosts' => ['linkedin.com']]);
});

function botCheckedListing(User $user, string $url): Listing
{
    Http::fake([$url => Http::response('<html><head><title>Just a moment...</title></head><body></body></html>', 403)]);

    return Listing::factory()->for($user)->create([
        'state' => 'new',
        'raw_text' => null, // nothing from the feed, so enrichment must fetch it
        'canonical_url' => $url,
        'title' => 'Senior PHP Engineer',
        'location_text' => null,
        'remote_type' => 'remote',
    ]);
}

test('with the browser tier on, a bot-checked listing goes plain fetch -> browser -> filters -> scored in one run', function () {
    config(['magpie.browser.enabled' => true]);
    $listing = botCheckedListing($this->user, 'https://www.ziprecruiter.com/job/1');
    $this->fetcher->default = new BrowserPage($listing->canonical_url, $listing->canonical_url, 200, 'Senior PHP Engineer',
        'Senior PHP Engineer. '.str_repeat('We need a remote PHP and Laravel engineer. ', 10));

    $run = app(RunOrchestratorService::class)->run('schedule');

    expect($run->status)->toBe('done');
    expect($run->stage_stats['enrichment']['needs_browser'])->toBe(1);
    expect($run->stage_stats['browser']['fetched'])->toBe(1);
    expect($listing->refresh()->state)->toBe('scored');
    expect($listing->browser_attempts)->toBe(1);
});

test('with the browser tier off (the default), needs_browser listings are left alone', function () {
    config(['magpie.browser.enabled' => false]);
    $listing = botCheckedListing($this->user, 'https://www.ziprecruiter.com/job/2');

    $run = app(RunOrchestratorService::class)->run('schedule');

    expect($run->stage_stats['browser'])->toBe(['enabled' => false]);
    expect($this->fetcher->fetchedUrls)->toBe([]);
    expect($listing->refresh()->state)->toBe('needs_browser');
});

test('the browser stage stops at max_per_run and leaves the rest for the next run', function () {
    config(['magpie.browser.enabled' => true, 'magpie.browser.max_per_run' => 2]);
    Listing::factory()->for($this->user)->count(3)->create(['state' => 'needs_browser']);

    $run = app(RunOrchestratorService::class)->run('schedule');

    expect($this->fetcher->fetchedUrls)->toHaveCount(2);
    expect($run->stage_stats['browser']['capped'])->toBeTrue();
    expect(Listing::where('state', 'needs_browser')->count())->toBe(1);
});

test('skipped hosts and capped listings do not use up the per-run budget', function () {
    config(['magpie.browser.enabled' => true, 'magpie.browser.max_per_run' => 1]);
    Listing::factory()->for($this->user)->create(['state' => 'needs_browser', 'canonical_url' => 'https://www.linkedin.com/jobs/view/9', 'first_seen_at' => now()->subDays(3)]);
    Listing::factory()->for($this->user)->create(['state' => 'needs_browser', 'browser_attempts' => 2, 'first_seen_at' => now()->subDays(2)]);
    $fresh = Listing::factory()->for($this->user)->create(['state' => 'needs_browser', 'first_seen_at' => now()->subDay()]);

    app(RunOrchestratorService::class)->run('schedule');

    expect($this->fetcher->fetchedUrls)->toBe([$fresh->canonical_url]);
});
