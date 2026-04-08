# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a PHP-based course management system that uses SQLite as its database. The application manages courses, classes, venues, and people associated with educational programs.

## Tech Stack

- **Backend**: PHP 8.4
- **Database**: SQLite 3.43
- **Frontend**: HTML, CSS, **progressively enhanced** vanilla JavaScript that **gracefully degrades**. [htmx 2.0](assets/vendor/htmx/) for in-place partial updates (tab switching, form submissions) with full no-JS fallback.
- **Server**: PHP built-in server or Apache/Nginx with PHP support

## Commands

### Database Setup
```bash
# Initial setup - creates storage directory, database, and imports CSV data
./scripts/setup.sh

# Manual database access (database is in storage/ directory)
sqlite3 storage/course_management.db

# Import CSV data manually
php tools/import_csv_data.php

# For production, set storage path via environment variable:
STORAGE_DIR=/var/www/data/lsapp/ ./scripts/setup.sh
```

### Development Server
```bash
# Start PHP development server (via dev router)
php -S localhost:8383 dev_router.php

# In a second terminal, start the task scheduler loop
php tools/dev_scheduler.php

# Override the authenticated user (defaults to IDIR\ahaggett)
DEV_USER="IDIR\otheruser" php -S localhost:8383 dev_router.php

# Or use your local web server (Apache/Nginx)
# Place files in your web server's document root
```

## Architecture

The application follows a traditional PHP architecture with direct database queries:

### Core Components

1. **Configuration** (`includes/config.php`): Defines storage paths; override with `config.local.php` in root
2. **Database Layer** (`includes/db_connection.php`): PDO connection to SQLite database
3. **Authentication** (`includes/auth.php`): User authentication, RBAC (role-based access control), CSRF protection, and onboarding redirect
4. **App Settings** (`includes/app_settings.php`): Encrypted key-value settings stored in `app_settings` table (libsodium)
5. **Demographic API Client** (`includes/demographic_client.php`): Queries PSA Analytics API for employee data during onboarding, auditing, and team assignment
6. **Data Import** (`tools/import_csv_data.php`): Single entry point for importing all legacy data (CSV, JSON, course change requests, resource reviews). Delegates to `clean_and_import.php` which handles encoding detection and character normalization.
7. **UI Pages**: Individual PHP files in root for different views:
   - `index.php`: Dashboard — people/teams/functions/collaborators widget cards, enlarged search bar, classes (upcoming/recent/enrolment chart), courses, partners, platforms, top 5 facilitators and administrators leaderboards. Executive Director displayed prominently above teams.
   - `courses.php`: Browse and search courses with sidebar filters (topic, audience, delivery, partner, platform)
   - `course.php`: View individual course details (sidebar with action buttons, team, platform, repo, content folder, history person cards; 66/33 split for notes; delivery/topic/audience widget cards; keywords link to catalog; EasyMDE on notes; request notes with truncation; htmx partial updates for team/notes/links and class tab switching)
   - `course_edit.php`: Edit course information
   - `course_request.php`: Request a new course
   - `requested_courses.php`: List courses in "Requested" status
   - `classes.php`: Browse/filter all classes with Upcoming/Past/Calendar tabs (htmx tab switching)
   - `classes-ical.php`: iCalendar (RFC 5545) feed for class subscriptions — firehose, per-course (?course_id=), per-team (?team=). No auth required.
   - `class.php`: View class details with enrolment breakdown, facilitator/admin management, requested/modified person cards
   - `class_edit.php`: Edit class information (admin)
   - `class-bulk-insert.php`: Bulk insert new class dates for a course
   - `upcoming_classes.php`: List upcoming classes
   - `people.php`: Browse staff/instructors with batch audit button, leadership table split, sortable columns
   - `person.php`: View person details with sidebar + 33/66 split profile card layout, audit and team assignment, facilitated classes with Upcoming/Past/Calendar tabs (htmx tab switching)
   - `profile-image.php`: Serves profile images from storage directory
   - `person_edit.php`: Edit person information
   - `venues.php`: Browse training venues
   - `venue.php`: View venue details and associated classes
   - `teams.php`: View team membership and hierarchy (50/50 people/functions columns, directors featured, ED pulled out above teams)
   - `teams_admin.php`: Create and manage teams (admin)
   - `taxonomy.php`: Manage topics, audiences, delivery methods, and platforms (admin)
   - `function-map.php`: Organizational functions — assign people to functional roles
   - `function-graph.php`: Interactive SVG graph visualization of functions by category with team-connection highlighting, zoom/pan, and keyboard accessibility
   - `course_team_roles_admin.php`: Manage course team roles (admin) — CRUD with importance levels and warnings
   - `search.php`: Global full-text search (FTS5) across courses, people, and classes
   - `course_roles.php`: Course team roles dashboard showing people by role across courses
   - `partner_view.php`: View learning partner details with associated courses
   - `open-access-code-manager.php`: Manage shared access codes for open-access courses (admin)
   - `admin.php`: Admin dashboard — requested classes, pending changes, unassigned classes
   - `onboarding.php`: New user onboarding and access request flow
   - `requests.php`: Service requests routing (course changes, class bulk insert)
   - `bythenumbers.php`: Presentation-style analytics dashboard with scroll-snap slides
   - `documentation/`: Documentation hub — browsable directory UI backed by local SQLite mirror of GitHub `docs/`, full-text search, Parsedown rendering
   - `documentation/index.php`: Documentation hub with directory browsing (`?dir=`), breadcrumbs, FTS search (`?q=`), and static guide cards
   - `documentation/github-doc.php`: Markdown document viewer — reads from `github_docs` table, Parsedown rendering, image/link rewriting
   - `documentation/github-image.php`: Image proxy for GitHub-hosted documentation images (file-cached, 24h TTL)
   - `documentation/snowplow.php`: Snowplow/GDX Analytics information page (moved from root)
   - `documentation/video-embedding-guide.php`: Help page for embedding videos (moved from root)
   - `documentation/ical-subscribe.php`: User guide for subscribing to iCalendar class feeds
8. **Sub-Applications** (standalone directories with own auth/header/footer):
   - `resource-review/`: Learning resource alignment reviews against BCPS learning principles
   - `learninghub/`: Partner portal for LearningHUB course management
   - `course-changes/`: Course change request workflow (categories, comments, files, timeline)
   - `emails/`: Email template management and send log viewer
   - `newsletters/`: Newsletter/campaign management (separate SQLite database: `newsletters.db`)
   - `settings/`: Settings hub — demographic API, CHES email, and GitHub API configuration
   - `partners-development/`: Development partners CRUD (distinct from LearningHUB partners)
   - `sync/`: Sync dashboard, file upload, history, and log viewer
   - `audit/`: Audit log viewer with entity/actor/date filtering
   - `content-inventory/`: Production /Learning folder inventory, file browser, and soft-delete pipeline (separate SQLite database: `content_inventory.db`)
   - `queries/`: Saved SQL query editor, runner, and CSV exporter with newsletter attachment integration (superadmin only)
   - `links/`: Footer link manager — categories, subcategories, and links with CRUD admin and arrow-based sorting
   - `documentation/`: Documentation hub — browsable directory UI, FTS search, GitHub docs mirror, guides (kepler, snowplow, video embedding, iCal subscribe)
   - `api/`: REST API with bearer token authentication, rate limiting, and 23+ endpoints for courses, classes, people, and partners
   - `openaccess/`: Public-facing course pages gated by shared access codes
   - `partners/`: Partner approval and management workflow with email notifications
9. **Helper Libraries** (`includes/`):
   - `audit_service.php`: Audit logging service
   - `ches_client.php`: CHES email service client
   - `email_service.php`: Email sending, template rendering, and queue helpers (`queueEmail`, `processEmailQueue`)
   - `easymde.php`: EasyMDE markdown editor integration (opt-in per page)
   - `helpers.php`: Utility functions auto-loaded via config — `classLocation()` (resolve venue vs platform from WebinarLink), `shortName()` (first name + last initial)
   - `github_client.php`: GitHub API client for repository stats, docs sync, and org info (credentials encrypted in app_settings)
   - `newsletter_db.php`: Separate PDO connection to the newsletter SQLite database
   - `Parsedown.php`: Markdown parsing library for notes, docs, and review rendering
   - `XlsxWriter.php` / `XlsxSheet.php`: Zero-dependency XLSX export
   - `content_inventory_db.php`: Content inventory database connection (separate SQLite DB)
   - `runtime_guard.php`: CLI-only enforcement for backend scripts
   - `text_sanitizer.php`: Normalizes Word/Outlook paste artifacts (smart quotes, em dashes, zero-width chars, non-breaking spaces)

### Database Schema

The SQLite database contains the following main tables:

**Core entities:**
- `people`: Staff and instructors (includes `role_level` for RBAC permissions, `contractor_org` for TES contractors, `audit_flag` for EMPL_STATUS detection)
- `venues`: Training locations
- `courses`: Course definitions with LearningHUB and taxonomy fields, `repository_url`, `legacy_content_folder`, `legacy_content_source`, `CHEFSFormID`, `modifiedby`
- `classes`: Scheduled course instances with enrolment tracking, `Attendance`, `Survey`
- `courses_people`: Junction table linking courses to people with role assignments (references `course_team_roles`)
- `courses_notes`: Notes on courses (Note, created_by, timestamps)
- `courses_links`: Links associated with courses (url, title, description, sort_order)

**Taxonomies:**
- `topics`: Learning topics with `description`, `slug`, `display_order`
- `audiences`: Learner audiences with `description`, `slug`, `display_order`
- `delivery_methods`: Delivery methods with `description`, `slug`, `display_order`

**Partners and platforms:**
- `partners`: LearningHUB partners (from JSON seed data)
- `partner_contacts`: Normalized contacts for partners
- `platforms`: Learning platforms with taxonomy-like CRUD (`slug`, `display_order`, managed via `taxonomy.php`)
- `development_partners`: Development partners (distinct from LearningHUB partners)
- `courses_development_partners`: Junction table linking courses to development partners

**Teams and functions:**
- `teams`: Team definitions with `level3_branch` API mapping and `parent_team_id` hierarchy
- `functions`: Organizational functions with `description` and team associations
- `functions_people`: Junction table assigning people to functions
- `functions_teams`: Junction table linking functions to teams

**Course team roles:**
- `course_team_roles`: Managed role definitions for course team members (`name`, `description`, `importance`, `sort_order`). Importance levels: required, recommended, optional. Seeded with Course Steward, Developer, Facilitator, Instructor, SME, Program Lead.

**Footer links:**
- `link_categories`: Hierarchical categories with `parent_id` for subcategories and `sort_order`
- `links`: Managed links with `category_id`, `title`, `url`, `description`, `sort_order`

**Change requests:**
- `classes_changes`: Class-level change request tracking
- `classes_notes`: Notes on classes
- `courses_changes`: Course-level change requests (categories, scope, CRM ticket)
- `courses_changes_categories`: Categories for course change requests
- `courses_changes_comments`: Comments on course change requests
- `courses_changes_timeline`: Field-level change history for course changes
- `courses_changes_links`: URLs associated with course change requests
- `courses_changes_files`: File attachments on course change requests

**Access, settings, and API:**
- `access_requests`: User onboarding requests (Pending/Approved/Denied)
- `app_settings`: Key-value store for application settings (API credentials stored encrypted)
- `api_tokens`: Bearer tokens for REST API authentication (token_hash, idir, name, rate_limit)
- `api_rate_limits`: Rate limiting tracking per token (token_id, window_start, request_count)

**Sync and audit:**
- `sync_runs`: Sync execution tracking (date, status, counts)
- `course_changes`: Detailed log of field-level changes during sync runs
- `audit_log`: Comprehensive audit trail of all database changes (auto-populated by triggers)

**Email:**
- `email_templates`: Editable email notification templates with placeholder tokens
- `email_log`: Audit trail of every email send attempt
- `email_queue`: Outbound emails pending async delivery via CHES (status: pending/sent/failed, retry up to max_attempts)

**Reviews:**
- `resource_reviews`: Learning resource alignment reviews against BCPS principles

**Saved queries:**
- `saved_queries`: Named SQL SELECT queries with `{param}` placeholders, parameter definitions (JSON), and audit triggers

**GitHub documentation mirror:**
- `github_docs`: Local mirror of markdown files from the repository's `docs/` directory (path, title, content, SHA for change detection)
- `github_docs_fts`: FTS5 virtual table for full-text search across doc titles and content (standalone, rebuilt by sync tool)

Foreign key relationships are enforced between:
- `classes` → `courses` and `venues`
- `classes_changes` and `classes_notes` → `classes`
- `courses_people` → `courses` and `people`
- `courses_changes` → `courses_changes_categories`
- `courses_development_partners` → `courses` and `development_partners`
- `resource_reviews` → `courses` (optional link)
- `links` → `link_categories`
- `link_categories.parent_id` → `link_categories` (self-referencing hierarchy)

### Directory Structure

**Source Data** (`data/` directory - gitignored):
- CSV files: `people.csv`, `venues.csv`, `courses.csv`, `classes.csv`, etc.
- JSON files: `partners.json`, `platforms.json`
- Legacy data (`legacy-data/`): `functions.json`, `functions_teams.json` (function definitions and team associations)
- Used for initial database seeding

**Storage** (`storage/` directory - gitignored):
- `course_management.db`: SQLite database
- `sync/`: Uploaded sync files and intermediate data
- `sync/logs/`: Sync log files
- `uploads/`: User file uploads

In production, the storage directory should be placed below the web root for security. Override the path by creating `config.local.php`:
```php
<?php
define('STORAGE_DIR', '/var/www/data/lsapp/');
```

The encryption key for API tokens is loaded from the `LSAPP_ENCRYPTION_KEY` environment variable (not stored in config files). Generate one with: `php -r "echo base64_encode(random_bytes(32));"`. In development, `dev_router.php` sets a default automatically.

The setup script imports source data into the SQLite database for querying.

## Key Features

- Course catalog with full-text search (FTS5) and sidebar filtering
- Class scheduling with venue management and enrolment tracking
- People management (instructors, staff) with demographic API audit, contractor org tracking, EMPL_STATUS detection
- User onboarding with demographic API lookup and access request workflow
- Course change request system (categories, comments, files, timeline)
- Class change request tracking and notes system
- Course team roles management with importance levels (required/recommended/optional) and steward/developer warnings
- Email notifications via CHES with editable templates, send log, and async queue with retry
- Taxonomy management (topics, audiences, delivery methods, platforms) with descriptions
- Data sync from ELM with history, logging, and JSON feed publishing
- Learning Hub integration — partner portal, course publishing
- Development partners management (distinct from LearningHUB partners)
- Organizational function mapping with team associations, descriptions, and interactive graph visualization
- iCalendar (RFC 5545) feeds for class subscriptions (firehose, per-course, per-team)
- Resource review tool for BCPS learning principle alignment
- Analytics presentation dashboard (`bythenumbers.php`)
- Audit log with automatic SQLite triggers on all business tables
- Content inventory with filesystem scanning, source tracking, soft-delete pipeline, and cleanup tools
- Saved SQL query editor with parameterized execution, CSV export, and newsletter attachment integration
- Documentation hub with database-backed GitHub docs mirror, browsable directory UI, FTS search, and image proxy
- Footer link manager with hierarchical categories and admin CRUD
- REST API with bearer token auth and rate limiting (`api/`)
- htmx progressive enhancement for in-place tab switching and form submissions
- XLSX export (zero-dependency writer)

### Onboarding and Access Requests

Users who authenticate via IDIR but are not in the `people` table are redirected to `onboarding.php`. The page queries the PSA demographic API (configured in Settings) to pre-fill their profile:

- **Corporate Learning** division staff are auto-approved and immediately granted access
- All other users submit an access request that appears on `people.php` for admins to approve or deny
- API credentials (URL and token) are managed via `settings.php` (superadmin only) and stored encrypted using libsodium
- Migration: `php tools/migrate_access_requests.php` (creates `access_requests` table and generates an encryption key)

### Access Control and Permissions

The application uses a three-tier role-based access control (RBAC) system. Permissions are stored as `role_level` INTEGER on the `people` table:

| Level | Name | Description |
|-------|------|-------------|
| 0 | User | Any authenticated staff member. Can browse, search, view, and create resource reviews. |
| 1 | Admin | Operational management. Can edit courses, classes, people, taxonomy, teams, partners, newsletters, email templates, links, and view audit logs. |
| 2 | Super | System administration. Can access settings, saved queries, sync, content inventory, role_level management, and destructive operations. |

**Auth functions** in `includes/auth.php`:
- `getUserRoleLevel()` -- returns the current user's role level as an integer (-1 if not authenticated, 0/1/2 otherwise)
- `isAdmin()` -- returns true if `role_level >= 1`
- `isSuperUser()` -- returns true if `role_level >= 2`
- `requireAuth(bool|int)` -- gates page access: `false` or `0` = any authenticated user, `1` = admin required, `2` or `true` = super required

**API equivalent** in `api/bootstrap.php`:
- `apiRequireAuth(bool|int)` -- same tiered pattern for API endpoints, reads role_level from token auth path

**What moved from super to admin (level 1)**: `course_edit.php`, `class_edit.php`, `taxonomy.php`, `teams_admin.php`, `course_team_roles_admin.php`, `open-access-code-manager.php`, `audit/index.php`, `links/`, newsletter management, email templates, `partners-development/` CRUD, and 12 API endpoints.

**What stays super-only (level 2)**: `settings/`, `sync/`, `content-inventory/`, `queries/`, role_level editing on `person_edit.php`, and database tools.

**UI indicators**: The header shows a "Super" badge (red) for level 2 users and an "Admin" badge (amber) for level 1 users. The `people.php` directory includes a sortable Access column showing each person's role level.

**Security**: Access request approve/deny requires admin (level 1+).

**Migration**: `php tools/migrate_role_level.php` -- adds `role_level` column to people, backfills admins from the legacy `Super` column, updates audit triggers.

### People Audit

The system periodically reconciles people records against the PSA demographic API (`Datamart_ELM_peoplesoft_employee_demographic`). The API uses the `x-cdata-authtoken` header for authentication.

**Entry points** (all share the same logic):
- **CLI tool** (`tools/people-audit.php`): Designed for cron. Processes 10 people per run with 1.5s delays between requests. Configurable via `--batch`, `--delay`, `--stale-days`, `--dry-run` flags.
- **Batch audit button** on `people.php`: Superadmin only. Runs the same rate-limited batch from the browser.
- **Refresh from Directory** on `person.php`: Audits a single person on demand. Available to all authenticated users.

**What gets synced**: Name, Email, Title, Phone, `level3_branch`, and team assignment (Role).

**Contractor skipping**: People with a `contractor_org` value (e.g., TES contractors) are excluded from the audit batch. They are not government employees and would not be found in the demographic API.

**EMPL_STATUS detection**: The audit checks the `EMPL_STATUS` field from the API. `A` (Active) clears any flag. `P` (On Hold — paid leave, secondment) is treated as valid with no flag. Other statuses are flagged as `empl_status_<value>` for review. This is handled by `resolveEmplStatus()` in `includes/demographic_client.php`.

**Flagging**: People not found in the API are flagged with `audit_flag = 'not_found'`. People with unexpected EMPL_STATUS values are flagged as `empl_status_<value>`. Flags are cleared automatically if the API returns data with an active status on a subsequent audit.

### Teams and Branch Mapping

People are assigned to teams via the `people.Role` column, which references `teams.id`. The `teams.level3_branch` column maps each team to the corresponding value from the demographic API's `level3_branch` field:

| Team ID | Display Name | API `level3_branch` value |
|---------|-------------|--------------------------|
| `Operations` | Operations & Technology | Corp Learning - Ops & Tech |
| `Employees` | Corp Learning All Employees | Corp Learning - All EEs |
| `Leaders` | Corp Learning People Leaders | Corp Learning - People Leaders |
| `Governance` | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |
| `Coaching` | Coaching Services | *(none — sub-team of Leaders)* |
| `LeadershipDev` | Leadership Development | *(none — sub-team of Leaders)* |

**Sub-team preservation**: Coaching and LeadershipDev are children of Leaders (`parent_team_id = 'Leaders'`). When the API reports `level3_branch = "Corp Learning - People Leaders"` for someone already assigned to Coaching or LeadershipDev, their sub-team assignment is preserved. New people or those in unrelated teams get assigned to Leaders. This logic is implemented in `resolveTeamFromBranch()` in `includes/demographic_client.php`.

**Migrations**:
- `php tools/migrate_people_audit_columns.php` — adds `last_audited_at` and `audit_flag` to people
- `php tools/migrate_team_branches.php` — adds `level3_branch` and `parent_team_id` to teams, `level3_branch` to people, and populates the team mappings

### Resource Reviews

The resource review tool lets staff evaluate learning resources against the 7 BCPS Corporate Learning Framework principles. It lives in the `resource-review/` directory and is served at `/resource-review/` (outside the main `/lsapp/` path, same pattern as `/learninghub/`).

**Architecture**: Standalone sub-app with its own `includes/auth.php`, `includes/header.php`, and `includes/footer.php`. Uses the main app's database, config, and Bootstrap assets. Routed via `dev_router.php` in development and a separate virtual directory in production.

**Review structure** (4 parts, stored in `resource_reviews` table):
1. **Overview** — resource type, name, partner, delivery method, audience, topic, learning outcomes
2. **Priorities and Impact** — learning metrics, organizational outcomes, changing skills
3. **BCPS Principle Alignment** — 7 principles each with Yes/No/Yes & No rating and supporting text, plus overall alignment percentage (25/50/75/100%)
4. **Continuous Improvement** — accessibility, missing content, risk reduction, audience reach, recommended updates, alternative resources

**Key files**:
- `resource-review/index.php` — dashboard with standard sidebar+filters layout
- `resource-review/create.php` — new review form (supports `?courseid=` pre-fill from course catalog)
- `resource-review/edit.php` — edit existing review (owner or admin)
- `resource-review/view.php` — read-only view with Parsedown rendering
- `resource-review/controller.php` — handles create/update POST actions
- `resource-review/includes/form.php` — shared form partial used by create and edit

**Access control**: Any authenticated user can create reviews and view/edit their own. Super users can view and edit all reviews.

**Migration**: `php tools/migrate_resource_reviews.php` — creates `resource_reviews` table and imports legacy JSON files from `legacy-data/reviews/`. The import process handles versioned backup files (`-modified-` suffix) by importing the latest version of each review.

**Config constant**: `RESOURCE_REVIEW_BASE_PATH` (default `/resource-review`) in `includes/config.php`.

### Course Change Requests

The course change request system (`course-changes/`) manages structured modification requests for courses. This is distinct from `classes_changes` which tracks class-level changes.

**Key files**: `index.php` (list), `create.php`, `edit.php`, `view.php`, `controller.php`, `guidance.php` (category guidance content), `add-comment.php`, `update-status.php`, `update-progress.php`, `update-claim.php`, `download-file.php`.

**Features**: Categories with guidance text, scope levels (Minor/Moderate/Major), progress tracking, file attachments, comments, timeline of field changes, CRM ticket reference.

**Tables**: `courses_changes`, `courses_changes_categories`, `courses_changes_comments`, `courses_changes_timeline`, `courses_changes_links`, `courses_changes_files`.

### Data Sync and Feed Publishing

The sync system (`sync/`) imports course and enrolment data from external learning systems (ELM/PeopleSoft) and publishes a JSON feed for consumption by the LearningHUB.

**Stages**:
1. **Course Sync** (`elm-course-sync.php`): Imports/updates courses from ELM export CSV
2. **Enrolment Sync** (`elm-enrolment-sync.php`): Updates class enrolment numbers from ELM export
3. **Feed Publish** (`feed-publish.php`): Generates JSON feed of active HUB courses

**UI**: `index.php` (dashboard/upload), `history.php` (run history), `view_log.php` (detailed logs).

**Tables**: `sync_runs` (execution tracking), `course_changes` (field-level change log per sync).

### Email Notifications

The system sends templated email notifications via CHES (Common Hosted Email Service). Template-based emails are sent inline via `triggerEmailEvent()`. An email queue is also available for callers that prefer async delivery with retry logic.

**Key files**: `includes/ches_client.php` (CHES API client), `includes/email_service.php` (template rendering, sending, and queue helpers), `emails/index.php` (template dashboard/log), `emails/template_edit.php` (edit templates).

**Tables**: `email_templates` (editable templates with `{{placeholder}}` tokens), `email_log` (audit trail of sends), `email_queue` (outbound emails pending async delivery).

**Configuration**: CHES credentials stored encrypted in `app_settings`. Configured via `settings/ches-email.php`. Email redirect for dev/testing via `config.local.php`.

**Email queue**: Callers use `queueEmail($db, ...)` to insert emails for deferred sending. The CLI tool `tools/process_email_queue.php` fetches pending emails, sends via CHES, and retries failures up to `max_attempts` (default 3). Supports `--batch=N` and `--dry-run` flags. Respects CHES rate limits (30/min) and stops on 429 errors.

**Cron example**: `* * * * * cd /path/to/lsapp5000 && php tools/process_email_queue.php >> storage/sync/logs/email-queue.log 2>&1`

**Migration**: `php tools/migrate_email_queue.php` -- creates `email_queue` table and updates `email_log` status CHECK constraint to include 'queued'.

**Email templates** (21 seeded in `schema.sql`, editable via `/emails/`):

| Event | Slug | Recipient | Trigger Location |
|---|---|---|---|
| `partner.requested` | `partner-request-team-notify` | superusers | `learninghub/partners/new-partner-form.php` |
| `partner.requested` | `partner-request-confirmation` | submitter | `learninghub/partners/new-partner-form.php` |
| `partner.approved` | `partner-approved-team-notify` | superusers | `partners/index.php` |
| `partner.approved` | `partner-approved-welcome` | dynamic (partner contacts) | `partners/index.php` |
| `partner.course_submitted` | `partner-course-submitted-confirmation` | submitter | `learninghub/partners/dashboard.php` |
| `partner.course_submitted` | `partner-course-submitted-team-notify` | function (Partnership Mgmt, id=35) | `learninghub/partners/dashboard.php` |
| `partner.course_approved` | `partner-course-approved` | dynamic (partner contacts) | `partners/index.php` |
| `partner.course_approved` | `partner-course-published-team-notify` | function (Partnership Mgmt, id=35) | `partners/index.php` |
| `account.created` | `account-created-welcome` | submitter | `onboarding.php`, `people.php` |
| `account.created` | `account-created-admin-notify` | function (Onboarding) | `onboarding.php`, `people.php` |
| `account.requested` | `account-requested-confirmation` | submitter | `onboarding.php` |
| `account.requested` | `account-requested-admin-notify` | function (Onboarding) | `onboarding.php` |
| `course.requested` | `course-requested-confirmation` | submitter | `course_request.php` |
| `course.requested` | `course-requested-admin-notify` | superusers | `course_request.php` |
| `course.requested.team` | `course-requested-team-notify` | dynamic (team members) | `course_request.php` |
| `course.change.created` | `course-change-created-confirmation` | submitter | `course-changes/controller.php` |
| `course.change.created` | `course-change-created-pool` | function (Developer Pool, id=27) | `course-changes/controller.php` |
| `course.change.created` | `course-change-created-assignee` | dynamic (assignee) | `course-changes/controller.php` |
| `course.change.comment` | `course-change-comment` | dynamic (stakeholders) | `course-changes/add-comment.php` |
| `course.change.assigned` | `course-change-assigned` | dynamic (assignee) | `course-changes/update-claim.php` |
| `course.change.progress` | `course-change-progress` | dynamic (stakeholders) | `course-changes/update-progress.php` |
| `course.change.closed` | `course-change-closed` | dynamic (stakeholders) | `course-changes/update-progress.php` |

**Migrations**: `php tools/migrate_partner_course_emails.php`, `php tools/migrate_course_change_emails.php`, `php tools/migrate_onboarding_email_templates.php`, `php tools/migrate_onboarding_emails_v2.php`

### Unified Task Scheduler

All scheduled background tasks are managed through a single database table (`scheduled_tasks`) and executed by one gateway script (`tools/run_scheduler.php`). This replaces individual crontab entries with a database-driven schedule configurable through the admin UI at `/settings/scheduler.php`.

**Single cron entry**: `* * * * * cd /path/to/lsapp5000 && php tools/run_scheduler.php >> storage/sync/logs/scheduler.log 2>&1`

**Key files**: `includes/scheduler.php` (cron expression matching), `tools/run_scheduler.php` (gateway), `settings/scheduler.php` (admin UI), `tools/migrate_scheduled_tasks.php` (migration)

**Concurrency**: Global scheduler lock + per-task lock files via `flock()` in `storage/scheduler/locks/`. Lock files auto-release on crash.

**Platform filtering**: Tasks have a `platform` column (`any`, `linux`, `windows`). The scheduler auto-detects the current platform and skips non-matching tasks.

**Admin UI** (`/settings/scheduler.php`, super-admin only): View all tasks with status, enable/disable toggle, "Run Now" button, last output expandable.

**Migration**: `php tools/migrate_scheduled_tasks.php`

### Scheduled Newsletter Campaigns

Newsletter sends can be scheduled for future delivery instead of sending immediately. When composing a newsletter, the "Schedule for later" option allows setting a date/time and optional recurrence (weekly, biweekly, monthly).

**How it works**: Scheduled campaigns are stored in `email_campaigns` with `processing_status = 'scheduled'` and `scheduled_for` set. Emails are not queued until send time — the subscriber list and any attached saved query CSV are evaluated fresh when the schedule fires.

**CLI tool** (`tools/process-scheduled-campaigns.php`): Checks for due campaigns, queues emails, then the existing `newsletters/process_email_queue.php` handles actual delivery. For recurring campaigns, automatically creates the next occurrence after processing.

**Cron example**: `*/15 * * * * cd /path/to/lsapp5000 && php tools/process-scheduled-campaigns.php >> storage/sync/logs/scheduled-campaigns.log 2>&1`

**Columns** (on `email_campaigns` in newsletters.db): `scheduled_for`, `schedule_frequency` (null/weekly/biweekly/monthly), `schedule_day`, `schedule_time`.

**Migration**: `php tools/migrate_scheduled_campaigns.php`

### Newsletter Subscriber Audit

Newsletter subscriber email addresses are periodically verified against the PSA demographic API to ensure they belong to active government employees. Only `@gov.bc.ca` addresses on type='newsletter' lists are audited; one-off email lists and non-government addresses are skipped.

**How it works**: The tool queries the demographic API with `email eq 'address@gov.bc.ca'` using the same OData endpoint and credentials as the people audit. It checks the `EMPL_STATUS` field — only `'A'` (Active) passes. Any other status or a missing record results in automatic unsubscription.

**CLI tool** (`tools/newsletter-subscriber-audit.php`): Designed for hourly cron. Processes 15 emails per run with 300ms delays between API requests. Configurable via `--batch`, `--delay`, `--stale-days`, `--dry-run` flags.

**Cron example**: `0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1`

**Columns** (on `subscriptions` table in newsletters.db): `last_audited_at`, `audit_flag` (null = clean, `'not_found'`, or the `EMPL_STATUS` value like `'I'`, `'T'`).

**Migration**: `php tools/migrate_newsletter_subscriber_audit.php` — adds audit columns and index to subscriptions.

### Subscriber Re-Confirmation

Newsletter subscribers who have been on a list for 6+ months without confirming are progressively prompted across consecutive campaign sends. The system uses a 3-stage state machine on the `subscriptions` table:

- **Stage 0** — confirmed / not yet due (default)
- **Stage 1** — soft ask: green banner injected at top of email asking subscriber to click a confirmation link
- **Stage 2** — warning: amber banner warning this is their last chance before removal
- **Unsubscribe** — subscriber is automatically unsubscribed and sent a final notice with a re-subscribe link

Stage advances happen at queue time (in `send_newsletter.php` and `process-scheduled-campaigns.php`). A 24-hour guard prevents rapid sends from double-advancing. Only applies to `newsletters.type = 'newsletter'` (not one-off sends).

**Confirmation endpoint** (`newsletters/confirm.php`): Public page (no auth required). Validates token, resets `reconfirm_stage` to 0 and `confirmed_at` to now. Tokens expire after 90 days.

**Shared logic** (`newsletters/includes/reconfirmation.php`): `processReconfirmationStage()`, `renderReconfirmationBanner()`, `renderReconfirmationBannerText()`, `injectReconfirmationBanner()`, `renderUnsubscribeNoticeHtml()`, `renderUnsubscribeNoticeText()`.

**Columns** (on `subscriptions` table in newsletters.db): `confirmed_at` (last confirmation timestamp, seeded from `created_at`), `reconfirm_stage` (0/1/2), `reconfirm_token` (64 hex chars), `reconfirm_token_created_at`.

**Resubscription paths**: All three paths (manual add in `newsletter_dashboard.php`, CSV import in `import_csv.php`, CHEFs sync in `sync_subscriptions.php`) reset `confirmed_at` and `reconfirm_stage` when reactivating an unsubscribed email.

**Migration**: `php tools/migrate_reconfirmation.php` — adds columns, seeds `confirmed_at`, creates indexes.

### Saved Queries

The saved queries sub-app (`queries/`) provides a superadmin-only interface for writing, saving, and running SQL SELECT queries against the main database with parameterized inputs and CSV export.

**Security**: Queries execute against a **read-only** PDO connection (`SQLite ?mode=ro`). A server-side validator rejects any non-SELECT statement (INSERT, UPDATE, DELETE, DROP, PRAGMA, etc.) and blocks multiple statements. Access is restricted to superadmins via `requireAuth(true)`.

**Parameters**: Queries can include `{param_name}` placeholders that become form fields at run time. Parameters are configured with a label, type (text/select/date), default value, and dropdown options. At execution time, `{param_name}` is converted to `:param_name` and bound via PDO prepared statements.

**Key files**:
- `queries/index.php` — list saved queries with search
- `queries/create.php` / `queries/edit.php` — editor with auto-detected parameter configuration
- `queries/run.php` — execute with parameter form, results table (1000 row cap), CSV export link
- `queries/export_csv.php` — stream query results as CSV download
- `queries/controller.php` — CRUD POST handler (validates SQL, test-runs before saving)
- `queries/includes/query_helpers.php` — read-only DB connection, validation, param extraction, execution, CSV generation

**Newsletter integration**: When composing a newsletter send, users can optionally attach a saved query's CSV output. The query runs at send-time for fresh data, and the CSV is base64-encoded and sent as a CHES API attachment on each outgoing email.

**Table**: `saved_queries` with audit triggers. Columns: `name`, `description`, `sql_text`, `parameters_json`, `created_by`, `updated_by`, timestamps.

**Migration**: `php tools/migrate_saved_queries.php` — creates the table, audit triggers, and adds attachment columns to the newsletter DB.

### Content Inventory

The content inventory sub-app (`content-inventory/`) manages the production `/Learning` folder on the KEPLER Windows server — a 48GB directory of 260,000+ files containing static courses, media, and development artifacts accumulated over a decade. The tool provides a database-backed dashboard for analyzing folder contents and a soft-delete pipeline for safely cleaning up files in preparation for an OpenShift migration.

**Architecture**: Standalone sub-app within the main `/lsapp/` path. Uses its own SQLite database (`content_inventory.db`) to avoid lock contention with the main app during scanner writes. Shared sidebar navigation partial at `content-inventory/includes/sidebar_nav.php`.

**Database** (in `content_inventory.db`):
- `files`: One row per file — path, size, timestamps, `root_folder`, `depth`, `is_junk`, `is_dead_tech`, `queue_status`, `source`
- `deletion_queue`: Tracks files through the flag → approve → trash → purge pipeline, with batch grouping, reasons, and actor audit trail
- `scan_runs`: History of scanner executions with file counts and timing
- `summary_by_extension`, `summary_by_folder`, `summary_by_modified_year`, `summary_by_accessed_year`: Pre-computed aggregations rebuilt after each scan

**Dashboard pages**:
- `content-inventory/index.php` — Summary cards (total files, dead tech, junk, stale, not accessed since 2020), source selector, folder and file type breakdowns with size bars, modification/access year tables, about/process guide section
- `content-inventory/files.php` — Filterable, paginated file browser with checkboxes for flagging. Filters: size threshold, extension, root folder, junk/dead tech category, directory prefix. Breadcrumb navigation when drilling into subdirectories
- `content-inventory/folder-detail.php` — Folder drill-down showing subdirectories with sizes, direct files, extension breakdown, and "flag entire folder" action
- `content-inventory/queue.php` — Deletion queue review page. Shows batches grouped by status (pending/approved/completed/rejected). Approve/reject with confirmation step
- `content-inventory/controller.php` — POST action handler for flagging files/folders and approving/rejecting queue items
- `content-inventory/export.php` — CSV export of filtered file data

**Soft-delete pipeline** (4 stages):
1. **Flag**: Users select files or folders and provide a reason. Items enter `deletion_queue` with status `pending` and a batch ID
2. **Review**: A reviewer approves or rejects batches via the queue page. Confirmation step prevents accidental approval
3. **Trash**: CLI tool moves approved files to a dated trash folder (`_trash/YYYY-MM-DD/...`) preserving directory structure for potential restore
4. **Purge**: CLI tool permanently deletes files that have been in trash for N days (default 30) and removes their database records

**CLI tools**:
- `tools/content-folder-scan.php` — Nightly filesystem scanner. Supports incremental (default) and full re-scan modes. Skips files in the deletion pipeline. Rebuilds summary tables after each run. Configurable via `--full`, `--batch`, `--delay`, `--scan-root`, `--dry-run`
- `tools/import_content_inventory_csv.php` — Seeds the database from a PowerShell-generated CSV inventory. Used for initial data load
- `tools/content-inventory-trash.php` — Moves approved files to trash. Handles same-volume `rename()` with cross-volume `copy()`+`unlink()` fallback. Configurable via `--batch`, `--dry-run`
- `tools/content-inventory-purge.php` — Permanently deletes files in trash older than N days. Cleans up empty directories. Configurable via `--days`, `--dry-run`

**Configuration** (in `config.php`, overridable in `config.local.php`):
- `CONTENT_INVENTORY_DB_PATH` — Path to the SQLite database (default: `storage/content_inventory.db`)
- `CONTENT_INVENTORY_SCAN_ROOT` — Filesystem path to scan (e.g., `E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning`)
- `CONTENT_INVENTORY_BASE_URL` — Public URL prefix for file links (default: `https://gww.bcpublicservice.gov.bc.ca/learning/`)
- `CONTENT_INVENTORY_TRASH_ROOT` — Filesystem path for the trash staging folder (e.g., `E:\Learning\_trash`)

**Junk detection**: Thumbs.db, .DS_Store, desktop.ini, `~$*` Office temp files, `.tmp`, `.bak`, `.old`

**Dead technology detection**: `.swf`, `.flv`, `.fla` (Flash), `.dcr`, `.dir` (Shockwave)

**Migrations**:
- `php tools/migrate_learning_inventory.php` — Creates base tables (files, scan_runs, summaries)
- `php tools/migrate_learning_inventory_deletion_queue.php` — Adds deletion_queue table and queue_status column

**Windows Task Scheduler examples**:
- Scanner: `php C:\path\to\lsapp5000\tools\content-folder-scan.php >> C:\path\to\storage\sync\logs\content-scan.log 2>&1`
- Trash mover: `php C:\path\to\lsapp5000\tools\content-inventory-trash.php >> C:\path\to\storage\sync\logs\content-trash.log 2>&1`

**Generating the initial CSV inventory** (run on the production server):
```powershell
Get-ChildItem -Path "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "E:\content_inventory.csv" -NoTypeInformation
```

### Course Team Roles

The `course_team_roles` table defines the managed set of roles available when assigning people to courses via `courses_people`. Replaces the previous free-form text entry with a dropdown of defined roles.

**Schema**: `id`, `name` (unique), `description`, `importance` (required/recommended/optional), `sort_order`.

**Seeded roles**: Course Steward, Developer, Facilitator, Instructor, Subject Matter Expert, Program Lead.

**Warnings**: Courses missing a Course Steward or Developer show warnings on `course.php`.

**Admin page**: `course_team_roles_admin.php` (admin) — CRUD interface for managing roles, descriptions, and importance levels.

**Migration**: `php tools/migrate_course_team_roles.php` — creates the table, seeds default roles, creates audit triggers, and normalizes existing `courses_people.Role` values.

### Footer Link Manager

The link manager (`links/`) provides a CRUD interface for managing footer navigation links organized into hierarchical categories with subcategories.

**Key files**:
- `links/index.php` — admin interface for managing categories and links with arrow-based sort ordering
- `links/controller.php` — POST handler for CRUD operations on categories and links

**Tables**: `link_categories` (hierarchical with `parent_id`), `links` (with `category_id` FK). Both have audit triggers.

**Footer display**: The footer renders managed links grouped by category/subcategory, alongside navigation mirroring the main menu and a branding bar.

**Migration**: `php tools/migrate_links.php` — creates both tables and audit triggers.

### Documentation Hub

The documentation hub (`documentation/`) consolidates all documentation pages and provides a browsable, searchable mirror of the repository's `docs/` directory.

**Architecture**: Markdown files from GitHub are mirrored into the `github_docs` table by a CLI sync tool. Pages query the database instead of the GitHub API, eliminating cold-cache latency. Full-text search uses an FTS5 virtual table (`github_docs_fts`). Documentation also appears in global search results (`search.php`).

**Key files**:
- `documentation/index.php` — browsable directory UI with `?dir=` navigation, breadcrumbs, FTS search (`?q=`), and static guide cards
- `documentation/github-doc.php` — renders markdown from `github_docs` table using Parsedown with image/link rewriting
- `documentation/github-image.php` — proxies images from GitHub for display in rendered documents (file-cached, 24h TTL)
- `documentation/snowplow.php` — Snowplow/GDX Analytics information page (moved from root)
- `documentation/video-embedding-guide.php` — help page for embedding videos (moved from root)

**CLI sync tool** (`tools/github-docs-sync.php`): Walks the `docs/` tree via GitHub API, uses SHA-based change detection to skip unchanged files, upserts content, rebuilds the FTS index. Designed for cron (every 6 hours). Configurable via `--dry-run`, `--delay`, `--force` flags.

**Cron example**: `0 */6 * * * cd /path/to/lsapp5000 && php tools/github-docs-sync.php >> storage/sync/logs/github-docs-sync.log 2>&1`

**Migration**: `php tools/migrate_github_docs.php` — creates `github_docs` table and `github_docs_fts` virtual table.

### Taxonomy System

Topics, audiences, and delivery methods are managed as taxonomies with `name`, `description`, `slug`, and `display_order` columns. Admins manage them via `taxonomy.php`.

**Tables**: `topics`, `audiences`, `delivery_methods`. All have audit triggers.

**Migration**: `php tools/migrate_taxonomy_descriptions.php` — adds `description` column and populates baseline descriptions.

### Audit Log

All database changes are automatically logged via SQLite triggers on business tables (INSERT/UPDATE/DELETE). The `audit_log` table records event type, entity, actor, IP, and a JSON diff of changes.

**Viewer**: `audit/index.php` — filterable by entity type, actor, and date range.

### Guidance for writing code

- Do **NOT** use Javascript for anything. Anything at all. If you **MUST** use Javascript to accomplish the task, clearly explain why. **Exception**: htmx is approved for progressive enhancement — use `hx-get`/`hx-post` with `hx-target`/`hx-swap="outerHTML"` for in-place updates. Always keep the `href`/`action` fallback working without JS. On the server, check `$_SERVER['HTTP_HX_REQUEST']` and use `ob_start()`/`ob_end_clean()` to return just the fragment.
- Use Bootstrap 5.3+ paying special attention to use -subtle class variations and avoid bg-light classes that do not support color modes.
- **Audit triggers must be updated with schema changes.** When adding, renaming, or removing columns on any table that has audit triggers, update the corresponding triggers in `database/schema.sql`, `tests/setup.sql`, and create a migration script to drop/recreate them on existing databases. The triggers use explicit `json_object()` column lists — new columns are silently missed otherwise.
- **Use `sanitizeText()` on all user-supplied text** before storing to the database. This normalizes Word/Outlook paste artifacts (smart quotes, em dashes, zero-width characters, non-breaking spaces). Apply to human-readable text fields (names, descriptions, notes, comments). Keep `trim()` for URLs, emails, codes, IDs, and other structured values that should not have character normalization. The function is auto-loaded via `includes/config.php`.