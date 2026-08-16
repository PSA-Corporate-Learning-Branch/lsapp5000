# Front-end Analytics

Basic web analytics for the learning content we serve — a step above a hit
counter, well short of a full analytics platform. It answers: how much traffic
is a course's content getting, how is that trending, which pages inside it are
used, where do people arrive from, and (once demographic matching is in place)
which ministries are participating.

Tracking issue: [#424](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/424).
Design and rationale: [analytics-design.md](../development/analytics-design.md).

## Where to look

- **A course's Front-end Stats tab** — `course.php` → **Front-end Stats**. The
  primary view: page hits, downloads, unique visitors and active days for a
  date range; a hits/visitors chart; the pages within the course; ministries;
  referrers; and *where this traffic is counted from* (the attribution rules).
- **Analytics** (Courses menu → *Front-end Stats*, `/analytics/`) — the
  site-wide view: overview across all content, a browsable/filterable pages
  table, the **Unattributed** worklist (folders with traffic that no course
  claims), and **Attribution rules** (every rule, its traffic, and overlaps).

Everyone who can sign in can view stats. Adding or removing attribution rules
needs admin. Configuration (log sources) is a deployment setting.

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
logging is on. Content hosted elsewhere (LearningHUB, GitHub Pages, other gov
hosts) will be covered by a small drop-in script in a later phase; see the design
doc.

Dashboards lag the logs by a few minutes.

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

## Privacy: what is and isn't kept

Visitors on the intranet host are IDIR-authenticated, so the log line names
them. The rule is: **the IDIR is transient input, never a stored dimension.**

- Each hit stores a **visitor key** — an HMAC of the username with a secret
  pepper — used only to count unique visitors. It is not reversible without the
  pepper, and rotating the pepper orphans every existing key.
- The plaintext IDIR is held in exactly one place (`visitors.idir_pending`)
  only until the background resolver looks the person up in the demographic
  directory for their **ministry** (and division/branch), then it is deleted.
  If the directory is unreachable, the IDIR is discarded after 7 days
  regardless and the visitor reports as *Unknown ministry*.
- Client IP addresses and session cookies are **never** stored — the parser
  drops those fields before anything downstream sees them.
- Hits older than 35 days lose their visitor key entirely (the ministry stays
  on the row); raw hits are pruned after 400 days.
- There is **no per-person view anywhere** — no visitor lists, no visitor
  filter, no raw-hit export.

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
```

Files last modified before the retention window (400 days) are skipped without
being read (`--ignore-before=YYYY-MM-DD` overrides that).
