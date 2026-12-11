/** GET/PUT /api/preferences — what the scorer and the filters run against. */
export interface Preferences {
    remote_floor: number
    onsite_floor: number
    hard_min: number
    onsite_states: string[]
    include_titles: string[]
    exclude_titles: string[]
    include_stack: string[]
    exclude_stack: string[]
    /** Gate 1: word match (resume + titles + stack) needed before Claude scores. */
    min_match_percent: number
    /** Gate 2: Claude's fit needed to show on the dashboard. */
    min_fit_percent: number
    /** null = using default_scoring_criteria */
    scoring_criteria: string | null
    default_scoring_criteria: string
    resume_text: string | null
    resume_filename: string | null
    resume_uploaded_at: string | null
    has_resume_file: boolean
    /** Pending listings scored against older criteria or an older resume. */
    stale_scored_count: number
    /** What application prep may type into forms; blank fields use application_profile_from_resume. */
    application_profile: ApplicationProfile
    application_profile_from_resume: ApplicationProfile
    /** Extra experience/notes drawn on for draft answers; null = resume only. */
    application_context: string | null
}

export interface ApplicationProfile {
    first_name?: string | null
    last_name?: string | null
    email?: string | null
    phone?: string | null
    linkedin?: string | null
    website?: string | null
    location?: string | null
}

export type PreferencesUpdate = Partial<
    Pick<
        Preferences,
        | 'remote_floor'
        | 'onsite_floor'
        | 'hard_min'
        | 'onsite_states'
        | 'include_titles'
        | 'exclude_titles'
        | 'include_stack'
        | 'exclude_stack'
        | 'min_match_percent'
        | 'min_fit_percent'
        | 'scoring_criteria'
        | 'resume_text'
        | 'application_profile'
        | 'application_context'
    >
>
