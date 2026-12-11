# <img src="public/favicon.svg" alt="" width="36" align="top"> Magpie

[![CI](https://github.com/shane-coleman-dev/magpie/actions/workflows/ci.yml/badge.svg)](https://github.com/shane-coleman-dev/magpie/actions/workflows/ci.yml)

Magpie is a self-hosted job-search pipeline. Three times a week it collects
new listings from job boards, company career pages and job-alert emails. It
throws out the ones that clearly don't fit using plain rules. Then it asks
Claude to judge each remaining listing against your resume and criteria, and
sends a push notification when something is a strong match.

For the good matches it goes further:
- For a job seen on a board that charges job seekers, it finds the free
  original posting.
- It reads the application form's questions and drafts answers from your
  resume and your own notes. It never submits anything.

It also notices "thank you for applying" emails and marks those listings
applied.

**→ [How it works, in detail](docs/how-it-works.md)**

![Dashboard](docs/screenshots/dashboard.png)

<sub>Screenshots use demo data.</sub>

## How it works

Each run takes listings through a series of stages. A listing's `state`
records how far it got, so a run that stops partway (time cap, rate limit)
picks up where it left off next time. Nothing has to be redone.

```mermaid
flowchart LR
    A["<b>1. Intake</b><br/>feeds, APIs, company boards,<br/>search pages, job-alert emails<br/><i>duplicates merged</i>"]
    B["<b>2. Stub filters</b><br/>title and location rules"]
    C["<b>3. Enrichment</b><br/>fetch full posting;<br/>login walls and bot checks<br/>go to the browser"]
    D["<b>4. Browser</b><br/>shared logged-in Chrome<br/>(read-only fetch)"]
    E["<b>5. Hard filters</b><br/>salary, stack, location,<br/>match gate"]
    F["<b>6. Scoring</b> 🤖<br/>Strong / Medium / Weak<br/>+ fit %"]
    G["<b>7. Follow-up</b> 🤖<br/>free original for paid boards;<br/>application questions<br/>+ draft answers"]

    A --> B --> C --> D --> E --> F --> G

    classDef intake fill:#3B82F6,stroke:#1E40AF,color:#fff
    classDef stub fill:#14B8A6,stroke:#0F766E,color:#fff
    classDef enrich fill:#22C55E,stroke:#15803D,color:#fff
    classDef browser fill:#0EA5E9,stroke:#0369A1,color:#fff
    classDef hard fill:#F59E0B,stroke:#B45309,color:#fff
    classDef score fill:#8B5CF6,stroke:#5B21B6,color:#fff
    classDef follow fill:#EF4444,stroke:#B91C1C,color:#fff

    class A intake
    class B stub
    class C enrich
    class D browser
    class E hard
    class F score
    class G follow
```

1. **Intake.** Built-in adapters read job boards through RSS or public APIs:
   We Work Remotely, LaraJobs, Remotive, Remote OK, Himalayas, Jobicy, and
   Hacker News "Who is hiring?". They also read single companies' Greenhouse,
   Lever and Ashby boards. Search pages that need a login are read in Chrome.
   Any other career page is read with XPath selectors you set per site.
   Job-alert emails are read over IMAP. Duplicates are merged by canonical
   URL and by company + title.
2. **Stub filters.** Title and location rules drop obvious mismatches before
   any further work is spent on them.
3. **Enrichment.** Magpie fetches each surviving posting. Pages behind a login
   wall, a bot check (Cloudflare and similar), or that are empty until
   JavaScript runs are recognised and set aside for the browser, so they
   aren't mistaken for empty postings.
4. **Browser.** Set-aside pages are opened in a shared, logged-in Chrome on
   another machine. Magpie reaches it over SSH with a key that can only fetch
   a page or read an application form.
5. **Hard filters.** Rules handle tiered pay ranges, "up to" ceilings, OTE
   and hourly rates. They check the tech stack (softening "or similar"
   requirements) and location eligibility. A free match gate then scores
   each posting against your target titles, wanted stack and resume, and
   drops the weak ones before Claude sees them.
6. **Scoring.** Claude rates each remaining listing Strong, Medium or Weak,
   with a fit percentage and reasons, against your resume and your own
   written criteria. Low-fit listings are hidden. A listing is scored again
   only if your resume or criteria have changed. Strong matches trigger a
   Pushover notification.
7. **Follow-up for Strong and Medium matches.**
   - **Free originals:** a listing from a board that charges job seekers
     gets a web search for the same job posted for free. Magpie checks the
     result before linking to it.
   - **Application questions:** Chrome opens the application form. On a
     first page that asks only for contact details, it may fill those in,
     attach the resume and click Next. It stops at the first questions it
     sees and never submits. Claude then drafts answers from your resume and
     your own notes, and they're shown on the listing for you to copy.

Runs happen Monday, Wednesday and Friday at 2am Central time. There's a daily
catch-up run if a backlog is waiting, and a scan for application
confirmations every four hours.

### Where AI is used, and where it isn't

Everything up to scoring is ordinary code: fast, free, and predictable. Claude
is used in these places only:

| Task | Model | Why |
|---|---|---|
| Scoring a listing against your resume | Claude Sonnet 5.5 | Needs judgment |
| Reading a job-alert email no parser recognises | Claude Haiku 5.5 | Cheap extraction, used only as a fallback |
| Finding a paid-board job's free original, or an employer's application page | Claude Sonnet 5.5, web search only | Search plus judgment; Magpie checks the result |
| Drafting answers to application questions | Claude Sonnet 5.5 | Writing from your resume and notes |

Claude runs through the Claude Code CLI on a Claude Pro plan. Every call is
recorded with its token usage and an "API-equivalent" cost, and tagged with
the run it belongs to. That's what powers the cost breakdowns below. The
prompt is built in a fixed order, with the parts that never change (scoring
instructions, resume, criteria) first and the posting last, so that within a
run everything but the posting can be served from Claude's prompt cache.

## Features

**Insights.** Cost per run, broken down by task and by model; which sources
produce Strong matches; and how each run's rating mix changes over time. Each
dashboard tile links to the matching Insights tab.

![Insights: cost](docs/screenshots/insights-cost.png)

**Your criteria, your resume.** You write what the scorer should judge on in
your own words, and upload your resume (PDF, Word or text). You can see, and
correct, the exact text Claude reads. If you change either one, a single
button queues pending listings to be scored again. That never happens
automatically, because every re-score costs usage.

![Scoring criteria](docs/screenshots/scoring-criteria.png)

**Adding a site checks how it can be read.** Before you save a site, Magpie
fetches the URL from the server and tells you which way it can read it:
- it's a feed or API, with a built-in adapter if there is one;
- the server can read the page directly, plus any feed the page advertises;
- the page needs a real browser (a login wall, bot protection, or content that
  appears only after JavaScript runs).

The same checks run on every scheduled fetch, so if a site later puts up a
wall, it's flagged instead of quietly returning nothing.

![Add site URL check](docs/screenshots/add-site-check.png)

Also included:
- Live progress updates during a run, over WebSockets (Laravel Reverb).
- Every API error carries a reference ID that the UI shows, so a failure on
  screen can be matched to its server log line.
- A layout that works on phones.

## Stack

- **Backend:** Laravel 13 on PHP 8.3, with SQLite in WAL mode. The scheduler
  runs the pipeline, and Reverb pushes live updates.
- **Frontend:** Vue 3 with TypeScript, Quasar and Tailwind CSS 4, built with
  Vite. Pages load on demand.
- **AI:** Claude Sonnet 5.5 and Haiku 5.5 through the Claude Code CLI.
- **Quality:**
  - 447 Pest tests.
  - PHPStan (level 6, with Larastan) and Laravel Pint.
  - The frontend type-checks with `vue-tsc`.
  - CI runs all of the above, plus a production build, on every push and pull
    request.

### Design notes

- **External services sit behind interfaces.** Each of these is behind an
  interface, so tests swap in fakes:
  - the LLM (`LlmDriver`)
  - the mailbox (`MailSource`)
  - notifications (`Notifier`)
  - the browser (`BrowserFetcher`)
  - the application scout (`ApplicationScout`)
  - the web searcher (`OriginalPostingSearcher`)

  HTTP and the CLI are faked in tests too.
- **One definition per rule.** Shared logic lives in one place:
  - `PageAccess` decides whether a page needs a browser, for enrichment, the
    URL check and site runs alike.
  - `SourceBuckets` groups sources for both the dashboard and Insights.
  - `shared/lib/ratings.ts` defines each rating's label and colour once.
- **Accessible charts.** Ratings use a single teal ramp checked for contrast
  and colour-blindness. Chart values show on hover and on keyboard focus, and
  every value is also printed next to its bar or listed in a table, so no
  value is only readable on hover.

## Running it

**Requirements:**
- PHP 8.3 and Composer
- Node 22
- The `claude` CLI, installed and logged in for the user that runs the
  scheduler

**Setup:**

```bash
composer setup          # install deps, create .env, generate a key, migrate, build the frontend
php artisan db:seed --class=AdminUserSeeder
```

**Configuration.** Set these in `.env`:

| Setting | Purpose |
|---|---|
| `ADMIN_EMAIL`, `ADMIN_PASSWORD` | The owner's login; runs act on this account |
| `MAGPIE_MAIL_*` | IMAP mailbox and the labels used for job-alert emails |
| `MAGPIE_LLM_SCORING_MODEL`, `MAGPIE_LLM_TRIAGE_MODEL` | Default to `claude-sonnet-5-5` / `claude-haiku-5-5` |
| `MAGPIE_BROWSER_ENABLED`, `MAGPIE_BROWSER_SSH_HOST` | The shared Chrome machine (optional; also needed for application questions) |
| `PUSHOVER_TOKEN`, `PUSHOVER_USER_KEY` | Phone notifications (optional) |
| `REVERB_*`, `VITE_REVERB_*` | Live run updates (optional) |

**Scheduling.** Add Laravel's scheduler to cron:

```cron
* * * * * cd /path/to/magpie && php artisan schedule:run >> /dev/null 2>&1
```

**Useful commands:**

```bash
php artisan magpie:run --trigger=schedule   # run the full pipeline now
php artisan magpie:process-emails           # email intake only
php artisan magpie:check-confirmations      # scan for application confirmations
php artisan magpie:prep-applications        # application questions + draft answers only
php artisan magpie:prep-applications --redraft  # redo drafts after editing your Context
php artisan test                            # the test suite
```

## License

MIT, see [LICENSE](LICENSE).
