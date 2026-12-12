<?php

declare(strict_types=1);

use App\Support\HostList;

test('a comma-separated config value is split, trimmed and lowercased', function () {
    config(['magpie.test_hosts' => ' JobLeads.com, flexjobs.com ,']);

    expect(HostList::fromConfig('magpie.test_hosts'))->toBe(['jobleads.com', 'flexjobs.com']);
});

test('an array config value is accepted too', function () {
    config(['magpie.test_hosts' => ['linkedin.com', ' ']]);

    expect(HostList::fromConfig('magpie.test_hosts'))->toBe(['linkedin.com']);
});

test('a URL matches its listed host and that host\'s subdomains, but not lookalikes', function (?string $url, ?string $expected) {
    expect(HostList::match($url, ['jobleads.com']))->toBe($expected);
})->with([
    ['https://jobleads.com/job/1', 'jobleads.com'],
    ['https://www.jobleads.com/job/1', 'jobleads.com'],
    ['https://notjobleads.com/job/1', null],
    ['https://example.com/jobleads.com', null],
    [null, null],
]);
