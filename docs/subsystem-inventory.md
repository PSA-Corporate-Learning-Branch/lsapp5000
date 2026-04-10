# Subsystem Inventory

**Last updated:** 2026-04-09

## Scheduled Tasks

Managed via `scheduled_tasks` table. Executed by `tools/run_scheduler.php`. Admin UI at `/settings/scheduler.php`.

| Task Key | Schedule | Platform | Description |
|----------|----------|----------|-------------|
| `email_queue` | Every minute | any | Process outbound email queue via CHES API (batch=30) |
| `newsletter_email_queue` | Every minute | any | Process newsletter-specific email queue |
| `scheduled_campaigns` | Every 15 min | any | Send scheduled newsletter campaigns, create next recurrences |
| `subscriber_audit` | Hourly | any | Verify newsletter subscribers against PSA demographic API |
| `people_audit` | 6 AM daily | any | Reconcile people records against PSA demographic API |
| `github_docs_sync` | Every 6 hours | any | Mirror markdown docs from GitHub repo (SHA-based change detection) |
| `unassigned_reminder` | Monday 9 AM | any | Email leadership with unassigned course change requests |
| `content_folder_scan` | 2 AM daily | windows | Scan production `/Learning` folder into content inventory DB |
| `content_inventory_trash` | 3 AM daily | windows | Move approved deletion queue items to trash folder |
| `content_inventory_purge` | 4 AM Sunday | windows | Permanently delete files in trash older than 30 days |

## Sub-Applications

| Directory | Auth Level | Description |
|-----------|-----------|-------------|
| `api/` | Bearer token + session | REST API — 23+ endpoints with rate limiting |
| `audit/` | Admin (1) | Audit log viewer with entity/actor/date filtering |
| `content-inventory/` | Super (2) | Production file inventory, soft-delete pipeline (own SQLite DB) |
| `course-changes/` | User (0) | Course change request wizard with categories, comments, timeline |
| `documentation/` | User (0) | GitHub docs mirror with FTS search and Parsedown rendering |
| `emails/` | Admin (1) | Email template management and send log viewer |
| `learninghub/` | Partner auth | Partner portal for LearningHUB course management (own header/footer) |
| `links/` | Admin (1) | Footer link manager — hierarchical categories with CRUD |
| `newsletters/` | Admin (1) | Campaign management, subscriber audit, re-confirmation (own SQLite DB) |
| `openaccess/` | Public (code-gated) | Public course pages gated by shared access codes |
| `partners/` | User (0) | Partner approval workflow with email notifications |
| `partners-development/` | Admin (1) | Development partners CRUD |
| `queries/` | Super (2) | Saved SQL query editor/runner with CSV/XLSX export |
| `resource-review/` | User (0) | Learning resource alignment reviews (own header/footer) |
| `scheduling/` | Admin (1) / User (0) | Tentative class scheduling — term-based planning (draft→open→finalized→submitted), recurring series (weekly/biweekly/monthly/daily), facilitator/tech/onboard assignments with confirmation workflow, tech workload tracking, course scheduling config, submit-to-operations bridge |
| `settings/` | Super (2) | Settings hub — CHES, demographic API, GitHub, scheduler, and backup status |
| `surveys/` | Admin (1) | CHEFS form integration — sync questions and responses |
| `sync/` | Super (2) | Data sync dashboard — ELM/PeopleSoft imports, JSON feed publish |

## External Integrations

| Integration | Client File | Auth Method | Used By |
|-------------|-------------|-------------|---------|
| **CHES Email API** | `includes/ches_client.php` | OAuth2 client credentials | Email queue processors, campaign sends, reminders |
| **PSA Demographic API** | `includes/demographic_client.php` | Token (`x-cdata-authtoken`) | People audit, subscriber audit, onboarding |
| **GitHub REST API** | `includes/github_client.php` | Bearer token (PAT) | Docs sync, repo stats, org info |
| **CHEFS Forms API** | `surveys/sync.php` | Basic auth (form_id:secret) | Survey question/response sync |

All integrations are outbound (app queries external APIs). No inbound webhooks.

## Secondary Databases

| Database | File | Connection Helper | Purpose |
|----------|------|-------------------|---------|
| `newsletters.db` | `NEWSLETTER_DB_PATH` | `getNewsletterDb()` | Campaign, subscriber, and send data — separate to avoid lock contention with email queue |
| `content_inventory.db` | `CONTENT_INVENTORY_DB_PATH` | `getContentInventoryDb()` | File metadata (260k+ rows) — separate to avoid audit trigger overhead |
| `surveys.db` | `SURVEYS_DB_PATH` | `getSurveysDb()` | CHEFS form responses — separate to avoid write lock during bulk syncs |

All delegate to `getSecondaryDb($name)` in `includes/secondary_db.php`.

## CLI Tools

### Scheduled (run by scheduler)
See Scheduled Tasks table above.

### Scheduler Management
- `tools/run_scheduler.php` — Unified cron entry point, runs due tasks
- `tools/run_task.php` — Run a single task by key (used by admin "Run Now")
- `tools/dev_scheduler.php` — Development loop (60s interval, foreground)

### Import / Migration
- `tools/import_csv_data.php` — Main CSV/JSON importer for initial database seeding
- `tools/import_content_inventory_csv.php` — Content inventory CSV import
- `tools/import_change_requests.php` — Course change requests from JSON
- `tools/import_surveys_legacy.php` — Legacy survey data from JSON
- `tools/course_link_migration.php` — Normalize legacy course columns into courses_links
- `tools/migrate_*.php` — Various one-time migration scripts

### Database
- `tools/setup_fts.php` — Create FTS5 virtual table for course search
- `tools/admin_wipe_database.php` — Web interface for full database wipe (super-only)

### Development / Testing
- `tools/auth_test.php` — Test authentication with `?test_user=IDIR`
- `tools/clear_session.php` — Force-clear session
- `tools/color-test.php` — Bootstrap color palette test page
