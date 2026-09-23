# Production Deployment Guide

Step-by-step guide for deploying lsapp5000 to the KEPLER Windows/IIS production server.

---

## 1. Prerequisites

- Windows Server with IIS and PHP 8.4+
- PHP extensions: `pdo_sqlite`, `sodium`, `mbstring`, `zip`
- Write access to a data directory outside the web root (e.g., `D:\inetpub\data\lsapp\`)
- Basic Authentication enabled in IIS for the main app
- The legacy CSV/JSON seed data files in `legacy-data/`

---

## 2. Environment Variable

Set the encryption key on the IIS Application Pool (**not** in config files):

```
LSAPP_ENCRYPTION_KEY=<base64-encoded 32-byte key>
```

Generate one:
```bash
php -r "echo base64_encode(random_bytes(32));"
```

**IIS steps:** Application Pools → your pool → Advanced Settings → Environment Variables → Add `LSAPP_ENCRYPTION_KEY`.

---

## 3. Create config.local.php

Place in the application root alongside `index.php`:

```php
<?php
// Storage — MUST be outside web root
define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');

// Portable Pandoc executable used only for Word-to-Markdown imports.
// Keep the versioned tool directory outside the web root.
define('PANDOC_BINARY_PATH', 'E:/LSAppTools/pandoc/pandoc-3.10.1/pandoc.exe');

// Public URL for generating absolute links (emails, feeds)
define('APP_PUBLIC_URL', 'https://your-internal-domain.gov.bc.ca');

// Published JSON feed. Defaults to <STORAGE_DIR>publish/ if unset; the
// NonSSO host serves it via a directory junction (see the cutover notes).
// Only override if you are not using the default storage-relative path.
define('PUBLISH_DIR', 'E:/WebSites/lsapp-data/');

// Open access public URL (external-facing domain)
define('OPEN_ACCESS_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/openaccess');

// iCal subscription feed (see section 9). ICAL_PUBLISH_DIR defaults to
// <STORAGE_DIR>/ical-publish if unset; ICAL_PUBLIC_URL builds the subscription links.
define('ICAL_PUBLISH_DIR', 'E:/WebSites/lsapp-data/ical/');
define('ICAL_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/ical');

// Content inventory — both content folders
define('CONTENT_INVENTORY_SOURCES', [
    'learning' => [
        'label'      => 'Learning (Intranet)',
        'scan_root'  => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning',
        'base_url'   => 'https://gww.bcpublicservice.gov.bc.ca/learning/',
        'trash_root' => 'E:\\Learning\\_trash',
    ],
    'public' => [
        'label'      => 'Public (NonSSO)',
        'scan_root'  => 'E:/WebSites/NonSSOLearning',
        'base_url'   => 'https://learn.bcpublicservice.gov.bc.ca/',
        'trash_root' => 'E:\\NonSSOLearning\\_trash',
    ],
]);
```

### Portable Pandoc for Word Imports

The documentation mini-CMS can import `.docx` files and convert them to Markdown.
On Windows Server 2016, use Pandoc's official `windows-x86_64.zip` release rather
than its MSI. The official Windows instructions explicitly support unzipping the
binaries into any directory. This route does not register an installer, update
machine or user `PATH`, install a Windows service, or add shared DLLs.

Pandoc 3.10.1 is the current release as of July 24, 2026. For a later deployment,
check the [official Pandoc releases](https://github.com/jgm/pandoc/releases/latest)
and change the version deliberately rather than downloading an unpinned asset.

Run these commands from PowerShell. They only create a versioned tools directory
and a ZIP in the current administrator's temporary directory:

```powershell
$PandocVersion = "3.10.1"
$PandocTools = "E:\LSAppTools\pandoc"
$PandocArchive = Join-Path $env:TEMP "pandoc-$PandocVersion-windows-x86_64.zip"
$PandocUrl = "https://github.com/jgm/pandoc/releases/download/$PandocVersion/pandoc-$PandocVersion-windows-x86_64.zip"

# GitHub requires TLS 1.2. This affects this PowerShell process only.
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

New-Item -ItemType Directory -Force -Path $PandocTools
Invoke-WebRequest -Uri $PandocUrl -OutFile $PandocArchive -UseBasicParsing
Get-FileHash -Path $PandocArchive -Algorithm SHA256
Expand-Archive -LiteralPath $PandocArchive -DestinationPath $PandocTools

$PandocExe = Join-Path $PandocTools "pandoc-$PandocVersion\pandoc.exe"
& $PandocExe --version
```

Compare the `Get-FileHash` result with the SHA-256 shown beside the ZIP asset on
that version's official GitHub release before expanding it. If production cannot
download from GitHub, perform the download and hash verification on an approved
workstation, then transfer the unchanged ZIP and continue at `Expand-Archive`.

The IIS application-pool identity needs read and execute access to this isolated
folder. If it does not inherit that permission already, grant only `RX`:

```powershell
icacls "E:\LSAppTools\pandoc" /grant "IIS AppPool\YourAppPoolName:(OI)(CI)RX"
```

Point LSApp directly to the executable in `config.local.php`, as shown in the
example above. Do not add Pandoc to `PATH`:

```php
define('PANDOC_BINARY_PATH', 'E:/LSAppTools/pandoc/pandoc-3.10.1/pandoc.exe');
```

Then visit **Settings → GitHub → Documentation Writes** as a super user. The
**Word document imports** status runs that exact executable with `--version` and
shows either the detected version or the failure. No machine reboot is required.
An application-pool recycle may be needed only if PHP OPcache is retaining the
old `config.local.php`.

For an upgrade, extract the next release beside the old directory, verify it,
change the one constant, and leave the old directory in place until the health
check and a representative Word import pass. Rollback is the inverse: point the
constant back to the previous version. This side-by-side arrangement is why the
portable route does not require a server snapshot for Pandoc itself (subject to
the organization's normal change policy).

LSApp invokes Pandoc with an argument array instead of a command shell, enables
Pandoc's sandbox, and applies upload, expanded-ZIP, media-count, memory, and time
limits. Conversion working files live below
`<STORAGE_DIR>\uploads\docs-conversion\`, are private to the importing admin, and
expire after two hours.

---

## 4. Create Storage Directories

Run the setup script, or create manually:

```powershell
$root = "D:\inetpub\data\lsapp"
New-Item -ItemType Directory -Force -Path `
    "$root", `
    "$root\sync", `
    "$root\sync\logs", `
    "$root\uploads", `
    "$root\uploads\course-changes", `
    "$root\uploads\docs-conversion", `
    "$root\uploads\profile-images", `
    "$root\cache\github", `
    "$root\publish"

# Grant IIS app pool identity full control
icacls $root /grant "IIS AppPool\YourAppPoolName:(OI)(CI)F"
```

---

## 5. Initial Database Setup

```bash
# From the application root (bash script; needs a bash shell):
./scripts/setup.sh
```

Or manually:

```bash
# Create database from schema
sqlite3 D:\inetpub\data\lsapp\course_management.db < database\schema.sql

# Import seed data (includes CSV/JSON people, courses, classes, venues,
# partners, functions, course change requests, and resource reviews)
php tools/import_csv_data.php

# Set up full-text search
php tools/setup_fts.php
```

---

## 6. Migrations

**A fresh install does not run migrations.** `scripts/setup.sh` builds the database from `database/schema.sql`, which already reflects every migration that has ever landed — running the individual `migrate_*.php` scripts against a fresh database is unnecessary and, for the destructive ones, wrong.

Migrations are only for **upgrading an existing database** on a later deploy. For that procedure — finding which migrations are new since your last deploy via git and running them in commit order — see the [Migration Runbook](migrations.md).

---

## 7. IIS Virtual Directories

Create four virtual applications or directories in IIS:

| URL Path | Points To | Authentication |
|----------|-----------|----------------|
| `/lsapp/` | Application root | Basic Auth (IDIR) |
| `/learninghub/` | `learninghub/` subdirectory | Basic Auth (IDIR) |
| `/resource-review/` | `resource-review/` subdirectory | Basic Auth (IDIR) |
| `/openaccess/` | `openaccess/` subdirectory | **Anonymous** (code-gated) |

The `/openaccess/` virtual directory must allow anonymous access — it serves public course pages protected by a shared access code, not IDIR authentication.

---

## 8. Course Repo Publishing (GitHub course sites)

> Feature guide: [Course Repo Publishing](../guides/course-repo-publishing.md)
> (admin workflow, internals, troubleshooting). This section covers the
> production hosting setup only.

The course publish service deploys a course's GitHub repo contents to a data
folder **below web root**, then each host serves it through a directory junction.
Content is never cloned directly into a web-served folder.

### 8.1 Filesystem layout

`COURSES_PUBLISH_DIR` defaults to `<STORAGE_DIR>\courses\` (no override needed if
`STORAGE_DIR` is set). Two siblings hold the deployed content:

```
<STORAGE_DIR>\courses\
  ├─ private\<repo-slug>\    served by the IDIR-protected (Intranet) host
  └─ public\<repo-slug>\     served by the public (NonSSO) host
```

The publish service creates `private/`, `public/`, and per-slug folders
automatically (recursive `mkdir`) on first publish, but create the two parents
up front so the junctions below have real targets:

```powershell
New-Item -ItemType Directory -Force -Path `
  "E:\WebSites\keplerlms-data\storage\courses\private", `
  "E:\WebSites\keplerlms-data\storage\courses\public"
```

### 8.2 Configuration

Set these (env var or `config.local.php` — env var preferred, see
[windows-environment-config.md](windows-environment-config.md)):

| Key | Purpose | Notes |
|-----|---------|-------|
| `STORAGE_DIR` | Drives `COURSES_PUBLISH_DIR` | Required; already set for the rest of the app |
| `COURSES_PRIVATE_URL` | Base URL of the IDIR host's `/courses` | Optional — falls back to `APP_BASE_PATH . '/courses'` (same host) when empty |
| `COURSES_PUBLIC_URL` | Base URL of the public host's `/courses` | **Required for public publishing** — no fallback; when empty, public course-site links are not rendered |

Neither URL has a trailing slash. The private side works with `COURSES_PRIVATE_URL`
unset **only if** the app is served at the site root (`APP_BASE_PATH = ''`) so the
fallback `/courses/...` resolves through the junction below; if the app is served
under a path (e.g. `/lsapp`), set `COURSES_PRIVATE_URL` explicitly.

### 8.3 Create the host junctions

Each host's `wwwroot\courses` is a directory junction to the matching subdir.
Junctions (not symlinks) are used because the link and target are on the same
volume (`E:`), so no symlink privilege is required.

```powershell
# Intranet / IDIR-protected host  ->  private content
# (remove any existing wwwroot\courses first; New-Item fails if it exists)
New-Item -ItemType Junction `
  -Path   "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\courses" `
  -Target "E:\WebSites\keplerlms-data\storage\courses\private"

# Public / NonSSO host  ->  public content
New-Item -ItemType Junction `
  -Path   "E:\WebSites\NonSSOLearning\courses" `
  -Target "E:\WebSites\keplerlms-data\storage\courses\public"
```

cmd equivalent: `mklink /J "<link>" "<target>"`.

> ⚠️ Point each junction at the `private`/`public` **subdir**, never at the
> storage root — linking `wwwroot\courses` to `<STORAGE_DIR>` would expose the
> SQLite databases, logs, and encryption-key file over the web.

### 8.4 Verify

```powershell
Get-Item "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\courses" | Select-Object LinkType, Target
# from the app root, with the production PHP:
& "E:\php-8.3.30\php-cgi.exe" -r "require 'includes/config.php'; echo COURSES_PUBLISH_DIR, PHP_EOL, COURSES_PRIVATE_URL, PHP_EOL, COURSES_PUBLIC_URL;"
```

Then open a published course's **"Course site"** link and confirm it lands on the
content. (The migrations in section 6 — `migrate_course_repo_publish.php` and
`migrate_course_repo_conversions.php` — add the `repo_publish_target` /
`repo_published_at` / `repo_published_ref` columns, the
`course_repo_conversion_jobs` queue table, the `course_repo_conversion`
scheduled task, and the two `course.repo.*` email templates this feature needs.)

For the **Convert to GitHub repo** action (legacy folder → new repo), the GitHub
token at **Settings → GitHub API** also needs **Administration: Read and write**
(repo creation) on top of the **Contents: Read and write** the publish flow uses,
and `git` must be reachable by the service account (set
`COURSES_CONVERT_GIT_BINARY` in `config.local.php` if it isn't on PATH). See the
[Course Repo Publishing guide](../guides/course-repo-publishing.md) for the full
permission matrix.

---

## 9. Calendar Feed Publishing (iCal subscriptions)

> Feature guide: [Calendar and iCalendar Subscriptions](../guides/calendar.md#icalendar-subscriptions)
> (user workflow, scopes, security model, event-time handling). This section
> covers the production hosting setup only.

Like course-repo publishing and open access, the lsapp5000 side publishes into a
storage directory and the **NonSSO host junctions to that directory** — never to
the app code tree. The public side reads **files only**: no database, no writes.
The difference from open access is that this feed publishes a tiny reader
(`feed.php`) plus a data file (`feed-data.json`) that must **not** be directly
downloadable, so the publish dir's `web.config` blocks `feed-data.json` over HTTP
while `feed.php` still reads it from the filesystem.

### 9.1 Configuration

Set both in `config.local.php` (or env var — preferred, see
[windows-environment-config.md](windows-environment-config.md)):

| Key | Purpose | Notes |
|-----|---------|-------|
| `ICAL_PUBLISH_DIR` | Where the publisher writes `feed-data.json` and the served files live | Defaults to `<STORAGE_DIR>/ical-publish`; must end with a separator |
| `ICAL_PUBLIC_URL` | Public base URL of the feed, used to build subscription links | No trailing slash; e.g. `https://learn.bcpublicservice.gov.bc.ca/ical` |

### 9.2 Deploy the served files and junction

```powershell
# 1. Create the publish directory
New-Item -ItemType Directory -Force -Path "E:\WebSites\lsapp-data\ical"

# 2. Copy the repo's reserved static files into it (the publisher never overwrites these)
Copy-Item ".\ical\feed.php",".\ical\index.php",".\ical\web.config" -Destination "E:\WebSites\lsapp-data\ical"

# 3. Junction the NonSSO web root at the publish directory
New-Item -ItemType Junction `
  -Path   "E:\WebSites\NonSSOLearning\ical" `
  -Target "E:\WebSites\lsapp-data\ical"

# 4. Grant the NonSSO app-pool identity NTFS Read (read-only is sufficient)
icacls "E:\WebSites\lsapp-data\ical" /grant "IIS AppPool\NonSSO:(OI)(CI)(R)"
```

cmd equivalent for the junction: `mklink /J "<link>" "<target>"`.

> ⚠️ **`feed-data.json` must stay un-downloadable** — it holds every scope's body,
> so serving it directly would bypass the token gate. The shipped `web.config`
> blocks it (IIS request filtering) and disables directory browsing. For
> defence-in-depth you may instead place `feed-data.json` in a **separate,
> non-junctioned** storage subdirectory and point `ICAL_PUBLISH_DIR` there — then
> the data file is never under any web root at all.

### 9.3 Migration and scheduled refresh

`migrate_calendar_tokens.php` (section 6) creates the `calendar_tokens` table and
its audit triggers. The unified scheduler's `ical_publish` task then keeps
`feed-data.json` fresh every 5 minutes, and token create/revoke in the in-app
manager republishes immediately — no separate Windows Task Scheduler entry is
needed (it runs under the single `run_scheduler.php` cron entry; see
[Scheduled Tasks](../reference/scheduled-tasks.md#calendar-feed-publisher)).

### 9.4 Verify

```powershell
Get-Item "E:\WebSites\NonSSOLearning\ical" | Select-Object LinkType, Target
# Force a publish, then confirm the artifact exists and a token streams a calendar:
php tools/publish_ical_feeds.php
```

Then create a subscription in `/documentation/ical-subscribe.php`, open the
revealed URL, and confirm it returns `text/calendar` content (and that fetching
`/ical/feed-data.json` directly returns 404).

---

## 10. Content Inventory Initial Import

Import the file inventories from PowerShell-generated CSVs:

```bash
# Learning folder (intranet)
php tools/import_content_inventory_csv.php --csv=path\to\learning_inventory.csv --source=learning --scan-root="E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning"

# Public folder (NonSSO)
php tools/import_content_inventory_csv.php --csv=path\to\nik_inventory.csv --source=public --scan-root="E:\WebSites\NonSSOLearning"
```

Generate the CSVs on the server first:
```powershell
# Learning folder
Get-ChildItem -Path "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "D:\learning_inventory.csv" -NoTypeInformation

# Public folder
Get-ChildItem -Path "E:\WebSites\NonSSOLearning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "D:\nik_inventory.csv" -NoTypeInformation
```

---

## 11. Standalone Content Scanner (NonSSO Server)

The intranet task scheduler runs under an identity that cannot read the public
NonSSO content tree, so the public folder is scanned by a **standalone copy** of
the scanner deployed on the NonSSO host. It writes to the same content inventory
database by absolute path (same server — see the calendar-feed notes for the
shared-host model).

1. Copy `tools/content-inventory-scanner-standalone.php` to the NonSSO server (e.g. `E:\WebSites\NonSSOLearning\`). It has no dependency on the app's `includes/` — it connects directly to the shared SQLite DB. **Recopy it whenever the scanner engine changes**; it is a hand-maintained inline copy of `includes/content_scan_service.php`, kept in sync by `tests/Unit/ContentScannerParityTest.php`.
2. Copy `tools/scanner-config.example.php` alongside it, rename to `scanner-config.php`, and set the values:

```php
<?php
return [
    'db_path'   => 'D:\\inetpub\\data\\lsapp\\content_inventory.db',
    'source'    => 'public',
    'scan_root' => 'E:\\WebSites\\NonSSOLearning',
];
```

3. Set up its Task Scheduler entry (see §12).

The scanner is **resumable**: each run processes a bounded chunk (up to `--max-seconds`, default 40s) and exits, resuming across runs — a single process cannot walk the whole tree before the host's process timeout. It is therefore triggered **frequently** (every 5 minutes), not as a nightly one-shot, and it gates a fresh full pass to once per day internally (`--hour`).

---

## 11.1 Front-end Analytics (IIS access logs) {#front-end-analytics}

The analytics sub-app (#424, [guide](../guides/analytics.md)) reads each IIS
site's W3C access logs; nothing is added to served content. One-time setup:

1. **Make sure both sites log.** In IIS Manager select the site → **Logging**.
   The intranet site (`BCPSA_Intranet_Prod`, id 2) was found **disabled** on
   2026-08-15 — a greyed-out Logging page and *Enable* in the Actions pane means
   off. Enable it: format **W3C**, rollover **Daily** (the site was set to
   *MaxSize*, which produces `u_extend<N>.log` files — the ingester handles both,
   daily is easier to prune), directory the server default `E:\LogFiles`
   (files land in `E:\LogFiles\W3SVC<id>`). Under **Select Fields…** ensure
   `date time cs-method cs-uri-stem cs-uri-query cs-username cs-host sc-status
   cs(User-Agent) cs(Referer)` are ticked; **untick `cs(Cookie)`** — it is
   discarded by the parser anyway and each value is ~3 KB of session tokens.
   No restart needed; data accrues from that minute. Confirm with
   `Get-Content E:\LogFiles\W3SVC2\u_ex*.log -Tail 3` (IIS flushes every 60 s).
   To list every site's logging state:
   ```powershell
   Import-Module WebAdministration
   Get-Website | ForEach-Object { "{0,-28} id={1} enabled={2} period={3} dir={4}\W3SVC{1}" -f $_.Name, $_.ID, $_.logFile.enabled, $_.logFile.period, $_.logFile.directory }
   ```
2. **Grant read on the log folders** to the scheduler identity (the app pool):
   ```powershell
   icacls "E:\LogFiles\W3SVC2" /grant "IIS AppPool\YourAppPoolName:(OI)(CI)R"
   icacls "E:\LogFiles\NON-SSO\W3SVC4" /grant "IIS AppPool\YourAppPoolName:(OI)(CI)R"
   ```
3. **Configure the sources** in `config.local.php` (an empty `log_dir` disables a source):
   ```php
   define('ANALYTICS_LOG_SOURCES', [
       'intranet' => ['label' => 'Learning (Intranet)', 'host' => 'gww.bcpublicservice.gov.bc.ca',
                      'log_dir' => 'E:\\LogFiles\\W3SVC2', 'authenticated' => true],
       'public'   => ['label' => 'Public (NonSSO)', 'host' => 'learn.bcpublicservice.gov.bc.ca',
                      'log_dir' => 'E:\\LogFiles\\NON-SSO\\W3SVC4', 'authenticated' => false],
   ]);
   ```
4. **Create the database and backfill:**
   ```
   php tools/migrate_analytics.php
   php tools/analytics-ingest.php --status     # readable? newest file?
   php tools/analytics-ingest.php --loop       # first catch-up; then the scheduled task (every 5 min) keeps up
   ```
   The ingester needs `LSAPP_ENCRYPTION_KEY` (the visitor-key pepper is stored
   encrypted in `app_settings`). Files older than the 400-day retention window
   are skipped without being read — `E:\LogFiles\W3SVC2` also holds ~14 GB of
   daily logs from April–May 2021 that are deliberately ignored.
5. **Publish the public beacon.** Copy only `analytics/a.js` and
   `analytics/collect.php` to a dedicated directory on the public host, such as
   `E:\WebSites\NonSSOLearning\analytics`. Do not junction the whole `analytics/`
   folder: it also contains private dashboard and management pages. These two
   files load no application code and need no database access.

   Enable anonymous access to the public directory. The private app uses IIS
   Basic Authentication with an IDIR credential prompt; neither beacon file
   should inherit that requirement. Configure the URL in `config.local.php`:
   ```php
   define('ANALYTICS_BEACON_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/analytics');
   ```
   The snippet generator uses this URL for both files, and the ingester
   recognizes its collector path. Leave the public log source unauthenticated
   (`authenticated => false`) and ensure `cs-uri-query` is logged. Verify both
   URLs load without credentials, then confirm a test pixel request appears in
   the public site's IIS logs. These views are anonymous and cannot supply
   IDIR-based unique learner or ministry counts. Those counts come from
   authenticated private-site logs.
6. **Prune the raw IIS logs.** IIS never deletes its own logs and the intranet
   site is busy. Once ingestion is running, 30–60 days of raw logs is plenty
   (the analytics database keeps 400 days of hits and rollups indefinitely). A
   daily Task Scheduler entry, e.g.
   `forfiles /P E:\LogFiles\W3SVC2 /M u_ex*.log /D -45 /C "cmd /c del @path"`
   (and the same for `NON-SSO\W3SVC4`), keeps the disk in check.

---

## 12. Scheduled Tasks (Windows Task Scheduler)

Background jobs run through the **unified task scheduler**, not individual
Task Scheduler entries. A single entry runs the gateway every minute, and it
dispatches every registered task on its own cron schedule from the
`scheduled_tasks` table — people audit, newsletter subscriber audit, the
intranet content scan, trash/purge, reminders, email queue, backups, and so on.
Schedules are edited, enabled/disabled, and monitored in the admin UI at
**Settings > Scheduled Tasks** (`/settings/scheduler.php`); the full task list
and cadences live in [scheduled-tasks.md](../reference/scheduled-tasks.md).

> **Upgrading from an older deployment?** Delete any per-task Windows Task
> Scheduler entries (people audit, content scan, trash, purge, reminders, …) —
> they are superseded by the single gateway below and would otherwise double-run.

### Unified scheduler gateway (every minute)

| Setting | Value |
|---------|-------|
| **Schedule** | Every 1 minute (repeat indefinitely) |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\run_scheduler.php >> D:\inetpub\data\lsapp\sync\logs\scheduler.log 2>&1` |
| **Start in** | `C:\path\to\lsapp5000` (working directory must be the project root) |
| **Run as** | App pool identity (some tasks need network/API access) |

That single entry handles all trusted tasks — no per-task cron lines are needed.
The intranet `/Learning` content scan (`content_folder_scan`) runs this way,
every 5 minutes, gating a fresh full pass to ~02:00 daily and resuming across
runs until it completes.

### Public content scan (NonSSO host — separate entry)

The **one** job that needs its own Task Scheduler entry: the public folder scan
runs on the NonSSO host (§11), which the intranet gateway's identity cannot
reach. Deploy the standalone scanner there and schedule it:

| Setting | Value |
|---------|-------|
| **Schedule** | Every 5 minutes (repeat every 5 min for a duration of 1 day) |
| **Program** | `php` |
| **Arguments** | `E:\WebSites\NonSSOLearning\content-inventory-scanner-standalone.php --hour=3 >> D:\inetpub\data\lsapp\sync\logs\content-scan-public.log 2>&1` |
| **Run as** | Identity that can read the NonSSO tree and the shared DB |

`--hour=3` gates its daily fresh pass to 03:00 — staggered from the intranet
scan's 02:00 so they don't start fresh passes at the same minute on the shared
DB. Between passes the 5-minute firings are cheap no-ops.

---

## 13. Post-Deployment Verification

1. **Access the app** at `/lsapp/` — should show the dashboard after IDIR login
2. **Check sub-apps**: `/learninghub/`, `/resource-review/`
3. **Test open access**: `/openaccess/?course=<slug>&accesscode=<code>` — should show course without IDIR prompt
4. **Configure APIs** via Settings (`/lsapp/settings/`):
   - Demographic API URL and token
   - CHES email service credentials
5. **Verify logs** are being created in `D:\inetpub\data\lsapp\sync\logs\`
6. **Run a dry-run scan** to verify content inventory:
   ```bash
   php tools/content-folder-scan.php --source=learning --dry-run
   ```

---

## 14. Ongoing Operations

- **Database backups**: Schedule regular copies of `course_management.db`, `newsletters.db`, and `content_inventory.db`
- **Log rotation**: Logs in `sync/logs/` grow indefinitely — set up periodic archival
- **Sync**: Course/enrolment sync from ELM is triggered manually from `/lsapp/sync/`. There is no ELM sync task in the scheduler registry — it is operator-run, and the Telemetry Monitoring email heartbeat signals whether a run happened
- **Code updates**: `git pull` on the server, then run any new migrations for an existing DB (see the [Migration Runbook](migrations.md))
