<?php

declare(strict_types=1);

use App\Browser\BrowserFetchException;
use App\Browser\SshBrowserFetcher;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    config(['magpie.browser.ssh_binary' => 'ssh', 'magpie.browser.ssh_host' => 'chrome', 'magpie.browser.timeout' => 120]);
});

test('it runs `ssh <host> fetch <url>` and maps the JSON to a BrowserPage', function () {
    Process::fake(['*' => Process::result(json_encode([
        'url' => 'https://example.com/job/1',
        'final_url' => 'https://example.com/job/1?ref=x',
        'status' => 200,
        'title' => 'Project Manager',
        'text' => 'Full posting text',
    ]))]);

    $page = (new SshBrowserFetcher)->fetch('https://example.com/job/1');

    expect($page->status)->toBe(200);
    expect($page->finalUrl)->toBe('https://example.com/job/1?ref=x');
    expect($page->title)->toBe('Project Manager');
    expect($page->text)->toBe('Full posting text');

    Process::assertRan(fn (PendingProcess $process) => $process->command === ['ssh', 'chrome', 'fetch', 'https://example.com/job/1']
        && $process->timeout === 120);
});

test('an {error} reply becomes a BrowserFetchException', function () {
    Process::fake(['*' => Process::result('{"error":"timeout"}', '', 1)]);

    (new SshBrowserFetcher)->fetch('https://example.com/job/1');
})->throws(BrowserFetchException::class, 'Browser: timeout');

test('a host-blocked reply is flagged so it does not count as an attempt', function () {
    Process::fake(['*' => Process::result('{"error":"host blocked: linkedin.com"}', '', 1)]);

    try {
        (new SshBrowserFetcher)->fetch('https://www.linkedin.com/jobs/view/1');
        $this->fail('expected an exception');
    } catch (BrowserFetchException $e) {
        expect($e->hostBlocked)->toBeTrue();
    }
});

test('no JSON at all (ssh failed) becomes a BrowserFetchException', function () {
    Process::fake(['*' => Process::result('', 'ssh: connect to host chrome port 22: Connection timed out', 255)]);

    (new SshBrowserFetcher)->fetch('https://example.com/job/1');
})->throws(BrowserFetchException::class, 'exit 255');

test('URLs the forced command would reject are refused before running ssh', function (string $url) {
    Process::fake();

    try {
        (new SshBrowserFetcher)->fetch($url);
        $this->fail('expected an exception');
    } catch (BrowserFetchException) {
        Process::assertNothingRan();
    }
})->with(['file:///etc/passwd', 'https://example.com/a b', "https://example.com/'x", 'javascript:alert(1)']);
