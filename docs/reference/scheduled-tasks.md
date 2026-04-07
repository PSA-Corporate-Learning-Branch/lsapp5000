# Scheduled Tasks Index

Every CLI tool designed for automated execution via cron (Linux) or Windows Task Scheduler. All scripts live in the `tools/` directory, support `--dry-run` for previewing without side effects, and log to `storage/sync/logs/`.

## Quick Reference

| Schedule | Script | Purpose |
|----------|--------|---------|
| Every minute | `process_email_queue.php` | Send queued emails via CHES |
| Every 5-15 min | `process-scheduled-campaigns.php` | Fire due newsletter campaigns |
| Hourly | `newsletter-subscriber-audit.php` | Verify subscriber emails against PSA API |
| Daily | `people-audit.php` | Reconcile people records against PSA API |
| Every 6 hours | `github-docs-sync.php` | Mirror docs/ from GitHub into database |
| Weekly (Mon 9am) | `unassigned-changes-reminder.php` | Email leadership about unassigned change requests |
| Nightly | `content-folder-scan.php` | Scan production content folders into inventory DB |
| Nightly | `content-inventory-trash.php` | Move approved deletions to trash staging folder |
| Weekly | `content-inventory-purge.php` | Permanently delete files in trash 30+ days |

---

## Email Queue Processor

**Script:** `tools/process_email_queue.php`
**Schedule:** Every minute
**Platform:** Linux (cron)

Sends queued outbound emails via the CHES API, respecting the rate limit of 30 emails/minute. Retries failures up to `max_attempts` (default 3). Stops immediately on HTTP 429 responses.

```
* * * * * cd /path/to/lsapp5000 && php tools/process_email_queue.php >> storage/sync/logs/email-queue.log 2>&1
```

**Options:**
- `--batch=N` — override batch size (default 30)
- `--dry-run` — preview without sending

---

## Scheduled Campaign Processor

**Script:** `tools/process-scheduled-campaigns.php`
**Schedule:** Every 5-15 minutes
**Platform:** Linux (cron)

Checks for newsletter campaigns with a `scheduled_for` datetime that has passed, queues the emails for delivery, then the email queue processor handles actual sending. For recurring campaigns (weekly, biweekly, monthly), automatically creates the next occurrence.

```
*/15 * * * * cd /path/to/lsapp5000 && php tools/process-scheduled-campaigns.php >> storage/sync/logs/scheduled-campaigns.log 2>&1
```

**Options:**
- `--dry-run` — preview what would be processed without sending

**Database:** `newsletters.db` (`email_campaigns` table)

---

## Newsletter Subscriber Audit

**Script:** `tools/newsletter-subscriber-audit.php`
**Schedule:** Hourly
**Platform:** Linux (cron)

Verifies that newsletter subscriber email addresses belong to active government employees by querying the PSA demographic API. Only audits `@gov.bc.ca` addresses on type='newsletter' lists. Subscribers not found or with inactive EMPL_STATUS are automatically unsubscribed and flagged.

At 15 emails/hour, a list of 5,000 subscribers is fully audited in ~14 days.

```
0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1
```

**Options:**
- `--batch=N` — emails per run (default 15)
- `--delay=N` — seconds between API requests (default 0.3)
- `--stale-days=N` — re-audit interval (default 30)
- `--dry-run` — preview without changes

**Database:** `newsletters.db` (`subscriptions` table: `last_audited_at`, `audit_flag`)

---

## People Audit

**Script:** `tools/people-audit.php`
**Schedule:** Daily (e.g., 6am)
**Platform:** Linux (cron)

Reconciles people records against the PSA demographic API (`Datamart_ELM_peoplesoft_employee_demographic`). Updates name, email, title, phone, team assignment, and EMPL_STATUS. People with `contractor_org` set are skipped (not government employees). People not found are flagged `audit_flag = 'not_found'`; unexpected EMPL_STATUS values are flagged as `empl_status_<value>`.

At 10 people/day, a team of 300 is fully audited every 30 days.

```
0 6 * * * cd /path/to/lsapp5000 && php tools/people-audit.php >> storage/sync/logs/people-audit.log 2>&1
```

**Options:**
- `--batch=N` — people per run (default 10)
- `--delay=N` — seconds between API requests (default 1.5)
- `--stale-days=N` — re-audit interval (default 30)
- `--dry-run` — preview without writing changes

**Requires:** PSA demographic API credentials configured in Settings.

---

## GitHub Documentation Sync

**Script:** `tools/github-docs-sync.php`
**Schedule:** Every 6 hours
**Platform:** Linux (cron)

Mirrors markdown files from the repository's `docs/` directory into the `github_docs` table via the GitHub API. Uses SHA-based change detection to skip unchanged files, upserts content, and rebuilds the FTS5 index for full-text search in the documentation hub.

```
0 */6 * * * cd /path/to/lsapp5000 && php tools/github-docs-sync.php >> storage/sync/logs/github-docs-sync.log 2>&1
```

**Options:**
- `--force` — re-fetch all files regardless of SHA
- `--delay=N` — seconds between API requests (default 0.5)
- `--dry-run` — preview without writing changes

**Requires:** GitHub API credentials configured in Settings.

---

## Unassigned Change Request Reminder

**Script:** `tools/unassigned-changes-reminder.php`
**Schedule:** Weekly (Monday 9am)
**Platform:** Linux (cron)

Sends an email to leadership (superusers) listing all open course change requests that have no assignee. Supports the workflow where the Learning Support Team creates requests and leadership reviews the backlog weekly.

```
0 9 * * 1 cd /path/to/lsapp5000 && php tools/unassigned-changes-reminder.php >> storage/sync/logs/unassigned-reminder.log 2>&1
```

**Options:**
- `--dry-run` — preview without sending

---

## Content Folder Scanner

**Script:** `tools/content-folder-scan.php`
**Schedule:** Nightly
**Platform:** Windows (Task Scheduler)

Scans the production `/Learning` folder (48GB, 260,000+ files) on the KEPLER Windows server and stores file metadata in the content inventory database. Supports incremental (default) and full re-scan modes. Skips files already in the deletion pipeline. Rebuilds summary tables after each run.

```
php C:\path\to\lsapp5000\tools\content-folder-scan.php >> C:\path\to\storage\sync\logs\content-scan.log 2>&1
```

**Options:**
- `--source=learning|public` — which content folder to scan (default `learning`)
- `--full` — full re-scan instead of incremental
- `--scan-root=PATH` — override the scan root directory
- `--batch=N` — commit every N files (default 1000)
- `--delay=N` — milliseconds between batches (default 50)
- `--dry-run` — preview without changes

**Database:** `content_inventory.db`

---

## Content Inventory Trash Mover

**Script:** `tools/content-inventory-trash.php`
**Schedule:** Nightly (after scanner)
**Platform:** Windows (Task Scheduler)

Processes approved items from the deletion queue by moving files from production content folders to a dated trash staging folder (`_trash/YYYY-MM-DD/...`), preserving directory structure for potential restore. Handles same-volume `rename()` with cross-volume `copy()`+`unlink()` fallback.

```
php C:\path\to\lsapp5000\tools\content-inventory-trash.php >> C:\path\to\storage\sync\logs\content-trash.log 2>&1
```

**Options:**
- `--batch=N` — limit to N items per run
- `--dry-run` — preview without moving files

**Database:** `content_inventory.db` (`deletion_queue` table)

---

## Content Inventory Purge

**Script:** `tools/content-inventory-purge.php`
**Schedule:** Weekly
**Platform:** Windows (Task Scheduler)

Permanently deletes files that have been in the trash staging folder for N days (default 30) and removes their records from the database. Cleans up empty directories left behind.

```
php C:\path\to\lsapp5000\tools\content-inventory-purge.php >> C:\path\to\storage\sync\logs\content-purge.log 2>&1
```

**Options:**
- `--days=N` — retention period in days (default 30)
- `--dry-run` — preview without deleting

**Database:** `content_inventory.db` (`deletion_queue` table)

---

## Environment Notes

### Linux (cron)

All Linux cron jobs use the pattern:
```
SCHEDULE cd /path/to/lsapp5000 && php tools/SCRIPT.php >> storage/sync/logs/LOGFILE.log 2>&1
```

The `STORAGE_DIR` environment variable can be set if the storage directory is outside the project root.

### Windows (Task Scheduler)

Content inventory tools run on the KEPLER Windows server where the production content folders are accessible. Use Windows Task Scheduler with:
- **Program:** `php`
- **Arguments:** `C:\path\to\lsapp5000\tools\SCRIPT.php`
- **Start in:** `C:\path\to\lsapp5000`

### Monitoring

All scripts write timestamped output to their log files. Errors are written to stderr (captured by `2>&1`). Scripts exit with code 0 on success, non-zero on failure.

To verify a script is running on schedule, check the log file modification time or tail the last few lines:
```bash
tail -20 storage/sync/logs/people-audit.log
```
