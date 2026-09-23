# Front-end Analytics — Design

**Status:** Agreed 2026-08-15; **Phases 1–4 built** (log plane, attribution, Front-end Stats tab, sub-app; resolver, rollups + de-identification, settings; beacon collector + drop-in + snippet + Beacon page; content-inventory `file_hits` feed + dashboard widget).
**Tracking issue:** [#424](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/424).

## What we want

Basic web analytics for the learning content we deliver — a step above a hit
counter, well short of Matomo. Concretely:

- **Per course, first.** The primary surface is a **Front-end Stats** tab on
  `course.php`: how much traffic is this course's content getting, trend over
  time, top pages within it, which ministries are participating.
- **Site-wide, second.** A small `analytics/` sub-app: overview across all
  content, top pages, referrers, ministries, unattributed traffic (pages we
  couldn't tie to a course — a to-do list for attribution).
- **Ministry participation over person tracking.** Visitors are IDIR-authenticated,
  so we *can* know who; we deliberately keep only *what kind of employee*
  (ministry and a couple of org dimensions) and never expose a per-person view.

Two ingestion planes feed one pipeline:

| Plane | Covers | Drop-in needed? | Gets IDIR? |
|-------|--------|-----------------|-----------|
| **A. IIS access logs** | Everything Kepler serves: `/learning/…` (intranet), the NonSSO public tree, published course sites (`/courses/<slug>/`), LSApp itself | **No** — server-wide, retroactive to log retention | Yes after IIS Basic Authentication on the private host (`cs-username`), no on the public host |
| **B. Beacon (JS drop-in / pixel)** | Content hosted elsewhere (LearningHUB/Moodle, GitHub Pages, other gov hosts) | Yes — one `<script>` tag | No — script and collector are public and anonymous |

Non-goals: sessions/funnels/heatmaps, real-time, per-visitor drill-down,
consent banners, replacing ELM completion reporting.

## Architecture

```
  IIS site 1 (private)   ─┐  u_exYYMMDD.log            ┌──────────────────────┐
  IIS site 2 (learn)     ─┼─▶ E:\LogFiles\…\W3SVC<n>  ─▶│ analytics-ingest.php │  every 5 min, budgeted, resumable
  beacon hits (plane B)  ─┘  (the beacon's log line     │  parse ▸ filter ▸    │
   collect.php returns a     IS its record — no spool)  │  normalize ▸ attribute│
   1×1 GIF and writes nothing                           └──────────┬───────────┘
                                                                   ▼
                                                        analytics.db (secondary SQLite)
                                                        hits · visitors · course_paths · runs
                                                                   │
              analytics-resolve-visitors.php (every 10 min) ───────┤  IDIR ▸ demographic API ▸ dims, then IDIR dropped
              analytics-maintenance.php (nightly) ─────────────────┤  rollups · retention · de-identify · rebuild auto attribution
                                                                   ▼
                                       course.php "Front-end Stats" tab · analytics/ sub-app · dashboard widget
```

### The one trick worth calling out: the IIS log is the beacon's spool

`analytics/collect.php` is a *write-nothing* endpoint. It sets
`Cache-Control: no-store`, returns a 42-byte transparent GIF, and does nothing
else — no DB, no app includes. IIS then logs the request like any other:
`cs-username` is empty for the anonymous public request; `cs-uri-query` carries what the
snippet sent (`s=` registered course label and `_=` cache-busting timestamp).
The snippet suppresses the Referer header. Ingestion recognizes collector hits
by path, validates the registered label, and records course-level access. Unsupported
URL/title/referrer-URL payloads are discarded, never persisted. The browser
extracts only `document.referrer`'s hostname into `rh=` before sending a request;
ingestion independently validates it and never falls back to the collector's
HTTP Referer header (which describes the course page, not its arrival source).

Why this beats writing to a spool or straight to the DB from the web tier:

- one pipeline — beacon hits get identical bot filtering, normalization,
  attribution, and enrichment as native hits;
- zero write contention and zero PHP-side risk on a public-facing endpoint;
- `collect.php` is served from the public host (anonymous, DB-free —
  the same "no DB access on the public host" posture as the iCal feed).

Trade-off: plane B depends on plane A's log access. If ops can't grant log-dir
read, **plan B** is a one-flag change: `collect.php` appends NDJSON to
`STORAGE_DIR/analytics/spool/` and the ingester reads spool files as a third
source. The parser is source-agnostic (everything becomes the same "hit" array),
so this is additive.

## Data model — `analytics.db`

New secondary database via `getSecondaryDb('analytics')` (register in
`secondary_db.php`, `ANALYTICS_DB_PATH` in `config.php`), schema created by
`analyticsEnsureSchema()` in the service (same shape as `contentIndexEnsureSchema`)
and a `tools/migrate_analytics.php` wrapper. No audit triggers — machine-written
cache, like the repo index.

```sql
hits (
  id INTEGER PRIMARY KEY,
  source TEXT NOT NULL,           -- 'intranet' | 'public' (registry key of the log source)
  via TEXT NOT NULL,              -- 'log' | 'beacon'
  ts_utc TEXT NOT NULL,           -- from the log (W3C timestamps are always UTC)
  date_local TEXT NOT NULL,       -- America/Vancouver YYYY-MM-DD, for cheap grouping
  host TEXT NOT NULL,             -- canonical host of the tracked page
  path TEXT NOT NULL,             -- normalized: lowercased, query stripped, index.html→/, // collapsed
  hit_type TEXT NOT NULL,         -- 'page' | 'download' (pdf/docx/media) — assets are never stored
  status INTEGER NOT NULL,
  title TEXT,                     -- compatibility column; always NULL
  referrer_host TEXT,             -- native logs or validated beacon rh=; hostname only
  referrer_path TEXT,             -- compatibility column; always NULL
  site_key TEXT,                  -- beacon 's=' (course_id or a registered external site key)
  course_id TEXT,                 -- attributed at ingest (see Attribution); NULL = unattributed
  visitor_key TEXT,               -- HMAC-SHA256(pepper, normalized username); NULL = anonymous
  -- denormalized visitor dimensions (filled at ingest if the visitor is already resolved,
  -- back-filled by the resolver otherwise; these survive de-identification):
  ministry TEXT, division TEXT, branch TEXT,
  ua_browser TEXT, ua_os TEXT, ua_device TEXT   -- Phase 2 (tiny regex classifier)
);
-- indexes: (course_id, date_local), (date_local, source), (host, path, date_local), (visitor_key)

visitors (
  visitor_key TEXT PRIMARY KEY,
  idir_pending TEXT,              -- plaintext IDIR ONLY while a lookup is pending; NULL otherwise. The one place identity lives.
  ministry TEXT, division TEXT, branch TEXT, classification TEXT,
  empl_status TEXT,
  resolved_at TEXT, resolve_attempts INTEGER NOT NULL DEFAULT 0, last_error TEXT,
  first_seen TEXT NOT NULL, last_seen TEXT NOT NULL
);

course_paths (                    -- hit → course attribution rules
  id INTEGER PRIMARY KEY,
  course_id TEXT NOT NULL,
  host TEXT NOT NULL,             -- 'gww.bcpublicservice.gov.bc.ca' | 'learn.bcpublicservice.gov.bc.ca' | '*' (beacon site keys)
  path_prefix TEXT NOT NULL,      -- folder prefix, exact file path, or beacon site key
  match_type TEXT NOT NULL DEFAULT 'prefix', -- 'prefix' or 'exact'; existing rules migrate as prefix
  origin TEXT NOT NULL,           -- 'auto:links' | 'auto:path_live' | 'auto:legacy_folder' | 'auto:published' | 'manual'
  created_by_id INTEGER, created_at TEXT,
  UNIQUE(host, path_prefix, course_id)
);

log_files (                       -- ingest cursors, one per physical log file
  source TEXT, filename TEXT, byte_offset INTEGER, size_seen INTEGER,
  fields_json TEXT,               -- last '#Fields:' directive seen (positions vary per site config)
  last_ts TEXT, completed_at TEXT, PRIMARY KEY (source, filename)
);

ingest_runs (started_at, finished_at, source, lines_read, hits_stored, dropped_status,
             dropped_asset, dropped_bot, dropped_ignored, files_touched, budget_exhausted)

daily_stats (date_local, course_id, host, path, hits, visitors)   -- Phase 2 rollups, additive
```

## Privacy model — the IDIR lifecycle

This is the load-bearing rule of the design: **the plaintext IDIR is transient
input, never a stored dimension.**

1. **Ingest** reads `cs-username` (or `REMOTE_USER` on the collector), normalizes
   it (`IDIR\AHaggett` → `idir\ahaggett`) and computes
   `visitor_key = HMAC-SHA256(pepper, username)`. The pepper is 32 random bytes
   in `app_settings` (encrypted, `analytics_pepper`), generated on first run.
   The hit row stores the key, never the name. Client IP is **not stored at all**.
2. If `visitors[visitor_key]` doesn't exist (or is stale — resolved > 180 days
   ago), the ingester upserts it with `idir_pending = username`.
3. **Resolver** (every 10 min, rate-limited like `people-audit`) queries the
   demographic API for each `idir_pending`, writes the dimensions, back-fills them
   onto that visitor's un-dimensioned hits, and **sets `idir_pending = NULL`**.
   Under normal operation an IDIR sits in the pending column for minutes.
   If the API is down: retry with backoff; after **7 days** the IDIR is dropped
   regardless and the visitor reports as *Unknown ministry*. Non-IDIR accounts
   (service accounts, other domains) are never sent to the API — they get a key
   and stay unresolved (and are usually on the ignore list anyway).
4. **De-identification horizon** (nightly maintenance, default 35 days,
   Settings → Analytics): hits older than the horizon get `visitor_key = NULL`.
   Division and branch are removed with the key; ministry remains. Safe
   day/month rollups preserve unique counts when complete source observations
   permit it. The horizon is a maximum: if rollups cannot safely finish,
   maintenance destroys expired keys anyway and marks affected figures unknown.
   `analytics_identity_loss` records which hits were stripped and whether the
   loss prevents a visitor count. This survives reattribution and backup restore;
   rollup uncertainty survives raw-hit pruning. Counts inside a reliable keyed
   window are exact; historical cross-period visitor estimates are approximate.
5. **Retention**: raw `hits` pruned after 400 days (setting); rollups kept.
6. **Pepper rotation** (super, settings page): regenerates the pepper. Existing
   keys change for future traffic. This is not historical secret erasure:
   existing main-database audit history and backups can retain the old pepper.
   Do not promise anonymity from rotation alone.

What we should say out loud: the HMAC makes hits *pseudonymous* inside the
horizon, not anonymous — IDIRs are low-entropy, so someone with DB access *and*
the pepper could test "did user X hit page Y" for the last 35 days. The UI never
offers that view (no per-visitor pages, no visitor filter, no CSV of raw hits).
And the raw IIS logs themselves — outside this app, on IT's retention policy —
remain the actual store of who-visited-what; we don't add a second copy.

Reporting the ministry rows: no small-count suppression by default (internal
tool, aggregate view). Easy to add a `< 5 → "fewer than 5"` rule if wanted.

## Attribution — how a hit becomes "course X traffic"

`course_paths` holds multiple `(host, path_prefix, match_type) → course_id` rules
per course. Manual rules support `prefix` (folder and contents) or `exact`
(individual file). The additive `match_type` migration defaults existing rules
to `prefix`. Exact file paths are retained for display and canonicalized for
matching against hits, including the existing default-document folding.
Site keys retain first priority, then exact files, then the longest folder
prefix; equal matches keep the existing manual-origin/course-ID ordering.
Reattribution, deletion, per-rule traffic and overlap reporting respect the
match type. Auto-derived rules keep their folder semantics. Auto rules refresh
on every ingest from things a course already has — no new data entry for the
common case:

| Seed | Example | Derived rule |
|------|---------|--------------|
| `courses_links` URL on one of our hosts (Production Path, NIK Path, …) | `https://gww…/learning/hiring/courses/cert/index.html` | `gww` + `/learning/hiring/courses/cert/` |
| `courses.path_live` when it's a URL on our hosts, or a UNC/FS path under a content-inventory scan root | `\\kepler.dmz\Learning\pcmp\courses\pcmp100` | `gww` + `/learning/pcmp/courses/pcmp100/` (via `CONTENT_INVENTORY_SOURCES` scan_root ↔ base_url) |
| `courses.legacy_content_folder` + `legacy_content_source` | `hiring/courses/cert` / `learning` | same |
| published course site (`repo_publish_target`, `course_name_slug`) | private / `foo` | `gww` + `/courses/foo/` (or `learn` for public) |
| beacon `data-site="<course_id>"` | — | `*` + `<course_id>` |

For auto rules, the prefix is the URL's directory (file part dropped, trailing
`/` enforced), so one seed covers the whole course folder. Admins can add manual
folder or file rules on the course's Front-end Stats tab or the Attribution
rules page. A file rule does not remove a separate auto folder rule for the same
course; overly broad seed locations still need correcting in the course record.
Editing rules triggers bounded re-attribution: prefix matching for folders,
exact canonical-path matching for files. Overlaps and equivalent file-path
collisions are listed on the Attribution rules page.

Unattributed hits are still stored and reported (`course_id IS NULL`) — the
"Unattributed pages" report on the sub-app is the worklist for adding rules and
also where genuinely non-course content (hub landing pages, PDFs in shared
folders) shows up.

## Ingest — the W3C log parser

- **Directive-driven.** Field positions come from the `#Fields:` line, re-read
  whenever one appears (IIS re-emits it after a config change or restart).
  Minimum useful fields: `date time cs-method cs-uri-stem cs-uri-query
  cs-username sc-status cs(User-Agent)`; `cs(Referer)` is optional (**not** in
  the IIS default set — worth enabling; without it native hits lack referrers but
  beacon hits still carry `r=`).
- **Resumable + budgeted**, same shape as the content scanner: per-file byte
  cursor in `log_files`; the current day's file grows and is re-tailed each run;
  a file is `completed` once a newer file exists and its size hasn't changed.
  `--max-seconds=45` default; commits in chunks; exits and resumes. Runs every
  5 minutes → dashboards lag ≤ 10 min. First run over historical logs just takes
  many ticks (or `--loop` from a shell).
- **Filter** (each drop counted in `ingest_runs`):
  - status not in the countable set (default `200,304`; 401 IWA-handshake lines
    fall out here naturally; 206 partial-content counted separately in run stats
    so we can decide about video later);
  - method not GET;
  - extension in the asset set (css js map png jpg gif svg ico woff* ttf json xml
    txt manifest…) → dropped; html/htm/aspx/php/asp/directory → `page`;
    pdf/doc(x)/xls(x)/ppt(x)/mp4/mp3/zip → `download`;
  - bot UA patterns (`bot|crawler|spider|monitor|pingdom|uptime|headless…`);
  - configurable ignore lists: usernames (service accounts, e.g. the ELM sync
    account), path prefixes, hosts.
- **Normalize**: lowercase path (IIS is case-insensitive), strip query, collapse
  `//`, `index.htm(l)|default.aspx|default.htm` → `/`; timestamps UTC → also
  `date_local` in America/Vancouver.
- **Beacon lines**: `cs-uri-stem` = the collector path → decode `u/r/t/s` from
  `cs-uri-query`, validate `u` is http(s), cap lengths, strip control chars,
  and proceed as a normal hit with `via='beacon'`. Everything from the log is
  treated as untrusted input; output is escaped as usual.

Sources come from a config registry mirroring `CONTENT_INVENTORY_SOURCES`:

```php
define('ANALYTICS_LOG_SOURCES', [
    'intranet' => ['label' => 'Learning (Intranet)', 'host' => 'gww.bcpublicservice.gov.bc.ca',
                   'log_dir' => 'E:\\LogFiles\\W3SVC2', 'authenticated' => true],
    'public'   => ['label' => 'Public (NonSSO)',     'host' => 'learn.bcpublicservice.gov.bc.ca',
                   'log_dir' => 'E:\\LogFiles\\NON-SSO\\W3SVC4', 'authenticated' => false],
]);
```

## The drop-in (plane B)

`analytics/a.js` — ~15 lines, no dependencies, the one place JavaScript *is*
the product:

```html
<script async referrerpolicy="no-referrer" src="https://learn.bcpublicservice.gov.bc.ca/analytics/a.js" data-site="ITEM-1234"></script>
<noscript><img referrerpolicy="no-referrer" src="https://learn.bcpublicservice.gov.bc.ca/analytics/collect.php?s=ITEM-1234" alt=""></noscript>
```

It builds `collect.php?s=<registered-course-label>&_=<timestamp>&rh=<hostname>`
(omitting `rh` if unavailable or invalid)
and requests it as an `Image()`. `<img>` is chosen over `fetch`/`sendBeacon`
because a cross-origin image does not need response access. Both files are
served anonymously from `ANALYTICS_BEACON_PUBLIC_URL`, independent of the private
app URL. Snippets are unavailable until that public URL is configured; there is
no authenticated primary collector or retry against another host. The private
site uses IIS Basic Authentication with an IDIR credential prompt. Being on the
network does not authenticate a beacon or identify the learner. Public beacon
views have no IDIR, unique learner count or ministry attribution. Private-site
logs still support identity resolution after IIS authenticates the request.
Image requests use `referrerPolicy = "no-referrer"`.
External course-page URLs and hostnames are not sent. Only
the referring hostname is included: no credentials, port, path, query or
fragment. Both browser and ingestion validate ASCII hostname labels (IDNs use
punycode; unsupported IPv6 literals remain unknown). Full-URL `r=` payloads are ignored.
Maintenance and sanitized backups preserve only valid referring hostnames.

The snippet (with the right `data-site`) is generated on the course's Front-end
Stats tab. Custom labels require an administrator-created site-key rule.
Unregistered labels are discarded and must never be learner identifiers.
Caveat to document: host CSPs must allow `img-src`/`script-src` for our host.

## UI

- **`course.php` → "Front-end Stats" tab** (new main tab, same htmx pattern
  as Survey/Reviews/Changes with `href` fallback): range presets (30/90/365 days,
  all); hits and unique visitors line chart (`renderLineChart()` from
  `dashboard_chart.php`, server-rendered SVG); totals; top pages within the
  course; ministries table; referrers; "where this traffic is counted from"
  (attribution rules, add/remove manual ones — admin); the beacon snippet.
  Empty state explains attribution and offers to add a rule.
- **`analytics/`** sub-app (standard sidebar-filters + table layout, sortable
  via `table-sort.js`): `index.php` overview across sources; `pages.php`
  (host/path filter, hits/visitors, attributed course); `unattributed.php`;
  `ministries.php`; `referrers.php`; `sites.php` (external beacon sites);
  `attribution.php` (all rules, overlaps). Read access role 0 (it's "view"
  data about our content), rule editing admin, configuration super.
- **`settings/analytics.php`** (super): source status (last file, last line
  timestamp, lag), run history and drop counters, ignore lists, retention /
  horizon settings, pepper rotation, plan-B spool toggle.
- **Dashboard widget** (later): "Content traffic, last 30 days".

## Scheduling

| Task | Cadence | Script |
|------|---------|--------|
| `analytics_ingest` | every 5 min, budgeted 45 s | `tools/analytics-ingest.php` |
| `analytics_resolve_visitors` | every 10 min, rate-limited | `tools/analytics-resolve-visitors.php` |
| `analytics_maintenance` | nightly 03:30 | `tools/analytics-maintenance.php` (rollups, retention, horizon, rebuild auto attribution) |

Registered in `TASK_REGISTRY`, seeded in `schema.sql` + `tests/setup.sql`, CLI
guard on each — the standard four steps.

## What we need to confirm on the server (blocking for plane A)

1. ~~IIS logging on, W3C, fields~~ — **confirmed for the NonSSO site**
   (`E:\LogFiles\NON-SSO\W3SVC4\u_exYYMMDD.log`, daily rollover, ~30 MB per
   weekday, ~1–2 MB weekends). Its field set is the full one:
   `date time s-sitename s-computername s-ip cs-method cs-uri-stem cs-uri-query
   s-port cs-username c-ip cs-version cs(User-Agent) cs(Cookie) cs(Referer)
   cs-host sc-status sc-substatus sc-win32-status sc-bytes cs-bytes time-taken`.
   Two consequences baked into the parser: **`cs(Cookie)` is discarded at parse
   time and never stored** (it carries PeopleSoft/SiteMinder session tokens), and
   `cs-host` is used as the hit's host when present (falls back to the source's
   configured host). The `#Software/#Version/#Date/#Fields` directive block
   repeats many times per file (every log reopen), which the parser handles by
   re-reading `#Fields:` whenever it appears.
2. **Still open: the SSO/intranet site's log folder.** `E:\LogFiles\` holds
   `W3SVC1..7` but none has today's mtime, so the intranet site logs elsewhere
   (or logging is off). On Kepler:
   ```powershell
   Import-Module WebAdministration
   Get-Website | ForEach-Object { "{0,-30} id={1} enabled={2} period={3} dir={4}\W3SVC{1} fields={5}" -f $_.Name, $_.ID, $_.logFile.enabled, $_.logFile.period, $_.logFile.directory, $_.logFile.logExtFileFlags }
   ```
   gives site ID, log dir, rollover and field set per site. Both dirs are
   `config.local.php` values (`ANALYTICS_LOG_SOURCES`), and the settings page
   shows readable/newest-file/lag per source so a wrong path is visible.
3. Read access for the scheduler identity:
   `icacls "C:\inetpub\logs\LogFiles\W3SVC1" /grant "IIS AppPool\<pool>:(OI)(CI)R"`
   (same for the NonSSO site's folder — same server, so one identity can read
   both, unlike the public content tree). If that's not grantable, the
   standalone-copy pattern from §11 of production-deployment.md, or plan B for
   the beacon plane.
4. ~~The demographic record's ministry column~~ — **confirmed: `Organization`.**
   (`level1_program`/`level2_division`/`level3_branch` are the org hierarchy
   below it; the resolver stores `Organization` as `ministry` and keeps
   `level2_division`/`level3_branch` as the two finer dims.)
5. Rough traffic volume — the first ingest run's counters tell us whether reports
   can query `hits` directly for a year or need the Phase 2 rollups.

## Phases

- **Phase 0 — prelims (small).** Raw-record toggle on `settings/demographic-api.php`;
  ops questions above; tracking issue.
- **Phase 1 — plane A + course tab (the MVP).** `analytics.db` + schema +
  migration; `includes/analytics_service.php` (parser, filters, normalizer,
  cursor/budget runner, attribution, HMAC) with unit tests on fixture logs
  (pure logic — written test-first); `tools/analytics-ingest.php` + registry;
  auto attribution rules from existing course fields; **Front-end Stats tab** on
  `course.php` (hits/visitors chart, top pages, rules, empty state);
  `analytics/index.php` + `pages.php` + `unattributed.php`; nav entry;
  config registry; docs guide. Visitor keys are computed from day one; no
  demographics yet, so no ministry table.
- **Phase 2 — identity & ministry.** Resolver task + IDIR-drop lifecycle;
  ministries on the course tab and sub-app; UA classifier; maintenance task
  (rollups if volume demands, retention, de-identification horizon);
  `settings/analytics.php`.
- **Phase 3 — plane B.** `collect.php` + `a.js`; parser recognizes collector
  lines; snippet generator on the course tab; `sites.php` for non-course
  external pages; trial on one off-server course; public anonymous script and
  collector deployment.
- **Phase 4 — integration.** Content-inventory "last hit" feed (real usage data
  for the soft-delete pipeline instead of NTFS access times); dashboard widget;
  small-count suppression if wanted; referrers page.

## Open decisions

All decided 2026-08-15:

1. Stats visible to everyone (role 0); rule editing admin; configuration super.
2. De-identification horizon 35 days; raw `hits` retention 400 days.
3. `download` hits (PDF/media) counted and shown as a separate line from pages.
4. LSApp's own pages ignored by a default path-prefix rule (`/lsapp/`).

## Launch hardening — September 2026

`analytics_lifecycle.php` owns the shared collection, transaction and identity-loss
contracts. Manual add/delete, automatic rule replacement, orphan retirement and
historical reassignment reserve the SQLite writer before reading rules and
commit together. Import batches buffer parsed hits only; each batch reserves the
same writer and loads current rules before assigning/inserting hits and saving
its cursor. Serializing that read/write boundary removes obsolete mappings
without a separate revision counter or repair queue. Large edits can still hold
the writer for the duration of their historical reassignment.

Completeness requires a successful observation in the last 15 minutes for every
enabled source, directory equality, and no new/unread file bytes. No-op passes
refresh observations without flooding history. The content-feed function owns
its own gate, including host coverage and completed scans, so CLI paths cannot
bypass it. Identity expiry runs independently of that gate.

Snapshots mark all stripped keyed hits as uncertain before clearing identifiers.
Previously frozen safe totals remain; recent/partial affected totals are unknown.
Report tables and chart buckets propagate that state instead of rendering zero.
The collection migration scrubs legacy beacon metadata, including old page-rollup
keys; compaction is explicit in `tools/analytics-privacy-upgrade.php` for live
preview data and retained snapshot copies. Source IIS logs are outside this
migration. Native content paths remain operational data and are not guaranteed
anonymous simply because visitor-key columns were cleared.
