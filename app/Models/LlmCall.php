<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per `claude` CLI invocation (ClaudeCli::run). Persists
 * what used to only reach a text log file — exact token usage and
 * Anthropic's own computed cost for the call, straight from the CLI's
 * `--output-format json` envelope. The owner is on Claude Pro, not
 * metered API billing, so cost_usd is "what this would have cost on
 * the API" — a usage-trend proxy, not a real charge.
 *
 * @property int $id
 * @property int|null $run_id
 * @property string $context
 * @property string $model
 * @property int|null $input_tokens
 * @property int|null $output_tokens
 * @property int|null $cache_creation_input_tokens
 * @property int|null $cache_read_input_tokens
 * @property string|null $cost_usd
 * @property int $duration_ms
 * @property string $outcome
 */
#[Fillable([
    'run_id',
    'context',
    'model',
    'input_tokens',
    'output_tokens',
    'cache_creation_input_tokens',
    'cache_read_input_tokens',
    'cost_usd',
    'duration_ms',
    'outcome',
    'created_at',
])]
class LlmCall extends Model
{
    public $timestamps = false;

    /**
     * Call count, cost and token totals for a set of calls, as typed
     * numbers (0 when there are no calls). Pass $withFailures to also
     * count the calls whose outcome wasn't "ok".
     *
     * @param  Builder<LlmCall>  $query
     * @return array{calls: int, failed_calls?: int, cost_usd: float, input_tokens: int, output_tokens: int, cache_read_input_tokens: int, cache_creation_input_tokens: int}
     */
    public static function totals(Builder $query, bool $withFailures = false): array
    {
        $query->selectRaw('COUNT(*) as calls');

        if ($withFailures) {
            $query->selectRaw("SUM(CASE WHEN outcome <> 'ok' THEN 1 ELSE 0 END) as failed_calls");
        }

        // Aggregates, not columns: read them as attributes.
        $row = $query
            ->selectRaw('SUM(cost_usd) as cost_usd, SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens')
            ->selectRaw('SUM(cache_read_input_tokens) as cache_read_input_tokens, SUM(cache_creation_input_tokens) as cache_creation_input_tokens')
            ->first();

        $totals = ['calls' => (int) $row->getAttribute('calls')];

        if ($withFailures) {
            $totals['failed_calls'] = (int) $row->getAttribute('failed_calls');
        }

        return $totals + [
            'cost_usd' => (float) ($row->getAttribute('cost_usd') ?? 0),
            'input_tokens' => (int) ($row->getAttribute('input_tokens') ?? 0),
            'output_tokens' => (int) ($row->getAttribute('output_tokens') ?? 0),
            'cache_read_input_tokens' => (int) ($row->getAttribute('cache_read_input_tokens') ?? 0),
            'cache_creation_input_tokens' => (int) ($row->getAttribute('cache_creation_input_tokens') ?? 0),
        ];
    }
}
