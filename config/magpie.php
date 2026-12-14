<?php

declare(strict_types=1);

return [
    'admin_email' => env('ADMIN_EMAIL'),
    'admin_password' => env('ADMIN_PASSWORD'),

    // Read-only /api/yeti/* for the household's Yeti (Core). Off while the token is empty.
    // ALLOWED_IPS: comma separated; empty = any address (the token still applies).
    'yeti' => [
        'token' => (string) env('YETI_API_TOKEN', ''),
        'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('YETI_API_ALLOWED_IPS', ''))))),
    ],

    'llm' => [
        // 'cli' (Claude Code headless on the owner's plan) now; 'api' later.
        'driver' => env('MAGPIE_LLM_DRIVER', 'cli'),
        'scoring_model' => env('MAGPIE_LLM_SCORING_MODEL', 'claude-sonnet-5-5'),
        'triage_model' => env('MAGPIE_LLM_TRIAGE_MODEL', 'claude-haiku-5-5'),
        'cli_timeout' => env('MAGPIE_LLM_CLI_TIMEOUT', 120),
        // Absolute path when `claude` isn't on the PATH of the process that
        // runs it (cron's PATH is just /usr/bin:/bin).
        'cli_binary' => env('MAGPIE_LLM_CLI_BINARY', 'claude'),
    ],

    'mail' => [
        // Gmail IMAP with an app password (spec section 2 "Mail intake").
        // The inbox_label must have "Show in IMAP" enabled in Gmail settings.
        'host' => env('MAGPIE_MAIL_HOST', 'imap.gmail.com'),
        'port' => env('MAGPIE_MAIL_PORT', 993),
        'encryption' => env('MAGPIE_MAIL_ENCRYPTION', 'ssl'),
        'username' => env('MAGPIE_MAIL_USERNAME'),
        'password' => env('MAGPIE_MAIL_PASSWORD'),
        'inbox_label' => env('MAGPIE_MAIL_INBOX_LABEL', 'jobs'),
        'processed_label' => env('MAGPIE_MAIL_PROCESSED_LABEL', 'jobs-processed'),

        // Application-confirmation scan (spec section 9's "deterministic
        // confirmation matcher" alternative to Gatsby): a second, separate
        // poll target from the job-alert inbox_label above — confirmation
        // emails ("thank you for applying") land in the owner's normal
        // mail, not the jobs label. Messages are only ever peeked at
        // (never marked \Seen, moved, or relabeled) so he can still see
        // them himself; confirmation_lookback_days is a rolling window
        // re-scanned every run, with ProcessedConfirmationEmail (by
        // Message-ID) as the dedup record since there's no IMAP-side
        // "already handled" signal to rely on.
        'confirmation_folder' => env('MAGPIE_MAIL_CONFIRMATION_FOLDER', 'INBOX'),
        // Kept short (vs. e.g. the email intake's unbounded "jobs" label
        // fetch) since this scan runs every 4 hours, not once a sweep —
        // there's no need to re-walk weeks of INBOX history each time.
        'confirmation_lookback_days' => env('MAGPIE_MAIL_CONFIRMATION_LOOKBACK_DAYS', 1),
        // Shared between the full pipeline run's confirmation_check stage
        // and the standalone magpie:check-confirmations command so the
        // two can never process the same inbox scan concurrently.
        'confirmation_lock_seconds' => env('MAGPIE_MAIL_CONFIRMATION_LOCK_SECONDS', 300),
    ],

    'sites' => [
        // The Add Site "Check URL" fetch. Separate from the enrichment
        // timeout so tuning one never silently changes the other.
        'probe_timeout' => env('MAGPIE_SITE_PROBE_TIMEOUT', 15),
    ],

    'original_lookup' => [
        // The owner's rule (2026-12-11): a listing from a source that
        // charges job seekers, scored Strong or Moderate, gets a web search
        // (claude CLI, WebSearch only) for the same job posted for free.
        'enabled' => env('MAGPIE_ORIGINAL_LOOKUP_ENABLED', true),
        'paid_hosts' => env('MAGPIE_PAID_HOSTS', 'jobleads.com,flexjobs.com'),
        'ratings' => ['Strong', 'Moderate'],
        // Lookups per run (each is one Claude call with web search).
        'max_per_run' => env('MAGPIE_ORIGINAL_LOOKUP_MAX_PER_RUN', 15),
        // Tries for a lookup that errored (not for "not found").
        'max_attempts' => env('MAGPIE_ORIGINAL_LOOKUP_MAX_ATTEMPTS', 2),
        'timeout' => env('MAGPIE_ORIGINAL_LOOKUP_TIMEOUT', 240),
    ],

    'application_prep' => [
        // The owner's request (2026-12-11): for Strong/Moderate listings,
        // walk the application form in Chrome (identity fields + resume and
        // Next only, never submit) and leave draft answers as a comment.
        // Needs the browser tier on as well.
        'enabled' => env('MAGPIE_APPLICATION_PREP_ENABLED', true),
        'ratings' => ['Strong', 'Moderate'],
        // Forms per run: each is up to ~4 min in Chrome plus one Claude call.
        'max_per_run' => env('MAGPIE_APPLICATION_PREP_MAX_PER_RUN', 8),
        'max_attempts' => env('MAGPIE_APPLICATION_PREP_MAX_ATTEMPTS', 2),
        // Per form, including waiting for the Chrome VM's lock.
        'timeout' => env('MAGPIE_APPLICATION_PREP_TIMEOUT', 450),
        // Applicant-tracking systems: a listing URL here is the form itself,
        // so no search for the employer's application page is needed.
        'ats_hosts' => env('MAGPIE_ATS_HOSTS', 'greenhouse.io,lever.co,ashbyhq.com,rippling.com,myworkdayjobs.com,smartrecruiters.com,bamboohr.com,workable.com,jobvite.com,icims.com,breezy.hr,recruitee.com,teamtailor.com,applytojob.com,paylocity.com,dover.com,gem.com,pinpointhq.com,jazzhr.com,personio.com,wellfound.com'),
    ],

    'enrichment' => [
        // Spec section 5 "enrichment escalation": plain HTTP fetch of the
        // posting, falling back to needs_browser on a login wall or an
        // empty JS-rendered shell. min_body_length is the stripped-text
        // length below which a 200 response is treated as a JS shell.
        'timeout' => env('MAGPIE_ENRICHMENT_TIMEOUT', 15),
        'min_body_length' => env('MAGPIE_ENRICHMENT_MIN_BODY_LENGTH', 200),
        // A stub whose text from the feed/API is at least this long is
        // taken as the full posting and not fetched again.
        'min_stub_text' => env('MAGPIE_ENRICHMENT_MIN_STUB_TEXT', 600),
    ],

    'browser' => [
        // Spec section 5's browser tier: listings the plain fetch parked as
        // needs_browser are loaded in the shared Chrome VM (over SSH, a
        // forced command that only fetches). Off until switched on.
        'enabled' => (bool) env('MAGPIE_BROWSER_ENABLED', false),
        // Host alias from the app user's ~/.ssh/config (key, user, pinned host key).
        'ssh_host' => env('MAGPIE_BROWSER_SSH_HOST', 'chrome'),
        'ssh_binary' => env('MAGPIE_BROWSER_SSH_BINARY', 'ssh'),
        // Per fetch, including waiting for the Chrome VM's one-at-a-time lock.
        'timeout' => env('MAGPIE_BROWSER_TIMEOUT', 240),
        // Tries per listing before it stays needs_browser for good.
        'max_attempts' => env('MAGPIE_BROWSER_MAX_ATTEMPTS', 2),
        // Fetches per run (the Chrome VM spaces them ~8 s apart).
        'max_per_run' => env('MAGPIE_BROWSER_MAX_PER_RUN', 60),
        // Never sent to the browser (ToS / account risk); they stay
        // needs_browser for the owner to open by hand. Comma separated.
        'skip_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('MAGPIE_BROWSER_SKIP_HOSTS', 'linkedin.com'))))),
    ],

    'run' => [
        // Spec section 8 "Run behavior": a global wall-clock cap for the
        // whole run, plus a smaller per-stage cap so one slow stage
        // (e.g. a hung intake fetch) can't eat the entire budget. Both
        // are checked per-item inside each stage's loop.
        'time_cap_minutes' => env('MAGPIE_RUN_TIME_CAP_MINUTES', 120),
        'stage_timeout_minutes' => env('MAGPIE_RUN_STAGE_TIMEOUT_MINUTES', 30),
        // Pooled intake fetch timeout per site (spec section 8 "per-site
        // stage timeout"), and the run lock's own safety-valve TTL (a bit
        // over the time cap, in case the process dies mid-run).
        'intake_timeout_seconds' => env('MAGPIE_RUN_INTAKE_TIMEOUT_SECONDS', 15),
        'lock_seconds' => env('MAGPIE_RUN_LOCK_SECONDS', 7500),
    ],
];
