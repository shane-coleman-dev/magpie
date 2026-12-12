<script setup lang="ts">
import { computed } from 'vue'
import BarList from '@/shared/charts/BarList.vue'
import Card from '@/shared/components/Card.vue'
import DataTable, { type DataTableColumn } from '@/shared/components/DataTable.vue'
import EmptyState from '@/shared/components/EmptyState.vue'
import { formatCount } from '@/shared/lib/format'
import { ratingCounts, ratings } from '@/shared/lib/ratings'
import type { SourceInsightsRow } from '../types'

const props = defineProps<{ rows: SourceInsightsRow[] }>()

function strongShare(row: SourceInsightsRow): string {
    return row.total > 0 ? `${Math.round((row.Strong / row.total) * 100)}%` : '–'
}

const columns: DataTableColumn[] = [
    { key: 'source', label: 'Source' },
    { key: 'total', label: 'Listings', right: true, format: (v) => formatCount(Number(v)) },
    ...ratings.map((s) => ({ key: s.key, label: s.label, right: true, muted: true, format: (v: unknown) => formatCount(Number(v)) })),
    { key: 'strong_share', label: 'Strong share', right: true },
]

const tableRows = computed(() => props.rows.map((row) => ({ ...row, strong_share: strongShare(row) })))
</script>

<template>
    <div class="flex flex-col gap-3">
        <Card title="Listings by source" subtitle="How each source's listings rated" :legend="ratings">
            <BarList
                v-if="rows.length"
                :rows="rows.map((r) => ({ key: r.source, label: r.source, values: ratingCounts(r) }))"
                :series="ratings"
                :format="formatCount"
            />
            <EmptyState v-else>No listings in this range.</EmptyState>
        </Card>

        <Card v-if="rows.length" title="Sources">
            <DataTable :columns="columns" :rows="tableRows" row-key="source" />
        </Card>
    </div>
</template>
