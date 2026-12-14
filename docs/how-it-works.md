# How Magpie works

This is the detailed guide to Magpie: what each part does, the order things
happen in, the rules each stage applies, and the settings that control them.
The [README](../README.md) has the short version and setup steps.

**Contents**

1. [The big picture](#1-the-big-picture)
2. [When runs happen](#2-when-runs-happen)
3. [A listing's life: state and status](#3-a-listings-life-state-and-status)
4. [The run, stage by stage](#4-the-run-stage-by-stage)
5. [The browser tier (shared Chrome)](#5-the-browser-tier-shared-chrome)
6. [Application questions and draft answers](#6-application-questions-and-draft-answers)
7. [Where Claude is used](#7-where-claude-is-used)
8. [Your settings](#8-your-settings)
9. [The dashboard](#9-the-dashboard)
10. [Commands](#10-commands)
11. [Configuration reference](#11-configuration-reference)
12. [Safety rules and guarantees](#12-safety-rules-and-guarantees)
13. [Code map](#13-code-map)
14. [Testing](#14-testing)

---

## 1. The big picture

Magpie is a single-owner job-search pipeline. It:

1. **Collects** new listings from job boards, company boards, search pages
   and job-alert emails.
2. **Filters** out what clearly doesn't fit using plain rules (free and fast).
3. **Scores** what's left with Claude against your resume and your written
   criteria.
4. **Follows up** on the good ones (Strong and Moderate). For a job seen on a
   board that charges job seekers, it finds the free original posting. It
   also reads each application form's questions and drafts answers for you.
5. **Tells you** about Strong matches by push notification, and marks
   listings applied when a "thank you for applying" email arrives.

Everything is stored in SQLite. Every Claude call is logged with its token
use and an API-equivalent cost. The web app (Vue + Quasar) is where you
review listings, read draft answers, and change settings.

```mermaid
flowchart TD
    subgraph run["One pipeline run"]
        I[1. Intake] --> SF[2. Stub filter]
        SF --> E[3. Enrichment]
        E --> B[4. Browser tier]
        B --> HF[5. Hard filters + match gate]
        HF --> S[6. Scoring 🤖]
        S --> O[7. Free-original lookup 🤖]
        O --> A[8. Application questions 🤖]
        A --> C[9. Confirmation check]
    end
    S -. Strong .-> N[Push notification]
```

The parts outside Magpie:

| Part | What it is |
|---|---|
| `claude` CLI | Claude Code, run headless (`-p`) by the user that runs the scheduler. All Claude calls go through it. |
| IMAP mailbox | Job-alert emails (a label/folder), and the inbox scanned for application confirmations. |
| Chrome machine | A separate machine with a real, logged-in Chrome. Magpie reaches it over SSH with a key locked to one command. See [section 5](#5-the-browser-tier-shared-chrome). |
| Pushover | Phone notifications (optional). |
| Reverb | WebSockets for live run progress (optional). |

---

## 2. When runs happen

Laravel's scheduler (`php artisan schedule:run`, every minute from cron)
starts everything:

| Schedule | Command | What |
|---|---|---|
| Mon/Wed/Fri 02:00 America/Chicago | `magpie:run --trigger=schedule` | A full run. 2am is chosen so the Claude plan's usage window has reset by morning. |
| Daily 07:05 America/Chicago | `magpie:catch-up` | A full run, only if the 2am run paused (time cap or rate limit) and work is waiting. |
| Every 4 hours | `magpie:check-confirmations` | Scans the inbox for "thank you for applying" emails. No Claude calls. |
| Every minute | `magpie:run-requested` | Starts a run if someone pressed **Run pipeline** on the dashboard. |

**Why the button only files a request.** The web server process can't run the
`claude` CLI (it isn't logged in as that user, and a web request can't wait an
hour). So the button stores a request in the cache (`magpie:run-request`,
10-minute TTL). The every-minute scheduler job picks it up and runs the
pipeline as the scheduler user. The dashboard shows "Queued…" until the run
starts, then live progress. You can close the tab: the run doesn't depend on it.

**One run at a time.** Every run takes the cache lock `magpie:run-lock`. A
second run that finds it taken skips. `magpie:prep-applications` takes the
same lock, so it never uses Chrome at the same time as a full run.

**Time limits.** A run stops starting new work after 120 minutes
(`run.time_cap_minutes`), and each stage stops after 30 (`run.stage_timeout_minutes`).
Both are checked between items, so nothing is cut off mid-item. A run that
hits the cap ends as `paused_time`. If Claude reports a usage limit, the run
ends as `paused_rate_limited`. Either way, the next run picks up exactly where
this one stopped, because progress is stored on each listing (next section),
not on the run.

Run statuses: `running`, `done`, `paused_time`, `paused_rate_limited`, `failed`.
Each run stores per-stage counts in `runs.stage_stats`, which the dashboard
turns into the summary banner.

---

## 3. A listing's life: state and status

Each listing has two separate fields.

**`state`: how far the pipeline got** (the pipeline changes it):

| State | Meaning |
|---|---|
| `new` | Just collected. |
| `fetched` | Full posting text is in hand. |
| `needs_browser` | A plain fetch hit a login wall, bot check, or empty JavaScript shell. Waits for the browser tier. |
| `enrichment_failed` | The posting couldn't be fetched (gone, 404). Hidden. |
| `filtered_out` | A rule or the match gate rejected it. Kept, with `filter_reason`, but hidden. |
| `filtered_in` | Passed every filter. Waiting for Claude. |
| `scored` | Claude rated it. |

**`status`: what you decided** (only you change it):

| Status | Meaning |
|---|---|
| `new` | Not acted on yet. |
| `applied` | You applied (or a confirmation email said so). |
| `not_interested` | You passed on it. |

Every status change is recorded in `listing_status_history` with an optional
reason.

Because each stage only picks up listings in the state it handles, a run can
stop anywhere and the next run carries on. Filtered-out and failed listings
are kept, not deleted. That way, when the same job turns up again, it's
recognised as a duplicate and skipped instead of being processed again.

Extra per-listing fields used by later stages:

- `match_percent`: the free word-match score from gate 1 ([4.5](#45-hard-filters-and-the-match-gate)).
- `original_url`, `original_status`, `original_note`, `original_attempts`:
  the free-original lookup ([4.7](#47-free-original-lookup)).
- `apply_prep_status`, `apply_prep_url`, `apply_prep_attempts`, `apply_prep_at`:
  application questions ([section 6](#6-application-questions-and-draft-answers)).
- `listing_comments`: notes attached to a listing. Kind `application_questions`
  holds the form's questions and draft answers.

---

## 4. The run, stage by stage

### 4.1 Intake

Two sources feed new listings in.

**Sites** (Admin → Sites). Each site has an adapter:

| Adapter | Reads | Notes |
|---|---|---|
| `we_work_remotely` | RSS | |
| `larajobs` | RSS | |
| `remotive` | Public API | |
| `remote_ok` | Public API | |
| `himalayas` | Public API | |
| `jobicy` | Public API | |
| `hn_who_is_hiring` | Algolia HN API | Finds the newest "Ask HN: Who is hiring?" thread and parses each top-level comment's `Company \| Role \| Location` line. A comment listing several roles becomes "Multiple roles (see post)". |
| `greenhouse`, `lever`, `ashby` | That company's public job-board API | One site per company. You give the company's careers-page URL, and Magpie works out the API URL (`CompanyBoard`). These systems can't be searched across companies, so each company is added on its own. |
| `html` | Any page, with XPath selectors you set | For career pages without a feed. |
| Browser list | A search page loaded in Chrome | For boards that need a real browser or a login (Built In, FlexJobs, Jobright, Welcome to the Jungle). Chrome returns the page's links, and a per-site `link_pattern` (and optional `text_pattern` with `company`/`title` groups) picks out the job links. A page that comes back with no job links is flagged `needs_login`. |

`php artisan magpie:add-default-sites` adds a standard set of sites.

When you add a site, **Check URL** fetches it from the server first and tells
you how it can be read: a feed or API (with a built-in adapter if one fits),
directly readable HTML (plus any feed the page advertises), or a page that
needs a real browser. The same check runs on every fetch, so a site that later
puts up a wall is flagged instead of quietly returning nothing.

**Email** (`EmailIntakeService`). Messages under the IMAP label
`mail.inbox_label` (default `jobs`) are read. LinkedIn, for example, reaches
Magpie only this way, through its job-alert emails. No per-sender parser
exists yet, so every email goes to the triage model (Haiku), which extracts
the listings as JSON (`HaikuFallbackParser`). A message that parses is moved
to `mail.processed_label` (default `jobs-processed`), so it loses the `jobs`
label. One that fails to parse keeps its label and is tried again next run.

**Duplicates.** Before inserting, Magpie normalises the URL (drops tracking
parameters and fragments) into a canonical URL. A listing counts as a
duplicate if either of these matches one already stored:

- the canonical URL, or
- a hash of company + title. With no company, it uses the canonical URL +
  title instead.

A duplicate isn't imported again. Magpie only records the extra source
(`listing_sources`), so the dashboard can show every place a job was seen.

### 4.2 Stub filter

A cheap first pass on the little that's known so far (title, location), using
the same title and location rules as the hard filters. Obvious mismatches,
such as titles you excluded, are set to `filtered_out` before anything is
fetched.

### 4.3 Enrichment

Fetches the full posting over plain HTTP. It's skipped when the feed or API
already supplied at least 600 characters of text (`enrichment.min_stub_text`).

`PageAccess` decides what a response means:

- **Readable posting:** the text is stored and the state becomes `fetched`.
- **Gone (4xx/5xx):** the state becomes `enrichment_failed`.
- **Login wall, bot check (Cloudflare "Just a moment…" and similar), or an
  empty JavaScript shell** (under `min_body_length` characters of text): the
  state becomes `needs_browser`.

The same `PageAccess` rules power Check URL and site runs, so the decision is
made the same way everywhere.

### 4.4 Browser tier

Listings in `needs_browser` are opened in the shared Chrome. Details in
[section 5](#5-the-browser-tier-shared-chrome). Readable results move on to
`fetched`. Hosts in `browser.skip_hosts` (default `linkedin.com`) are never
sent, and a listing gets at most `browser.max_attempts` tries (default 2).
At most 60 are fetched per run.

### 4.5 Hard filters and the match gate

`ListingFilterService` applies plain rules, in order:

- **Title** (`TitleFilter`): your exclude-title patterns.
- **Location** (`LocationFilter`): remote, or on-site/hybrid only in your
  allowed states (`onsite_states`).
- **Salary** (`SalaryFilter`): understands ranges, tiered ranges, "up to"
  ceilings, OTE and hourly rates. It compares them against your floors
  (`remote_floor`, `onsite_floor`, `hard_min`). A posting with no salary is
  not rejected for that. Its salary is shown as "unknown".
- **Stack** (`StackFilter`): your excluded technologies. "Or similar"
  wording softens a requirement.

Rules can also set **flags** without rejecting, for example a stack you're
light on. The flags show as chips on the dashboard.

**Gate 1, the match gate (free).** `MatchScorer` gives each posting a 0–100
`match_percent`. Listings under your **minimum match** (default 20%) are
filtered out before Claude sees them, which saves usage.

- **With target titles and/or a wanted stack set**, the score is a weighted
  mix. Any part with nothing set is left out, and the remaining weights are
  rescaled.
  - **50%: stack coverage.** The share of your wanted technologies the posting
    mentions. Matching is whole-word, and allows the usual suffixes: "Vue"
    matches "Vue.js", "Postgres" matches "PostgreSQL", "PHP" matches "PHP8".
  - **30%: title match.** 100 if the title matches any of your title patterns
    (regular expressions such as `Back[- ]?end (Developer|Engineer)`), else 0.
  - **20%: resume overlap.** How much of the posting's vocabulary is in your
    resume.
- **With neither set**, the score is the resume overlap alone.
- **With no resume and no criteria**, the listing passes.

Listings that pass become `filtered_in`.

### 4.6 Scoring

Each `filtered_in` listing goes to Claude with the scoring model (default
`claude-sonnet-5-5`). Claude returns:

- a **rating**: `Strong`, `Moderate` or `Weak` (the dashboard labels Moderate as "Medium");
- a **fit** from 0–100;
- **reasons**, any **flags**, and **commentary** (shown as the title's tooltip
  on the dashboard).

**Gate 2.** A scored listing whose fit is under your **minimum fit**
(default 20%) is hidden on the dashboard but kept.

**Prompt order.** The prompt is built with the parts that don't change within
a run first (instructions, resume, criteria) and the posting last. That way
everything but the posting can come from Claude's prompt cache.

**Rescoring.** Each score stores hashes of your resume and your scoring
preferences at the time. If you change either, the Settings page shows how
many pending listings are now stale. **Re-score** queues them for the next
run. It never happens automatically, because each re-score costs usage.

When a run scores at least one Strong listing, a push notification goes out.

### 4.7 Free-original lookup

Some boards charge job seekers to see or apply (default `jobleads.com` and
`flexjobs.com`, set by `MAGPIE_PAID_HOSTS`). For a Strong or Moderate listing
from one of them:

1. Claude, with **web search as its only tool**, looks for the same job posted
   for free. It prefers the employer's own careers page or applicant-tracking
   system (ATS). It must never return the paid host. It returns a URL, a
   confidence, and a note.
2. Magpie doesn't take the suggestion on trust. It drops it if it's on a paid
   host or has low confidence. Otherwise Magpie loads the page itself and
   keeps it only if the page answers and names the employer or most of the
   title. A page that needs a browser to read is kept on high or medium
   confidence, noted as unchecked. A high-confidence page that loads but
   doesn't clearly name the job is kept, with a note saying so.
3. The dashboard links the title to the free original, with a note such as
   "Links to the free original (seen on jobleads.com)".

Statuses: `found`, `not_found`, `failed`. A failure is retried once
(`max_attempts` 2). Strong listings go first, then by fit. At most 15 per run.

### 4.8 Application questions

Reads the application form of Strong and Moderate listings and drafts answers.
See [section 6](#6-application-questions-and-draft-answers).

### 4.9 Confirmation check

Scans the last day of the main inbox (`mail.confirmation_folder`, default
`INBOX`) for "thank you for applying" style emails. When one matches a
listing, that listing is marked `applied`. Messages are only peeked at: never
marked read, moved, or relabeled. Handled emails are remembered by Message-ID.
This also runs on its own every 4 hours, and both share a lock so they never
overlap.

---

## 5. The browser tier (shared Chrome)

Some pages only work in a real, logged-in browser: login walls, bot checks,
JavaScript-only boards. For these, Magpie uses a separate machine running a
visible Chrome that the owner has logged in to the boards they use. Magpie
never sees the owner's passwords or cookies. It only gets back page text and
links.

### How Magpie reaches it

```
Magpie (scheduler user)
  └─ ssh <browser.ssh_host> fetch <url>                 (SshBrowserFetcher)
  └─ ssh <browser.ssh_host> apply-questions <url>       (SshApplicationScout, JSON on stdin)
        │
        ▼  Chrome machine: authorized_keys entry for Magpie's key
           from="<Magpie host>",restrict,command="/usr/local/bin/browse-magpie" ssh-ed25519 …
        │
        ▼  browse-magpie (forced command)
           - accepts exactly two verbs, each with one http(s) URL
           - refuses hosts in /etc/browse-magpie/blocked-hosts (LinkedIn by default)
           - one job at a time (flock), at least 8 s between jobs
           - hard timeout: 90 s for fetch, 240 s for apply-questions;
             on timeout it closes the tabs that job opened
           - logs host + outcome to syslog (tag browse-magpie), never page content
        │
        ▼  Chrome, driven through its DevTools port on localhost (Playwright connect_over_cdp)
```

The SSH key can't run anything else: no shell, no port forwarding, no other
commands. The SSH host alias, key and pinned host key live in the scheduler
user's `~/.ssh/config`, not in Magpie.

### The two verbs

**`fetch <url>`** (read-only). It opens a new tab, loads the URL, scrolls
twice so lazy content loads, reads the text (up to 60,000 characters) and up
to 400 links, and closes the tab. It prints
`{url, final_url, status, title, text, links}` or `{error}`.

**`apply-questions <url>`.** It runs `apply-scout` with the JSON on stdin. See
the next section for exactly what it may and may not do.

The Chrome-side scripts (`browse`, `browse-magpie`, `apply-scout`) are
installed on the Chrome machine and kept with its host setup, not in this
repository. Their inputs and outputs are as described here.

---

## 6. Application questions and draft answers

For each Strong and Moderate listing you haven't acted on yet, Magpie reads
the application form's questions and leaves a comment with draft answers you
can copy and edit.

```mermaid
flowchart LR
    L[Strong/Moderate listing<br/>status new] --> U{Form URL}
    U -->|listing or free original<br/>is on an ATS| F[Use it]
    U -->|otherwise| W[Claude web search:<br/>employer's own<br/>application page]
    W -->|found, not low<br/>confidence| F
    W -->|not found| LU[Use the listing URL]
    F --> SC[apply-scout in Chrome]
    LU --> SC
    SC -->|questions| D[Claude drafts answers<br/>from resume + Context]
    SC -->|no form / sign-in /<br/>contact fields only| NOTE[Note: why]
    D --> CM[Comment on the listing]
    NOTE --> CM
```

### 6.1 Choosing the page

- If the listing's URL or its free original is on a known applicant-tracking
  system (`application_prep.ats_hosts`: Greenhouse, Lever, Ashby, Rippling,
  Workday, SmartRecruiters, BambooHR, Workable, Jobvite, iCIMS and others),
  that URL is the form.
- Otherwise Claude (web search only) looks for the employer's own application
  page for that exact role, and not a job board. A low-confidence answer or
  a paid host is ignored.
- If nothing is found, the listing's own URL is used. On job boards this
  usually ends at "needs an account" or "no form", and the note says so.

### 6.2 What the scout does in Chrome

`apply-scout` gets the URL, plus JSON with the **application profile** (name,
email, phone, LinkedIn, website, location) and the **resume file**
(base64; written to a temp file and deleted after).

It may:

- Follow an **Apply** control, only on a page that has no form fields yet
  (to open the form). This happens at most 3 times.
- On a page that has **only** contact fields and a resume upload, and has a
  **Next/Continue** button: fill the empty contact fields from the profile,
  attach the resume, and click Next.

It never:

- Clicks anything labelled submit, apply (once on the form), send, finish,
  complete, review, confirm, done, sign up, register or create account.
- Presses Enter in a field.
- Types a password. A page asking for one stops the scout: "Needs an account
  (asks for a password): open it yourself."
- Clicks anything once questions are on screen. **The first step that shows
  any real question is the last step touched**, even if a Next/Continue
  button is there.
- Types into a one-page form. If every question is on the first page, it is
  read without typing anything.

It closes every tab it opened. It returns
`{url, final_url, steps: [{step, url, questions: [{label, type, required, options}]}], filled, stopped, possibly_submitted}`.
`filled` lists which fields it typed into, and `stopped` gives the reason it
stopped in plain words. The question list leaves out the contact and resume
fields, browser widgets such as search boxes, and duplicates.

**Safety net.** If a page ever says an application was received ("thank you
for applying" and similar), the scout reports `possibly_submitted`. Magpie
then flags the listing in red on the dashboard and sends a push notification
so you can check. This shouldn't happen given the rules above. It's there in
case a site behaves unexpectedly.

### 6.3 Drafting the answers

Magpie removes the contact and resume questions, which the profile already
covers. It sends the rest to Claude (scoring model, no tools) with:

- the job title, employer and posting text;
- your resume text;
- your **Context** text, if you've written any ([8.4](#84-context)).

The rules given to Claude:

- Write in the first person, plain and specific. Short fields get a few
  words. Free-text questions get 2–5 sentences tied to the role.
- Use only facts from the resume (and the Context, if set). Never invent
  employers, dates, numbers, degrees or skills.
- If only you can know the answer and neither source says it, write a
  `[Your call: …]` placeholder, with a suggestion if something hints at one.
  This covers salary, work authorization or sponsorship, start date,
  relocation, notice period, references, and personal circumstances.
- Answer voluntary demographic (EEO) questions with
  `[Your choice: voluntary]`.
- For select, radio or checkbox questions, pick one of the listed options
  when the sources support it.
- For file uploads other than the resume, say what to attach. For a cover
  letter, draft a short one.

### 6.4 The comment and statuses

One comment per listing (kind `application_questions`). It contains the form
URL, which fields were filled (if any) and "Nothing was submitted", why the
scout stopped, and each question with `(required)`, its options, and the
draft answer. The questions and answers are also stored as JSON in the
comment's `meta`.

| `apply_prep_status` | Meaning | Retried? |
|---|---|---|
| `drafted` | Questions found; answers drafted. | No. Use `--redraft` to redo the answers. |
| `no_questions` | The form asks only for contact details and a resume. | No |
| `stopped` | No form, a sign-in page, an account needed, or the job is closed. The comment says which. | No |
| `blocked` | The host is blocked on the Chrome side (LinkedIn). | No |
| `failed` | An error (timeout, SSH, drafting). | Once more. After the last try, a note is left. |
| `possibly_submitted` | A page said an application was received. Check the job. | No |

A Claude usage limit records nothing, so the listing is tried again next run.
The stage runs only when the browser tier is enabled. It handles up to 8
listings per run, Strong first, then by fit.

---

## 7. Where Claude is used

Everything else is ordinary code. Claude is called in five places, always
through the `claude` CLI in headless mode with `--restricted`,
`--strict-mcp-config`, `--disable-slash-commands` and
`--permission-prompts none`:

| Task | Model | Tools | Logged as |
|---|---|---|---|
| Scoring a listing | Scoring (Sonnet 5.5) | None | `listing:{id}` |
| Parsing a job-alert email | Triage (Haiku 5.5) | None | `generic` |
| Finding a paid-board job's free original | Scoring | WebSearch only | `original:{id}` |
| Finding an employer's application page | Scoring | WebSearch only | `apply-page:{id}` |
| Drafting application answers | Scoring | None | `generic` |

Every call is stored in `llm_calls`, with the model, input, output and cache
tokens, an API-equivalent cost, duration, outcome, and the run it belongs to.
Insights → Cost is built from this table.

The scoring model is used for web searches because, in testing, the triage
model settled for job-board copies where the scoring model found the
employer's own posting.

---

## 8. Your settings

All settings are under **Admin**, which has three tabs.

### 8.1 Sites

Add, edit, test-run and remove intake sources ([4.1](#41-intake)).

### 8.2 Scoring

- **Salary floors:** `remote_floor`, `onsite_floor`, `hard_min`.
- **On-site states:** the two-letter codes where on-site or hybrid work is OK.
- **Target titles** (`include_titles`, regex patterns) and **exclude titles**.
- **Wanted stack** (`include_stack`) and **excluded stack**.
- **Worth my time:** minimum match % (gate 1) and minimum fit % (gate 2).
  Both default to 20.
- **Scoring criteria:** free text telling Claude what to judge on. Leave it
  empty to use the built-in default.

### 8.3 Resume and application details

- **Resume file:** PDF, Word (.docx) or text, up to 5 MB. The file is kept for
  application uploads, and its extracted text is what Claude reads. You can
  edit the text if extraction garbled something.
- **Application details:** first and last name, email, phone, LinkedIn,
  website, location. These are the **only** values the application scout ever
  types. Blank fields fall back to what's read from the resume header, shown
  as greyed-out example text in each field.

### 8.4 Context

A free-text box (up to 20,000 characters) for experience, stories, notes and
lessons that aren't on your resume. Examples: projects and wins with numbers,
why you're looking, salary range, start date, work authorization.

- **Empty:** draft answers use the resume alone.
- **Filled:** draft answers draw on it as well as the resume. Anything it
  covers replaces a `[Your call]` placeholder.
- Scoring doesn't read it, so editing it doesn't make listings stale.

Existing drafts don't change when you edit it. To redo them with the new
Context (no browser, Claude only), run:

```bash
php artisan magpie:prep-applications --redraft
```

---

## 9. The dashboard

- **Header:** the backlog (listings waiting on a stage), the last run's
  status, and **Run pipeline**.
- **Run progress:** "Queued…" until the scheduler starts the run. Then the
  current stage, step N of 8, elapsed time, and a progress bar, updated live.
  At the end, a summary: listings scored, Strong count, free postings found,
  answers drafted, and anything to check.
- **Stat tiles:** sources, ratings, usage, and the browser tier ("Claude in
  Chrome"). Each links to the matching Insights tab.
- **Tabs** by your status: New, Applied, Not interested. A **Scoring** filter
  (Strong, Moderate, Weak, unscored), and **Show filtered out (N)** to show
  hidden listings with the reason each was hidden.
- **Each row:**
  - The rating chip with fit %, and the match %. Unscored listings say what
    they're waiting for.
  - The title, linking to the free original when one was found, with Claude's
    commentary as a tooltip.
  - The paid-board note, if any.
  - The **application questions link**: "draft answers ready" (teal), "⚠ Check
    this job" (red), or why the form couldn't be read (grey). It opens the
    comment in a dialog with **Open the application** and **Copy**.
  - Salary, flags, and the **Applied** / **Not interested** buttons. Each
    asks for an optional reason.

**Insights** has three tabs: cost per run (by task and model), which sources
produce Strong matches, and how ratings change over runs.

---

## 10. Commands

```bash
php artisan magpie:run --trigger=manual         # a full run now (schedule | catchup | manual)
php artisan magpie:catch-up                     # a full run only if work is waiting after a paused run
php artisan magpie:run-requested                # start a run if the dashboard button asked for one
php artisan magpie:process-emails               # email intake only
php artisan magpie:check-confirmations          # scan for "thank you for applying" emails
php artisan magpie:add-default-sites            # add the standard set of sources
php artisan magpie:prep-applications            # application questions only, for every eligible listing
php artisan magpie:prep-applications --limit=5  #   ... only the first 5 (Strong first)
php artisan magpie:prep-applications --listing=123
php artisan magpie:prep-applications --redraft  # redo drafted answers from saved questions (no Chrome)
php artisan magpie:import-v1 /path/to/magpie.db   # one-off import from Magpie 1
```

`magpie:prep-applications` takes the run lock, so it won't start while a run
is in progress, and a run won't start while it's going.

---

## 11. Configuration reference

All settings are in `config/magpie.php` and can be set from `.env`.

| Setting (env) | Default | What |
|---|---|---|
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | | The owner's login. Runs act on this account. |
| `MAGPIE_LLM_SCORING_MODEL` | `claude-sonnet-5-5` | Scoring, web searches, drafting. |
| `MAGPIE_LLM_TRIAGE_MODEL` | `claude-haiku-5-5` | Email parsing. |
| `MAGPIE_LLM_CLI_BINARY` | `claude` | Use an absolute path when cron's PATH doesn't include it. |
| `MAGPIE_LLM_CLI_TIMEOUT` | 120 s | Per scoring or completion call. |
| `MAGPIE_MAIL_HOST`, `_PORT`, `_USERNAME`, `_PASSWORD` | Gmail IMAP | Mailbox (an app password for Gmail). |
| `MAGPIE_MAIL_INBOX_LABEL` / `_PROCESSED_LABEL` | `jobs` / `jobs-processed` | Job-alert intake. |
| `MAGPIE_MAIL_CONFIRMATION_FOLDER` / `_LOOKBACK_DAYS` | `INBOX` / 1 | Confirmation scan. |
| `MAGPIE_ENRICHMENT_TIMEOUT` | 15 s | Plain fetch. |
| `MAGPIE_ENRICHMENT_MIN_BODY_LENGTH` | 200 | Below this much text, a page is treated as a JavaScript shell. |
| `MAGPIE_ENRICHMENT_MIN_STUB_TEXT` | 600 | Feed text at least this long counts as the full posting. |
| `MAGPIE_BROWSER_ENABLED` | false | Turns on the browser tier, which also enables application questions. |
| `MAGPIE_BROWSER_SSH_HOST` | `chrome` | SSH alias of the Chrome machine. |
| `MAGPIE_BROWSER_TIMEOUT` | 240 s | Per fetch, including the wait for the Chrome lock. |
| `MAGPIE_BROWSER_MAX_PER_RUN` / `_MAX_ATTEMPTS` | 60 / 2 | |
| `MAGPIE_BROWSER_SKIP_HOSTS` | `linkedin.com` | Never sent to Chrome. |
| `MAGPIE_PAID_HOSTS` | `jobleads.com,flexjobs.com` | Boards that charge job seekers. |
| `MAGPIE_ORIGINAL_LOOKUP_ENABLED` / `_MAX_PER_RUN` / `_MAX_ATTEMPTS` / `_TIMEOUT` | true / 15 / 2 / 240 s | |
| `MAGPIE_APPLICATION_PREP_ENABLED` | true | Also needs the browser tier. Off in tests. |
| `MAGPIE_APPLICATION_PREP_MAX_PER_RUN` / `_MAX_ATTEMPTS` | 8 / 2 | |
| `MAGPIE_APPLICATION_PREP_TIMEOUT` | 450 s | Per form, including the wait for the Chrome lock. |
| `MAGPIE_ATS_HOSTS` | Greenhouse, Lever, Ashby, Rippling, Workday, … | Hosts whose URLs are application forms. |
| `MAGPIE_RUN_TIME_CAP_MINUTES` / `_STAGE_TIMEOUT_MINUTES` | 120 / 30 | |
| `MAGPIE_RUN_LOCK_SECONDS` | 7500 | The run lock's safety expiry. |
| `PUSHOVER_TOKEN`, `PUSHOVER_USER_KEY` | | Phone notifications (optional). |
| `REVERB_*`, `VITE_REVERB_*` | | Live run updates (optional). |

---

### Yeti (read-only API)

The household's Yeti assistant (Core on VM 120) reads the owner's listings through
`GET /api/yeti/summary`, `GET /api/yeti/listings` (filters: `status`, `rating`, `q`, `since`,
`include_hidden`, `limit` up to 50) and `GET /api/yeti/listings/{id}`. They take a bearer token
(`YETI_API_TOKEN`, not a web login) and, if `YETI_API_ALLOWED_IPS` is set, only those caller
addresses. With the token empty the routes answer 404. Nothing here changes a listing.

## 12. Safety rules and guarantees

- **Magpie never applies for you.** Nothing in Magpie or on the Chrome side
  clicks submit. The application scout stops at the first questions it sees,
  and types only the contact fields you set.
- **Chrome access is narrow.** Magpie's SSH key can run two verbs with one URL
  each, one at a time, with a time limit. LinkedIn is blocked on both sides.
  Tabs Magpie opens are closed.
- **No credentials leave the Chrome machine.** Magpie gets page text, links
  and question lists, never cookies or passwords. The scout never types a
  password.
- **Claude's tools are minimal.** It runs with `--restricted`. Only the two
  search tasks get a tool, and it's WebSearch alone.
- **Claude's suggestions are checked.** Free-original URLs are loaded and
  checked by Magpie before use. Draft answers are only text in a comment for
  you to review.
- **Usage is visible and bounded.** Each stage has a per-run cap. Re-scoring
  never happens on its own. Every call's cost is logged.
- **Nothing is lost.** Rejected and failed listings are kept, with their
  reasons, and hidden, so they're recognised if they turn up again.

---

## 13. Code map

| Area | Where |
|---|---|
| Run orchestration and stages | `app/Services/RunOrchestratorService.php` |
| Run commands and schedule | `app/Console/Commands/*`, `routes/console.php` |
| Intake adapters | `app/Intake/*`, `app/Services/SiteIntakeService.php`, `EmailIntakeService.php`, `ListingIntakeService.php` |
| Page access rules | `app/Support/PageAccess.php` |
| Filters and match gate | `app/Filters/*`, `app/Services/ListingFilterService.php`, `app/Support/MatchScorer.php` |
| Scoring | `app/Llm/CliLlmDriver.php`, `ScoringPromptBuilder.php`, `app/Services/ListingScoringService.php` |
| Free-original lookup | `app/Services/OriginalPostingService.php`, `app/Llm/CliOriginalPostingSearcher.php` |
| Browser tier | `app/Browser/SshBrowserFetcher.php`, `app/Services/BrowserEnrichmentService.php` |
| Application questions | `app/Services/ApplicationPrepService.php`, `app/Browser/SshApplicationScout.php`, `app/Support/ApplicationProfile.php`, `app/Models/ListingComment.php` |
| Confirmations | `app/Services/ApplicationConfirmationService.php` |
| Interfaces (swapped for fakes in tests) | `app/Contracts/*`: `LlmDriver`, `BrowserFetcher`, `ApplicationScout`, `OriginalPostingSearcher`, `Notifier`; `App\Inbox\MailSource` |
| API | `routes/api.php`, `app/Http/Controllers/Actions/*`, `app/Http/Resources/*` |
| Frontend | `resources/js/features/{listings,preferences,sites,stats,insights}` |

---

## 14. Testing

```bash
php artisan test          # Pest
vendor/bin/phpstan analyse
vendor/bin/pint --test
npx vue-tsc --noEmit
npm run build
```

Every outside service is faked in tests: the LLM, the mailbox, the
notifier, the browser, the application scout, and the web searcher. HTTP and
processes are faked too, so the suite never calls Claude, a mailbox, Chrome
or the internet. Application questions are switched off in the test
environment, and their own tests switch them on with a fake scout. CI runs
all of the above on every push and pull request.
