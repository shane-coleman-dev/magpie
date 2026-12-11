<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Llm\LlmRateLimitedException;
use App\Models\Listing;
use App\Models\Preference;
use App\Models\User;
use App\Services\ApplicationPrepService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

#[Signature('magpie:prep-applications {--limit=0 : stop after this many listings (0 = all eligible)} {--listing= : only this listing id} {--redraft : draft the answers again from the questions already read (no Chrome), e.g. after editing your context}')]
#[Description('Run only the application-questions step: read each Strong/Moderate form up to its questions and draft answers (never submits)')]
class PrepApplications extends Command
{
    public function handle(ApplicationPrepService $prep): int
    {
        $user = User::where('email', config('magpie.admin_email'))->first();

        if ($user === null) {
            $this->error('No admin user found.');

            return self::FAILURE;
        }

        // Same lock as a full run, so the two never use Chrome at once.
        $lock = Cache::lock('magpie:run-lock', 6 * 3600);

        if (! $lock->get()) {
            $this->warn('A pipeline run is in progress. Try again when it ends.');

            return self::FAILURE;
        }

        try {
            $preferences = Preference::forUser($user);
            $redraft = (bool) $this->option('redraft');
            $listings = $redraft
                ? Listing::query()->where('user_id', $user->id)->where('status', 'new')
                    ->where('apply_prep_status', ApplicationPrepService::DRAFTED)->get()
                : $prep->eligible($user);

            if ($this->option('listing') !== null) {
                $listings = $listings->where('id', (int) $this->option('listing'))->values();
            }

            $limit = (int) $this->option('limit');
            if ($limit > 0) {
                $listings = $listings->take($limit);
            }

            $total = $listings->count();
            $this->info("{$total} listing(s) to read.");
            $counts = [];

            foreach ($listings->values() as $i => $listing) {
                $started = microtime(true);

                try {
                    $status = $redraft
                        ? ($prep->redraft($listing, $preferences) ?? 'skipped')
                        : $prep->prepare($listing, $preferences);
                } catch (LlmRateLimitedException $e) {
                    $this->warn('Claude usage limit reached; stopping. The rest wait for the next run.');
                    break;
                }

                $counts[$status] = ($counts[$status] ?? 0) + 1;
                $seconds = (int) round(microtime(true) - $started);
                $this->line(sprintf('[%d/%d] #%d %s: %s (%ds)', $i + 1, $total, $listing->id, mb_substr($listing->title, 0, 60), $status, $seconds));
            }

            $this->info('Done: '.json_encode($counts));
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
