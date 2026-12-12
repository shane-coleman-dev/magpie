<?php

declare(strict_types=1);

use App\Support\RatingCounts;

test('every rating is present, missing ones are zero and counts are ints', function () {
    expect(RatingCounts::from(collect(['Strong' => '3', 'Weak' => 1])))
        ->toBe(['Strong' => 3, 'Moderate' => 0, 'Weak' => 1, 'Unscored' => 0]);
});

test('nothing at all reads as all zeros', function () {
    expect(RatingCounts::from([]))->toBe(['Strong' => 0, 'Moderate' => 0, 'Weak' => 0, 'Unscored' => 0]);
});
