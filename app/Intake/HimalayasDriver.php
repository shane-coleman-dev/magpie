<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use Illuminate\Http\Client\Response;

/**
 * Himalayas public jobs API (remote jobs only). Search returns 20 a page:
 * https://himalayas.app/jobs/api/search?q=laravel
 */
final class HimalayasDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $url = (string) ($job['guid'] ?? '');
            if (! str_starts_with($url, 'http')) {
                $url = (string) ($job['applicationLink'] ?? '');
            }

            $title = trim((string) ($job['title'] ?? ''));

            if ($url === '' || $title === '') {
                continue;
            }

            $stubs[] = [
                'url' => $url,
                'company' => trim((string) ($job['companyName'] ?? '')) ?: null,
                'title' => $title,
                'location_text' => self::location($job['locationRestrictions'] ?? []),
                'remote_type' => 'remote',
                'raw_text' => StubText::join(
                    StubText::fromHtml($job['description'] ?? null) ?? StubText::fromHtml($job['excerpt'] ?? null),
                    StubText::salaryLine($job['minSalary'] ?? null, $job['maxSalary'] ?? null, $job['currency'] ?? null, $job['salaryPeriod'] ?? null),
                ),
            ];
        }

        return $stubs;
    }

    private static function location(mixed $restrictions): string
    {
        $names = [];

        foreach (is_array($restrictions) ? $restrictions : [] as $restriction) {
            $name = is_array($restriction) ? (string) ($restriction['name'] ?? '') : (string) $restriction;
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return match (true) {
            $names === [] => 'Remote (worldwide)',
            count($names) <= 4 => 'Remote ('.implode(', ', $names).')',
            default => 'Remote ('.count($names).' countries'.(in_array('United States', $names, true) ? ' incl. United States' : '').')',
        };
    }
}
