<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * One company's Greenhouse job board (public API, one site per company):
 * https://boards-api.greenhouse.io/v1/boards/{company}/jobs?content=true
 */
final class GreenhouseDriver extends AbstractIntakeDriver
{
    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $location = StubText::clean($job['location']['name'] ?? null);

            $stub = self::stub(
                url: $job['absolute_url'] ?? null,
                title: $job['title'] ?? null,
                company: StubText::clean($job['company_name'] ?? null) ?? CompanyBoard::companyName($site),
                location: $location,
                remoteType: RemoteTypeGuesser::guess($location),
                rawText: StubText::fromHtml($job['content'] ?? null),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
