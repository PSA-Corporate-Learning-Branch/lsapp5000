# Production Deployment Guide

Step-by-step guide for deploying lsapp5000 to the KEPLER Windows/IIS production server.

---

## 1. Prerequisites

- Windows Server with IIS and PHP 8.4+
- PHP extensions: `pdo_sqlite`, `sodium`, `mbstring`
- Write access to a data directory outside the web root (e.g., `D:\inetpub\data\lsapp\`)
- Windows Authentication enabled in IIS for the main app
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

// Public URL for generating absolute links (emails, feeds)
define('APP_PUBLIC_URL', 'https://your-internal-domain.gov.bc.ca');

// Published JSON feeds (symlinked across app pools)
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
    "$root\uploads\profile-images", `
    "$root\cache\github", `
    "$root\publish"

# Grant IIS app pool identity full control
icacls $root /grant "IIS AppPool\YourAppPoolName:(OI)(CI)F"
```

---

## 5. Initial Database Setup

```bash
# From the application root:
php scripts/setup.sh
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

## 6. Run Migrations

Run all migration scripts. They are idempotent — safe to run multiple times. Order matters for the first group; the rest are independent.

```bash
# Core (run in order)
php tools/migrate_audit_log.php
php tools/migrate_people_audit_columns.php
php tools/migrate_people_org_columns.php
php tools/migrate_people_jobcode.php
php tools/migrate_people_names.php
php tools/migrate_people_guid.php
php tools/migrate_people_preferred_name.php
php tools/migrate_profile_image.php
php tools/migrate_team_branches.php
php tools/migrate_team_description.php
php tools/migrate_taxonomy_descriptions.php
php tools/migrate_taxonomy_triggers.php
php tools/migrate_normalize_lookups.php
php tools/migrate_update_audit_triggers.php

# Features (independent)
php tools/migrate_access_requests.php
php tools/migrate_email_tables.php
php tools/migrate_onboarding_email_templates.php
php tools/migrate_onboarding_emails_v2.php
php tools/migrate_change_request_github.php
php tools/migrate_course_change_summary.php
php tools/migrate_course_change_emails.php
php tools/migrate_legacy_content_folder.php
php tools/migrate_legacy_content_source.php
php tools/migrate_audit_triggers_categories_timeline.php
php tools/migrate_resource_reviews.php
php tools/migrate_saved_queries.php
php tools/migrate_api_tokens.php
php tools/migrate_courses_links.php
php tools/migrate_courses_notes.php
php tools/migrate_existing_links.php
php tools/migrate_functions_teams.php
php tools/migrate_github_fields.php
php tools/migrate_platforms_taxonomy.php
php tools/migrate_contractor_org.php
php tools/migrate_course_team_roles.php
php tools/migrate_links.php
php tools/migrate_role_level.php
php tools/migrate_course_repo_publish.php   # course GitHub repo publishing (see section 8)
php tools/migrate_calendar_tokens.php        # iCal subscription tokens + audit triggers (see section 9)
php tools/migrate_normalize_class_times.php  # one-time: normalize legacy class start/end times to HH:MM

# Separate databases
php tools/migrate_newsletter_db.php
php tools/migrate_newsletter_templates.php
php tools/migrate_newsletter_type.php
php tools/migrate_newsletter_subscriber_audit.php
php tools/migrate_scheduled_campaigns.php
php tools/migrate_learning_inventory.php
php tools/migrate_learning_inventory_deletion_queue.php
php tools/migrate_content_inventory_source.php

# Open access code
php tools/migrate_open_access_code.php
```

---

## 7. IIS Virtual Directories

Create four virtual applications or directories in IIS:

| URL Path | Points To | Authentication |
|----------|-----------|----------------|
| `/lsapp/` | Application root | Windows Auth (IDIR) |
| `/learninghub/` | `learninghub/` subdirectory | Windows Auth |
| `/resource-review/` | `resource-review/` subdirectory | Windows Auth |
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

> Feature guide: [Courses and Classes — iCalendar Subscriptions](../guides/courses-and-classes.md#icalendar-subscriptions)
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

## 11. Standalone Scanner Deployment (NonSSO Server)

For the public/NonSSO folder, deploy the standalone scanner alongside the content:

1. Copy `tools/content-inventory-scanner-standalone.php` to the NonSSO server (e.g., `E:\WebSites\NonSSOLearning\`)
2. Copy `tools/scanner-config.example.php` alongside it, rename to `scanner-config.php`
3. Edit `scanner-config.php`:

```php
<?php
return [
    'db_path'   => 'D:\\inetpub\\data\\lsapp\\content_inventory.db',
    'source'    => 'public',
    'scan_root' => 'E:\\WebSites\\NonSSOLearning',
];
```

4. Set up a Task Scheduler entry (see below)

The standalone scanner has no dependency on the app's includes — it connects directly to the shared SQLite database.

---

## 12. Scheduled Tasks (Windows Task Scheduler)

Create these scheduled tasks. All output to log files in `D:\inetpub\data\lsapp\sync\logs\`.

### People Audit (daily)
Reconciles people records against the PSA demographic API.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 6:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\people-audit.php >> D:\inetpub\data\lsapp\sync\logs\people-audit.log 2>&1` |
| **Run as** | App pool identity (needs network access for API calls) |

### Newsletter Subscriber Audit (hourly)
Verifies subscriber emails against the demographic API; auto-unsubscribes inactive employees.

| Setting | Value |
|---------|-------|
| **Schedule** | Hourly |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\newsletter-subscriber-audit.php >> D:\inetpub\data\lsapp\sync\logs\subscriber-audit.log 2>&1` |

### Content Folder Scan — Learning (nightly)
Scans the intranet `/Learning` folder and updates the content inventory database.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 11:00 PM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-folder-scan.php --source=learning >> D:\inetpub\data\lsapp\sync\logs\content-scan.log 2>&1` |

### Content Folder Scan — Public (nightly)
Scans the public NonSSO folder using the standalone scanner.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 11:30 PM |
| **Program** | `php` |
| **Arguments** | `E:\WebSites\NonSSOLearning\content-inventory-scanner-standalone.php >> D:\inetpub\data\lsapp\sync\logs\content-scan-public.log 2>&1` |

### Content Inventory Trash (daily)
Moves approved deletion queue items to trash staging folders.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 2:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-inventory-trash.php >> D:\inetpub\data\lsapp\sync\logs\content-trash.log 2>&1` |

### Content Inventory Purge (weekly)
Permanently deletes files that have been in trash for 30+ days.

| Setting | Value |
|---------|-------|
| **Schedule** | Weekly, Sunday 3:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-inventory-purge.php --days=30 >> D:\inetpub\data\lsapp\sync\logs\content-purge.log 2>&1` |

### Unassigned Change Request Reminder (weekly)
Emails superusers about open change requests with no assignee.

| Setting | Value |
|---------|-------|
| **Schedule** | Weekly, Monday 9:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\unassigned-changes-reminder.php >> D:\inetpub\data\lsapp\sync\logs\unassigned-reminder.log 2>&1` |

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
- **Sync**: Course/enrolment sync from ELM is triggered manually via `/lsapp/sync/` or automated via the 3x daily schedule (see sync dashboard)
- **Code updates**: `git pull` on the server, then run any new `migrate_*.php` scripts
