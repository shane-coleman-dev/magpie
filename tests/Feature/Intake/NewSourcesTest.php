<?php

declare(strict_types=1);

use App\Browser\BrowserFetchException;
use App\Browser\BrowserPage;
use App\Console\Commands\AddDefaultSitesCommand;
use App\Contracts\BrowserFetcher;
use App\Intake\AshbyDriver;
use App\Intake\BrowserListDriver;
use App\Intake\CompanyBoard;
use App\Intake\GreenhouseDriver;
use App\Intake\HackerNewsHiringDriver;
use App\Intake\HimalayasDriver;
use App\Intake\IntakeDriverRegistry;
use App\Intake\JobicyDriver;
use App\Intake\LeverDriver;
use App\Models\Listing;
use App\Models\Site;
use App\Models\User;
use App\Services\ListingEnrichmentService;
use App\Services\ListingIntakeService;
use App\Services\SiteIntakeService;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeBrowserFetcher;

function sourceFixture(string $name): string
{
    return (string) file_get_contents(base_path("tests/Fixtures/{$name}"));
}

test('feed and board drivers turn their fixtures into stubs with plain text', function (string $driverClass, string $fixture, string $url, string $urlPrefix) {
    Http::fake(['*' => Http::response(sourceFixture($fixture), 200)]);
    $site = Site::factory()->create(['url' => $url]);

    $stubs = parseSite(app($driverClass), $site);

    expect($stubs)->not->toBeEmpty();
    foreach ($stubs as $stub) {
        expect($stub['url'])->toStartWith($urlPrefix)
            ->and($stub['title'])->not->toBeEmpty()
            ->and($stub['company'])->not->toBeEmpty()
            ->and($stub['raw_text'])->not->toBeNull()
            ->and($stub['raw_text'])->not->toMatch('/<\/?(p|div|li|ul|strong)\b/i');
    }
})->with([
    'Himalayas' => [HimalayasDriver::class, 'himalayas.json', 'https://himalayas.app/jobs/api/search?q=laravel', 'https://himalayas.app/'],
    'Jobicy' => [JobicyDriver::class, 'jobicy.json', 'https://jobicy.com/api/jobs?count=3&tag=php', 'https://jobicy.com/'],
    'Greenhouse' => [GreenhouseDriver::class, 'greenhouse.json', 'https://boards-api.greenhouse.io/v1/boards/gitlab/jobs?content=true', 'https://'],
    'Lever' => [LeverDriver::class, 'lever.json', 'https://api.lever.co/v0/postings/palantir?mode=json', 'https://jobs.lever.co/'],
    'Ashby' => [AshbyDriver::class, 'ashby.json', 'https://api.ashbyhq.com/posting-api/job-board/ramp?includeCompensation=true', 'https://jobs.ashbyhq.com/'],
]);

test('Lever and Ashby name the company from the board slug, or config.company', function () {
    Http::fake(['*' => Http::response(sourceFixture('lever.json'), 200)]);

    $fromSlug = Site::factory()->create(['url' => 'https://api.lever.co/v0/postings/palantir?mode=json']);
    $configured = Site::factory()->create(['url' => 'https://api.lever.co/v0/postings/palantir?mode=json', 'config' => ['adapter' => 'lever', 'company' => 'Palantir Technologies']]);

    expect(parseSite(new LeverDriver, $fromSlug)[0]['company'])->toBe('Palantir')
        ->and(parseSite(new LeverDriver, $configured)[0]['company'])->toBe('Palantir Technologies');
});

test('Himalayas sums up long country lists and adds the salary line', function () {
    $body = ['jobs' => [[
        'title' => 'Senior Laravel Developer', 'companyName' => 'Acme', 'guid' => 'https://himalayas.app/companies/acme/jobs/1',
        'locationRestrictions' => ['Canada', 'Mexico', 'United States', 'Brazil', 'Peru'],
        'description' => '<p>Build things.</p><p>With Laravel.</p>', 'minSalary' => 120000, 'maxSalary' => 150000, 'currency' => 'USD', 'salaryPeriod' => 'yearly',
    ]]];
    Http::fake(['*' => Http::response($body, 200)]);

    $stub = parseSite(new HimalayasDriver, Site::factory()->create(['url' => 'https://himalayas.app/jobs/api/search?q=laravel']))[0];

    expect($stub['location_text'])->toBe('Remote (5 countries incl. United States)')
        ->and($stub['raw_text'])->toBe("Build things.\nWith Laravel.\n\nSalary: USD 120,000 - 150,000 per year");
});

test('Hacker News reads the newest Who is hiring thread, one stub per post', function () {
    Http::fake([
        'hn.algolia.com/api/v1/search_by_date*' => Http::response(sourceFixture('hn_search.json'), 200),
        'hn.algolia.com/api/v1/items/*' => Http::response(sourceFixture('hn_thread.json'), 200),
    ]);
    $site = Site::factory()->create([
        'url' => 'https://hn.algolia.com/api/v1/search_by_date?tags=story,author_whoishiring&hitsPerPage=10',
        'config' => ['adapter' => 'hn_who_is_hiring'],
    ]);

    $count = app(SiteIntakeService::class)->run($site);

    expect($count)->toBeGreaterThan(3)
        ->and($site->refresh()->last_status)->toBe('ok');

    $listing = Listing::where('canonical_url', 'like', 'https://news.ycombinator.com/item?id=%')->first();
    expect($listing)->not->toBeNull()
        ->and($listing->company)->not->toBeEmpty()
        ->and(mb_strlen((string) $listing->raw_text))->toBeGreaterThan(80);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/api/v1/items/'.json_decode(sourceFixture('hn_thread.json'), true)['id']));
});

test('Hacker News posts: role, location and fallbacks from the first line', function () {
    $post = fn (int $id, string $first) => ['id' => $id, 'text' => $first.'<p>'.str_repeat('We build useful software for people. ', 4)];
    Http::fake(['*' => Http::response(['children' => [
        $post(1, 'Acme | Senior Laravel Developer | Chicago, IL | Hybrid | $150k'),
        $post(2, 'Shepherd (Series B) | ONSITE | San Francisco, CA'),
        $post(3, 'Coveo | Multiple roles | Canada, US | Full-time'),
        $post(4, 'No pipes in this one, so there is no title to give it at all'),
        ['id' => 5, 'text' => null],
    ]], 200)]);

    $stubs = collect(parseSite(new HackerNewsHiringDriver, Site::factory()->create(['url' => 'https://hn.algolia.com/api/v1/items/1'])))->keyBy('url');

    expect($stubs)->toHaveCount(3);
    expect($stubs['https://news.ycombinator.com/item?id=1'])->toMatchArray([
        'company' => 'Acme', 'title' => 'Senior Laravel Developer', 'location_text' => 'Chicago, IL | Hybrid', 'remote_type' => 'hybrid',
    ]);
    expect($stubs['https://news.ycombinator.com/item?id=2']['title'])->toBe('Multiple roles (see post)')
        ->and($stubs['https://news.ycombinator.com/item?id=3']['title'])->toBe('Multiple roles');
});

test('Hacker News with no hiring thread marks the site as an error', function () {
    Http::fake(['*' => Http::response(['hits' => [['objectID' => '1', 'title' => 'Ask HN: Who wants to be hired? (December 2026)']]], 200)]);
    $site = Site::factory()->create(['url' => 'https://hn.algolia.com/api/v1/search_by_date?tags=story,author_whoishiring', 'config' => ['adapter' => 'hn_who_is_hiring']]);

    expect(app(SiteIntakeService::class)->run($site))->toBe(0)
        ->and($site->refresh()->last_status)->toBe('error');
});

test('the registry knows the new sources by host', function (string $url, string $adapter) {
    expect(app(IntakeDriverRegistry::class)->forUrl($url))->toBe(['driver' => 'api', 'adapter' => $adapter]);
})->with([
    ['https://himalayas.app/jobs/api/search?q=php', 'himalayas'],
    ['https://jobicy.com/api/jobs?tag=php', 'jobicy'],
    ['https://hn.algolia.com/api/v1/search_by_date', 'hn_who_is_hiring'],
    ['https://boards-api.greenhouse.io/v1/boards/acme/jobs', 'greenhouse'],
    ['https://api.lever.co/v0/postings/acme', 'lever'],
    ['https://api.ashbyhq.com/posting-api/job-board/acme', 'ashby'],
]);

test('a careers-page link maps to its board API', function (string $page, ?array $expected) {
    expect(CompanyBoard::apiUrlFor($page))->toBe($expected);
})->with([
    ['https://boards.greenhouse.io/acme', ['adapter' => 'greenhouse', 'url' => 'https://boards-api.greenhouse.io/v1/boards/acme/jobs?content=true']],
    ['https://job-boards.greenhouse.io/acme/jobs/123', ['adapter' => 'greenhouse', 'url' => 'https://boards-api.greenhouse.io/v1/boards/acme/jobs?content=true']],
    ['https://jobs.lever.co/acme', ['adapter' => 'lever', 'url' => 'https://api.lever.co/v0/postings/acme?mode=json']],
    ['https://jobs.ashbyhq.com/acme', ['adapter' => 'ashby', 'url' => 'https://api.ashbyhq.com/posting-api/job-board/acme?includeCompensation=true']],
    ['https://example.com/careers', null],
]);

test('probing a careers-page link offers the board API as the URL to save', function () {
    Http::fake(['api.lever.co/*' => Http::response(sourceFixture('lever.json'), 200, ['Content-Type' => 'application/json'])]);

    $this->actingAs(User::factory()->create())
        ->postJson('/api/admin/sites/probe', ['url' => 'https://jobs.lever.co/palantir'])
        ->assertOk()
        ->assertJsonPath('data.verdict', 'api')
        ->assertJsonPath('data.suggested_adapter', 'lever')
        ->assertJsonPath('data.feed_url', 'https://api.lever.co/v0/postings/palantir?mode=json');
});

function newBrowserSite(array $config, string $url = 'https://builtin.com/jobs/remote?search=laravel'): Site
{
    return Site::factory()->create(['url' => $url, 'driver' => 'browser', 'config' => $config]);
}

function pageWithLinks(string $url, array $links, string $text = 'Jobs for you'): BrowserPage
{
    return new BrowserPage($url, $url, 200, 'Jobs', $text, $links);
}

test('a browser list keeps matching job links, once each, and skips button text', function () {
    $site = newBrowserSite(['link_pattern' => '#^https://builtin\.com/job/#']);
    $page = pageWithLinks($site->url, [
        ['text' => 'Senior Laravel Developer', 'href' => 'https://builtin.com/job/senior-laravel/1'],
        ['text' => 'Senior Laravel Developer', 'href' => 'https://builtin.com/job/senior-laravel/1'],
        ['text' => 'Apply', 'href' => 'https://builtin.com/job/other/2'],
        ['text' => 'Acme Inc', 'href' => 'https://builtin.com/company/acme'],
        ['text' => 'Remote Full Stack Engineer', 'href' => 'https://builtin.com/job/full-stack/3'],
    ]);

    $stubs = (new BrowserListDriver)->parse($site, $page);

    expect(array_column($stubs, 'url'))->toBe(['https://builtin.com/job/senior-laravel/1', 'https://builtin.com/job/full-stack/3'])
        ->and($stubs[1]['remote_type'])->toBe('remote');
});

test('a browser list text_pattern splits company from title', function () {
    $site = newBrowserSite(['link_pattern' => '#^https://jobright\.ai/jobs/info/#', 'text_pattern' => '/^(?<company>.+?) · (?:just now|.*?\bago) (?<title>.+)$/u'], 'https://jobright.ai/jobs/recommend');
    $page = pageWithLinks($site->url, [['text' => 'Amazon · just now Software Development Engineer', 'href' => 'https://jobright.ai/jobs/info/abc']]);

    expect((new BrowserListDriver)->parse($site, $page)[0])->toMatchArray(['company' => 'Amazon', 'title' => 'Software Development Engineer']);
});

test('a browser list without a link pattern is refused', function () {
    (new BrowserListDriver)->parse(newBrowserSite([]), pageWithLinks('https://x.test', []));
})->throws(RuntimeException::class, 'link_pattern');

test('browser sites are read through Chrome during a run', function () {
    config(['magpie.browser.enabled' => true]);
    $site = newBrowserSite(['link_pattern' => '#^https://builtin\.com/job/#']);
    $fetcher = new FakeBrowserFetcher([$site->url => pageWithLinks($site->url, [
        ['text' => 'Senior Laravel Developer', 'href' => 'https://builtin.com/job/a/1'],
        ['text' => 'Senior Laravel Developer', 'href' => 'https://builtin.com/job/b/2'],
    ])]);
    app()->instance(BrowserFetcher::class, $fetcher);
    Http::preventStrayRequests();

    $results = app(SiteIntakeService::class)->runMany(collect([$site]));

    expect($results[$site->id])->toBe(2)
        ->and($fetcher->fetchedUrls)->toBe([$site->url])
        ->and($site->refresh()->last_status)->toBe('ok')
        // Same title, no company, different URLs: two jobs, not one.
        ->and(Listing::count())->toBe(2);
});

test('a browser site with no job links is flagged as needing login', function () {
    config(['magpie.browser.enabled' => true]);
    $site = newBrowserSite(['link_pattern' => '#^https://jobright\.ai/jobs/info/#'], 'https://jobright.ai/jobs/recommend');
    app()->instance(BrowserFetcher::class, new FakeBrowserFetcher(default: pageWithLinks($site->url, [['text' => 'Sign in', 'href' => 'https://jobright.ai/login']])));

    expect(app(SiteIntakeService::class)->run($site))->toBe(0)
        ->and($site->refresh()->last_status)->toBe('needs_login');
});

test('browser sites fail cleanly when the browser tier is off or the fetch fails', function () {
    $site = newBrowserSite(['link_pattern' => '#job#']);
    $fetcher = new FakeBrowserFetcher(default: null, responses: [$site->url => new BrowserFetchException('timeout')]);
    app()->instance(BrowserFetcher::class, $fetcher);

    config(['magpie.browser.enabled' => false]);
    expect(app(SiteIntakeService::class)->run($site))->toBe(0)
        ->and($site->refresh()->last_status)->toBe('error')
        ->and($fetcher->fetchedUrls)->toBe([]);

    config(['magpie.browser.enabled' => true]);
    expect(app(SiteIntakeService::class)->run($site))->toBe(0)
        ->and($site->refresh()->last_status)->toBe('error');
});

test('a stub that already has the full posting is not fetched again', function () {
    Http::preventStrayRequests();
    $listing = Listing::factory()->create(['state' => 'new', 'raw_text' => str_repeat('A long, complete job description. ', 30)]);

    expect(app(ListingEnrichmentService::class)->enrich($listing))->toBe('fetched')
        ->and($listing->refresh()->state)->toBe('fetched');
});

test('stubs with a company still dedupe on company and title across URLs', function () {
    $user = User::factory()->create();
    $intake = app(ListingIntakeService::class);

    $a = $intake->firstOrCreateFromStub($user->id, ['url' => 'https://a.test/1', 'company' => 'Acme', 'title' => 'Engineer']);
    $b = $intake->firstOrCreateFromStub($user->id, ['url' => 'https://b.test/2', 'company' => 'Acme', 'title' => 'Engineer']);

    expect($b->id)->toBe($a->id);
});

test('add-default-sites adds the starter sources once', function () {
    $user = User::factory()->create(['email' => 'owner@example.test']);
    config(['magpie.admin_email' => 'owner@example.test']);

    $this->artisan('magpie:add-default-sites')->assertSuccessful();
    $count = Site::where('user_id', $user->id)->count();
    $this->artisan('magpie:add-default-sites')->assertSuccessful();

    expect($count)->toBe(count(AddDefaultSitesCommand::sites()))
        ->and(Site::where('user_id', $user->id)->count())->toBe($count);

    foreach (Site::where('user_id', $user->id)->where('driver', '!=', 'browser')->get() as $site) {
        expect(fn () => app(IntakeDriverRegistry::class)->resolve($site))->not->toThrow(Throwable::class);
    }
});
