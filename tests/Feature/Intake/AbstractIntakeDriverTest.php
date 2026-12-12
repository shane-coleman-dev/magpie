<?php

declare(strict_types=1);

use App\Intake\AbstractIntakeDriver;
use App\Intake\StubText;
use App\Models\Site;
use Illuminate\Http\Client\Response;

/**
 * A driver that only exposes the shared stub builder.
 */
function stubBuilderDriver(): AbstractIntakeDriver
{
    return new class extends AbstractIntakeDriver
    {
        public function parse(Site $site, Response $response): array
        {
            return [];
        }

        /**
         * @return array<string, mixed>|null
         */
        public function build(mixed ...$args): ?array
        {
            return self::stub(...$args);
        }
    };
}

test('a stub trims its fields and turns blank company and location into null', function () {
    $stub = stubBuilderDriver()->build(url: ' https://example.com/1 ', title: ' Engineer ', company: '  ', location: '', remoteType: 'remote', rawText: 'Body');

    expect($stub)->toBe([
        'url' => 'https://example.com/1',
        'company' => null,
        'title' => 'Engineer',
        'location_text' => null,
        'remote_type' => 'remote',
        'raw_text' => 'Body',
    ]);
});

test('a posting without a URL or a title yields no stub', function (mixed $url, mixed $title) {
    expect(stubBuilderDriver()->build(url: $url, title: $title))->toBeNull();
})->with([
    [null, 'Engineer'],
    ['', 'Engineer'],
    ['https://example.com/1', null],
    ['https://example.com/1', '   '],
]);

test('drivers send no extra headers unless they override', function () {
    expect(stubBuilderDriver()->headers())->toBe([]);
});

test('StubText::clean only keeps non-blank scalars', function () {
    expect(StubText::clean('  x '))->toBe('x')
        ->and(StubText::clean('  '))->toBeNull()
        ->and(StubText::clean(null))->toBeNull()
        ->and(StubText::clean(['a']))->toBeNull()
        ->and(StubText::clean(12))->toBe('12');
});
