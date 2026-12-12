<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use Illuminate\Http\Client\Response;

/**
 * Jobicy remote jobs API: https://jobicy.com/api/jobs?count=50&tag=laravel
 */
final class JobicyDriver extends AbstractIntakeDriver
{
    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $geo = StubText::clean($job['jobGeo'] ?? null);

            $stub = self::stub(
                url: $job['url'] ?? null,
                title: html_entity_decode((string) ($job['jobTitle'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
                company: $job['companyName'] ?? null,
                location: $geo !== null ? "Remote ({$geo})" : 'Remote',
                remoteType: 'remote',
                rawText: StubText::join(
                    StubText::fromHtml($job['jobDescription'] ?? null) ?? StubText::fromHtml($job['jobExcerpt'] ?? null),
                    StubText::salaryLine($job['salaryMin'] ?? null, $job['salaryMax'] ?? null, $job['salaryCurrency'] ?? null, $job['salaryPeriod'] ?? null),
                ),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
