<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * One company's Lever job board (public API, one site per company):
 * https://api.lever.co/v0/postings/{company}?mode=json
 */
final class LeverDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    public function parse(Site $site, Response $response): array
    {
        $postings = $response->json();
        $stubs = [];

        foreach (is_array($postings) ? $postings : [] as $job) {
            $url = (string) ($job['hostedUrl'] ?? '');
            $title = trim((string) ($job['text'] ?? ''));

            if ($url === '' || $title === '') {
                continue;
            }

            $location = trim((string) ($job['categories']['location'] ?? ''));

            $lists = [];
            foreach ($job['lists'] ?? [] as $list) {
                $lists[] = StubText::join(trim((string) ($list['text'] ?? '')) ?: null, StubText::fromHtml($list['content'] ?? null));
            }

            $stubs[] = [
                'url' => $url,
                'company' => CompanyBoard::companyName($site),
                'title' => $title,
                'location_text' => $location !== '' ? $location : null,
                'remote_type' => CompanyBoard::workplace($job['workplaceType'] ?? null) ?? RemoteTypeGuesser::guess($location),
                'raw_text' => StubText::join(
                    trim((string) ($job['descriptionPlain'] ?? '')) ?: null,
                    ...array_merge($lists, [trim((string) ($job['additionalPlain'] ?? '')) ?: null]),
                ),
            ];
        }

        return $stubs;
    }
}
