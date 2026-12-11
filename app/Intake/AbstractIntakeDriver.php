<?php

declare(strict_types=1);

namespace App\Intake;

/**
 * What the intake drivers share: no extra request headers unless they
 * ask for some, and one way to build a listing stub, so every source
 * trims its fields and drops a posting without a URL or title the same
 * way.
 */
abstract class AbstractIntakeDriver implements IntakeDriver
{
    public function headers(): array
    {
        return [];
    }

    /**
     * A stub in the shape ListingIntakeService::firstOrCreateFromStub
     * takes, or null when the posting has no URL or no title. Blank
     * company and location become null.
     *
     * @return array{url: string, company: ?string, title: string, location_text: ?string, remote_type: ?string, raw_text: ?string}|null
     */
    protected static function stub(mixed $url, mixed $title, mixed $company = null, mixed $location = null, ?string $remoteType = null, ?string $rawText = null): ?array
    {
        $url = StubText::clean($url);
        $title = StubText::clean($title);

        if ($url === null || $title === null) {
            return null;
        }

        return [
            'url' => $url,
            'company' => StubText::clean($company),
            'title' => $title,
            'location_text' => StubText::clean($location),
            'remote_type' => $remoteType,
            'raw_text' => $rawText,
        ];
    }
}
