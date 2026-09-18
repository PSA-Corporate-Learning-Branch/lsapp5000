# Front-end Analytics

Basic web analytics for the learning content we serve — a step above a hit
counter, well short of a full analytics platform. It answers: how much traffic
is a course's content getting, how is that trending, which pages inside it are
used, where do people arrive from, and
which ministries are participating.

Tracking issue: [#424](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/424).
Design and rationale: [analytics-design.md](../development/analytics-design.md).

## Where to look

- **A course's Front-end Stats tab** — `course.php` → **Front-end Stats**. The
  primary view: page hits, downloads, unique visitors and active days for a
  date range; a hits/visitors chart; the pages within the course; ministries;
  referrers; and *where this traffic is counted from* (the attribution rules).
- **LearningHUB partner dashboard → Stats** — beside each course's edit action,
  including draft and ELM-managed courses. Opens
  `/learninghub/partners/course-stats.php?partnerid=NNN&courseid=COURSE_ID`
  with the same course totals, chart, pages, ministries and referrers, plus date
  filters. Active partner contacts can view their partner's courses; LSApp
  admins can view any partner's courses. Attribution controls and collection
  settings stay in LSApp. These figures measure content traffic, not enrolments
  or completions; courses without recorded traffic show an empty state.
  Public beacon views count toward course totals and trends. Unique learner and
  ministry counts come from authenticated private-site visits. The report
  shows referring hostnames when available. Beacons do not collect page
  addresses or downloads; the page breakdown includes only content measured
  through access logs.
- **Analytics** (Courses menu → *Front-end Stats*, `/analytics/`) — the
  site-wide view: overview across all content (with browser / OS / device
  breakdowns), a browsable/filterable pages table, **Ministries** (ministry
  participation across everything we serve), the **Unattributed** worklist
  (folders with traffic that no course claims), and **Attribution rules**
  (every rule, its traffic, and overlaps).
- **Settings → Analytics** (super) — source health, the visitor resolver and
  nightly maintenance status, the de-identification horizon and retention,
  ignore lists (usernames, path prefixes), and pepper rotation.

Everyone who can sign in to LSApp can view its stats. LearningHUB partner
access is limited to the courses of partners they manage. Adding or removing attribution rules
needs admin. Log sources are a deployment setting; the privacy tunables are on
Settings → Analytics.

Date ranges: last 30 / 90 days, last 12 months, all time, or custom. Charts
show days for ranges up to ~2 months, then weeks, then months.

## Where the data comes from

The web server (IIS on Kepler) already writes an access log line for every
request to both hosts — the IDIR-protected intranet site and the public NonSSO
site. A scheduled task (`analytics_ingest`, every 5 minutes) tails those logs
and turns each **countable** request into a hit:

- **Counted:** `GET` requests answered `200`/`304` for pages (`.html`, `.aspx`,
  `.php`, folder URLs…) and downloads (PDF, Office documents, video/audio, zip).
  Downloads are shown as their own line, separate from page views.
- **Not counted:** assets (CSS, JS, images, fonts, JSON…), errors and redirects,
  non-`GET` requests, machine traffic (crawlers, monitors, Outlook/Exchange
  calendar fetches, requests with no user agent), and LSApp's own pages under
  `/lsapp/`.

Because this happens server-side, nothing needs to be added to course content
for it to be counted — anything served from Kepler is covered from the moment
logging is on. Content hosted elsewhere is covered by the drop-in below.

Dashboards lag the logs by a few minutes.

## Content hosted elsewhere: the drop-in

For a course's content on another host (LearningHUB/Moodle, GitHub Pages,
another gov site), paste the snippet from the course's Front-end Stats tab
(*Content hosted elsewhere? Drop-in tracking*) or from **Analytics → Beacon**
before `</body>` on each page:

```html
<script async referrerpolicy="no-referrer" src="https://<public host>/analytics/a.js" data-site="<course id>"></script>
<noscript><img referrerpolicy="no-referrer" src="https://<public host>/analytics/collect.php?s=<course id>" alt=""></noscript>
```

How it works: the script requests `collect.php` as an image with the
registered course label, a cache-busting timestamp and an optional referring
hostname. It does not read or send
page URLs, page titles or the host of the course page. It sends the referring
hostname, when available, in `rh=`. Paths, query strings, fragments, credentials
and ports are stripped in the browser before the request reaches access logs;
ingestion accepts only a valid hostname, never a full URL or an `r=`
parameter. The generated snippet
sets `referrerpolicy="no-referrer"` on both script and image requests. `collect.php` returns a 1×1
GIF and **writes nothing** — the IIS access-log line for that request is the
record, so beacon hits go through exactly the same filtering, attribution and
privacy treatment as native ones. An image request (not `fetch`) is used
because it can load a cross-origin pixel without reading the response. Both files
must be publicly accessible without authentication. The private site uses IIS
Basic Authentication with an IDIR credential prompt; the beacon does not attempt
to authenticate learners, regardless of their network location. Public beacon
views contribute course totals and referring hostnames, but cannot identify
unique learners or their ministries. Ministry participation still comes from
private-site access logs where IIS records an authenticated IDIR.

Set the public directory in `config.local.php` or the matching environment variable:

```php
define('ANALYTICS_BEACON_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/analytics');
```

Publish **only `analytics/a.js` and `analytics/collect.php`** into that public
directory; keep the analytics dashboard and management pages private. Use HTTPS
(loopback HTTP is accepted for local development). The snippet generator has no
private-app URL fallback: when the setting is empty or invalid, it shows a setup
message instead of a broken snippet. The ingester automatically recognizes the
configured collector path. Configure the public site's log source with
`authenticated => false`, and ensure IIS logs `cs-uri-query` so `s` and `rh`
reach ingestion. Verify both public URLs load without credentials and a test
pixel request appears in that site's logs.

`data-site` is a **site key**. Every course automatically accepts its own
course id (`auto:site_key` rule), so hits tagged with it count on that course's
tab. A custom key must first be registered as a course attribution rule;
unregistered keys are discarded at ingestion. Keys are public course labels,
not secrets or learner IDs. Without JavaScript the `<noscript>` pixel still
records course-level access without needing a page URL or referrer. The host page's Content-Security-Policy must allow
`script-src` and `img-src` for the configured public beacon host.

The course report groups referrers by hostname, with **Direct / unknown** for
direct visits, suppressed or unsupported referrers, and no-JavaScript hits.
Referrer policies can withhold this information, and embedded
courses can report their enclosing platform. This is the referring hostname
available on each view, not a persistent first-touch attribution. The breakdown
uses retained hits; historical rollups do not preserve referrer detail.

Maintenance and sanitized backups retain validated hostnames only.

## How traffic becomes *course* traffic

A course can have **multiple folders and individual files**, including locations
on different configured hosts. Add one rule for each location:

- **Folder and contents** includes all eligible pages and downloads below that folder.
- **File only** includes just the matching page or download, such as `/resources/guide.pdf`.

A hit still counts for one course. Beacon site-key mappings take priority,
then exact file matches, then the longest matching folder. Equal matches prefer
manual rules over auto rules, with course ID as the deterministic final tie-breaker.
For example, one course can combine `/learning/course/`, `/other/module/` and
`/shared/guide.pdf` without claiming the other files in `/shared/`.

File rules use the same canonical paths as the recorded traffic: case and query
strings do not distinguish files. Default documents such as `index.html` and
`default.aspx` are grouped with their folder URL. A file-only rule for one of
those pages includes that equivalent URL group, but not the folder's other
pages. Root-level files and extensionless pages are supported.

Rules are derived automatically from what the course record already holds —
you rarely need to add anything:

| Course field | Example | Rule |
|--------------|---------|------|
| **Production Path / NIK Path** course links on our hosts | `https://gww…/learning/hiring/courses/cert/index.html` | `gww…/learning/hiring/courses/cert/` |
| **Live path** (URL, UNC or filesystem path on our hosts) | `\\kepler.dmz\Learning\pcmp\courses\pcmp100` | `gww…/learning/pcmp/courses/pcmp100/` |
| **Legacy Content** folder (source + folder) | *Learning (Intranet)* + `BRIW` | `gww…/learning/briw/` |
| Published course site (repo publish target + slug) | private, `my-course` | `gww…/courses/my-course/` |

A file in a seed becomes its folder; a URL that would name a whole host or the
whole `/learning/` tree is ignored as too broad. Auto rules refresh on every
ingest and **re-attribute existing hits** under any prefix that changed — so
tying a course to a folder claims the traffic already recorded there. Untying
it releases those hits back to unattributed.

**Manual rules** can be added on the course's Front-end Stats tab (admin) or
from the Unattributed page (**Assign to course** pre-fills the folder). They
survive auto refreshes and can be removed the same way. Choose **File only**
when adding an individual file, and repeat the form to add additional locations.
Adding or removing a rule updates matching stored hits immediately and marks
related monthly totals for refresh. Older history already pruned from the hit
table cannot be reassigned. Existing folder rules retain their previous behaviour. Auto rules can't be
removed by hand — fix the course record and they refresh.

Auto rules still derive a **folder** from a course-record file URL. Adding a
file-only rule does not narrow or remove a separate auto folder rule: review the
listed rules and correct any overly broad course-record location when the course
should claim only a single file.

Nested folders and exact files within another course's folder are flagged on the Attribution rules page.

## Ministries

Visitors on the intranet host are IDIR-authenticated. A background job (the
**visitor resolver**, every minute, rate-limited) looks each new visitor up
once in the PSA demographic directory and keeps their **ministry** (the
record's `Organization`), division and branch; those dimensions are copied
onto the visitor's hits, and the IDIR is deleted. Someone not in the directory
(contractors, service accounts) is recorded as *not found* and not retried
until the 180-day refresh; if the directory is unreachable, the lookup is
retried for 7 days and then the IDIR is discarded unresolved. Ministry
participation therefore appears a few minutes after a visitor's first hit,
and refreshes every 180 days so people who move ministries are re-counted
under the new one (their historical hits keep the ministry of the time).

## Privacy: what is and isn't kept

The rule is: **the IDIR is transient input, never a stored dimension.**

- Each hit stores a **visitor key** — an HMAC of the username with a secret
  pepper — used only to count unique visitors. It is not reversible without the
  pepper. Rotation changes future keys; it does not erase historical secrets
  from existing audit history or backups. These keys are pseudonymous, not
  anonymous, while retained.
- The plaintext IDIR is held in exactly one place (`visitors.idir_pending`),
  from ingest until the resolver has matched (or given up on) it — minutes in
  normal operation, at most 7 days.
- Client IP addresses and session cookies are **never** stored — the parser
  drops those fields before anything downstream sees them.
- **De-identification horizon** (default 35 days, Settings → Analytics): the
  nightly maintenance job removes the visitor key from hits older than the
  horizon, together with division and branch. Ministry stays for reporting.
  The job preserves safe aggregate visitor counts before removing keys when
  possible. If collection is incomplete, identity expiry still proceeds and
  affected visitor counts become **Unavailable** rather than a misleading zero.
  Maintenance also enforces the pending IDIR expiry if the resolver is down.
- Titles and referrer paths are not retained. Beacons keep registered
  course labels and, when available, validated referring hostnames. Native server-log paths remain necessary for file/folder
  reporting and inventory matching: configure this for shared learning content,
  excluding personalized applications. Removing visitor keys is not a blanket
  guarantee that arbitrary file names or small populations are anonymous.
- Analytics backups strip visitor identities and record which counts cannot be
  reconstructed. Restoring one preserves hits, ingestion cursors and reliable
  frozen totals; affected recent visitor counts show **Unavailable**, including
  gaps in charts. Scrubbed authenticated hits do not become public/anonymous hits.
- These controls apply to the analytics database and newly sanitized backups.
  Original IIS logs and previously retained backup copies need their own access
  and retention controls. See the upgrade procedure below.
- Raw hits are pruned after the **retention** window (default 400 days);
  rollups are kept.
- There is **no per-person view anywhere** — no visitor lists, no visitor
  filter, no raw-hit export.

## Real usage in the content inventory

The nightly maintenance job also maps the last 12 months of hits onto
content-inventory files (host → source, path → `files.full_path`; folder hits
resolve to the folder's default document) and stores an aggregate beside them.
The inventory then shows real usage instead of NTFS timestamps — which, on the
server, mostly record when a file was copied there, not whether anyone opens
it:

- **File browser** — *Hits (12 mo)* and *Last hit* columns; sort by most hits
  or most recently hit; a **No hits in 12 months** category filter (pages and
  downloads only — assets never register hits).
- **Folder pages** — hits in 12 months / 30 days, last hit, and *N of M
  pages/downloads with no hits* linking to that filter.
- **Deletion queue** — each batch shows its traffic; batches containing files
  hit in the last 90 days carry a warning, and the batch view highlights those
  files, so nobody approves a purge of something people are still using.
- **Inventory dashboard** — a *No Hits in 12 Months* card (files + size), the
  honest replacement for "not accessed since…".

Only the scanned trees can be mapped; published course sites and beacon hits
stay in analytics only. The feed needs a completed scan run per source and is
rebuilt nightly (`php tools/analytics-maintenance.php --content-feed` runs it
on demand).

The dashboard's **Content traffic** widget shows the last 30 days site-wide
with the five busiest courses.

### Reading the ≈ figures

Inside the horizon, "unique visitors" is exact. For a range that reaches
further back, the figure combines the exact count over the still-keyed part
with the frozen rollups for the older part — the month the horizon falls in
contributes only the visitors seen solely in its de-identified head, so that
month is exact too, but visitors who return across *different* months are
counted once per month. Such figures are shown with **≈** (hover for the
explanation) and should be read as an upper bound. Hits, page views and
downloads are always exact.

The raw IIS logs themselves (on the server, under IT's retention policy) remain
the actual record of who requested what; the analytics database does not add a
second copy of that.

## For deployers

Configuration lives in `config.local.php`:

```php
define('ANALYTICS_LOG_SOURCES', [
    'intranet' => ['label' => 'Learning (Intranet)', 'host' => 'gww.bcpublicservice.gov.bc.ca',
                   'log_dir' => 'E:\\LogFiles\\W3SVC2', 'authenticated' => true],
    'public'   => ['label' => 'Public (NonSSO)', 'host' => 'learn.bcpublicservice.gov.bc.ca',
                   'log_dir' => 'E:\\LogFiles\\NON-SSO\\W3SVC4', 'authenticated' => false],
]);
```

Then `php tools/migrate_analytics.php`, and `php tools/analytics-ingest.php --loop`
for the first backfill. The scheduled task takes over from there. Full server
steps (enabling IIS logging on the intranet site, field selection, folder
permissions, log pruning) are in
[production-deployment.md](../development/production-deployment.md#front-end-analytics).

Useful commands:

```bash
php tools/analytics-ingest.php --status          # per-source readable / newest file / ingested-to / last run
php tools/analytics-ingest.php --loop            # catch up everything now (backfill)
php tools/analytics-ingest.php --source=public   # one source
php tools/analytics-resolve-visitors.php --status   # matched / not found / pending counts, last run
php tools/analytics-maintenance.php --status        # last nightly run, rollup counts
php tools/analytics-maintenance.php                 # identity expiry always runs; incomplete sources block rollups/feed
```

The resolver needs the Demographic API configured (Settings → Demographic API);
until it is, pending IDIRs simply expire after the TTL and visitors report as
unknown ministry.

Files last modified before the retention window (400 days) are skipped without
being read (`--ignore-before=YYYY-MM-DD` overrides that).

## Source health and upgrades

A complete inventory feed requires a successful log-source observation within
15 minutes, matching the configured directory and current file cursors, plus a
completed inventory scan for every mapped source. Quiet imports refresh that
observation. Disabled sources do not block privacy cleanup, but an inventory
host without enabled log coverage cannot be certified complete. Missing,
stopped, failed or backlogged imports retain the previous feed and mark it
incomplete. Direct `--content-feed` rebuilds use the same check; `--force` cannot
bypass it.

Before using an existing preview database with this version, run
`php tools/analytics-privacy-upgrade.php`. This applies the collection contract,
expires overdue identity and compacts the live analytics database. It does not
start collection or enable the feature. For an older retained analytics snapshot,
run `php tools/analytics-privacy-upgrade.php --snapshot=/absolute/path/to/analytics.sqlite`
on each copy, including retained mirrors. The snapshot sanitizer removes all
identities and records uncertainty before compacting. Refresh copied beacon
snippets so their script and no-JS requests also suppress the Referer header.
