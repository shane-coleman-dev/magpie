<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * One company's Ashby job board (public API, one site per company):
 * https://api.ashbyhq.com/posting-api/job-board/{company}?includeCompensation=true
 */
final class AshbyDriver extends AbstractIntakeDriver
{
    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            if (($job['isListed'] ?? true) === false) {
                continue;
            }

            $location = StubText::clean($job['location'] ?? null);
            $pay = $job['compensation']['compensationTierSummary'] ?? null;

            $stub = self::stub(
                url: $job['jobUrl'] ?? null,
                title: $job['title'] ?? null,
                company: CompanyBoard::companyName($site),
                location: $location,
                remoteType: ($job['isRemote'] ?? false) === true ? 'remote' : (CompanyBoard::workplace($job['workplaceType'] ?? null) ?? RemoteTypeGuesser::guess($location)),
                rawText: StubText::join(
                    trim((string) ($job['descriptionPlain'] ?? '')) ?: StubText::fromHtml($job['descriptionHtml'] ?? null),
                    is_string($pay) && $pay !== '' ? "Compensation: {$pay}" : null,
                ),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
