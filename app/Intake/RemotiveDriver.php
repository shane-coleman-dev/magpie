<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * Remotive JSON API. Its ToS asks for at most ~4 requests/day and no
 * public redistribution of listings; our schedule (3x/week plus a
 * catch-up) is well under that, and this is a private single-user
 * dashboard, not a public job board republishing their listings.
 */
final class RemotiveDriver extends AbstractIntakeDriver
{
    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json('jobs') ?? [] as $job) {
            $location = StubText::clean($job['candidate_required_location'] ?? null);

            $stub = self::stub(
                url: $job['url'] ?? null,
                title: $job['title'] ?? null,
                company: $job['company_name'] ?? null,
                location: $location,
                remoteType: RemoteTypeGuesser::guess($location) ?? 'remote',
                rawText: StubText::fromHtml($job['description'] ?? null),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
