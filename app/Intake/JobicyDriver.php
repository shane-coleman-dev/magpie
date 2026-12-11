<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use Illuminate\Http\Client\Response;

/**
 * Jobicy remote jobs API: https://jobicy.com/api/jobs?count=50&tag=laravel
 */
final class JobicyDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $url = (string) ($job['url'] ?? '');
            $title = trim(html_entity_decode((string) ($job['jobTitle'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

            if ($url === '' || $title === '') {
                continue;
            }

            $geo = trim((string) ($job['jobGeo'] ?? ''));

            $stubs[] = [
                'url' => $url,
                'company' => trim((string) ($job['companyName'] ?? '')) ?: null,
                'title' => $title,
                'location_text' => $geo !== '' ? "Remote ({$geo})" : 'Remote',
                'remote_type' => 'remote',
                'raw_text' => StubText::join(
                    StubText::fromHtml($job['jobDescription'] ?? null) ?? StubText::fromHtml($job['jobExcerpt'] ?? null),
                    StubText::salaryLine($job['salaryMin'] ?? null, $job['salaryMax'] ?? null, $job['salaryCurrency'] ?? null, $job['salaryPeriod'] ?? null),
                ),
            ];
        }

        return $stubs;
    }
}
