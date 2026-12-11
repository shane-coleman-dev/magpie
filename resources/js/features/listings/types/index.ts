export type ListingState =
    | 'new'
    | 'fetched'
    | 'filtered_out'
    | 'filtered_in'
    | 'scored'
    | 'enrichment_failed'
    | 'needs_browser'

export type ListingStatus = 'new' | 'applied' | 'not_interested'

export type RemoteType = 'remote' | 'hybrid' | 'onsite'

export type Rating = 'Strong' | 'Moderate' | 'Weak'

export interface ListingScoreSummary {
    rating: Rating
    /** Claude's 0-100 overall fit (null for scores made before it existed). */
    fit_percent: number | null
    reasons: string[]
    commentary: string | null
}

export interface ListingSalarySummary {
    tiers: Array<{ low?: number; high?: number; period?: string; type?: string; label?: string }>
    snippet: string | null
    status: 'pass' | 'fail' | 'unknown'
    tiered: boolean
    parse_confidence: string
}

export type ApplyPrepStatus = 'drafted' | 'no_questions' | 'stopped' | 'blocked' | 'failed' | 'possibly_submitted'

export interface ListingComment {
    id: number
    /** 'application_questions': the form's questions and draft answers. */
    kind: string
    author: string
    body: string
    updated_at: string
}

export interface Listing {
    id: number
    canonical_url: string
    apply_url: string
    paid_source: string | null
    original_url: string | null
    original_status: 'found' | 'not_found' | 'failed' | null
    original_note: string | null
    /** Application prep: whether the form's questions were read and answers drafted. */
    apply_prep_status: ApplyPrepStatus | null
    apply_prep_url: string | null
    comments: ListingComment[]
    company: string | null
    title: string
    location_text: string | null
    remote_type: RemoteType | null
    state: ListingState
    status: ListingStatus
    status_reason: string | null
    applied_at: string | null
    first_seen_at: string
    filter_reason: string | null
    filter_flags: Record<string, boolean> | null
    /** Gate 1 word match, 0-100 (null until the hard filters ran, or with no profile). */
    match_percent: number | null
    /** Why the dashboard hides this listing by default; null = shown. */
    hidden_reason: string | null
    score: ListingScoreSummary | null
    salary: ListingSalarySummary | null
    sources: string[]
}

export type RunTrigger = 'schedule' | 'catchup' | 'manual'

export type RunStatus = 'running' | 'done' | 'paused_time' | 'paused_rate_limited' | 'failed'

export interface Run {
    id: number
    trigger: RunTrigger
    status: RunStatus
    started_at: string
    ended_at: string | null
    stage_stats: Record<string, unknown> | null
}
