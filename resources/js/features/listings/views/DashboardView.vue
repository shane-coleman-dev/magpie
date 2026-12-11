<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import api from '@/shared/lib/api'
import { useAuthStore } from '@/features/auth/stores/auth'
import AppHeader from '@/shared/components/AppHeader.vue'
import StatsPanels from '@/features/stats/components/StatsPanels.vue'
import { ratingByKey, type RatingKey } from '@/shared/lib/ratings'
import { listingColumns, scoringOptions, statusTabs } from '../constants'
import { useListingStatusDialog } from '../composables/useListingStatusDialog'
import { pipelineStages, usePipelineRun } from '../composables/usePipelineRun'
import { useRunSummary } from '../composables/useRunSummary'
import type { Listing, ListingComment } from '../types'

const auth = useAuthStore()

const listings = ref<Listing[]>([])
const loading = ref(false)

const statusTab = ref('new')
const scoringFilter = ref<string[]>([])
const showHidden = ref(false)

/** What an unscored listing is waiting on, in plain words. */
function waitingLabel(listing: Listing): string {
    switch (listing.state) {
        case 'needs_browser':
            return 'Waiting for Chrome'
        case 'filtered_out':
            return 'Filtered out'
        case 'enrichment_failed':
            return 'Posting gone'
        default:
            return 'Waiting to be scored'
    }
}

/** For a listing seen on a paid board: where its link goes instead. */
function paidSourceLabel(listing: Listing): string {
    const source = listing.paid_source ?? 'a paid board'
    switch (listing.original_status) {
        case 'found':
            return `Links to the free original (seen on ${source})`
        case 'not_found':
            return `Only found on ${source}, which charges`
        case 'failed':
            return `Seen on ${source}; the search for a free posting failed`
        default:
            return `Seen on ${source}, which charges`
    }
}

/** The application-questions comment, if application prep left one. */
function prepComment(listing: Listing): ListingComment | undefined {
    return listing.comments?.find((c) => c.kind === 'application_questions')
}

function prepLabel(listing: Listing): string {
    switch (listing.apply_prep_status) {
        case 'drafted':
            return 'Application questions: draft answers ready'
        case 'possibly_submitted':
            return '⚠ Check this job: a page said an application was received'
        case 'no_questions':
            return 'Application asks only for contact details and resume'
        default:
            return 'Application not read: see why'
    }
}

const commentDialog = ref(false)
const commentListing = ref<Listing | null>(null)
const copied = ref(false)

function openComment(listing: Listing) {
    commentListing.value = listing
    copied.value = false
    commentDialog.value = true
}

async function copyComment() {
    const body = commentListing.value ? prepComment(commentListing.value)?.body : undefined
    if (!body) return
    await navigator.clipboard.writeText(body)
    copied.value = true
}

const hiddenCount = computed(() => listings.value.filter((l) => l.status === statusTab.value && l.hidden_reason).length)

function matchesScoring(listing: Listing, value: string): boolean {
    return value === 'unscored' ? !listing.score : listing.score?.rating === value
}

const filteredListings = computed(() =>
    listings.value.filter((listing) => {
        if (listing.status !== statusTab.value) return false
        if (listing.hidden_reason && !showHidden.value) return false
        if (scoringFilter.value.length > 0 && !scoringFilter.value.some((value) => matchesScoring(listing, value))) return false

        return true
    }),
)

const { backlog, latestRun, pending, running, load: loadRunSummary, subscribeToLiveUpdates } = useRunSummary(() => auth.user?.id)

const {
    busy: pipelineBusy,
    active: pipelineActive,
    outcome: pipelineOutcome,
    currentStage,
    completedStages,
    elapsedSeconds,
    start: runPipeline,
    dismiss: dismissOutcome,
} = usePipelineRun({ latestRun, pending, running, load: loadRunSummary }, () => loadListings())

function formatElapsed(seconds: number): string {
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`
}

// Changes as a run starts, finishes each stage, and ends — the stat
// tiles re-pull on each change so they track a run while it's going.
const statsRefreshKey = computed(() =>
    latestRun.value ? `${latestRun.value.id}:${latestRun.value.status}:${Object.keys(latestRun.value.stage_stats ?? {}).length}` : '',
)

async function loadListings() {
    loading.value = true
    try {
        // The API paginates; the dashboard filters and tabs client-side, so it needs every page.
        const all: Listing[] = []
        let page = 1
        let lastPage = 1

        do {
            const { data } = await api.get<{ data: Listing[]; meta: { last_page: number } }>('/api/listings', { params: { page } })
            all.push(...data.data)
            lastPage = data.meta.last_page
            page++
        } while (page <= lastPage)

        listings.value = all
    } finally {
        loading.value = false
    }
}

function applyUpdatedListing(updated: Listing) {
    const index = listings.value.findIndex((l) => l.id === updated.id)
    if (index !== -1) {
        listings.value[index] = updated
    }
}

const {
    dialogOpen: reasonDialog,
    pendingAction,
    open: openReasonDialog,
    confirm: confirmAction,
} = useListingStatusDialog(applyUpdatedListing)

onMounted(() => {
    loadListings()
    loadRunSummary()
    subscribeToLiveUpdates()
})
</script>

<template>
    <q-layout view="hHh lpR fFf">
        <AppHeader />

        <q-page-container>
            <q-page class="q-pa-md">
                <div class="row q-mb-md q-gutter-sm items-center">
                    <q-chip dense class="bg-white/10 text-zinc-300" icon="hourglass_empty">
                        Backlog: {{ backlog }} waiting
                    </q-chip>
                    <q-chip
                        v-if="latestRun"
                        dense
                        :class="latestRun.status === 'done' ? 'bg-green-500/15 text-green-400' : 'bg-amber-500/15 text-amber-400'"
                    >
                        Last run ({{ latestRun.trigger }}): {{ latestRun.status }}
                    </q-chip>
                    <q-btn
                        color="primary"
                        unelevated
                        no-caps
                        dense
                        icon="play_arrow"
                        label="Run pipeline"
                        :loading="pipelineBusy"
                        @click="runPipeline"
                    />
                </div>

                <q-banner v-if="pipelineActive" dense rounded class="q-mb-md bg-white/5 text-zinc-200">
                    <template #avatar>
                        <q-spinner color="accent" size="24px" />
                    </template>
                    <div v-if="!running" class="text-weight-medium">Queued. The run starts within a minute…</div>
                    <template v-else>
                        <div class="text-weight-medium">
                            {{ currentStage?.label ?? 'Wrapping up' }}…
                            <span class="text-zinc-400">
                                step {{ Math.min(completedStages + 1, pipelineStages.length) }} of {{ pipelineStages.length }}
                                · {{ formatElapsed(elapsedSeconds) }} elapsed · {{ backlog }} listing{{ backlog === 1 ? '' : 's' }} waiting
                            </span>
                        </div>
                        <q-linear-progress
                            :value="completedStages / pipelineStages.length"
                            color="accent"
                            track-color="grey-9"
                            rounded
                            class="q-mt-sm"
                        />
                    </template>
                </q-banner>

                <q-banner
                    v-else-if="pipelineOutcome"
                    dense
                    rounded
                    class="q-mb-md"
                    :class="{
                        'bg-green-500/15 text-green-300': pipelineOutcome.tone === 'positive',
                        'bg-amber-500/15 text-amber-300': pipelineOutcome.tone === 'warning',
                        'bg-red-500/15 text-red-300': pipelineOutcome.tone === 'negative',
                    }"
                >
                    <div class="text-weight-medium">{{ pipelineOutcome.headline }}</div>
                    <div v-if="pipelineOutcome.details.length">{{ pipelineOutcome.details.join(' · ') }}</div>
                    <template #action>
                        <q-btn flat dense no-caps label="Dismiss" @click="dismissOutcome" />
                    </template>
                </q-banner>

                <StatsPanels :refresh-key="statsRefreshKey" class="q-mb-lg" />

                <q-tabs
                    v-model="statusTab"
                    dense
                    no-caps
                    align="left"
                    class="q-mb-md text-zinc-400"
                    active-color="white"
                    indicator-color="accent"
                >
                    <q-tab v-for="tab in statusTabs" :key="tab.value" :name="tab.value" :label="tab.label" />
                </q-tabs>

                <div class="row q-mb-md items-center">
                    <q-select
                        v-model="scoringFilter"
                        :options="scoringOptions"
                        option-value="value"
                        option-label="label"
                        emit-value
                        map-options
                        multiple
                        use-chips
                        dense
                        outlined
                        style="min-width: 240px"
                        label="Scoring"
                    />
                    <q-toggle v-model="showHidden" dense class="q-ml-md text-zinc-400" :label="`Show filtered out (${hiddenCount})`" />
                </div>

                <q-table :rows="filteredListings" :columns="listingColumns" row-key="id" :loading="loading" flat>
                    <template #body-cell-rating="props">
                        <q-td :props="props">
                            <span
                                v-if="props.row.score"
                                class="inline-flex items-center gap-1.5 rounded-full bg-white/5 px-2 py-0.5 text-xs font-medium text-zinc-200"
                            >
                                <span
                                    class="size-2 rounded-full"
                                    :style="{ backgroundColor: ratingByKey[props.row.score.rating as RatingKey]?.color }"
                                />
                                {{ ratingByKey[props.row.score.rating as RatingKey]?.label ?? props.row.score.rating }}
                                <span v-if="props.row.score.fit_percent !== null" class="tabular-nums text-zinc-400">{{ props.row.score.fit_percent }}%</span>
                            </span>
                            <span v-else class="text-xs text-zinc-400">{{ waitingLabel(props.row) }}</span>
                            <div v-if="props.row.match_percent !== null" class="mt-0.5 text-xs tabular-nums text-zinc-500">match {{ props.row.match_percent }}%</div>
                        </q-td>
                    </template>

                    <template #body-cell-salary="props">
                        <q-td :props="props">
                            <span v-if="props.row.salary?.snippet">{{ props.row.salary.snippet }}</span>
                            <span v-else class="text-zinc-400">unknown</span>
                        </q-td>
                    </template>

                    <template #body-cell-flags="props">
                        <q-td :props="props">
                            <span
                                v-for="(enabled, flag) in props.row.filter_flags"
                                v-show="enabled"
                                :key="flag"
                                class="mr-1 inline-block rounded-full bg-white/10 px-2 py-0.5 text-xs text-zinc-300"
                            >
                                {{ flag }}
                            </span>
                        </q-td>
                    </template>

                    <template #body-cell-title="props">
                        <q-td :props="props">
                            <a :href="props.row.apply_url" target="_blank" rel="noopener" class="text-teal-400 hover:underline">{{
                                props.row.title
                            }}</a>
                            <div v-if="props.row.paid_source" class="mt-0.5 text-xs" :class="props.row.original_url ? 'text-teal-300/80' : 'text-amber-400/80'">
                                {{ paidSourceLabel(props.row) }}
                                <q-tooltip v-if="props.row.original_note" max-width="360px">{{ props.row.original_note }}</q-tooltip>
                            </div>
                            <div v-if="prepComment(props.row)" class="mt-0.5 text-xs">
                                <a
                                    href="#"
                                    class="hover:underline"
                                    :class="props.row.apply_prep_status === 'possibly_submitted' ? 'font-medium text-red-400' : props.row.apply_prep_status === 'drafted' ? 'text-teal-300' : 'text-zinc-400'"
                                    @click.prevent="openComment(props.row)"
                                    >{{ prepLabel(props.row) }}</a
                                >
                            </div>
                            <q-tooltip v-if="props.row.score?.commentary" max-width="400px">
                                {{ props.row.score.commentary }}
                            </q-tooltip>
                            <div v-if="props.row.hidden_reason" class="mt-0.5 text-xs text-amber-400/80">{{ props.row.hidden_reason }}</div>
                        </q-td>
                    </template>

                    <template #body-cell-actions="props">
                        <q-td :props="props">
                            <q-btn
                                v-if="props.row.status !== 'applied'"
                                size="sm"
                                no-caps
                                unelevated
                                color="positive"
                                label="Applied"
                                @click="openReasonDialog(props.row, 'applied')"
                            />
                            <q-btn
                                v-if="props.row.status !== 'not_interested'"
                                size="sm"
                                no-caps
                                outline
                                color="negative"
                                label="Not interested"
                                @click="openReasonDialog(props.row, 'not_interested')"
                            />
                        </q-td>
                    </template>
                </q-table>
            </q-page>
        </q-page-container>

        <q-dialog v-model="commentDialog">
            <q-card v-if="commentListing" style="width: 760px; max-width: 95vw">
                <q-card-section>
                    <div class="text-h6">{{ commentListing.title }}</div>
                    <div class="text-sm text-zinc-400">
                        {{ commentListing.company ?? '' }}
                        <a v-if="commentListing.apply_prep_url" :href="commentListing.apply_prep_url" target="_blank" rel="noopener" class="ml-2 text-teal-400 hover:underline">Open the application</a>
                    </div>
                </q-card-section>
                <q-card-section class="q-pt-none">
                    <pre class="max-h-[65vh] overflow-auto whitespace-pre-wrap rounded bg-white/5 p-3 text-sm leading-relaxed text-zinc-200" style="font-family: inherit">{{ prepComment(commentListing)?.body }}</pre>
                    <div class="mt-2 text-xs text-zinc-500">Drafted by Magpie from your resume. Review every answer before using it; nothing was submitted.</div>
                </q-card-section>
                <q-card-actions align="right">
                    <q-btn flat no-caps :label="copied ? 'Copied' : 'Copy'" icon="content_copy" @click="copyComment" />
                    <q-btn flat no-caps label="Close" v-close-popup />
                </q-card-actions>
            </q-card>
        </q-dialog>

        <q-dialog v-model="reasonDialog">
            <q-card style="width: 360px">
                <q-card-section>
                    <div class="text-h6">
                        Mark as {{ pendingAction.status === 'applied' ? 'applied' : 'not interested' }}
                    </div>
                </q-card-section>

                <q-card-section>
                    <q-input v-model="pendingAction.reason" label="Reason (optional)" type="textarea" outlined autofocus />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Cancel" v-close-popup />
                    <q-btn color="primary" no-caps unelevated label="Confirm" @click="confirmAction" />
                </q-card-actions>
            </q-card>
        </q-dialog>
    </q-layout>
</template>
