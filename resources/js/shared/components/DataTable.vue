<script setup lang="ts" generic="T extends object">
/**
 * The plain table the Insights tabs share: a header row, one row per
 * item, hairline rules between rows. A column shows `row[key]` (through
 * its `format`, if it has one) unless a `cell-<key>` slot draws it, and
 * `right` columns are numeric (tabular figures, right-aligned).
 */
export interface DataTableColumn {
    key: string
    label: string
    right?: boolean
    /** Secondary text: dimmer than the row's main figures. */
    muted?: boolean
    nowrap?: boolean
    format?: (value: unknown) => string
}

defineProps<{
    columns: DataTableColumn[]
    rows: T[]
    /** Field on each row that identifies it (run id, source name). */
    rowKey: keyof T & string
}>()

defineSlots<{
    [name: `cell-${string}`]: (props: { row: T }) => unknown
}>()

function cellText(row: T, column: DataTableColumn): unknown {
    const value = (row as Record<string, unknown>)[column.key]

    return column.format ? column.format(value) : value
}
</script>

<template>
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-sm">
            <thead>
                <tr class="text-left text-xs text-zinc-500">
                    <th
                        v-for="(column, i) in columns"
                        :key="column.key"
                        class="py-2 font-medium"
                        :class="[column.right ? 'text-right' : '', i < columns.length - 1 ? 'pr-4' : '']"
                    >
                        {{ column.label }}
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in rows" :key="String(row[rowKey])" class="border-t border-white/5 text-zinc-300">
                    <td
                        v-for="(column, i) in columns"
                        :key="column.key"
                        class="py-2"
                        :class="[
                            column.right ? 'text-right tabular-nums' : '',
                            column.muted ? 'text-zinc-400' : '',
                            column.nowrap ? 'whitespace-nowrap' : '',
                            i < columns.length - 1 ? 'pr-4' : '',
                        ]"
                    >
                        <slot :name="`cell-${column.key}`" :row="row">{{ cellText(row, column) }}</slot>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
