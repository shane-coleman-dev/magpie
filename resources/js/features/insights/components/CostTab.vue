<script setup lang="ts">
import { computed } from 'vue'
import BarList from '@/shared/charts/BarList.vue'
import ColumnChart from '@/shared/charts/ColumnChart.vue'
import { seriesColor } from '@/shared/charts/palette'
import Card from '@/shared/components/Card.vue'
import DataTable, { type DataTableColumn } from '@/shared/components/DataTable.vue'
import EmptyState from '@/shared/components/EmptyState.vue'
import { formatCount, formatRunDate, formatTokens, formatUsd, formatUsdTick } from '@/shared/lib/format'
import type { CostBreakdown, CostInsights } from '../types'
import FigureTile from './FigureTile.vue'

const props = defineProps<{ data: CostInsights }>()

const runColumns: DataTableColumn[] = [
    { key: 'started_at', label: 'Started', nowrap: true, format: (v) => formatRunDate(String(v), true) },
    { key: 'trigger', label: 'Trigger', muted: true },
    { key: 'status', label: 'Status', muted: true },
    { key: 'calls', label: 'Calls', right: true, format: (v) => formatCount(Number(v)) },
    { key: 'cost_usd', label: 'Cost', right: true, format: (v) => formatUsd(Number(v)) },
]

const costSeries = [{ key: 'cost', label: 'Cost', color: seriesColor }]

/** Share of prompt input served from Claude's prompt cache. */
const cacheShare = computed(() => {
    const t = props.data.totals
    const input = t.input_tokens + t.cache_read_input_tokens + t.cache_creation_input_tokens

    return input > 0 ? Math.round((t.cache_read_input_tokens / input) * 100) : null
})

const breakdownRows = (rows: CostBreakdown[]) => rows.map((r) => ({ key: r.label, label: r.label, values: { cost: r.cost_usd } }))
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <FigureTile label="Estimated cost" :value="`≈ ${formatUsd(data.totals.cost_usd)}`" note="API-equivalent, not billed (Claude Pro)" />
            <FigureTile
                label="LLM calls"
                :value="formatCount(data.totals.calls)"
                :note="data.totals.failed_calls ? `${formatCount(data.totals.failed_calls)} failed` : 'None failed'"
            />
            <FigureTile
                label="Tokens"
                :value="`${formatTokens(data.totals.input_tokens + data.totals.cache_read_input_tokens + data.totals.cache_creation_input_tokens)} in`"
                :note="`${formatTokens(data.totals.output_tokens)} out`"
            />
            <FigureTile
                label="From prompt cache"
                :value="cacheShare === null ? '—' : `${cacheShare}%`"
                :note="`${formatTokens(data.totals.cache_read_input_tokens)} input tokens`"
            />
        </div>

        <Card title="Cost per run" subtitle="API-equivalent estimate">
            <ColumnChart
                v-if="data.runs.length > 1"
                :categories="data.runs.map((r) => ({ key: r.run_id, label: formatRunDate(r.started_at), detail: `${formatCount(r.calls)} calls · ${r.trigger}` }))"
                :series="costSeries"
                :values="data.runs.map((r) => ({ cost: r.cost_usd }))"
                :format="formatUsd"
                :tick-format="formatUsdTick"
            />
            <EmptyState v-else centered>
                {{ data.runs.length ? 'Switch to 7 or 30 days to see the trend across runs.' : 'No runs in this range.' }}
            </EmptyState>
        </Card>

        <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
            <Card title="By task">
                <BarList v-if="data.by_task.length" :rows="breakdownRows(data.by_task)" :series="costSeries" :format="formatUsd" />
                <EmptyState v-else>No calls in this range.</EmptyState>
            </Card>
            <Card title="By model">
                <BarList v-if="data.by_model.length" :rows="breakdownRows(data.by_model)" :series="costSeries" :format="formatUsd" />
                <EmptyState v-else>No calls in this range.</EmptyState>
            </Card>
        </div>

        <Card v-if="data.runs.length" title="Runs">
            <DataTable :columns="runColumns" :rows="[...data.runs].reverse()" row-key="run_id" />
        </Card>
    </div>
</template>
