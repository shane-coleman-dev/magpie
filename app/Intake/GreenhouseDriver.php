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
final class GreenhouseDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $url = (string) ($job['absolute_url'] ?? '');
            $title = trim((string) ($job['title'] ?? ''));

            if ($url === '' || $title === '') {
                continue;
            }

            $location = trim((string) ($job['location']['name'] ?? ''));

            $stubs[] = [
                'url' => $url,
                'company' => trim((string) ($job['company_name'] ?? '')) ?: CompanyBoard::companyName($site),
                'title' => $title,
                'location_text' => $location !== '' ? $location : null,
                'remote_type' => RemoteTypeGuesser::guess($location),
                'raw_text' => StubText::fromHtml($job['content'] ?? null),
            ];
        }

        return $stubs;
    }
}
