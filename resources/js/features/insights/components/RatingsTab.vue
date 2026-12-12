<script setup lang="ts">
import { computed } from 'vue'
import BarList from '@/shared/charts/BarList.vue'
import ColumnChart from '@/shared/charts/ColumnChart.vue'
import Card from '@/shared/components/Card.vue'
import DataTable, { type DataTableColumn } from '@/shared/components/DataTable.vue'
import EmptyState from '@/shared/components/EmptyState.vue'
import { formatCount, formatRunDate } from '@/shared/lib/format'
import { ratingCounts, ratings } from '@/shared/lib/ratings'
import type { RatingRun } from '../types'

const props = defineProps<{ runs: RatingRun[] }>()

/** With a single run there's no trend: show its mix as plain bars instead. */
const single = computed(() => (props.runs.length === 1 ? props.runs[0] : null))

const total = (run: RatingRun) => ratings.reduce((sum, s) => sum + run[s.key], 0)

const runColumns: DataTableColumn[] = [
    { key: 'started_at', label: 'Started', nowrap: true, format: (v) => formatRunDate(String(v), true) },
    { key: 'listings', label: 'Listings', right: true, format: (v) => formatCount(Number(v)) },
    ...ratings.map((s) => ({ key: s.key, label: s.label, right: true, muted: true, format: (v: unknown) => formatCount(Number(v)) })),
]

/** Newest first, with each run's listing total alongside its rating counts. */
const runRows = computed(() => [...props.runs].reverse().map((run) => ({ ...run, listings: total(run) })))
</script>

<template>
    <div class="flex flex-col gap-3">
        <Card
            :title="single ? 'Rating mix' : 'Rating mix per run'"
            :subtitle="single ? formatRunDate(single.started_at, true) : 'Listings each run pulled in'"
            :legend="single ? undefined : ratings"
        >
            <BarList
                v-if="single"
                :rows="ratings.map((s) => ({ key: s.key, label: s.label, values: { [s.key]: single![s.key] } }))"
                :series="ratings"
                :format="formatCount"
            />
            <ColumnChart
                v-else-if="runs.length"
                :categories="runs.map((r) => ({ key: r.run_id, label: formatRunDate(r.started_at) }))"
                :series="ratings"
                :values="runs.map(ratingCounts)"
                :format="formatCount"
            />
            <EmptyState v-else centered>No runs in this range.</EmptyState>
        </Card>

        <Card v-if="runs.length > 1" title="Runs">
            <DataTable :columns="runColumns" :rows="runRows" row-key="run_id" />
        </Card>
    </div>
</template>
