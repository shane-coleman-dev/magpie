<?php

declare(strict_types=1);

namespace App\Intake;

use App\Models\Site;

/**
 * For a source whose listings live at a URL that changes (Hacker News'
 * monthly "Who is hiring?" thread): the driver works out the URL to
 * fetch, and SiteIntakeService fetches that instead of site.url.
 */
interface ResolvesRequestUrl
{
    public function requestUrl(Site $site): string;
}
