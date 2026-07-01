# Migration & Tools Runbook

All scripts are in the `tools/` directory and are CLI-only (enforced by `runtime_guard.php`).

## Fresh Setup

For a new installation, `scripts/setup.sh` handles everything: creates the database from `database/schema.sql`, imports seed data, and runs the taxonomy normalization. No individual migrations needed.

## Migration Scripts

Migrations are idempotent — safe to run multiple times. Each checks whether its changes already exist before applying them. Run in roughly the order listed below when upgrading an existing database.

### Core Schema Migrations

These add columns and tables to the main database. Order matters where noted.

| Script | Purpose | Dependencies |
|--------|---------|-------------|
| `migrate_audit_log.php` | Creates `audit_log` table and triggers on all business tables | Run first — other migrations depend on triggers |
| `migrate_people_audit_columns.php` | Adds `last_audited_at` and `audit_flag` to people | |
| `migrate_people_org_columns.php` | Adds `level1_program` and `level2_division` to people | |
| `migrate_people_jobcode.php` | Adds `jobcode_desc` to people | |
| `migrate_people_names.php` | Adds `first_name` and `last_name` to people | |
| `migrate_people_guid.php` | Adds `GUID` to people | |
| `migrate_people_preferred_name.php` | Adds `preferred_name` to people. Updates people audit triggers. | |
| `migrate_profile_image.php` | Adds `profile_image` to people. Updates people audit triggers. Creates `storage/uploads/profile-images/`. | |
| `migrate_team_branches.php` | Adds `level3_branch` and `parent_team_id` to teams, `level3_branch` to people. Populates team branch mappings. | |
| `migrate_team_description.php` | Adds `description` to teams. Updates teams audit triggers. | |
| `migrate_taxonomy_descriptions.php` | Adds `description` column to topics, audiences, delivery_methods. Populates baseline descriptions. | |
| `migrate_taxonomy_triggers.php` | Adds audit triggers for topics, audiences, delivery_methods. | After taxonomy tables exist |
| `migrate_normalize_lookups.php` | Backfills `topic_id`, `audience_id`, `delivery_method_id` from legacy text columns. | After taxonomy tables are populated |
| `migrate_contractor_org.php` | Adds `contractor_org` column to people. Recreates people audit triggers. | |
| `migrate_role_level.php` | Adds `role_level` column to people for RBAC. Backfills from legacy `Super` column. Updates people audit triggers. | |
| `migrate_update_audit_triggers.php` | Updates audit triggers for people and teams to include newer columns. | Run after all column additions |

### Feature Migrations

Each creates tables for a specific feature. Independent of each other unless noted.

| Script | Purpose | Dependencies |
|--------|---------|-------------|
| `migrate_access_requests.php` | Creates `access_requests` table for onboarding. Generates encryption key if missing. | Needs `LSAPP_ENCRYPTION_KEY` env var |
| `migrate_email_tables.php` | Creates `email_templates` and `email_log` tables. Seeds default templates. | |
| `migrate_onboarding_email_templates.php` | Seeds initial email templates for onboarding events. | After `migrate_email_tables.php` |
| `migrate_onboarding_emails_v2.php` | Enriches onboarding templates with LSApp/CLB descriptions. Creates "Learning Branch Onboarding" function. Routes admin notifications to that function. | After `migrate_onboarding_email_templates.php` |
| `migrate_change_request_github.php` | Adds `github_issue_number` and `github_issue_url` to `courses_changes` for GitHub issue tracking. | |
| `migrate_legacy_content_folder.php` | Adds `legacy_content_folder` to `courses` for linking to production /Learning folder content inventory. | |
| `migrate_audit_triggers_categories_timeline.php` | Adds audit triggers for `courses_changes_categories` and timeline tables. | After course changes tables exist |
| `migrate_resource_reviews.php` | Creates `resource_reviews` table. Imports legacy JSON reviews from `legacy-data/reviews/`. | |
| `migrate_saved_queries.php` | Creates `saved_queries` table with audit triggers. Adds attachment columns to newsletter DB. | |
| `migrate_api_tokens.php` | Creates `api_tokens` and `api_rate_limits` tables for API auth. | |
| `migrate_course_team_roles.php` | Creates `course_team_roles` table with importance levels. Seeds default roles. Normalizes existing `courses_people.Role` values. | |
| `migrate_links.php` | Creates `link_categories` and `links` tables for the Link Manager. Creates audit triggers for both tables. | |
| `migrate_course_repo_publish.php` | Adds `repo_publish_target` / `repo_published_at` / `repo_published_ref` to `courses` and recreates the courses audit triggers. Backs [Course Repo Publishing](../guides/course-repo-publishing.md). | |
| `migrate_course_repo_conversions.php` | Creates the `course_repo_conversion_jobs` queue table, registers the `course_repo_conversion` scheduled task, and seeds the `course.repo.converted` / `course.repo.conversion_failed` email templates. Backs the legacy-folder→repo conversion in [Course Repo Publishing](../guides/course-repo-publishing.md). | After `migrate_course_repo_publish.php` |
| `migrate_calendar_tokens.php` | Creates the `calendar_tokens` table (per-user, sha256-hashed, revocable iCal feed tokens) with its indexes and audit triggers (the trigger column list deliberately excludes `token_hash`). Idempotent; no backfill. Backs [iCal Subscriptions](../guides/calendar.md#icalendar-subscriptions). | |
| `migrate_normalize_class_times.php` | One-time data migration: normalizes legacy free-text `classes.start_time` / `classes.end_time` to canonical 24-hour `HH:MM` (junk → NULL) and regenerates the `classes.times` display string. Only rewrites changed rows. Supports `--dry-run`. | |
| `migrate_scheduling.php` | Creates `scheduling_terms`, `scheduling_classes`, `scheduling_assignments`, and `course_scheduling_config` tables with indexes and audit triggers. Handles `series_id`, `tech_type`, `tech_hours` columns via ALTER TABLE fallback for re-runs. | |
| `import_scheduling_config.php` | Seeds `course_scheduling_config` from `import-data/course_scheduling_config.json`. Upserts (INSERT OR REPLACE), safe to re-run. | After `migrate_scheduling.php` |
| `migrate_vacation.php` | Creates `leave_types`, `leave_entries`, `holiday_calendar` tables with indexes, seed data (7 leave types, BC holidays 2025-2027), and audit triggers. | |
| `migrate_flex_schedule.php` | Adds `flex_schedule` column to people. Rebuilds people audit triggers. Removes ETO leave type and imported EDO entries. | After `migrate_vacation.php` |
| `migrate_notification_digest_add_preference.php` | Adds `people.email_notification_mode` column (`instant` / `daily_digest`). Rebuilds people audit triggers to include the new column. | |
| `migrate_notification_digest_add_template_flag.php` | Adds `email_templates.allow_daily_digest` column. Rebuilds its audit triggers. Expands `email_log.status` CHECK to include `deferred`. Seeds the initial digest allowlist. | After email tables exist |
| `migrate_notification_digest_items_table.php` | Creates `notification_digest_items` staging table with indexes. | |
| `migrate_notification_digest_template.php` | Seeds the `daily-notification-digest` email template and registers the `daily_notification_digest` scheduled task (forces schedule to `* * * * *`). | After the three migrations above |
| `import_vacation_data.php` | Parses vacation spreadsheet xlsx and imports future leave entries. Use `--dry-run` to preview, `--seed-file` to write `import-data/vacation_seed.sql`. | After `migrate_vacation.php` |
| `import_vacation_seed.php` | Loads `import-data/vacation_seed.sql` into the database. Called by `setup.sh` for persistence across DB resets. | After `migrate_vacation.php` |

### Separate Database Migrations

These operate on their own SQLite databases, not the main one.

| Script | Purpose | Database |
|--------|---------|----------|
| `migrate_newsletter_db.php` | Creates newsletter database schema (newsletters, subscriptions, email_campaigns, email_queue, etc.) | `newsletters.db` |
| `migrate_newsletter_templates.php` | Adds newsletter email templates and feature images | `newsletters.db` |
| `migrate_newsletter_type.php` | Adds `type` column to newsletters table | `newsletters.db` |
| `migrate_newsletter_subscriber_audit.php` | Adds `last_audited_at` and `audit_flag` to subscriptions | `newsletters.db` |
| `migrate_scheduled_campaigns.php` | Adds scheduling columns to email_campaigns (scheduled_for, frequency, day, time) | `newsletters.db` |
| `migrate_learning_inventory.php` | Creates content inventory database (files, scan_runs, summaries) | `content_inventory.db` |
| `migrate_learning_inventory_deletion_queue.php` | Adds `deletion_queue` table and `queue_status` column | `content_inventory.db` |
| `migrate_content_inventory_source.php` | Adds `source` column to files/scan_runs/deletion_queue; rebuilds summaries with a source dimension | `content_inventory.db` |
| `migrate_content_inventory_resumable.php` | Adds `scan_dirs` worklist, `scan_runs.phase`, and `idx_files_source_scan` for the resumable scanner; sets the `content_folder_scan` cadence to every 5 min (guarded) | `content_inventory.db` + main DB |

### Full-Text Search

| Script | Purpose |
|--------|---------|
| `setup_fts.php` | Creates `courses_fts` FTS5 virtual table and insert/update/delete triggers. Populates the index from existing courses. |

Run after the courses table is populated. Safe to re-run — drops and recreates the FTS table.

## Data Import Scripts

| Script | Purpose | When to Use |
|--------|---------|-------------|
| `clean_and_import.php` | Imports CSV and JSON seed data into an empty database. Called by `setup.sh`. | Fresh setup only |
| `import_csv_data.php` | Main import: CSV data, function descriptions from `functions.json`, team associations from `functions_teams.json`, and course change requests | After database reset or re-import |
| `import_change_requests.php` | Imports course change requests from JSON files in `legacy-data/` (called by `import_csv_data.php`) | Automatic — included in standard import |
| `import_content_inventory_csv.php` | Seeds the content inventory database from a PowerShell-generated CSV | Initial content inventory setup |

**Important:** After any database re-import (e.g. after running `seed-lighthouse-data.php` for screenshots), run `php tools/import_csv_data.php` to restore all data including function descriptions, team associations, and change requests. Then run `php tools/migrate_role_level.php` to restore role levels from the legacy `Super` column.

## Operational Tools

These run on a schedule or on-demand for ongoing maintenance.

| Script | Purpose | Typical Schedule |
|--------|---------|-----------------|
| `people-audit.php` | Syncs people records against demographic API. See [People Audit](../reference/people-audit.md). | Daily cron |
| `newsletter-subscriber-audit.php` | Verifies newsletter subscriber emails against demographic API. | Hourly cron |
| `content-folder-scan.php` | Scans production /Learning folder and updates inventory database. | Nightly (Windows Task Scheduler) |
| `content-inventory-trash.php` | Moves approved deletion queue items to trash folder. | Daily (Windows Task Scheduler) |
| `content-inventory-purge.php` | Permanently deletes files in trash older than N days. | Weekly (Windows Task Scheduler) |

## Utility Scripts

| Script | Purpose |
|--------|---------|
| `wipe_database.php` | Drops all data and recreates empty tables. **Destructive** — development/testing only. |

## Running a Migration

All migrations follow the same pattern:

```bash
cd /path/to/lsapp5000
php tools/migrate_something.php
```

Output shows what was created or skipped (if already applied). Example:

```
Adding profile_image column to people...
Updating people audit triggers...
Created directory: storage/uploads/profile-images

Migration complete.
```

No rollback mechanism — migrations only add columns, tables, and triggers. SQLite `ALTER TABLE ADD COLUMN` is non-destructive. If a migration fails midway, re-running it will skip completed steps and retry the rest.
