<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Stats;

use App\Models\LlmCall;
use App\Support\StatsRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Estimated LLM usage (calls, tokens, API-equivalent cost — the owner is
 * on Claude Pro via the CLI, not metered billing, so this is a cost
 * proxy, not a real charge) in the given range (see
 * StatsRange::llmCalls). Dashboard "estimated cost" stat-tile panel.
 */
final class UsageStatsAction
{
    public function __invoke(Request $request): JsonResponse
    {
        $range = StatsRange::fromRequest($request);

        return $range->json(LlmCall::totals($range->llmCalls()));
    }
}
