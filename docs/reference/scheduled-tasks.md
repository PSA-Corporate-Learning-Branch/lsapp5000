# Scheduled Tasks

All background tasks are managed through a unified scheduler. One cron entry replaces individual crontab lines for each task. Schedules, enable/disable, and monitoring are controlled through the admin UI at **Settings > Scheduled Tasks**.

Task definitions are now **code-defined**, not browser-defined. The admin UI can manage operational settings for trusted tasks, but it cannot create arbitrary new commands to run on the host.

## Unified Scheduler

The scheduler gateway runs every minute and checks which tasks are due based on their cron expressions in the `scheduled_tasks` database table.

**Setup (one-time):**
```
* * * * * cd /path/to/lsapp5000 && php tools/run_scheduler.php >> storage/sync/logs/scheduler.log 2>&1
```

On Windows (Task Scheduler), set `php tools/run_scheduler.php` to run every minute with the working directory set to the project root.

That single entry handles all trusted tasks. No other cron lines are needed.

**Dry run:**
```bash
php tools/run_scheduler.php --dry-run
```

### How It Works

1. The gateway acquires a global lock (`storage/scheduler/locks/scheduler.lock`) to prevent overlapping runs
2. It synchronizes the `scheduled_tasks` table with the trusted task registry in `includes/scheduler.php`
3. It queries `scheduled_tasks` for enabled tasks matching the current platform
4. For each task due now, it acquires a per-task lock and resolves the task key against the trusted registry
5. The task is executed as a subprocess using a predefined argv array, not a free-form shell command from the database
6. Exit code, duration, and tail output are recorded in the database
7. The next scheduled run time is computed and stored
8. Lock files use `flock()` — automatically released if the process crashes

### Security Model

- The scheduler database table stores **operational metadata** such as schedule, enabled state, run history, and sort order
- The actual executable command for each task is defined in code via `scheduledTaskRegistry()` in `includes/scheduler.php`
- `tools/run_scheduler.php` and `tools/run_task.php` refuse to run task keys that are not present in that trusted registry
- Tasks are launched with a predefined argument list, not a shell-expanded command string
- The admin UI no longer supports creating, deleting, or editing arbitrary commands

This keeps the scheduler useful for infrastructure admins without turning the web UI into a general-purpose command runner.

### Admin UI

**Settings > Scheduled Tasks** (`/settings/scheduler.php`, super-admin only):

- View all trusted tasks with schedule, platform, last run status, and next run time
- **Edit** a task's schedule
- **Enable/disable** tasks with a toggle
- **Run Now** fires a task in the background via `tools/run_task.php`, which executes the trusted task definition and records exit code, duration, and output to the database. Refresh the page to see results.
- Expand "Last output" to see the tail (4KB) of the most recent run
- If the database contains task rows that are not in the trusted code registry, the UI ignores them and shows a warning

### Database Table

```sql
scheduled_tasks (
    key TEXT PRIMARY KEY,       -- e.g. 'email_queue'
    label TEXT NOT NULL,        -- Human-readable name
    command TEXT NOT NULL,      -- Display-only mirror of the trusted code definition
    schedule TEXT NOT NULL,      -- 5-field cron expression
    platform TEXT DEFAULT 'any', -- 'any', 'linux', or 'windows'
    enabled INTEGER DEFAULT 1,
    last_run_at TEXT,
    last_duration_seconds REAL,
    last_exit_code INTEGER,
    last_output TEXT,            -- Tail 4KB of stdout/stderr
    next_run_at TEXT,
    sort_order INTEGER DEFAULT 0
)
```

### Key Files

| File | Purpose |
|------|---------|
| `tools/run_scheduler.php` | Gateway script — the single cron entry point |
| `tools/run_task.php` | Run a single task by key and record results to DB |
| `tools/dev_scheduler.php` | Development loop — runs the scheduler every 60s in the foreground |
| `includes/scheduler.php` | Cron helpers plus the trusted task registry |
| `settings/scheduler.php` | Admin UI — schedule editing, enable/disable, Run Now |
| `tools/migrate_scheduled_tasks.php` | Migration — creates table, seeds tasks, audit triggers |

---

## Task Reference

### Quick Reference

| Key | Schedule | Platform | Purpose |
|-----|----------|----------|---------|
| `email_queue` | `* * * * *` | Any | Send queued emails via CHES |
| `newsletter_email_queue` | `* * * * *` | Any | Send queued newsletter emails via CHES |
| `scheduled_campaigns` | `*/15 * * * *` | Any | Fire due newsletter campaigns |
| `subscriber_audit` | `0 * * * *` | Any | Verify subscriber emails against PSA API |
| `people_audit` | `0 6 * * *` | Any | Reconcile people records against PSA API |
| `github_docs_sync` | `0 */6 * * *` | Any | Mirror docs/ from GitHub into database |
| `ical_publish` | `*/5 * * * *` | Any | Rebuild the public iCal feed artifact from live tokens + class data |
| `unassigned_reminder` | `0 9 * * 1` | Any | Email leadership about unassigned change requests |
| `content_folder_scan` | `*/5 * * * *` | Windows | Resume the content inventory scan; a fresh daily pass is gated to ~02:00 |
| `content_inventory_trash` | `0 3 * * *` | Windows | Move approved deletions to trash staging folder |
| `content_inventory_purge` | `0 4 * * 0` | Windows | Permanently delete files in trash 30+ days |
| `sqlite_backup` | `15 1 * * *` | Any | Create verified SQLite backups with retention pruning |
| `sqlite_backup_health` | `0 20 * * *` | Any | Alert if backup health is stale or failed |
| `leave_digest` | `0 7 * * 1` | Any | Send weekly leave digest email |
| `daily_notification_digest` | `* * * * *` | Any | Run every minute; bundles opted-in notifications into one email per person when the clock matches the configured `digest_send_time` |
| `page_feedback_push` | `*/5 * * * *` | Any | Push local feedback changes to GitHub Issues |
| `page_feedback_pull` | `*/15 * * * *` | Any | Pull linked GitHub issue state into LSApp |
| `page_feedback_repair` | `0 */2 * * *` | Any | Retry failed page-feedback sync work |
| `page_feedback_auto_close` | `* * * * *` | Any | Apply the configured feedback-window close time |
| `open_access_publish` | `*/30 * * * *` | Any | Rebuild code-gated open-access pages |
| `course_repo_conversion` | `* * * * *` | Any | Process legacy-folder conversions and repo scaffolds |
| `content_index` | `*/10 * * * *` | Windows | Index content and links of scanned text files (waits for a completed scan per source) |
| `repo_index` | `*/15 * * * *` | Any | Enumerate org repos daily; index course-attached / `lsapp-index`-tagged repos on push |
| `survey_course_sync` | `0 * * * *` | Any | Add a pending survey for each Active course's CHEFS form ID that has none |
| `ministry_sync` | `0 5 * * 1` | Any | Sync the ministry directory from the public JSON feed weekly |

---

### Email Queue Processor

**Key:** `email_queue`
**Script:** `tools/process_email_queue.php`
**Default schedule:** Every minute (`* * * * *`)

Sends queued outbound emails via the CHES API, respecting the rate limit of 30 emails/minute. Retries failures up to `max_attempts` (default 3). Stops immediately on HTTP 429 responses.

**Options:** `--batch=N` (default 30), `--dry-run`
**Database:** `course_management.db` (`email_queue` table)

---

### Scheduled Campaign Processor

**Key:** `scheduled_campaigns`
**Script:** `tools/process-scheduled-campaigns.php`
**Default schedule:** Every 15 minutes (`*/15 * * * *`)

Checks for newsletter campaigns with a `scheduled_for` datetime that has passed, queues the emails for delivery, then the email queue processor handles actual sending. For recurring campaigns (weekly, biweekly, monthly), automatically creates the next occurrence.

**Options:** `--dry-run`

---

### Newsletter Email Queue Processor

**Key:** `newsletter_email_queue`
**Script:** `newsletters/process_email_queue.php`
**Default schedule:** Every minute (`* * * * *`)

Processes queued newsletter emails in the separate `newsletters.db` queue. This is distinct from the main application notification queue.

**Options:** `--dry-run`
**Database:** `newsletters.db`

---

### Newsletter Subscriber Audit

**Key:** `subscriber_audit`
**Script:** `tools/newsletter-subscriber-audit.php`
**Default schedule:** Hourly (`0 * * * *`)

Verifies that newsletter subscriber email addresses belong to active government employees by querying the PSA demographic API. Only audits `@gov.bc.ca` addresses on type='newsletter' lists. Subscribers not found or with inactive EMPL_STATUS are automatically unsubscribed and flagged.

At 15 emails/hour, a list of 5,000 subscribers is fully audited in ~14 days.

**Options:** `--batch=N` (default 15), `--delay=N` (default 0.3s), `--stale-days=N` (default 30), `--dry-run`
**Database:** `newsletters.db` (`subscriptions` table)
**Requires:** PSA demographic API credentials configured in Settings.

---

### People Audit

**Key:** `people_audit`
**Script:** `tools/people-audit.php`
**Default schedule:** Daily at 6am (`0 6 * * *`)

Reconciles people records against the PSA demographic API. Updates name, email, title, phone, team assignment, and EMPL_STATUS. People with `contractor_org` set are skipped (not government employees). People not found are flagged `audit_flag = 'not_found'`; unexpected EMPL_STATUS values are flagged as `empl_status_<value>`.

At 10 people/day, a team of 300 is fully audited every 30 days.

**Options:** `--batch=N` (default 10), `--delay=N` (default 1.5s), `--stale-days=N` (default 30), `--dry-run`
**Database:** `course_management.db` (`people` table)
**Requires:** PSA demographic API credentials configured in Settings.

---

### GitHub Documentation Sync

**Key:** `github_docs_sync`
**Script:** `tools/github-docs-sync.php`
**Default schedule:** Every 6 hours (`0 */6 * * *`)

Mirrors markdown files from the repository's `docs/` directory into the `github_docs` table via the GitHub API. Uses SHA-based change detection to skip unchanged files, upserts content, and rebuilds the FTS5 index for full-text search in the documentation hub.

**Options:** `--force` (re-fetch all), `--delay=N` (default 0.5s), `--dry-run`
**Database:** `course_management.db` (`github_docs` table)
**Requires:** GitHub API credentials configured in Settings.

---

### Course Survey Sync

**Key:** `survey_course_sync`
**Script:** `tools/survey-course-sync.php` (`--dry-run` to report only)
**Default schedule:** Hourly (`0 * * * *`)

Adds a `pending` survey to `surveys.db` for every Active course whose CHEFS form ID has no survey yet — the port of the legacy `survey/course-form-sync.php` (#525). Add-only and idempotent: existing surveys are never modified. Courses sharing a form ID and malformed form IDs are reported in the output rather than added. Super users can preview and run it from **Settings → Course Survey Sync**.

**Database:** `surveys.db` (`surveys`), reads `course_management.db` (`courses`)
**See also:** [Surveys](../guides/surveys.md#course-survey-sync)

---

### Ministry Directory Sync

**Key:** `ministry_sync`
**Script:** `tools/ministry-sync.php`
**Default schedule:** Monday at 5am, America/Vancouver (`0 5 * * 1`)

Syncs the public [BC ministry names feed](https://raw.githubusercontent.com/bcgov/ministry-org-names/refs/heads/main/ministry-names.json) into `course_management.db` (`ministries`) for shared lookups (#547). No GitHub credentials are required. The existing scheduler registers the task automatically; its schedule, enabled state, output, and **Run Now** action are available in **Settings > Scheduled Tasks**.

Authenticated users can browse the directory at **Colleagues > Ministries** (`/ministries.php`). The read-only view groups ministries by sector and lists names, acronyms, and active/inactive status. Sectors and the ministries within them are alphabetized.

Deploy the table before the scheduler runs the new task, then populate it:

```bash
php tools/migrate_ministries.php
php tools/ministry-sync.php --dry-run
php tools/ministry-sync.php
```

The migration is safe to repeat. Fresh databases created from `database/schema.sql` already have the table. No additional cron entry is needed.

`acronym` is the unique, case-insensitive sync and lookup key, stored uppercase by the sync. Each row also has a stable local numeric `id`, `name`, `sector`, `is_active`, `created_at`, and `updated_at`. Existing acronyms retain their IDs when names or sectors change. Missing entries become inactive; returning acronyms reactivate the same row. An acronym change creates a new row and leaves the former acronym inactive: the feed has no permanent upstream identifiers with which to infer continuity.

The full response must be valid, non-empty JSON with non-empty string fields and unique acronyms before any writes occur. HTTP/network errors, malformed feeds, and database failures leave the previous directory intact and produce a nonzero exit status. Changes are transactional and audited; identical snapshots make no writes. Dry runs report proposed additions, updates (including reactivations), and deactivations without writing. The scheduler records the last run time, exit status, and output for monitoring.

Shared lookup helpers in `includes/ministry_service.php` accept the main application's PDO connection:

```php
require_once __DIR__ . '/includes/ministry_service.php';

$ministries = getMinistries($db); // Active entries, sorted by name.
$ministry = getMinistryByAcronym($db, 'CITZ'); // Includes inactive historical entries.
$allMinistries = getMinistries($db, true);
```

Newsletter subscriber and survey respondent fields can use this directory in subsequent work; they are not populated or changed by this task. The HTTP adapter is separate from persistence so a future API can replace the temporary JSON source.

---

### Calendar Feed Publisher

**Key:** `ical_publish`
**Script:** `tools/publish_ical_feeds.php`
**Default schedule:** Every 5 minutes (`*/5 * * * *`)

Rebuilds the public iCal subscription artifact (`feed-data.json`) from the live `calendar_tokens` table and current class data, writing it atomically into `ICAL_PUBLISH_DIR`. The artifact maps each active token hash to its scope and bundles a pre-rendered ICS body per subscribed scope; the public `ical/feed.php` endpoint on the NonSSO host reads only this file (no database access). The rebuild is wholesale, so revoked/expired tokens simply drop out of the next publish — there is nothing to prune. Token create/revoke in the in-app manager (`documentation/ical-subscribe.php`) republishes immediately, so this scheduled run is the periodic backstop that also picks up class data changes.

**Database:** `course_management.db` (`calendar_tokens`, `classes` — read-only)
**Config:** `ICAL_PUBLISH_DIR` (where the artifact is written), `ICAL_PUBLIC_URL` (base URL used to build subscription links)
**See also:** [Calendar and iCalendar Subscriptions](../guides/calendar.md#icalendar-subscriptions) for the full architecture, security model, and deployment recipe.

---

### Content Index

**Key:** `content_index`
**Script:** `tools/content-index.php`
**Default schedule:** Every 10 minutes (`*/10 * * * *`), Windows only

Reads the text files the content scanner has inventoried and stores their content (full-text searchable) plus every outbound link with its exact byte offset in `content_inventory.db`. Indexing a source starts only after that source has at least one completed scan run. Budgeted and resumable: each firing processes a slice of the worklist and exits; between-backlog firings are cheap no-ops. Powers Content Inventory → Search Content and Link Reports.

**Database:** `content_inventory.db` (`file_contents`, `file_links`, `content_index_runs`)
**See also:** [Content Search & Link Reports](../guides/content-search-and-link-reports.md)

---

### GitHub Repo Index

**Key:** `repo_index`
**Script:** `tools/repo-index.php`
**Default schedule:** Every 15 minutes (`*/15 * * * *`)

Enumerates the GitHub org's repositories daily (metadata only) and indexes the content and links of repos that are attached to a course (`courses.repository_url`) or tagged with the `lsapp-index` GitHub topic — one zipball download per pushed repo, rate-limit governed. Exits immediately when GitHub is not configured. Feeds the course-repo half of the unified URL lookup.

**Database:** `course_management.db` (`github_repos`, `repo_files`, `repo_links`, `repo_index_runs`)
**Requires:** GitHub API credentials configured in Settings.

---

### Unassigned Change Request Reminder

**Key:** `unassigned_reminder`
**Script:** `tools/unassigned-changes-reminder.php`
**Default schedule:** Monday at 9am (`0 9 * * 1`)

Sends an email to leadership (superusers) listing all open course change requests that have no assignee. Supports the workflow where the Learning Support Team creates requests and leadership reviews the backlog weekly.

**Options:** `--dry-run`

---

### Content Folder Scanner

**Key:** `content_folder_scan`
**Script:** `tools/content-folder-scan.php`
**Default schedule:** Every 5 minutes (`*/5 * * * *`)
**Platform:** Windows only

Scans the production `/Learning` folder (~70GB, 300,000+ files) on the KEPLER Windows server and stores file metadata in the content inventory database. The tree is far too large to scan in a single process before the host's process timeout, so the scan is **resumable**: each invocation processes directories for up to `--max-seconds` (default 40) and exits, and the five-minute cadence re-invokes it until the pass finishes. The cadence only governs how quickly a pass completes and the overhead of idle wake-ups — not how much work the scan does. Five minutes finishes a daily pass in ~10–15 minutes (rather than dribbling one chunk per hour and possibly staying "Running" into the workday); the between-pass wake-ups are cheap no-ops. Lengthen the cadence to reduce churn, or raise `--max-seconds` so fewer chunks are needed, if you prefer. A **fresh full pass is gated to once per day** (default trigger hour 02:00) — between passes the frequent invocations no-op cheaply. Progress is tracked in the `scan_dirs` worklist and the run's `phase` (`scanning` → `finalizing` → `completed`); orphan removal and summary rebuilds happen in the wrapped, idempotent finalize phase. A run wedged for more than `--stale-hours` (default 3) is abandoned so a fresh pass can start. Files in the deletion pipeline (`queue_status` set) are skipped and never orphan-removed.

**Options:** `--source=learning|public`, `--full` (force a fresh pass now), `--force` (start/resume ignoring the daily gate), `--loop` (keep resuming until complete — for manual runs), `--max-seconds=N` (default 40), `--hour=H` (daily trigger, default 2), `--stale-hours=N` (default 3), `--scan-root=PATH`, `--batch=N` (default 1000), `--delay=N` (ms), `--dry-run`
**Database:** `content_inventory.db`

---

### Content Inventory Trash Mover

**Key:** `content_inventory_trash`
**Script:** `tools/content-inventory-trash.php`
**Default schedule:** Nightly at 3am (`0 3 * * *`)
**Platform:** Windows only

Processes approved items from the deletion queue by moving files from production content folders to a dated trash staging folder (`_trash/YYYY-MM-DD/...`), preserving directory structure for potential restore.

**Options:** `--batch=N`, `--dry-run`
**Database:** `content_inventory.db` (`deletion_queue` table)

---

### Content Inventory Purge

**Key:** `content_inventory_purge`
**Script:** `tools/content-inventory-purge.php`
**Default schedule:** Sunday at 4am (`0 4 * * 0`)
**Platform:** Windows only

Permanently deletes files that have been in the trash staging folder for N days (default 30) and removes their records from the database. Cleans up empty directories left behind.

**Options:** `--days=N` (default 30), `--dry-run`
**Database:** `content_inventory.db` (`deletion_queue` table)

---

### SQLite Backup

**Key:** `sqlite_backup`
**Script:** `tools/sqlite-backup.php`
**Default schedule:** Daily at 1:15am (`15 1 * * *`)

Creates consistent SQLite backups using PHP's `SQLite3::backup()` API for all app-owned SQLite databases. The task verifies each produced backup with `PRAGMA integrity_check`, checks for critical tables, runs a restore probe into a temporary database, writes JSON manifests and status output, optionally mirrors verified backups to `SQLITE_BACKUP_MIRROR_DIR`, and then prunes old backups by retention bucket.

Default retention:

- daily: 14
- weekly: 8
- monthly: 12

Backups are stored under `storage/backups/sqlite/` by database and period (`daily`, `weekly`, `monthly`).

**Options:** `--dry-run`

---

### SQLite Backup Health Monitor

**Key:** `sqlite_backup_health`
**Script:** `tools/sqlite-backup-health.php`
**Default schedule:** Daily at 8pm (`0 20 * * *`)

Checks `storage/backups/sqlite/backup-status.json` and alerts active superusers through CHES if the most recent backup run failed or if no successful verified backup has completed within the configured threshold (`SQLITE_BACKUP_ALERT_AFTER_HOURS`, default 25). Repeated alerts for the same condition are de-duplicated to avoid hourly spam.

---

### Leave Digest

**Key:** `leave_digest`
**Script:** `tools/send_leave_digest.php`
**Default schedule:** Monday at 7am (`0 7 * * 1`)

Builds the weekly leave summary from leave and flex-schedule data, renders digest content, and triggers the `leave.weekly_digest` email event to the configured recipients.

**Options:** `--date=YYYY-MM-DD`, `--dry-run`
**Database:** `course_management.db`

---

### Daily Notification Digest

**Key:** `daily_notification_digest`
**Script:** `tools/process_daily_notification_digests.php`
**Default schedule:** Every minute (`* * * * *`)

Bundles pending `notification_digest_items` into one bundled email per opted-in person when the current clock matches `app_settings.digest_send_time` (default `16:30` local). Every minute the script runs silently and exits without work unless the gate matches (or `--force` is passed). When it does run, it groups each person's pending items by event type, renders the `daily-notification-digest` template, and queues one `email_queue` row per person. Staged items are marked `status = 'batched'` with `email_queue_id` set. See [Email Notifications](email-notifications.md#daily-digest-routing) for the routing decision and recipient-resolution rules.

**Options:** `--date=YYYY-MM-DD`, `--dry-run`, `--force` (bypass the time gate — used by the Run Now button on `/settings/email-notifications.php?tab=digest`)
**Database:** `course_management.db` (`notification_digest_items`, `email_queue`, `email_log`)
**Settings UI:** `/settings/email-notifications.php?tab=digest` (super only)

---

### Feedback and Publishing Tasks

| Key | Script | Behavior |
|-----|--------|----------|
| `page_feedback_push` | `tools/page-feedback-push.php` | Pushes new and changed LSApp threads, comments, attachments, and relationships to GitHub Issues |
| `page_feedback_pull` | `tools/page-feedback-pull.php` | Pulls issue status and comments back into linked LSApp threads |
| `page_feedback_repair` | `tools/page-feedback-repair.php` | Retries failed or inconsistent feedback synchronization |
| `page_feedback_auto_close` | `tools/page-feedback-auto-close.php` | Disables new feedback when the configured review window closes |
| `open_access_publish` | `tools/publish_open_access.php` | Rebuilds generated open-access course pages |
| `course_repo_conversion` | `tools/process_course_repo_conversions.php` | Processes legacy-folder conversions and delivery-model repository scaffolds |
| `content_index` | `tools/content-index.php` | Indexes scanned text files' content and links into the content inventory DB |
| `repo_index` | `tools/repo-index.php` | Enumerates org repos and indexes course-attached / tagged repos' content and links |
| `survey_course_sync` | `tools/survey-course-sync.php` | Adds pending surveys for Active courses' CHEFS form IDs |

The iCalendar publisher is documented separately under [Calendar Feed Publisher](#calendar-feed-publisher).

---

## Adding a New Task

Tasks are added through code, not the admin UI.

1. Create the CLI tool in `tools/` following the existing pattern (`enforceCliOnly()`, `--dry-run` support, output to stdout)
2. Add the task definition to `scheduledTaskRegistry()` in `includes/scheduler.php`
3. Add or update the seeded row in **both** `database/schema.sql` (the canonical seed that fresh installs rely on) and `tests/setup.sql`
4. Update the scheduler tests in `tests/Unit/ScheduledTasksTest.php`
5. If existing deployments need the row inserted immediately rather than waiting for scheduler sync, update the migration or run a one-time data fix

On the next scheduler run, `syncScheduledTaskDefinitions()` will insert missing trusted tasks into `scheduled_tasks` and refresh code-owned metadata such as label, command display string, platform, and sort order.

### Editing tasks

Trusted tasks can have their **schedule** changed through the admin UI. Enable/disable and Run Now are also available there.

Task keys, commands, platform ownership, and existence in the system are controlled in code.

### Running a task manually

From the admin UI, click **Run Now** on any task. The task runs in the background and records its results to the database — refresh the page to see the outcome.

From the command line:
```bash
php tools/run_task.php email_queue
php tools/run_task.php github_docs_sync
```

This runs the task synchronously, writes output to the per-task log file, and updates `last_run_at`, `last_exit_code`, `last_duration_seconds`, and `last_output` in the database.

If the key is not present in the trusted registry, the runner refuses to execute it.

## Development

During local development, start the scheduler loop in a second terminal alongside the PHP dev server:

```
Terminal 1: php -S localhost:8383 dev_router.php
Terminal 2: php tools/dev_scheduler.php
```

`dev_scheduler.php` runs the gateway every 60 seconds in the foreground, printing output to the terminal. Ctrl+C to stop.

## Monitoring

The admin UI at **Settings > Scheduled Tasks** shows last run status, duration, and exit code for each task. For deeper inspection:

- **Scheduler log:** `storage/sync/logs/scheduler.log` — one line per task per run
- **Per-task logs:** `storage/sync/logs/{task_key}.log` — full output of each run
- **Last output:** Viewable in the admin UI (expandable per task, stores last 4KB)

To verify the scheduler is running:
```bash
tail -20 storage/sync/logs/scheduler.log
```

## Cron Expression Reference

The scheduler supports standard 5-field cron expressions: `minute hour day-of-month month day-of-week`

| Expression | Meaning |
|------------|---------|
| `* * * * *` | Every minute |
| `*/15 * * * *` | Every 15 minutes |
| `0 * * * *` | Hourly (at minute 0) |
| `0 6 * * *` | Daily at 6:00 |
| `0 */6 * * *` | Every 6 hours |
| `0 9 * * 1` | Monday at 9:00 |
| `0 4 * * 0` | Sunday at 4:00 |
| `0 0 1 * *` | First of the month at midnight |

Supported syntax: `*` (any), `N` (exact value), `*/N` (step/interval), `N-M` (range), `N-M/S` (stepped range), and comma lists (e.g. `0 8 * * 1-5` runs at 08:00 on weekdays).
