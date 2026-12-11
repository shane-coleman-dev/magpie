<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Preference;

/**
 * Gate 1 of the owner's "worth my time" rule: a free, deterministic
 * 0-100 match between a posting and the owner's profile (resume text +
 * target titles + wanted stack) run before any Claude call. Listings
 * under Preference::min_match_percent never reach scoring.
 *
 * Plain word overlap, deliberately crude, so it's meant for a LOW bar
 * (default 20%) that only drops clear misses:
 *  - terms: the posting's most frequent meaningful words (boilerplate,
 *    site chrome and common English removed, light plural stemming),
 *    and the share of them that also appear in the profile;
 *  - title: 1.0 when a target-title pattern matches the title,
 *    otherwise the share of the title's words found in the profile.
 * Score = 70% terms + 30% title. Returns null when there's no profile
 * to compare against (no resume, titles or stack yet): the gate then
 * lets everything through rather than guessing.
 *
 * Once the owner has set target titles and/or wanted stack, those are
 * "my criteria" and the score is built from them instead (tested on 880
 * real postings, 2026-12-11: resume overlap alone passed two-thirds of
 * them, sales and assistant roles included):
 *  - stack (50%): the share of wanted-stack items the posting mentions
 *    ("Vue" also matches "Vue.js", "Postgres" "PostgreSQL", "PHP" "PHP8");
 *  - title (30%): 1 when a target-title pattern matches, else 0;
 *  - resume (20%): the terms share above, as a tie-breaker.
 * A part the owner hasn't set is left out and the rest re-weighted.
 */
final class MatchScorer
{
    /** Only the posting's most prominent terms count; the long tail is mostly noise. */
    private const TOP_TERMS = 40;

    private const TERMS_WEIGHT = 0.7;

    private const TITLE_WEIGHT = 0.3;

    private const CRITERIA_STACK_WEIGHT = 0.5;

    private const CRITERIA_TITLE_WEIGHT = 0.3;

    private const CRITERIA_RESUME_WEIGHT = 0.2;

    /** Short tokens that still carry meaning in job postings. */
    private const SHORT_KEEP = ['go', 'c#', 'c++', 'ai', 'ml', 'qa', 'ui', 'ux', 'js', 'pm', 'hr', 'it', 'bi', 'r', 'sql', 'aws', 'gcp', 'api', 'css', 'php', 'seo', 'crm', 'erp', 'cpa', 'rn'];

    private const STOPWORDS = [
        // English
        'the', 'and', 'for', 'are', 'but', 'not', 'you', 'your', 'yours', 'all', 'any', 'can', 'her', 'his', 'was', 'one', 'our', 'ours', 'out',
        'has', 'have', 'had', 'him', 'how', 'its', 'may', 'new', 'now', 'old', 'see', 'two', 'way', 'who', 'did', 'get', 'got', 'let', 'say',
        'she', 'too', 'use', 'used', 'using', 'with', 'this', 'that', 'from', 'they', 'them', 'their', 'there', 'then', 'than', 'what', 'when',
        'where', 'which', 'while', 'will', 'would', 'should', 'could', 'into', 'onto', 'over', 'under', 'about', 'above', 'after', 'before',
        'also', 'just', 'like', 'more', 'most', 'much', 'many', 'some', 'such', 'only', 'other', 'others', 'each', 'every', 'both', 'very',
        'well', 'been', 'being', 'were', 'here', 'these', 'those', 'through', 'within', 'without', 'across', 'per', 'via', 'etc', 'able',
        'make', 'made', 'take', 'need', 'needs', 'help', 'want', 'look', 'looking', 'join', 'part', 'based', 'including', 'include', 'includes',
        'day', 'days', 'week', 'weeks', 'month', 'months', 'year', 'years', 'time', 'full', 'high', 'great', 'good', 'best', 'top', 'key',
        'must', 'plus', 'yes', 'own', 'whether', 'across', 'among', 'upon', 'every', 'everyone', 'people', 'world', 'make',
        // job-posting boilerplate
        'job', 'jobs', 'role', 'roles', 'position', 'positions', 'candidate', 'candidates', 'company', 'companies', 'team', 'teams', 'work',
        'working', 'works', 'experience', 'experienced', 'skill', 'skills', 'ability', 'abilities', 'responsibility', 'responsibilities',
        'requirement', 'requirements', 'required', 'require', 'requires', 'preferred', 'qualification', 'qualifications', 'opportunity',
        'opportunities', 'benefit', 'benefits', 'salary', 'compensation', 'pay', 'range', 'equal', 'employer', 'employment', 'employee',
        'employees', 'apply', 'applicant', 'applicants', 'application', 'hiring', 'hire', 'career', 'careers', 'location', 'locations',
        'remote', 'hybrid', 'onsite', 'office', 'strong', 'excellent', 'proven', 'related', 'relevant', 'similar', 'equivalent', 'degree',
        'bachelor', 'minimum', 'least', 'ideal', 'ideally', 'environment', 'culture', 'mission', 'values', 'growth', 'growing', 'support',
        'supporting', 'provide', 'providing', 'ensure', 'ensuring', 'across', 'business', 'customer', 'customers', 'client', 'clients',
        'status', 'gender', 'race', 'religion', 'disability', 'veteran', 'orientation', 'identity', 'national', 'origin', 'age', 'color',
        'sex', 'protected', 'law', 'policy', 'accommodation', 'reasonable', 'description', 'summary', 'overview', 'about', 'responsible',
        'duties', 'duty', 'perform', 'performs', 'other', 'assigned', 'insurance', 'health', 'dental', 'vision', 'paid', 'leave', 'holiday',
        // site chrome
        'search', 'sign', 'log', 'login', 'home', 'menu', 'cookie', 'cookies', 'privacy', 'terms', 'save', 'saved', 'share', 'post', 'posted',
        'view', 'more', 'less', 'show', 'hide', 'click', 'page', 'next', 'previous', 'back', 'contact', 'email', 'alert', 'alerts', 'now',
        'today', 'ago', 'new', 'easily', 'quickly', 'similar', 'recommended', 'filter', 'filters', 'sort', 'date', 'distance', 'mile', 'miles',
    ];

    /** @var array<string, true>|null */
    private static ?array $stop = null;

    public function score(string $title, string $text, Preference $preferences): ?int
    {
        $profileText = implode(' ', array_filter([
            (string) $preferences->resume_text,
            implode(' ', $preferences->include_titles ?? []),
            implode(' ', $preferences->include_stack ?? []),
        ]));

        $profile = array_flip(array_keys($this->counts($profileText)));

        if ($profile === []) {
            return null;
        }

        $postingCounts = $this->counts($title.' '.$title.' '.$text);

        if ($postingCounts === []) {
            return 0;
        }

        arsort($postingCounts);
        $top = array_slice(array_keys($postingCounts), 0, self::TOP_TERMS);
        $covered = count(array_filter($top, fn (string $term) => isset($profile[$term])));
        $termsShare = $covered / count($top);

        $stack = array_values(array_filter(array_map('trim', $preferences->include_stack ?? []), fn (string $item) => $item !== ''));
        $titles = array_values(array_filter($preferences->include_titles ?? [], fn (string $pattern) => trim($pattern) !== ''));

        if ($stack !== [] || $titles !== []) {
            return $this->criteriaScore($title, $text, $stack, $titles, $termsShare);
        }

        $titleShare = $this->titleShare($title, $profile, $preferences);

        return (int) round(100 * (self::TERMS_WEIGHT * $termsShare + self::TITLE_WEIGHT * $titleShare));
    }

    /**
     * @param  array<int, string>  $stack
     * @param  array<int, string>  $titles
     */
    private function criteriaScore(string $title, string $text, array $stack, array $titles, float $termsShare): int
    {
        /** @var array<int, array{0: float, 1: float}> $parts weight, value */
        $parts = [[self::CRITERIA_RESUME_WEIGHT, $termsShare]];

        if ($stack !== []) {
            $haystack = $title."\n".$text;
            $found = count(array_filter($stack, fn (string $item) => $this->mentions($item, $haystack)));
            $parts[] = [self::CRITERIA_STACK_WEIGHT, $found / count($stack)];
        }

        if ($titles !== []) {
            $matched = array_filter($titles, fn (string $pattern) => $this->patternMatches($pattern, $title)) !== [];
            $parts[] = [self::CRITERIA_TITLE_WEIGHT, $matched ? 1.0 : 0.0];
        }

        $weights = array_sum(array_column($parts, 0));
        $score = array_sum(array_map(fn (array $part) => $part[0] * $part[1], $parts)) / $weights;

        return (int) round(100 * $score);
    }

    /**
     * Whole-word, case-insensitive, allowing the usual suffixes: "Vue" in
     * "Vue.js", "Node" in "NodeJS", "Postgres" in "PostgreSQL", "PHP" in "PHP8".
     */
    private function mentions(string $item, string $text): bool
    {
        return preg_match('/(?<![\w.])'.preg_quote($item, '/').'(?:\.?js|ql|\d[\d.]*)?(?![\w])/i', $text) === 1;
    }

    /**
     * @param  array<string, int>  $profile
     */
    private function titleShare(string $title, array $profile, Preference $preferences): float
    {
        foreach ($preferences->include_titles ?? [] as $pattern) {
            if ($this->patternMatches($pattern, $title)) {
                return 1.0;
            }
        }

        $words = array_keys($this->counts($title));

        if ($words === []) {
            return 0.0;
        }

        return count(array_filter($words, fn (string $w) => isset($profile[$w]))) / count($words);
    }

    /**
     * Meaningful terms and how often each appears.
     *
     * @return array<string, int>
     */
    private function counts(string $text): array
    {
        self::$stop ??= array_fill_keys(self::STOPWORDS, true);
        $counts = [];

        preg_match_all('/[a-z0-9][a-z0-9+#.\-]*/', mb_strtolower($text), $matches);

        foreach ($matches[0] as $raw) {
            $term = $this->normalize($raw);

            if ($term === null) {
                continue;
            }

            $counts[$term] = ($counts[$term] ?? 0) + 1;
        }

        return $counts;
    }

    private function normalize(string $raw): ?string
    {
        // Trailing punctuation from prose ("Laravel." / "APIs,"), but keep c++ / c#.
        $term = rtrim($raw, '.-');

        if ($term === '' || ctype_digit(str_replace(['.', '-', '+'], '', $term))) {
            return null;
        }

        if (mb_strlen($term) < 3 && ! in_array($term, self::SHORT_KEEP, true)) {
            return null;
        }

        // Light plural stemming so "apis"/"api", "services"/"service" meet.
        if (mb_strlen($term) > 4 && str_ends_with($term, 'ies')) {
            $term = mb_substr($term, 0, -3).'y';
        } elseif (mb_strlen($term) > 3 && str_ends_with($term, 's') && ! str_ends_with($term, 'ss') && ! str_ends_with($term, 'us')) {
            $term = mb_substr($term, 0, -1);
        }

        return isset(self::$stop[$term]) ? null : $term;
    }

    private function patternMatches(string $pattern, string $title): bool
    {
        // Same tolerance as TitleFilter: a malformed owner pattern just doesn't match.
        set_error_handler(static fn (): bool => true);

        try {
            return preg_match('/'.str_replace('/', '\/', $pattern).'/i', $title) === 1;
        } finally {
            restore_error_handler();
        }
    }
}
