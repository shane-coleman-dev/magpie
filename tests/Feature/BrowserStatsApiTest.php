<?php

declare(strict_types=1);

use App\Models\Listing;
use App\Models\User;

beforeEach(function () {
    config(['magpie.browser.enabled' => true, 'magpie.browser.max_attempts' => 2]);
});

test('browser stats need a login', function () {
    $this->getJson('/api/stats/browser')->assertUnauthorized();
});

test('browser stats count pages opened in range, split by outcome, plus listings waiting', function () {
    $user = User::factory()->create();

    Listing::factory()->for($user)->create(['state' => 'scored', 'browser_attempts' => 1, 'browser_attempted_at' => now()->subHours(3)]);
    Listing::factory()->for($user)->create(['state' => 'fetched', 'browser_attempts' => 1, 'browser_attempted_at' => now()->subHours(2)]);
    Listing::factory()->for($user)->create(['state' => 'needs_browser', 'browser_attempts' => 1, 'browser_attempted_at' => now()->subHour()]);
    Listing::factory()->for($user)->create(['state' => 'enrichment_failed', 'browser_attempts' => 1, 'browser_attempted_at' => now()->subHour()]);
    Listing::factory()->for($user)->create(['state' => 'scored', 'browser_attempts' => 1, 'browser_attempted_at' => now()->subDays(3)]); // out of 1d
    Listing::factory()->for($user)->create(['state' => 'needs_browser']);                                                               // waiting, never tried
    Listing::factory()->for($user)->create(['state' => 'needs_browser', 'browser_attempts' => 2, 'browser_attempted_at' => now()->subDays(5)]); // at cap: not waiting
    Listing::factory()->create(['state' => 'needs_browser']);                                                                          // another user's

    $this->actingAs($user)->getJson('/api/stats/browser?range=1d')
        ->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.opened', 4)
        ->assertJsonPath('data.got_through', 2)
        ->assertJsonPath('data.still_blocked', 1)
        ->assertJsonPath('data.waiting', 2)
        ->assertJsonPath('meta.range', '1d');
});

test('browser stats report the tier as off when disabled', function () {
    config(['magpie.browser.enabled' => false]);

    $this->actingAs(User::factory()->create())->getJson('/api/stats/browser?range=7d')
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.opened', 0);
});

test('browser stats for last_run with no runs yet are empty', function () {
    $user = User::factory()->create();
    Listing::factory()->for($user)->create(['state' => 'scored', 'browser_attempts' => 1, 'browser_attempted_at' => now()]);

    $this->actingAs($user)->getJson('/api/stats/browser?range=last_run')
        ->assertOk()
        ->assertJsonPath('data.opened', 0);
});
