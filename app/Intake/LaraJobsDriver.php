<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * LaraJobs RSS (larajobs.com/feed). Well-structured custom job:* fields,
 * but <description>/<content:encoded> are typically empty — this
 * source needs the generic enrichment stage (ListingEnrichmentService)
 * to get the full body before hard filters or scoring can run on it.
 */
final class LaraJobsDriver extends AbstractIntakeDriver
{
    private const JOB_NS = 'https://larajobs.com';

    public function parse(Site $site, Response $response): array
    {
        $xml = simplexml_load_string($response->body());

        if ($xml === false) {
            return [];
        }

        $stubs = [];

        foreach ($xml->channel->item as $item) {
            $job = $item->children(self::JOB_NS);
            $location = StubText::clean((string) $job->location);

            $stub = self::stub(
                url: (string) $item->link,
                title: (string) $item->title,
                company: (string) $job->company,
                location: $location,
                remoteType: RemoteTypeGuesser::guess($location),
                rawText: StubText::fromHtml((string) $item->description),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }
}
