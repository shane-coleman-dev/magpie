<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;
use App\Support\RemoteTypeGuesser;
use Illuminate\Http\Client\Response;

/**
 * We Work Remotely RSS. Titles are "Company: Job Title"; the feed's
 * <description> carries the full HTML job body, so this source needs
 * no separate enrichment fetch.
 */
final class WeWorkRemotelyDriver extends AbstractIntakeDriver
{
    public function headers(): array
    {
        return ['User-Agent' => 'Mozilla/5.0'];
    }

    public function parse(Site $site, Response $response): array
    {
        $xml = simplexml_load_string($response->body());

        if ($xml === false) {
            return [];
        }

        $stubs = [];

        foreach ($xml->channel->item as $item) {
            [$company, $title] = $this->splitTitle((string) $item->title);
            $region = StubText::clean((string) $item->region);

            $stub = self::stub(
                url: (string) $item->link,
                title: $title,
                company: $company,
                location: $region,
                remoteType: RemoteTypeGuesser::guess($region) ?? 'remote',
                rawText: StubText::fromHtml((string) $item->description),
            );

            if ($stub !== null) {
                $stubs[] = $stub;
            }
        }

        return $stubs;
    }

    /**
     * @return array{0: ?string, 1: string}
     */
    private function splitTitle(string $title): array
    {
        if (str_contains($title, ':')) {
            [$company, $rest] = explode(':', $title, 2);

            return [trim($company), trim($rest)];
        }

        return [null, trim($title)];
    }
}
