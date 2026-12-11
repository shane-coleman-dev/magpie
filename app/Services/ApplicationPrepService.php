<?php

declare(strict_types=1);

namespace App\Services;

use App\Browser\ApplicationScoutException;
use App\Contracts\ApplicationScout;
use App\Contracts\LlmDriver;
use App\Contracts\Notifier;
use App\Contracts\OriginalPostingSearcher;
use App\Llm\LlmRateLimitedException;
use App\Models\Listing;
use App\Models\ListingComment;
use App\Models\Preference;
use App\Models\User;
use App\Support\ApplicationProfile;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The owner's request (2026-12-11): for Strong/Moderate listings, step
 * through the application to find its questions, and leave draft answers
 * in a comment on the listing.
 *
 * 1. Pick the page: an applicant-tracking-system URL (the listing's own,
 *    or the free original) is used as is; otherwise a web search looks
 *    for the employer's own application page, falling back to the
 *    listing URL.
 * 2. apply-scout walks the form in Chrome (identity fields + resume and
 *    Next only, never submit; see ApplicationScout).
 * 3. Claude drafts answers from the resume, with placeholders where only
 *    the owner knows the answer. Nothing is sent anywhere.
 */
final class ApplicationPrepService
{
    public const DRAFTED = 'drafted';

    public const NO_QUESTIONS = 'no_questions';

    public const STOPPED = 'stopped';

    public const BLOCKED = 'blocked';

    public const FAILED = 'failed';

    public const POSSIBLY_SUBMITTED = 'possibly_submitted';

    private const IDENTITY = '~^\s*(((first|last|given|family|full|legal|preferred)\s+)?name|e-?mail(\s+address)?|(phone|mobile|telephone)(\s+number)?|linked\s*in(\s+(profile|url))?|website|portfolio(\s+url)?|github(\s+url)?|(current\s+)?location|city|address|resume|cv|resume\s*/\s*cv)\s*[*\x{2731}:]?\s*$~iu';

    public function __construct(
        private readonly ApplicationScout $scout,
        private readonly OriginalPostingSearcher $searcher,
        private readonly LlmDriver $llm,
        private readonly Notifier $notifier,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('magpie.application_prep.enabled');
    }

    /**
     * Strong/Moderate listings still marked new that haven't been prepped,
     * or whose prep failed and has tries left. Best first.
     *
     * @return Collection<int, Listing>
     */
    public function eligible(User $user): Collection
    {
        return Listing::query()
            ->where('user_id', $user->id)
            ->where('state', 'scored')
            ->where('status', 'new')
            ->where(fn ($query) => $query->whereNull('apply_prep_status')
                ->orWhere(fn ($retry) => $retry->where('apply_prep_status', self::FAILED)
                    ->where('apply_prep_attempts', '<', (int) config('magpie.application_prep.max_attempts'))))
            ->whereHas('score', fn ($score) => $score->whereIn('rating', (array) config('magpie.application_prep.ratings')))
            ->with('score')
            ->get()
            ->sortBy(fn (Listing $listing) => [$listing->score?->rating === 'Strong' ? 0 : 1, -($listing->score->fit_percent ?? 0)])
            ->values();
    }

    /**
     * True when the URL is on an applicant tracking system, where the
     * application form itself lives.
     */
    public static function isAts(?string $url): bool
    {
        $host = strtolower((string) parse_url((string) $url, PHP_URL_HOST));
        $hosts = config('magpie.application_prep.ats_hosts');
        $hosts = is_array($hosts) ? $hosts : explode(',', (string) $hosts);

        foreach ($hosts as $ats) {
            $ats = strtolower(trim((string) $ats));
            if ($ats !== '' && ($host === $ats || str_ends_with($host, '.'.$ats))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string the apply_prep_status recorded
     *
     * @throws LlmRateLimitedException (nothing recorded, so the next run retries)
     */
    public function prepare(Listing $listing, Preference $preferences): string
    {
        $url = $this->applicationUrl($listing);

        try {
            $result = $this->scout->scout($url, ApplicationProfile::resolve($preferences), ...$this->resume($preferences));
        } catch (ApplicationScoutException $e) {
            if ($e->hostBlocked) {
                return $this->finish($listing, self::BLOCKED, $url, "Not opened: {$e->getMessage()}. Open the application yourself.", []);
            }

            Log::warning('Application scout failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return $this->fail($listing, $url, $e->getMessage());
        }

        $questions = $this->questionsToDraft($result['steps']);

        if ($result['possibly_submitted']) {
            $this->notifier->notify('Magpie: check an application', "While reading the form for \"{$listing->title}\", a page said an application was received. Please check {$url}.");

            return $this->finish($listing, self::POSSIBLY_SUBMITTED, $url, $this->body($listing, $url, $result, []), ['scout' => $result]);
        }

        if ($questions === []) {
            $status = $result['steps'] === [] ? self::STOPPED : self::NO_QUESTIONS;

            return $this->finish($listing, $status, $url, $this->body($listing, $url, $result, []), ['scout' => $result]);
        }

        try {
            $answers = $this->draft($listing, $preferences, $questions);
        } catch (LlmRateLimitedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('Drafting application answers failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return $this->fail($listing, $url, 'Drafting failed: '.$e->getMessage());
        }

        return $this->finish($listing, self::DRAFTED, $url, $this->body($listing, $url, $result, $answers), ['scout' => $result, 'answers' => $answers]);
    }

    /**
     * Drafts the answers again from the questions already read (no
     * Chrome), e.g. after the owner adds context. Only listings whose
     * comment holds questions; returns null when there's nothing to redo.
     *
     * @throws LlmRateLimitedException
     */
    public function redraft(Listing $listing, Preference $preferences): ?string
    {
        $comment = ListingComment::query()
            ->where('listing_id', $listing->id)
            ->where('kind', ListingComment::APPLICATION_QUESTIONS)
            ->first();
        $result = $comment?->meta['scout'] ?? null;

        if ($comment === null || ! is_array($result) || $listing->apply_prep_status !== self::DRAFTED) {
            return null;
        }

        $questions = $this->questionsToDraft($result['steps'] ?? []);

        if ($questions === []) {
            return null;
        }

        $answers = $this->draft($listing, $preferences, $questions);
        $url = (string) ($listing->apply_prep_url ?? $result['url'] ?? $listing->canonical_url);

        $comment->update([
            'body' => mb_substr($this->body($listing, $url, $result, $answers), 0, 60000),
            'meta' => ['scout' => $result, 'answers' => $answers],
        ]);

        return self::DRAFTED;
    }

    private function applicationUrl(Listing $listing): string
    {
        foreach ([$listing->original_url, $listing->canonical_url] as $url) {
            if (self::isAts($url)) {
                return (string) $url;
            }
        }

        $fallback = $listing->original_url ?? $listing->canonical_url;

        try {
            $found = $this->searcher->findApplicationPage($listing);
        } catch (LlmRateLimitedException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::info('Application page search failed', ['listing_id' => $listing->id, 'error' => $e->getMessage()]);

            return $fallback;
        }

        $url = $found['url'];

        if ($url === null || $found['confidence'] === 'low' || ! preg_match('#^https?://#i', $url) || OriginalPostingService::paidHost($url) !== null) {
            return $fallback;
        }

        return $url;
    }

    /**
     * @return array{0: ?string, 1: ?string} resume bytes and file name
     */
    private function resume(Preference $preferences): array
    {
        $path = $preferences->resume_path;

        if ($path === null || ! Storage::disk('local')->exists($path)) {
            return [null, null];
        }

        return [Storage::disk('local')->get($path), $preferences->resume_filename ?? basename($path)];
    }

    /**
     * Every question but the identity fields and the resume upload, which
     * the profile and the file already cover.
     *
     * @param  array<int, array{step: int, url: string, questions: array<int, array{label: string, type: string, required: bool, options: array<int, string>}>}>  $steps
     * @return array<int, array{label: string, type: string, required: bool, options: array<int, string>}>
     */
    private function questionsToDraft(array $steps): array
    {
        $questions = [];

        foreach ($steps as $step) {
            foreach ($step['questions'] as $question) {
                $isResumeUpload = $question['type'] === 'file' && preg_match('/\b(resume|cv)\b/i', $question['label']);
                if ($isResumeUpload || preg_match(self::IDENTITY, $question['label'])) {
                    continue;
                }
                $questions[$question['label']] ??= $question;
            }
        }

        return array_values($questions);
    }

    /**
     * @param  array<int, array{label: string, type: string, required: bool, options: array<int, string>}>  $questions
     * @return array<int, array{question: string, answer: string, needs_you: bool}>
     */
    private function draft(Listing $listing, Preference $preferences, array $questions): array
    {
        $resume = mb_substr(trim((string) $preferences->resume_text), 0, 12000);
        $context = mb_substr(trim((string) $preferences->application_context), 0, 20000);
        $facts = $context !== '' ? 'the resume and the applicant\'s own context notes' : 'the resume';
        $contextBlock = $context !== ''
            ? "\n\nThe applicant's own context (experience, notes and lessons beyond the resume; as factual as the resume, and often the better source for stories and specifics):\n{$context}"
            : '';
        $posting = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) $listing->raw_text)), 0, 4000);
        $list = json_encode($questions, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $company = $listing->company ?? 'the employer';

        $prompt = <<<PROMPT
        Draft answers to a job application's questions for the applicant whose resume is below. The applicant will review and edit every answer before using it; nothing is submitted automatically.

        Rules:
        - First person, plain and specific. Short fields: a few words. Free-text questions: 2-5 sentences tied to this role.
        - Use only facts from {$facts}. Never invent employers, dates, numbers, degrees or skills.
        - When only the applicant can know the answer (salary expectations, work authorization or sponsorship, start date, relocation, notice period, references, how they heard about the job, anything about their personal circumstances) and {$facts} does not say, write a bracketed placeholder such as "[Your call: ...]" with a brief suggestion if it hints at one, and set needs_you to true.
        - Voluntary demographic or EEO questions (gender, race, veteran, disability): answer "[Your choice: voluntary]" with needs_you true.
        - For select, radio or checkbox questions, answer with one of the listed options when {$facts} supports it.
        - File uploads other than the resume: say what to attach; for a cover letter, draft a short one.

        Job: {$listing->title} at {$company}
        Posting text: {$posting}

        Resume:
        {$resume}{$contextBlock}

        Questions (JSON):
        {$list}

        Respond with ONLY JSON, no prose: {"answers": [{"question": "exact question label", "answer": "...", "needs_you": true|false}]}
        PROMPT;

        $text = $this->llm->complete($prompt, (string) config('magpie.llm.scoring_model'));

        return self::parseAnswers($text);
    }

    /**
     * @return array<int, array{question: string, answer: string, needs_you: bool}>
     */
    public static function parseAnswers(string $text): array
    {
        $text = trim($text);
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }

        $data = json_decode($text, true);
        $answers = is_array($data) && is_array($data['answers'] ?? null) ? $data['answers'] : null;

        if ($answers === null) {
            throw new \RuntimeException('The draft was not the JSON asked for');
        }

        $clean = [];
        foreach ($answers as $answer) {
            if (is_array($answer) && trim((string) ($answer['question'] ?? '')) !== '') {
                $clean[] = [
                    'question' => trim((string) $answer['question']),
                    'answer' => trim((string) ($answer['answer'] ?? '')),
                    'needs_you' => (bool) ($answer['needs_you'] ?? false),
                ];
            }
        }

        return $clean;
    }

    /**
     * @param  array{url: string, final_url: ?string, steps: array<int, array{step: int, url: string, questions: array<int, array{label: string, type: string, required: bool, options: array<int, string>}>}>, filled: array<int, string>, stopped: ?string, possibly_submitted: bool}  $result
     * @param  array<int, array{question: string, answer: string, needs_you: bool}>  $answers
     */
    private function body(Listing $listing, string $url, array $result, array $answers): string
    {
        $lines = [];

        if ($result['possibly_submitted']) {
            $lines[] = '⚠ CHECK THIS JOB: while reading the form, a page said an application was received. Magpie never clicks submit, but please confirm on the site.';
            $lines[] = '';
        }

        $lines[] = 'Application form: '.($result['final_url'] ?? $url);
        if ($result['filled'] !== []) {
            $lines[] = 'Filled in to reach later steps: '.implode(', ', $result['filled']).'. Nothing was submitted.';
        }
        if ($result['stopped'] !== null) {
            $lines[] = 'Stopped: '.$result['stopped'];
        }

        if ($answers === []) {
            $lines[] = '';
            $lines[] = $result['steps'] === []
                ? 'No questions were found. Open the application yourself.'
                : 'Only name, contact and resume fields were found: nothing to draft.';

            return implode("\n", $lines);
        }

        $byLabel = [];
        foreach ($result['steps'] as $step) {
            foreach ($step['questions'] as $question) {
                $byLabel[$question['label']] ??= $question;
            }
        }

        $lines[] = '';
        $lines[] = 'Draft answers (review every one; [brackets] need you):';
        foreach ($answers as $i => $answer) {
            $question = $byLabel[$answer['question']] ?? null;
            $suffix = $question !== null && $question['required'] ? ' (required)' : '';
            $lines[] = '';
            $lines[] = ($i + 1).'. '.$answer['question'].$suffix;
            if ($question !== null && $question['options'] !== []) {
                $lines[] = '   Options: '.implode(' / ', array_slice($question['options'], 0, 12)).(count($question['options']) > 12 ? ' / …' : '');
            }
            $lines[] = '   → '.str_replace("\n", "\n     ", $answer['answer']);
        }

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function finish(Listing $listing, string $status, string $url, string $body, array $meta): string
    {
        ListingComment::query()->updateOrCreate(
            ['listing_id' => $listing->id, 'kind' => ListingComment::APPLICATION_QUESTIONS],
            ['author' => 'magpie', 'body' => mb_substr($body, 0, 60000), 'meta' => $meta],
        );

        return $this->record($listing, $status, $url);
    }

    private function fail(Listing $listing, string $url, string $error): string
    {
        $status = $this->record($listing, self::FAILED, $url);

        // Out of tries: leave a note so the listing doesn't look untouched.
        if ($listing->apply_prep_attempts >= (int) config('magpie.application_prep.max_attempts')) {
            ListingComment::query()->updateOrCreate(
                ['listing_id' => $listing->id, 'kind' => ListingComment::APPLICATION_QUESTIONS],
                ['author' => 'magpie', 'body' => "Application form: {$url}\nCouldn't read the application: ".mb_substr($error, 0, 300), 'meta' => ['error' => mb_substr($error, 0, 1000)]],
            );
        }

        return $status;
    }

    private function record(Listing $listing, string $status, string $url): string
    {
        $listing->forceFill([
            'apply_prep_status' => $status,
            'apply_prep_url' => mb_substr($url, 0, 2048),
            'apply_prep_attempts' => $listing->apply_prep_attempts + 1,
            'apply_prep_at' => Carbon::now(),
        ])->save();

        return $status;
    }
}
