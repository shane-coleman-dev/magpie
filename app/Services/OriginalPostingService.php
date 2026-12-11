<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\OriginalPostingSearcher;
use App\Llm\LlmRateLimitedException;
use App\Models\Listing;
use App\Models\User;
use App\Support\PageAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The owner's rule (2026-12-11): a listing from a source that charges
 * job seekers (config magpie.original_lookup.paid_hosts) that scores
 * Strong or Moderate gets a search for the same job posted for free,
 * and the dashboard links there instead.
 *
 * Claude only suggests a URL. Magpie then loads it itself and keeps it
 * only if it answers and, when readable, names the employer or most of
 * the title; a page that needs a browser to read is kept on a high or
 * medium confidence, noted as unchecked. Low confidence is not used.
 */
final class OriginalPostingService
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const FAILED = 'failed';

    public function __construct(
        private readonly OriginalPostingSearcher $searcher,
        private readonly PageAccess $pageAccess,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('magpie.original_lookup.enabled');
    }

    /**
     * The paid host a URL belongs to (subdomains included), or null.
     */
    public static function paidHost(?string $url): ?string
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));

        foreach (self::paidHosts() as $paid) {
            if ($host === $paid || str_ends_with($host, '.'.$paid)) {
                return $paid;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function paidHosts(): array
    {
        $hosts = config('magpie.original_lookup.paid_hosts');
        $hosts = is_array($hosts) ? $hosts : explode(',', (string) $hosts);

        return array_values(array_filter(array_map(fn ($host) => strtolower(trim((string) $host)), $hosts)));
    }

    /**
     * Paid-source listings rated Strong/Moderate that haven't been looked
     * up yet, or whose lookup failed and has tries left. Best first.
     *
     * @return Collection<int, Listing>
     */
    public function eligible(User $user): Collection
    {
        $hosts = self::paidHosts();

        if ($hosts === []) {
            return new Collection;
        }

        return Listing::query()
            ->where('user_id', $user->id)
            ->where('state', 'scored')
            ->where(fn ($query) => $query->whereNull('original_status')
                ->orWhere(fn ($retry) => $retry->where('original_status', self::FAILED)
                    ->where('original_attempts', '<', (int) config('magpie.original_lookup.max_attempts'))))
            ->where(function ($query) use ($hosts) {
                foreach ($hosts as $host) {
                    $query->orWhere('canonical_url', 'like', "%://{$host}/%")
                        ->orWhere('canonical_url', 'like', "%.{$host}/%");
                }
            })
            ->whereHas('score', fn ($score) => $score->whereIn('rating', (array) config('magpie.original_lookup.ratings')))
            ->with('score')
            ->get()
            ->sortBy(fn (Listing $listing) => [$listing->score?->rating === 'Strong' ? 0 : 1, -($listing->score->fit_percent ?? 0)])
            ->values();
    }

    /**
     * @return string found, not_found or failed
     *
     * @throws LlmRateLimitedException (nothing recorded, so the next run retries)
     */
    public function lookUp(Listing $listing): string
    {
        try {
            $suggestion = $this->searcher->search($listing);
        } catch (LlmRateLimitedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Original-posting search failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return $this->record($listing, self::FAILED, null, 'Search failed: '.mb_substr($e->getMessage(), 0, 200));
        }

        $url = $suggestion['url'];
        $note = $suggestion['note'];

        if ($url === null || ! preg_match('#^https?://#i', $url)) {
            return $this->record($listing, self::NOT_FOUND, null, $note ?? 'No free posting found.');
        }

        if (self::paidHost($url) !== null) {
            return $this->record($listing, self::NOT_FOUND, null, 'Only found on paid boards.');
        }

        if ($suggestion['confidence'] === 'low') {
            return $this->record($listing, self::NOT_FOUND, null, trim("Possible match, not confident enough to use: {$url}. ".($note ?? '')));
        }

        return $this->verify($listing, $url, $suggestion, $note);
    }

    /**
     * @param  array{url: ?string, employer: ?string, title_there: ?string, confidence: string, note: ?string}  $suggestion
     */
    private function verify(Listing $listing, string $url, array $suggestion, ?string $note): string
    {
        try {
            $response = Http::timeout((int) config('magpie.enrichment.timeout'))->get($url);
        } catch (ConnectionException $e) {
            return $this->record($listing, self::FAILED, null, "Couldn't open the suggested posting: {$url}");
        }

        $access = $this->pageAccess->assess($response);

        if ($access['verdict'] === PageAccess::HTTP_ERROR) {
            return $this->record($listing, self::NOT_FOUND, null, "The suggested posting is gone ({$access['reason']}): {$url}");
        }

        if ($access['verdict'] === PageAccess::NEEDS_BROWSER) {
            return $this->record($listing, self::FOUND, $url, trim(($note ?? '').' Not checked: the page needs a browser to read.'));
        }

        if ($this->mentions((string) $access['text'], $suggestion['employer'] ?? $listing->company, $suggestion['title_there'] ?? $listing->title)) {
            return $this->record($listing, self::FOUND, $url, $note);
        }

        return $suggestion['confidence'] === 'high'
            ? $this->record($listing, self::FOUND, $url, trim(($note ?? '').' The page loaded but did not clearly name the job.'))
            : $this->record($listing, self::NOT_FOUND, null, "The suggested page didn't mention this job: {$url}");
    }

    private function mentions(string $text, ?string $employer, string $title): bool
    {
        $text = mb_strtolower($text);

        if ($employer !== null && trim($employer) !== '' && str_contains($text, mb_strtolower(trim($employer)))) {
            return true;
        }

        preg_match_all('/[a-z][a-z+#.]{2,}/', mb_strtolower($title), $words);
        $words = array_values(array_unique(array_diff($words[0], ['senior', 'remote', 'the', 'and', 'for', 'with', 'fully'])));

        if ($words === []) {
            return false;
        }

        $found = count(array_filter($words, fn (string $word) => str_contains($text, $word)));

        return $found / count($words) >= 0.6;
    }

    private function record(Listing $listing, string $status, ?string $url, ?string $note): string
    {
        $listing->forceFill([
            'original_status' => $status,
            'original_url' => $url,
            'original_note' => $note !== null ? mb_substr($note, 0, 1000) : null,
            'original_attempts' => $listing->original_attempts + 1,
            'original_checked_at' => Carbon::now(),
        ])->save();

        return $status;
    }
}
