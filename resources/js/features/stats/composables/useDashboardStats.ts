import { ref } from 'vue'
import api from '@/shared/lib/api'
import type { BrowserStats, RatingStats, Ranged, SourceBucket, SourceStats, StatsMeta, StatsRange, UsageStats } from '../types'

type ByRange<T> = Partial<Record<StatsRange, Ranged<T>>>

const RANGES: StatsRange[] = ['last_run', '7d']

/** The sources endpoint puts its per-tile totals beside `data`, not inside it. */
type SourcesResponse = { data: SourceStats['rows']; buckets: Record<SourceBucket, number>; meta: StatsMeta }

const fetchStats = <T>(panel: string, range: StatsRange) => api.get<T>(`/api/stats/${panel}`, { params: { range } }).then(({ data }) => data)

/**
 * Loads every dashboard tile's stats for both ranges up front, so
 * swiping a tile between "Last run" and "7 days" is instant rather than
 * a fetch per swipe. Eight small requests, run in parallel.
 */
export function useDashboardStats() {
    const ratings = ref<ByRange<RatingStats>>({})
    const sources = ref<ByRange<SourceStats>>({})
    const usage = ref<ByRange<UsageStats>>({})
    const browser = ref<ByRange<BrowserStats>>({})
    const loading = ref(false)

    async function load() {
        loading.value = true
        try {
            await Promise.all(
                RANGES.flatMap((range) => [
                    fetchStats<Ranged<RatingStats>>('ratings', range).then((stats) => (ratings.value[range] = stats)),
                    fetchStats<SourcesResponse>('sources', range).then(({ data, buckets, meta }) => (sources.value[range] = { data: { rows: data, buckets }, meta })),
                    fetchStats<Ranged<UsageStats>>('usage', range).then((stats) => (usage.value[range] = stats)),
                    fetchStats<Ranged<BrowserStats>>('browser', range).then((stats) => (browser.value[range] = stats)),
                ]),
            )
        } finally {
            loading.value = false
        }
    }

    return { ratings, sources, usage, browser, loading, load }
}
