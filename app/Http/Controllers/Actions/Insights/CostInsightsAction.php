<?php

declare(strict_types=1);

namespace App\Http\Controllers\Actions\Insights;

use App\Models\LlmCall;
use App\Models\Run;
use App\Support\StatsRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Insights → Cost tab: estimated LLM spend (API-equivalent, see LlmCall)
 * for the range — totals, cost per run over time, and where it went by
 * task and by model.
 *
 * Which calls count is StatsRange::llmCalls; in the day ranges that
 * includes calls made outside a run, which the per-run series can't show.
 */
final class CostInsightsAction
{
    /**
     * Call contexts are "listing:{id}" for scoring and "generic" for
     * complete(), whose only caller is the email parser's LLM fallback.
     */
    private const TASK_CASE = "CASE WHEN context LIKE 'listing:%' THEN 'Scoring' WHEN context = 'generic' THEN 'Email parsing' ELSE context END";

    public function __invoke(Request $request): JsonResponse
    {
        $range = StatsRange::fromRequest($request);

        $runs = $range->runs();

        $perRun = LlmCall::whereIn('run_id', $runs->pluck('id'))
            ->groupBy('run_id')
            ->selectRaw('run_id, COUNT(*) as calls, SUM(cost_usd) as cost_usd')
            ->get()
            ->keyBy('run_id');

        return $range->json([
            'totals' => LlmCall::totals($range->llmCalls(), withFailures: true),
            'runs' => $runs->map(fn (Run $run) => [
                'run_id' => $run->id,
                'started_at' => $run->started_at->toIso8601String(),
                'trigger' => $run->trigger,
                'status' => $run->status,
                'calls' => (int) ($perRun->get($run->id)?->getAttribute('calls') ?? 0),
                'cost_usd' => (float) ($perRun->get($run->id)?->getAttribute('cost_usd') ?? 0),
            ])->values(),
            'by_task' => $this->breakdown($range->llmCalls(), self::TASK_CASE),
            'by_model' => $this->breakdown($range->llmCalls(), 'model'),
        ]);
    }

    /**
     * @param  Builder<LlmCall>  $query
     * @return array<int, array{label: string, calls: int, cost_usd: float}>
     */
    private function breakdown($query, string $expression): array
    {
        return $query
            ->selectRaw("{$expression} as label, COUNT(*) as calls, SUM(cost_usd) as cost_usd")
            ->groupByRaw($expression)
            ->orderByRaw('SUM(cost_usd) DESC')
            ->get()
            ->map(fn ($row) => [
                'label' => (string) $row->getAttribute('label'),
                'calls' => (int) $row->getAttribute('calls'),
                'cost_usd' => (float) ($row->getAttribute('cost_usd') ?? 0),
            ])
            ->all();
    }
}
