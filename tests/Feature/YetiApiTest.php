<?php

declare(strict_types=1);

use App\Models\Listing;
use App\Models\ListingScore;
use App\Models\User;

beforeEach(function () {
    config(['magpie.admin_email' => 'owner@example.com', 'magpie.yeti.token' => 'secret-token', 'magpie.yeti.allowed_ips' => []]);
    $this->owner = User::factory()->create(['email' => 'owner@example.com']);
});

function yeti(string $uri, string $token = 'secret-token')
{
    return test()->withToken($token)->getJson($uri);
}

test('the endpoints do not exist without a token configured', function () {
    config(['magpie.yeti.token' => '']);
    yeti('/api/yeti/summary', '')->assertNotFound();
});

test('a wrong or missing token is refused', function () {
    yeti('/api/yeti/listings', 'nope')->assertUnauthorized();
    $this->getJson('/api/yeti/listings')->assertUnauthorized();
});

test('callers outside the allowed addresses are refused', function () {
    config(['magpie.yeti.allowed_ips' => ['192.168.1.45']]);
    yeti('/api/yeti/summary')->assertForbidden();
});

test('a web login alone does not open the Yeti endpoints', function () {
    $this->actingAs($this->owner)->getJson('/api/yeti/listings')->assertUnauthorized();
});

test('listings default to new, shown ones, best rating first', function () {
    $weak = Listing::factory()->for($this->owner)->create(['title' => 'Weak one', 'state' => 'scored', 'first_seen_at' => now()]);
    ListingScore::factory()->create(['listing_id' => $weak->id, 'rating' => 'Weak', 'fit_percent' => 40]);
    $strong = Listing::factory()->for($this->owner)->create(['title' => 'Strong one', 'state' => 'scored', 'first_seen_at' => now()->subDays(3)]);
    ListingScore::factory()->create(['listing_id' => $strong->id, 'rating' => 'Strong', 'fit_percent' => 90]);
    $low = Listing::factory()->for($this->owner)->create(['state' => 'scored']);
    ListingScore::factory()->create(['listing_id' => $low->id, 'rating' => 'Weak', 'fit_percent' => 5]);
    Listing::factory()->for($this->owner)->create(['state' => 'filtered_out']);
    Listing::factory()->for($this->owner)->create(['status' => 'applied', 'applied_at' => now()]);
    Listing::factory()->for(User::factory())->create();

    $res = yeti('/api/yeti/listings')->assertOk();
    expect($res->json('total'))->toBe(2)
        ->and(collect($res->json('listings'))->pluck('title')->all())->toBe(['Strong one', 'Weak one'])
        ->and($res->json('listings.0.rating'))->toBe('Strong');

    expect(yeti('/api/yeti/listings?include_hidden=1')->json('total'))->toBe(4);
    expect(yeti('/api/yeti/listings?status=applied')->json('total'))->toBe(1);
    expect(yeti('/api/yeti/listings?rating=Strong')->json('total'))->toBe(1);
});

test('search matches title, company or location', function () {
    Listing::factory()->for($this->owner)->create(['title' => 'Senior Laravel Engineer', 'company' => 'Acme', 'state' => 'fetched']);
    Listing::factory()->for($this->owner)->create(['title' => 'Designer', 'company' => 'Laravel LLC', 'state' => 'fetched']);
    Listing::factory()->for($this->owner)->create(['title' => 'Chef', 'company' => 'Food Co', 'state' => 'fetched']);

    expect(yeti('/api/yeti/listings?q=laravel')->json('total'))->toBe(2);
});

test('one listing in full, only the owner\'s', function () {
    $listing = Listing::factory()->for($this->owner)->create(['title' => 'Platform Engineer', 'raw_text' => "Build   things\nwell"]);
    ListingScore::factory()->create(['listing_id' => $listing->id, 'rating' => 'Moderate', 'fit_percent' => 60, 'commentary' => 'Decent fit']);
    $other = Listing::factory()->for(User::factory())->create();

    yeti("/api/yeti/listings/{$listing->id}")->assertOk()
        ->assertJsonPath('title', 'Platform Engineer')
        ->assertJsonPath('commentary', 'Decent fit')
        ->assertJsonPath('posting', 'Build things well');
    yeti("/api/yeti/listings/{$other->id}")->assertNotFound();
});

test('summary counts listings by status and rating', function () {
    $l = Listing::factory()->for($this->owner)->create(['state' => 'scored', 'first_seen_at' => now()]);
    ListingScore::factory()->create(['listing_id' => $l->id, 'rating' => 'Strong', 'fit_percent' => 80]);
    Listing::factory()->for($this->owner)->create(['status' => 'applied', 'applied_at' => now()]);

    yeti('/api/yeti/summary')->assertOk()
        ->assertJsonPath('total_tracked', 2)
        ->assertJsonPath('by_status.applied', 1)
        ->assertJsonPath('new_shown_by_rating.Strong', 1)
        ->assertJsonPath('found_this_week', 2);
});
