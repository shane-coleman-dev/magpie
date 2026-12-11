<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Collection;

/**
 * The Strong/Moderate/Weak/Unscored mix the dashboard and Insights both
 * report: every rating always present, counts as ints.
 */
final class RatingCounts
{
    public const KEYS = ['Strong', 'Moderate', 'Weak', 'Unscored'];

    /**
     * @param  Collection<string, mixed>|array<string, mixed>  $counts  rating => count; missing ratings read 0
     * @return array{Strong: int, Moderate: int, Weak: int, Unscored: int}
     */
    public static function from(Collection|array $counts): array
    {
        $counts = collect($counts);

        return [
            'Strong' => (int) ($counts['Strong'] ?? 0),
            'Moderate' => (int) ($counts['Moderate'] ?? 0),
            'Weak' => (int) ($counts['Weak'] ?? 0),
            'Unscored' => (int) ($counts['Unscored'] ?? 0),
        ];
    }
}
