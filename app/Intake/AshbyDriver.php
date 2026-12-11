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
final class AshbyDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            if (($job['isListed'] ?? true) === false) {
                continue;
            }

            $url = (string) ($job['jobUrl'] ?? '');
            $title = trim((string) ($job['title'] ?? ''));

            if ($url === '' || $title === '') {
                continue;
            }

            $location = trim((string) ($job['location'] ?? ''));
            $pay = $job['compensation']['compensationTierSummary'] ?? null;

            $stubs[] = [
                'url' => $url,
                'company' => CompanyBoard::companyName($site),
                'title' => $title,
                'location_text' => $location !== '' ? $location : null,
                'remote_type' => ($job['isRemote'] ?? false) === true ? 'remote' : (CompanyBoard::workplace($job['workplaceType'] ?? null) ?? RemoteTypeGuesser::guess($location)),
                'raw_text' => StubText::join(
                    trim((string) ($job['descriptionPlain'] ?? '')) ?: StubText::fromHtml($job['descriptionHtml'] ?? null),
                    is_string($pay) && $pay !== '' ? "Compensation: {$pay}" : null,
                ),
            ];
        }

        return $stubs;
    }
}
