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
final class LeverDriver extends AbstractIntakeDriver
{
    public function parse(Site $site, Response $response): array
    {
        $postings = $response->json();
        $stubs = [];

        foreach (is_array($postings) ? $postings : [] as $job) {
            $location = StubText::clean($job['categories']['location'] ?? null);

            $lists = [];
            foreach ($job['lists'] ?? [] as $list) {
                $lists[] = StubText::join(StubText::clean($list['text'] ?? null), StubText::fromHtml($list['content'] ?? null));
            }

            $stub = self::stub(
                url: $job['hostedUrl'] ?? null,
                title: $job['text'] ?? null,
                company: CompanyBoard::companyName($site),
                location: $location,
                remoteType: CompanyBoard::workplace($job['workplaceType'] ?? null) ?? RemoteTypeGuesser::guess($location),
                rawText: StubText::join(
                    StubText::clean($job['descriptionPlain'] ?? null),
                    ...array_merge($lists, [StubText::clean($job['additionalPlain'] ?? null)]),
                ),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
