<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * Remote OK JSON API. The first array element is a metadata/legal
 * banner, not a job — skip it.
 */
final class RemoteOkDriver extends AbstractIntakeDriver
{
    public function headers(): array
    {
        return ['User-Agent' => 'Mozilla/5.0'];
    }

    public function parse(Site $site, Response $response): array
    {
        $stubs = [];

        foreach ($response->json() ?? [] as $job) {
            if (! isset($job['position'])) {
                continue; // the legal/metadata banner entry
            }

            $location = StubText::clean($job['location'] ?? null);

            $stub = self::stub(
                url: $job['url'] ?? $job['apply_url'] ?? null,
                title: $job['position'],
                company: $job['company'] ?? null,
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
