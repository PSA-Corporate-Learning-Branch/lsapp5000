# Subsystem Inventory

**Last verified against code:** 2026-06-11

This page is the high-level systems map for LSApp. Use it to answer:

- what subsystems exist
- what access level they require
- which scheduled tasks are active
- which external integrations the app depends on

## Scheduled Tasks

Managed via the `scheduled_tasks` table and trusted task registry in `includes/scheduler.php`. Executed by `tools/run_scheduler.php`. Admin UI at `/settings/scheduler.php`.

| Task Key | Schedule | Platform | Description |
|----------|----------|----------|-------------|
| `email_queue` | Every minute | any | Process outbound notification email queue via CHES |
| `newsletter_email_queue` | Every minute | any | Process newsletter campaign email queue |
| `scheduled_campaigns` | Every 15 min | any | Fire due scheduled newsletter campaigns |
| `subscriber_audit` | Hourly | any | Verify newsletter subscribers against PSA demographic API |
| `people_audit` | 6 AM daily | any | Reconcile people records against PSA demographic API |
| `github_docs_sync` | Every 6 hours | any | Mirror markdown docs from GitHub into `github_docs` |
| `unassigned_reminder` | Monday 9 AM | any | Email leadership about unassigned course change requests |
| `content_folder_scan` | Every 5 minutes (fresh pass gated to ~2 AM) | windows | Scan production content folders into content inventory DB |
| `content_index` | Every 10 minutes | windows | Index scanned text files' content and links (search + dead-URL reports) |
| `repo_index` | Every 15 minutes | any | Enumerate org repos; index course-attached / `lsapp-index`-tagged repos |
| `content_inventory_trash` | 3 AM daily | windows | Move approved deletion queue items to trash staging |
| `content_inventory_purge` | 4 AM Sunday | windows | Permanently delete old trash items |
| `sqlite_backup` | 1:15 AM daily | any | Create verified SQLite backups |
| `sqlite_backup_health` | 8 PM daily | any | Alert if backup health is stale or failed |
| `leave_digest` | Monday 7 AM | any | Send weekly leave digest email |
| `daily_notification_digest` | Every minute | any | Bundle opted-in notifications into one per-person email at configurable send time (`app_settings.digest_send_time`) |
| `page_feedback_push` | Every 5 minutes | any | Push new or changed LSApp feedback to GitHub Issues |
| `page_feedback_pull` | Every 15 minutes | any | Pull linked GitHub issue state and comments into LSApp |
| `page_feedback_repair` | Every 2 hours | any | Retry failed feedback synchronization |
| `page_feedback_auto_close` | Every minute | any | Stop accepting feedback when the configured review window closes |
| `open_access_publish` | Every 30 minutes | any | Rebuild code-gated open-access course pages |
| `course_repo_conversion` | Every minute | any | Process legacy-folder conversions and delivery-model repo scaffolds |
| `ical_publish` | Every 5 minutes | any | Rebuild the public calendar-feed artifact |
| `survey_course_sync` | Hourly | any | Add a pending survey for each Active course's CHEFS form ID that has none |

## Sub-Applications

| Directory / Surface | Access Level | Description |
|---------------------|--------------|-------------|
| `audit/` | Admin (1) | Audit log viewer with filters by entity, actor, and date |
| `content-inventory/` | User (0) browse; Admin (1) assignments; Super (2) approvals | Filesystem inventory, recursive folders, duplicates, course-folder assignment, export, and cleanup workflow |
| `course-changes/` | User (0) | Course change request workflow with comments, files, links, and timeline |
| `documentation/` | User (0); writes depend on repository access | Searchable GitHub-synced docs browser and authoring interface |
| `settings/email-notifications.php` | Super (2) | Event-triggered email template editor, send log, CHES config, daily digest settings |
| `feedback/` | User (0), when enabled | Pinned feedback, triage board, thread detail, attachments, and GitHub Issues two-way sync |
| `learninghub/` | Partner auth | Partner-facing LearningHUB portal — production-matching template, course CRUD, contact access requests with async demographic API lookup |
| `links/` | Admin (1) | Link/category manager used for curated footer and utility links |
| `newsletters/` | Admin (1) | Newsletter and one-off campaign management with separate DB |
| `openaccess/` | Public, code-gated | Public course view protected by a shared access code |
| `open-access-code-manager.php` | Admin (1) | Rotate and restore the shared open-access code |
| `partners/` | User (0), admin actions for approval | Corporate partner request approval and partner management |
| `partners-development/` | User (0), admin writes | Development partner directory and CRUD workflow |
| `queries/` | Super (2) | Saved SQL queries with CSV/XLSX export |
| `resource-review/` | User (0) | Learning resource review workflow |
| `scheduling/` | User (0) / Admin (1) | Term-based tentative scheduling, confirmations, and assignment workflow |
| `settings/` | Super (2) | Integration settings, scheduler control, and backup status |
| `surveys/` | User (0) for viewing reports, Admin (1) for config/sync | CHEFS survey config, response sync, reporting, and CSV export |
| `sync/` | Super (2) | Course sync, enrolment sync, feed publishing, and sync history |
| `timeoff/` | User (0) | Leave calendar and personal leave entry |

## External Integrations

| Integration | Client File | Auth Method | Used By |
|-------------|-------------|-------------|---------|
| CHES Email API | `includes/ches_client.php` | OAuth2 client credentials | Notification queue, newsletter sends, reminders, backup alerts |
| PSA Demographic API | `includes/demographic_client.php` | `x-cdata-authtoken` | People audit, onboarding lookups, newsletter subscriber audit |
| GitHub REST API | `includes/github_client.php` | Bearer token (PAT) | Docs sync, page feedback, course repo scaffolding/conversion, publishing, repo stats |
| CHEFS Forms API | `surveys/sync.php` and newsletter sync flows | Basic auth / form credentials | Survey sync, newsletter subscriber sync |

All integrations are outbound. There are no inbound webhook receivers in the current architecture.

## Secondary Databases

| Database | File | Connection Helper | Purpose |
|----------|------|-------------------|---------|
| `newsletters.db` | `NEWSLETTER_DB_PATH` | `getNewsletterDb()` | Campaigns, subscriptions, newsletter queue, and audit history |
| `content_inventory.db` | `CONTENT_INVENTORY_DB_PATH` | `getContentInventoryDb()` | File inventory and deletion workflow data |
| `surveys.db` | `SURVEYS_DB_PATH` | `getSurveysDb()` | CHEFS survey config, responses, and sync history |

All delegate to `getSecondaryDb($name)` in `includes/secondary_db.php`.

## Important Standalone Root Pages

These are not subdirectories but matter operationally:

- `admin.php` — LST dashboard
- `curriculum-manager.php` — read-only curriculum health and workload dashboard
- `taxonomy.php?tab=completion_models` — completion-model definitions and repository-template settings (formerly the retired course_models_admin.php)
- `course_roles.php` — course-team role coverage and assignments
- `course_request.php` — new course request flow
- `requested_courses.php` — requested course review list
- `class-bulk-insert.php` — multi-date class creation
- `function-map.php` — function assignment UI
- `search.php` — global search
- `ical/feed.php` — public, token-gated ICS feed (NonSSO host; reads a pre-published artifact, no DB access); `documentation/ical-subscribe.php` — per-user subscription-token manager; `includes/ical_publish_service.php` — rebuilds the feed artifact
- `profile-image.php` — controlled profile image delivery

## CLI Tool Groups

### Scheduler control

- `tools/run_scheduler.php`
- `tools/run_task.php`
- `tools/dev_scheduler.php`

### Imports and sync

- `tools/import_csv_data.php`
- `tools/import_content_inventory_csv.php`
- `tools/import_surveys_legacy.php`
- `tools/import_change_requests.php`
- `tools/import_vacation_data.php`

### Inventory / content operations

- `tools/content-folder-scan.php`
- `tools/content-inventory-trash.php`
- `tools/content-inventory-purge.php`

### Email and notification operations

- `tools/process_email_queue.php`
- `newsletters/process_email_queue.php`
- `tools/process-scheduled-campaigns.php`
- `tools/newsletter-subscriber-audit.php`
- `tools/send_leave_digest.php`
- `tools/process_daily_notification_digests.php`
- `tools/unassigned-changes-reminder.php`

### Feedback and publishing

- `tools/page-feedback-push.php`
- `tools/page-feedback-pull.php`
- `tools/page-feedback-repair.php`
- `tools/page-feedback-auto-close.php`
- `tools/publish_open_access.php`
- `tools/process_course_repo_conversions.php`
- `tools/publish_ical_feeds.php`

### Backups and health

- `tools/sqlite-backup.php`
- `tools/sqlite-backup-health.php`

### Migrations

- `tools/migrate_*.php`

## Related

- [Administrator Guide](../guides/administrator-guide.md)
- [Scheduled Tasks](scheduled-tasks.md)
- [Database Schema](schema.md)
