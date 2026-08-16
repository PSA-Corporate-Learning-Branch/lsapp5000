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
- **Analytics** (Courses menu → *Front-end Stats*, `/analytics/`) — the
  site-wide view: overview across all content (with browser / OS / device
  breakdowns), a browsable/filterable pages table, **Ministries** (ministry
  participation across everything we serve), the **Unattributed** worklist
  (folders with traffic that no course claims), and **Attribution rules**
  (every rule, its traffic, and overlaps).
- **Settings → Analytics** (super) — source health, the visitor resolver and
  nightly maintenance status, the de-identification horizon and retention,
  ignore lists (usernames, path prefixes), and pepper rotation.

Everyone who can sign in can view stats. Adding or removing attribution rules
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
<script async src="https://<lsapp host>/lsapp/analytics/a.js" data-site="<course id>"></script>
<noscript><img src="https://<lsapp host>/lsapp/analytics/collect.php?s=<course id>" alt=""></noscript>
```

How it works: the ~15-line script requests `collect.php` as an image with the
page URL, referrer and title in the query string. `collect.php` returns a 1×1
GIF and **writes nothing** — the IIS access-log line for that request is the
record, so beacon hits go through exactly the same filtering, attribution and
privacy treatment as native ones. An image request (not `fetch`) is used
deliberately: it needs no CORS, and Windows Integrated Auth silently
authenticates it from intranet-zone hosts, which is what puts the IDIR on the
log line for on-network visitors. Off-network the request fails silently and
nothing is counted; an optional `data-fallback` attribute (see the Beacon page)
retries anonymously against a collector on the public host, if one has been
junctioned there.

`data-site` is a **site key**. Every course automatically accepts its own
course id (`auto:site_key` rule), so hits tagged with it count on that course's
tab. Any other key (e.g. `hub-landing`) simply labels the traffic on the Beacon
page — useful for non-course sites. Without JavaScript the `<noscript>` pixel
still records a hit for the site key (the page URL comes from the referrer when
the browser sends one). The host page's Content-Security-Policy must allow
`script-src` and `img-src` for the LSApp host.

## How traffic becomes *course* traffic

A hit is tied to a course by **URL path prefix**: a hit counts for a course
when its host matches and its path starts with one of that course's prefixes.
When prefixes nest across courses, the longest match wins.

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
survive auto refreshes and can be removed the same way. Auto rules can't be
removed by hand — fix the course record and they refresh.

Nested prefixes across courses are flagged on the Attribution rules page.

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
  pepper, and rotating the pepper (Settings → Analytics) orphans every existing
  key.
- The plaintext IDIR is held in exactly one place (`visitors.idir_pending`),
  from ingest until the resolver has matched (or given up on) it — minutes in
  normal operation, at most 7 days.
- Client IP addresses and session cookies are **never** stored — the parser
  drops those fields before anything downstream sees them.
- **De-identification horizon** (default 35 days, Settings → Analytics): the
  nightly maintenance job removes the visitor key from hits older than the
  horizon. Ministry/division/branch stay on the row, so ministry breakdowns
  survive; and before removing keys the job freezes **rollups** — unique-visitor
  counts per day and month, per site / source / course / page / ministry — so
  unique-visitor figures for older periods still exist.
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
php tools/analytics-maintenance.php                 # run maintenance now (skips rollups while ingest is behind; --force overrides)
```

The resolver needs the Demographic API configured (Settings → Demographic API);
until it is, pending IDIRs simply expire after the TTL and visitors report as
unknown ministry.

Files last modified before the retention window (400 days) are skipped without
being read (`--ignore-before=YYYY-MM-DD` overrides that).
