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
```

### CI (Tiered)

Checks are tiered by speed — each tier is fast enough not to be worth skipping, and slow work runs where nobody waits on it.

| Tier | When | What | Budget |
|------|------|------|--------|
| 1 | `git commit` | PSR-12 on staged files | ~1s |
| 2 | `git push` | `composer ci:fast` (lint + PHPStan + security + audit triggers + **Unit** suite) | ~2 min |
| 3 | PR into `main`, and push to `main` | `composer ci` (adds the **Integration** suite), plus Semgrep gating on findings the PR *introduces* | ~7 min, Actions |
| 4 | Daily 16:05 UTC | axe-core + keyboard + Pa11y a11y audit; opens an issue on failure | ~7 min, Actions |
| 4 | Daily 17:20 UTC | Nuclei dynamic vulnerability scan; opens an issue on failure | ~20 min, Actions |

All GitHub Actions are pinned to commit SHAs (`@<sha> # v4.4.0`), not mutable tags; Dependabot bumps them weekly with a 7-day cooldown. Keep new workflows pinned — Semgrep gates on it.

```bash
git config core.hooksPath .githooks   # one-time per clone (setup.sh does this for new clones)
composer ci:fast                      # the pre-push gate (~2 min cold)
composer ci                           # everything (~3.5 min cold)
```

**Governing rule:** a check that outgrows its tier's budget moves up a tier — don't make the tier slower. A gate long enough to be worth bypassing has stopped protecting anything.

**Tests default to in-memory SQLite.** A test that opens the DB by path (subprocess page rendering, CLI tools, a second PDO handle) must set `protected bool $usesFileDatabase = true;` — `dbPath()` throws with instructions otherwise. This is the difference between a ~4 min suite and an ~86 min one on WSL2 (#387).

See [docs/development/ci-cd.md](docs/development/ci-cd.md) for the full model and rationale.

## Architecture

The application follows a traditional PHP architecture with direct database queries:

### Core Components

1. **Configuration** (`includes/config.php`): Defines storage paths; override with `config.local.php` in root
2. **Database Layer** (`includes/db_connection.php`): PDO connection to SQLite database
3. **Authentication** (`includes/auth.php`): User authentication, RBAC (role-based access control), CSRF protection, and onboarding redirect
4. **App Settings** (`includes/app_settings.php`): Encrypted key-value settings stored in `app_settings` table (libsodium)
5. **Demographic API Client** (`includes/demographic_client.php`): Queries PSA Analytics API for employee data during onboarding, auditing, team assignment, and LearningHUB partner contact pre-fill
6. **Data Import** (`tools/import_csv_data.php`): Single entry point for importing all legacy data. Delegates to `clean_and_import.php` for encoding detection and character normalization.

### UI Pages

Individual PHP files in root directory. Key patterns:
- **Dashboard** (`index.php`): A thin dispatcher over a per-user widget system (#264). Each section is a widget in `includes/dashboard/_<slug>.php` defining exactly two functions — `dashboardLoad<Camel>(PDO, array $ctx): array` (owns every query) and `dashboardRender<Camel>(array $data, array $ctx): void` (pure presentation, must not touch the DB). Only enabled widgets' loaders run. The layout is an ordered `slug:width` CSV in `people.dashboard_widgets`; widths are registry-fixed for now. Editor at `/?edit=1` (also served in a `<dialog>` overlay). Adding a widget = a registry entry in `includes/dashboard_widgets.php` + the partial; `DashboardWidgetsTest` pins the registry list deliberately, so it fails until you update it.
- **Browse pages** (`courses.php`, `classes.php`, `people.php`, `venues.php`): Standard sidebar+filters layout with tables
- **Detail pages** (`course.php`, `class.php`, `person.php`, `venue.php`): Sidebar + main content split. `course.php` shows partner contacts instead of course team for non-CLB partners, and a "Course site" panel for publishing/syncing a course's GitHub repo (see [Course Repo Publishing guide](docs/guides/course-repo-publishing.md)). `partner_view.php` shows courses grouped by platform.
- **Edit pages** (`course_edit.php`, `class_edit.php`, `person_edit.php`): Admin forms
- **Search** (`search.php`): Global FTS5 across courses, people, and classes
- **Teams** (`teams.php`, `teams_admin.php`): Team hierarchy with directors featured, ED pulled out above teams
- **Functions** (`function-map.php`): Org function mapping
- **Taxonomy** (`taxonomy.php`): Manage topics, audiences, delivery methods, platforms (admin)
- **Other**: `course_request.php`, `requested_courses.php`, `class-bulk-insert.php`, `upcoming_classes.php`, `course_roles.php`, `course_team_roles_admin.php`, `partner_view.php`, `onboarding.php`, `admin.php`, `requests.php`, `open-access-code-manager.php`, `profile-image.php`, `verify-import.php`
- **Calendar feed**: `ical/feed.php` (public, token-gated iCal endpoint served from the NonSSO host via a directory junction; reads a pre-published artifact — no database access) with the per-user token manager at `documentation/ical-subscribe.php`. See [Calendar and iCalendar Subscriptions](docs/guides/calendar.md#icalendar-subscriptions).

### Sub-Applications

Standalone directories with own auth/header/footer:
- `resource-review/`: Learning resource alignment reviews against BCPS learning principles (standalone sub-app at `/resource-review/`, own auth/header/footer)
- `learninghub/`: Partner portal for LearningHUB course management. Production-matching template (`style.css`, gov-blue header/footer). Partner dashboard with course CRUD, access request workflow (async demographic API pre-fill via `lookup-contact.php`/`lookup-person.php`, htmx progressive enhancement with no-JS meta-refresh fallback). Contact requests stored in `storage/partner_contact_requests.json`, surfaced on partners admin Requests tab.
- `course-changes/`: Course change request workflow (categories, comments, files, timeline)
- `newsletters/`: Newsletter/campaign management (separate SQLite: `newsletters.db`). Includes scheduled campaigns, subscriber audit, and re-confirmation state machine.
- `settings/`: Settings hub — demographic API, CHES email, GitHub API, daily digest send time, task scheduler, backup status
- `partners-development/`: Development partners CRUD (distinct from LearningHUB partners)
- `sync/`: Data sync dashboard — imports from ELM/PeopleSoft, publishes JSON feed for LearningHUB
- `audit/`: Audit log viewer with entity/actor/date filtering
- `content-inventory/`: Production /Learning folder inventory and soft-delete pipeline (separate SQLite: `content_inventory.db`)
- `queries/`: Saved SQL query editor/runner with CSV export (superadmin, read-only PDO connection)
- `links/`: Footer link manager — hierarchical categories with CRUD admin
- `documentation/`: Documentation hub — GitHub docs mirror with FTS search, Parsedown rendering, image proxy. Admins (`role_level >= 1`) can edit pages in-app via EasyMDE or import `.docx` files through a private Pandoc preview when `documentation_write_mode = direct-to-main`; saves commit straight to `main` with `[skip ci]` and an audit row. See [Documentation Hub guide](docs/guides/documentation-hub.md).
- `openaccess/`: Public course pages gated by shared access codes
- `partners/`: Partner approval workflow with email notifications
- `scheduling/`: Tentative class scheduling — term-based planning with facilitator confirmation workflow, series management, and submit-to-operations bridge. See [Class Scheduling Guide](docs/guides/class-scheduling.md). **Hidden behind a feature flag**: the whole sub-app, its navbar link, and the course-page Scheduling tab are gated by `scheduling_enabled` (`app_settings`, default off) via `includes/scheduling_gate.php`; super users can preview while it is off. Toggle at `/settings/scheduling.php` (super only).
- `feedback/`: Page feedback system — pinned-note UI on documentation pages, kanban/table dashboard, thread detail with comments, GitHub Issues two-way sync, file attachments, thread relationships. See [Page Feedback guide](docs/guides/page-feedback.md).
- `surveys/`: CHEFS survey integration — survey config, API sync, response reports, CSV export (separate SQLite: `surveys.db`). See [Surveys guide](docs/guides/surveys.md).
- `timeoff/`: Leave calendar — team absence visibility, personal time-off entry, flex schedule (EDO) auto-rendering, stat holiday overlay, spreadsheet import. See [Leave Calendar Guide](docs/guides/leave-calendar.md).
- `analytics/`: Front-end analytics (#424) — traffic to course content parsed from the IIS access logs of both hosts (no drop-ins on served content), attributed to courses by URL path prefix (`course_paths`, auto-derived from course links/paths/legacy folder/published slug + manual rules), stored in a separate SQLite (`analytics.db`). Primary UI is the **Front-end Stats** tab on `course.php` (`includes/analytics_course_tab.php`); the sub-app has overview, pages, unattributed worklist, and attribution rules. Content-inventory feed: nightly `file_hits` (hits mapped onto `files` via CONTENT_INVENTORY_SOURCES base_url↔scan_root, `includes/analytics_content_feed_service.php`) drives Hits/Last-hit columns + `filter=nohits` in `content-inventory/files.php`, folder totals, deletion-queue traffic warnings, and the inventory dashboard's *No Hits in 12 Months* card; dashboard widget `content-traffic`. Beacon plane for content hosted elsewhere: `analytics/a.js` (the one place JS is the product) + `analytics/collect.php` (write-nothing 1×1 GIF, public by design — its IIS log line is the record; parser decodes `s/rh/_` from `cs-uri-query`; both files use `ANALYTICS_BEACON_PUBLIC_URL` and anonymous public access, separate from the private app's IIS Basic Auth with IDIR credentials), every course auto-accepts its own id as a site key (`auto:site_key`), snippet on the course tab and `analytics/beacon.php`. Read access role 0, rule editing admin, `settings/analytics.php` super (horizon/retention/ignore lists/pepper rotation). Privacy is structural: hits carry an HMAC visitor key, the plaintext IDIR lives only in `visitors.idir_pending` until the resolver (`analytics_resolve_visitors`, every minute) stores ministry = demographic `Organization` + division/branch and deletes it; nightly `analytics_maintenance` freezes day/month rollups (`rollups`) then nulls `visitor_key` on hits older than the horizon (35d) and prunes beyond retention (400d). **Frozen is a data fact, not a setting**: `month_state` records `deidentified_at` (the month's keys are gone → never recomputed, so changing the horizon can't resurrect and zero it) plus `max_hit_id`, the watermark a rollup was computed from — only rows at or below it may be de-identified, so a late-arriving hit is never stripped before something has counted it. Freezing also waits until every source has ingested past the month end, bounded by a grace window so a dormant source can't stall de-identification. Re-attribution marks months stale; a stale month that is still keyed is recomputed, one that is frozen has its hit counts recomputed and its uniques marked `rollups.visitors_known = 0` — rendered as unknown by `analyticsVisitorsCell()`, never as a number the data no longer supports; read side is exact inside the horizon and rollup-estimated (≈) beyond; `cs(Cookie)`/`c-ip` never leave the parser. See [Front-end Analytics guide](docs/guides/analytics.md) and [design](docs/development/analytics-design.md).

### Helper Libraries (`includes/`)

- `audit_service.php`: Audit logging service
- `analytics_service.php`: Front-end analytics engine (#424) — W3C log parsing (`#Fields:`-directive driven; discards `cs(Cookie)`/`c-ip`), hit classification/normalization, HMAC visitor keys, longest-prefix course attribution (`analyticsAttribute`, `analyticsCompileRules`), auto rule derivation from course records (`analyticsDeriveCoursePathRules`, `analyticsUrlToHostPrefix` for URL/UNC/FS paths via `CONTENT_INVENTORY_SOURCES` + `ANALYTICS_PATH_ALIASES`), the budgeted/resumable ingest runner (`analyticsIngestRunOnce`, per-file byte cursors in `log_files`), and the read-side queries the tab and sub-app use
- `analytics_db.php`: `getAnalyticsDb()` — `getSecondaryDb('analytics')` + lazy `analyticsEnsureSchema()`
- `analytics_jobs_service.php`: analytics background jobs — visitor resolver (`analyticsResolvePendingVisitors`, injectable lookup, TTL, back-fill, IDIR deletion) and nightly maintenance (`analyticsMaintenanceRun`: retention prune → `analyticsRefreshRollups` → de-identify → content feed; skips rollups while ingest is behind), plus `job_runs` history
- `analytics_content_feed_service.php`: analytics → content inventory — `analyticsRebuildFileHits()` maps (host, path) hits onto `files` rows and writes `file_hits` in the content DB; read helpers (`analyticsFileHitsFor`, `analyticsFileHitsSubtreeTotals`, `analyticsFileHitsSummary`, `analyticsIsCountableExtension`)
- `analytics_chart.php`: `analyticsRenderChart()` — two-series SVG line chart (hits + unique visitors) over day/week/month buckets, with a collapsed data table
- `analytics_course_tab.php`: `analyticsRenderCourseTab()` — the course page's Front-end Stats tab body (function with explicit params, not a scope-coupled partial)
- `analytics_pages.php`: shared helpers for `analytics/` pages — range/source state, query-string builder, course-name lookup, sidebar
- `calendar_token_service.php`: Per-user, revocable bearer tokens for the public iCal feed — generate/revoke/list and the publish-eligibility query; tokens stored sha256-hashed (plaintext shown once)
- `ches_client.php`: CHES email service client
- `class_calendar.php`: Class calendar rendering
- `dashboard_widgets.php`: Dashboard widget registry + layout encode/decode/resolve/reorder — pure, DB-free, unit-tested like `course_columns.php`
- `dashboard_service.php`: Dashboard layout persistence — the only reader/writer of `people.dashboard_widgets`
- `dashboard_render.php`: Dashboard widget load/render dispatch, plus loaders shared by more than one widget (`dashboardLoadDirectors()`)
- `dashboard_editor.php`: Dashboard layout editor form (drag-to-reorder with a no-JS position-select fallback)
- `dashboard_chart.php`: `renderLineChart()` + `dashboardMonthlySeries()` for the dashboard's 12-month activity widgets
- `ical_service.php`: iCalendar (RFC 5545) feed generation (`buildClassesIcal()`) shared by the public token-gated endpoint; deliberately minimal content (course/date/venue only)
- `ical_publish_service.php`: Rebuilds the public feed artifact (`feed-data.json`) from live tokens + class data; atomic wholesale write so there is nothing to prune; run by the `ical_publish` scheduler task and on token create/revoke
- `email_service.php`: Email sending, template rendering, queue helpers (`queueEmail`, `processEmailQueue`, `triggerEmailEvent`). Branches per recipient into `includes/digest_service.php` when the recipient has opted into daily digests.
- `digest_service.php`: Daily notification digest — recipient resolution (`findActivePersonByEmail`), per-recipient routing (`resolveDeliveryMode`), staging (`stageDigestItem`), and processor (`processDailyDigests`).
- `documentation_service.php`: Documentation hub — GitHub docs sync, FTS search, page edit/commit workflow, rate limiting
- `easymde.php`: EasyMDE markdown editor integration (opt-in per page)
- `flash.php`: Flash message helpers — `setFlash()`, `getFlash()`, `redirectWithFlash()`
- `helpers.php`: Utility functions auto-loaded via config — `classLocation()`, `personFromPrefix()`
- `github_client.php`: GitHub API client for repo stats, docs sync, org info, repo zip download (`githubDownloadRepoZip`)
- `course_publish_service.php`: Course repo publishing — downloads a course's GitHub repo (zipball) and deploys it to `<COURSES_PUBLISH_DIR>{private,public}/<slug>/` for serving via host junctions. See [Course Repo Publishing guide](docs/guides/course-repo-publishing.md).
- `import_verifier.php`: Data import cross-validation and constraint checking
- `logger.php`: File-based logging to `storage/logs/`
- `newsletter_db.php`: Separate PDO connection to newsletter SQLite database
- `open_access_publish_service.php`: Open access course publishing and access code management
- `page_feedback_service.php`: Page feedback CRUD — threads, comments, status transitions
- `page_feedback_github_service.php`: Two-way GitHub Issues sync for feedback threads
- `page_feedback_attachment_service.php`: Feedback file attachment upload and retrieval
- `page_feedback_relationship_service.php`: Feedback thread linking — parent, blocks relationships
- `Parsedown.php`: Markdown parsing library
- `people_api_helpers.php`: PSA demographic API utility functions
- `person_edit_helpers.php`: Person edit form pre-fill and validation
- `person_service.php`: Admin people operations — `renamePersonIdir()` (super-only IDIR rename, cascades to denormalized references in `courses`, `classes`, `partner_contacts`).
- `XlsxWriter.php` / `XlsxSheet.php`: Zero-dependency XLSX export
- `content_inventory_db.php`: Content inventory database connection
- `content_index_service.php`: Content index engine — text content + FTS5 + link extraction (byte offsets) for the content inventory; worklist-derived, budgeted, resumable (#307)
- `link_search_service.php`: Unified link search (#307 Phase 4) — merges `file_links` (content DB, resolution-based) + `repo_links` (main DB, normalized-spelling match) over two PDO handles; powers the URL-lookup view in `content-inventory/links.php`
- `repo_index_service.php`: GitHub repo index — enumerates the org into `github_repos` (metadata only) and indexes text content + links (`repo_files`/`repo_files_fts`/`repo_links`, main DB) from one zipball per repo; **content indexing is scoped** to course-attached repos (`courses.repository_url`) plus repos tagged with the `lsapp-index` GitHub topic; reuses the content-index extraction layer so byte offsets and `normalized_target` match the filesystem plane (#307 Phase 3)
- `secondary_db.php`: Secondary database factory — `getSecondaryDb($name)` for newsletter/content-inventory/surveys databases
- `session_handler.php`: Session initialization and configuration
- `sqlite_backup.php`: Database backup utilities
- `surveys_db.php`: Surveys database connection wrapper
- `runtime_guard.php`: CLI-only enforcement for backend scripts
- `text_sanitizer.php`: Normalizes Word/Outlook paste artifacts (smart quotes, em dashes, zero-width chars, non-breaking spaces)
- `validation.php`: Input validation — `requireFields()`, `validateInt()`, `validateEmail()`, `validateUrl()`, `validateIntRange()`
- `scheduler.php`: Cron expression matching for the unified task scheduler
- `scheduling_service.php`: Tentative scheduling business logic — terms, classes, series, assignments, recurrence, submit bridge
- `scheduling_gate.php`: Scheduling feature flag — `schedulingIsEnabled()`, `schedulingSetEnabled()`, `schedulingVisibleToCurrentUser()` (enabled OR super), and `requireSchedulingEnabled()` page guard. Backed by the `scheduling_enabled` app setting (default off)
- `scheduling_config_service.php`: Course scheduling configuration — frequency, tech support rules, platform preferences
- `vacation_service.php`: Leave calendar business logic — leave entries, team calendar queries, flex schedule, holidays, BC holiday calculator

### Database Schema

The SQLite database schema is defined in `database/schema.sql`. Main table groups:

- **Core**: `people` (incl. `account_type`: `staff` | `partner` | `external` — see Access Control; and `dashboard_widgets`: per-person dashboard layout as a `slug:width` CSV — NULL = never customized → default layout, `'none'` = every widget removed → empty dashboard), `venues`, `courses` (incl. `repo_publish_target`/`repo_published_at`/`repo_published_ref` for course-site publishing), `classes`, `courses_people`, `courses_notes`, `courses_links`
- **Taxonomies**: `topics`, `audiences`, `delivery_methods`, `link_types` (each with `description`, `slug`, `display_order`)
- **Partners/platforms**: `partners`, `partner_aliases`, `partner_contacts`, `platforms`, `development_partners`, `courses_development_partners`
- **Teams/functions**: `teams` (with `level3_branch`, `parent_team_id`), `functions`, `functions_people`, `functions_teams`
- **Course team roles**: `course_team_roles` (importance: required/recommended/optional)
- **Change requests**: `courses_changes`, `courses_changes_categories`, `courses_changes_comments`, `courses_changes_timeline`, `courses_changes_links`, `courses_changes_files`, `classes_changes`, `classes_notes`
- **Footer links**: `link_categories` (hierarchical with `parent_id`), `links`
- **Access/settings/API**: `access_requests`, `app_settings` (encrypted), `api_tokens`, `api_rate_limits`, `calendar_tokens` (per-user revocable iCal feed tokens, sha256-hashed, with `scope`/`revoked_at`/`expires_at`)
- **Sync/audit**: `sync_runs`, `course_changes`, `audit_log` (auto-populated by triggers)
- **Email**: `email_templates` (45 seeded, `{{placeholder}}` tokens, `allow_daily_digest` flag per template), `email_log` (adds `deferred` status for staged digest items), `email_queue`, `notification_digest_items` (per-person-per-day staging for opt-in daily digests). `people.email_notification_mode` (`instant` | `daily_digest`) selects routing.
- **Page feedback**: `page_feedback_threads` (pinned notes on documentation pages with GitHub Issues sync), `page_feedback_comments` (thread replies, local or from GitHub), `page_feedback_comment_mentions` (@-mention tracking with notification status), `page_feedback_attachments` (file uploads on threads/comments), `page_feedback_relationships` (parent/blocks links between threads), `page_feedback_sync_runs`
- **Scheduling**: `scheduling_terms` (lifecycle: draft→open→finalized→submitted), `scheduling_classes` (tentative sessions with `series_id` for recurrence), `scheduling_assignments` (facilitator/tech/onboard confirm/decline with `tech_type`, `tech_hours`), `course_scheduling_config` (course-level scheduling preferences: frequency, tech support rules, webinar platform, facilitator signup process), `scheduling_frequencies` (pattern lookup: weekly/biweekly/monthly), `course_scheduling_notes`
- **Leave calendar**: `leave_types` (canonical leave definitions, 7 seeded), `leave_entries` (date-range records with half-day portions, `source` = manual|import), `holiday_calendar` (stat holidays, 3 years seeded). `people.flex_schedule` stores per-person EDO pattern (e.g., `fri-odd`).
- **Learner tracking**: `learners` (BCPS employees taking courses, keyed by BC Gov GUID), `enrollments`, `completions`, `cohorts` (completion_mode: content/attendance/hybrid), `cohort_sessions`, `cohort_enrollments`, `session_attendance`, `cohort_completions`, `scorm_data` (SCORM 1.2 runtime), `facilitators`, `sessions`
- **GitHub repo index** (#307): `github_repos` (org inventory + `pushed_at`-equality reindex cursor), `repo_files` + `repo_files_fts` (indexed text content), `repo_links` (per-occurrence links with byte offsets, `normalized_target` shared with `file_links`), `repo_index_runs`. Machine-written cache, no audit triggers
- **Other**: `resource_reviews`, `saved_queries`, `github_docs`, `github_docs_fts`, `documentation_write_limits`, `scheduled_tasks`, `course_repo_conversion_jobs` (async legacy-folder→GitHub-repo conversion queue)
- **Front-end analytics** (separate `analytics.db`, schema in `analyticsEnsureSchema()`, no audit triggers): `hits` (one row per countable request; `visitor_key` HMAC, `course_id` attributed at ingest, denormalized `ministry`/`division`/`branch`), `visitors` (`visitor_key` PK; `idir_pending` is the only plaintext identity and is nulled after resolution), `course_paths` (host + path_prefix → course, `origin` auto:*|manual), `log_files` (per-file byte cursors), `ingest_runs`, `rollups` (frozen day/month uniques per site/source/course/page/ministry), `job_runs`

### Directory Structure

- **`import-data/`** (gitignored): CSV/JSON source files for initial database seeding
- **`storage/`** (gitignored): SQLite databases, sync files, logs, uploads
- **`database/`**: `schema.sql` (canonical schema definition)
- **`tools/`**: CLI tools, migrations, import scripts
- **`includes/`**: Shared PHP libraries
- **`tests/`**: PHPUnit tests with `setup.sql` for test database

Storage path override via `config.local.php`:
```php
<?php
define('STORAGE_DIR', '/var/www/data/lsapp/');
```

Encryption key: `LSAPP_ENCRYPTION_KEY` environment variable. In dev, `dev_router.php` sets a default.

## Access Control and Permissions

Three-tier RBAC stored as `role_level` INTEGER on `people`:

| Level | Name | Description |
|-------|------|-------------|
| 0 | User | Browse, search, view, create resource reviews |
| 1 | Admin | Edit courses, classes, people, taxonomy, teams, partners, newsletters, email templates, links, audit logs |
| 2 | Super | Settings, saved queries, sync, content inventory, role_level management, destructive operations |

`role_level` answers *what may this account do*. A second, orthogonal axis — `account_type` TEXT on `people` — answers *what kind of account is this* (#453):

| Value | Meaning |
|-------|---------|
| `staff` | Directory staff. The historical meaning of a `people` row; the default. |
| `partner` | Learning-partner administrator. Authenticates, but `requireAuth()` redirects them to the LearningHUB — they have no standing in the internal app at any `role_level`. |
| `external` | Shell row for an external assignee who never signs in. Supersedes `is_external` (#108), which is retained until partner_contacts is narrowed to an edge table. |

**Both axes matter.** A partner admin sits at `role_level = 0` exactly like an ordinary staff user, so any query that means "internal staff" must filter on `account_type`, not on `role_level`. Partner accounts are excluded from assignment pickers (`people_picker_service.php`), audited for name/email/title but never assigned a Corporate Learning team (`people-audit.php`), and badged **Partner** in `people.php`.

**Auth functions** in `includes/auth.php`:
- `getUserRoleLevel()` — returns -1 (unauth) or 0/1/2
- `isAdmin()` — `role_level >= 1`
- `isSuperUser()` — `role_level >= 2`
- `getAccountType()` — `'staff'` | `'partner'` | `'external'`; defaults to `'staff'` for an unauthenticated or pre-migration session
- `isPartnerAccount()` — `account_type === 'partner'`
- `requireAuth(bool|int)` — `false`/`0` = any auth user, `1` = admin, `2`/`true` = super. **Bounces partner accounts to the LearningHUB before the level check** — this is the single chokepoint keeping them out of the internal app, so new pages must go through it rather than hand-rolling an `isAuthenticated()` check.

**UI indicators**: Header shows "Super" badge (red) for level 2, "Admin" badge (amber) for level 1. `people.php` has sortable Access column and shows a "Partner" badge for `account_type = 'partner'`.

## People Audit

Reconciles people records against the PSA demographic API (`Datamart_ELM_peoplesoft_employee_demographic`, `x-cdata-authtoken` header).

**Entry points**: CLI tool (`tools/people-audit.php`, batch with rate limiting), batch button on `people.php` (super), single refresh on `person.php` (all users).

**Syncs**: Name, Email, Title, `level3_branch`, team assignment. (Phone is **not** synced — no audit `UPDATE` writes it.) Contractors (`contractor_org` set) are skipped. Partner accounts (`account_type = 'partner'`) are audited for identity but **never** assigned a team — they are BC Gov employees, but not CLB staff.

**EMPL_STATUS**: `A` = active (clear flag), `P` = on hold (no flag), other = flagged as `empl_status_<value>`. Not found = `audit_flag = 'not_found'`. Logic in `resolveEmplStatus()` in `includes/demographic_client.php`.

## Teams and Branch Mapping

People assigned to teams via `people.Role` → `teams.id`. The `teams.level3_branch` maps to the demographic API:

| Team ID | Display Name | API `level3_branch` value |
|---------|-------------|--------------------------|
| `Operations` | Operations & Technology | Corp Learning - Ops & Tech |
| `Employees` | Corp Learning All Employees | Corp Learning - All EEs |
| `Leaders` | Corp Learning People Leaders | Corp Learning - People Leaders |
| `Governance` | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |
| `Coaching` | Coaching Services | *(sub-team of Leaders)* |
| `LeadershipDev` | Leadership Development | *(sub-team of Leaders)* |

**Sub-team preservation**: Coaching and LeadershipDev are children of Leaders (`parent_team_id = 'Leaders'`). API-reported `level3_branch = "Corp Learning - People Leaders"` preserves existing sub-team assignment. Logic in `resolveTeamFromBranch()` in `includes/demographic_client.php`.

## Email Notifications

Templated emails sent via CHES (Common Hosted Email Service). Key functions: `triggerEmailEvent()` for inline sends, `queueEmail()` for async delivery with retry.

- **Templates**: 45 seeded in `schema.sql`, editable via `/settings/email-notifications.php?tab=templates`. Events: `partner.requested`, `partner.approved`, `partner.course_submitted`, `partner.course_approved`, `partner.contact_requested`, `partner.contact_approved`, `account.*`, `course.requested.*`, `course.change.*`, `course.repo.converted`, `course.repo.conversion_failed`, `course.repo.scaffolded`, `course.repo.scaffold_failed`, `scheduling.*`, `leave.weekly_digest`, `notifications.daily_digest`
- **Queue**: `tools/process_email_queue.php` processes pending emails, retries up to 3 times, respects CHES rate limits (30/min)
- **Daily digest**: Opted-in recipients (`people.email_notification_mode = 'daily_digest'`) receive one bundled email per day. `triggerEmailEvent()` stages eligible items into `notification_digest_items` instead of `email_queue`; `tools/process_daily_notification_digests.php` (registered in the scheduler, runs every minute) bundles each person's pending items into one `email_queue` row when the clock matches `app_settings.digest_send_time` (default `16:30`). Template opt-in via `email_templates.allow_daily_digest`.
- **Config**: One settings hub at `/settings/email-notifications.php` (super only) with tabs for CHES credentials, test redirect, daily digest, templates, and the email log.

## Unified Task Scheduler

All scheduled tasks managed via `scheduled_tasks` table, executed by `tools/run_scheduler.php`. Single cron entry replaces individual crontabs. Admin UI at `/settings/scheduler.php` (super-only).

**Concurrency**: Global lock + per-task `flock()` in `storage/scheduler/locks/`. Platform filtering (`any`/`linux`/`windows`).

## Newsletters

Separate SQLite database (`newsletters.db`). Key features:
- **Scheduled campaigns**: `scheduled_for` + optional recurrence (weekly/biweekly/monthly). Subscriber list evaluated fresh at send time.
- **Subscriber audit**: `tools/newsletter-subscriber-audit.php` verifies `@gov.bc.ca` addresses against demographic API. Non-active employees auto-unsubscribed.
- **Re-confirmation**: 3-stage state machine (stage 0→1→2→unsubscribe) for subscribers 6+ months without confirming. 24-hour guard prevents double-advancing. Resubscription paths reset stage.
- **Saved query attachments**: Newsletter sends can attach a saved query's CSV output, evaluated fresh at send time.

## Content Inventory

Sub-app (`content-inventory/`) for managing the production content folders — `/Learning` (Intranet) and the NonSSO public folder, ~318k files / ~75GB across both. Own SQLite database (`content_inventory.db`).

- **Multi-source**: `files`, `scan_runs`, and the summary tables carry a `source` column (`learning` | `public`); roots/base URLs live in the `CONTENT_INVENTORY_SOURCES` registry in `config.php` (override in `config.local.php`)
- **Dashboard**: Summary cards, folder/extension breakdowns, modification/access year tables
- **File browser**: Filterable, paginated, with breadcrumb drill-down
- **Soft-delete pipeline**: Flag → Review → Trash (`_trash/YYYY-MM-DD/`) → Purge (30 days). Flagging is open to any authenticated user; approve/reject is admin (#426)
- **Access**: nothing in the sub-app requires super — admin (`role_level >= 1`) is the ceiling. `ContentInventoryAccessTest` pins this against the real source via `buildAccessSiteMap()`
- **Content index** (#307): `includes/content_index_service.php` + `tools/content-index.php` store text-file content (external-content FTS5, `courses_fts`-form triggers) and outbound links with byte offsets (`file_contents`, `file_contents_fts`, `file_links`, `content_change_log`, `content_index_runs`). JS is links-only by default. No `files`/scanner changes — the worklist is derived (LEFT JOIN + `modified_at` equality vs `mtime_at_index`); indexing is gated on a completed scan run per source. Scheduled task `content_index` (every 10 min, Windows)
- **Content search + link reports** (#307 Phase 2, admin): `content-inventory/search.php` (ranked FTS with snippets + case-sensitive exact mode) and `content-inventory/links.php` (broken links grouped by target with drill-down, external domains, "who links to this URL?" lookup via resolution so every spelling is found). Query layer lives in `content_index_service.php` (`contentIndexSearch`, `contentIndexStats`, `contentIndexBrokenLink*`, `contentIndexExternalDomains`, `contentIndexUrlLookup`); dashboard shows a Content Index card
- **CLI tools**: `content-folder-scan.php` (resumable scanner, every 5 min), `content-index.php` (content/link indexer, every 10 min), `content-inventory-trash.php`, `content-inventory-purge.php`

## Guidance for writing code

- Do **NOT** use Javascript for anything. Anything at all. If you **MUST** use Javascript to accomplish the task, clearly explain why. **Exception**: htmx is approved for progressive enhancement — use `hx-get`/`hx-post` with `hx-target`/`hx-swap="outerHTML"` for in-place updates. Always keep the `href`/`action` fallback working without JS. On the server, check `$_SERVER['HTTP_HX_REQUEST']` and use `ob_start()`/`ob_end_clean()` to return just the fragment.
- Use Bootstrap 5.3+ paying special attention to use -subtle class variations and avoid bg-light classes that do not support color modes.
- **Audit triggers must be updated with schema changes.** When adding, renaming, or removing columns on any table that has audit triggers, update the corresponding triggers in `database/schema.sql`, `tests/setup.sql`, and create a migration script to drop/recreate them on existing databases. The triggers use explicit `json_object()` column lists — new columns are silently missed otherwise.
- **Use `sanitizeText()` on all user-supplied text** before storing to the database. This normalizes Word/Outlook paste artifacts (smart quotes, em dashes, zero-width characters, non-breaking spaces). Apply to human-readable text fields (names, descriptions, notes, comments). Keep `trim()` for URLs, emails, codes, IDs, and other structured values that should not have character normalization. The function is auto-loaded via `includes/config.php`.

### Where business logic belongs

Entrypoint files (root PHP pages) should be **thin dispatchers**: authenticate, parse input, call a service function, flash/redirect or render. Business logic (DB operations, ownership checks, validation) goes in **service files** under `includes/`.

Existing service files and their scope:

| Service | Scope |
|---------|-------|
| `includes/course_service.php` | Course notes, links, team members (CRUD + ownership) |
| `includes/analytics_service.php` | Front-end analytics — IIS log ingest, hit→course attribution rules (auto + manual, with re-attribution), read queries |
| `includes/analytics_jobs_service.php` | Front-end analytics jobs — visitor resolver (IDIR → ministry, then delete), nightly rollups / de-identification / retention / content feed |
| `includes/analytics_content_feed_service.php` | Analytics → content inventory `file_hits` feed and its read helpers |
| `includes/class_service.php` | Service requests, class notes, facilitator/assigned lists |
| `includes/course_edit_service.php` | Course form validation (`validateCourseForm`) and persistence (`saveCourse`) |
| `includes/course_publish_service.php` | Course repo publishing — download/extract GitHub repo zip, deploy to private/public publish dirs, publish/unpublish state |
| `includes/profile_image_service.php` | Photo upload, EXIF rotation, crop, resize, deletion |
| `includes/person_service.php` | Admin people operations — IDIR rename with cascade |
| `includes/dashboard_service.php` | Dashboard layout persistence — read/save/reset `people.dashboard_widgets` |
| `includes/partner_service.php` | Partner contact CRUD — add/update/retire/restore/delete with partner-ownership scoping and role normalization |
| `includes/email_service.php` | Email templating, recipient resolution, queue management |
| `includes/digest_service.php` | Daily notification digest staging and processing |
| `includes/documentation_service.php` | Documentation hub — GitHub docs sync, FTS, edit/commit |
| `includes/open_access_publish_service.php` | Open access course publishing and code management |
| `includes/page_feedback_service.php` | Page feedback threads, comments, status transitions |
| `includes/page_feedback_github_service.php` | Two-way GitHub Issues sync for feedback |
| `includes/page_feedback_attachment_service.php` | Feedback file attachment upload and retrieval |
| `includes/page_feedback_relationship_service.php` | Thread linking — parent/blocks relationships |
| `includes/scheduling_service.php` | Tentative scheduling — terms, classes, series, assignments |
| `includes/scheduling_config_service.php` | Course scheduling config — frequency, tech, platform |
| `includes/vacation_service.php` | Leave calendar — entries, team queries, flex, holidays |
| `includes/calendar_token_service.php` | Calendar feed tokens — generate/validate/revoke/list per-user iCal subscription tokens |
| `includes/ical_service.php` | iCalendar feed generation (`buildClassesIcal`) for the public token-gated feed |
| `includes/ical_publish_service.php` | Publishes the feed artifact (`feed-data.json`) the public endpoint reads |

**Pattern for new service functions:**
```php
// Service function returns a result array — never redirects or exits
function doSomething(PDO $db, ...args): array {
    return ['message' => 'Done.', 'type' => 'success'];
}
```

**When to create a new service file vs. adding to an existing one:** Group by entity/domain. If the function operates on courses, add it to `course_service.php`. If it's a new domain (e.g., partners), create `partner_service.php`.

### Flash messages and POST responses

Use the unified flash helpers (auto-loaded via `config.php`):

```php
// In a POST handler that redirects (PRG pattern):
redirectWithFlash('/page.php', 'Record saved.', 'success');  // sets flash + redirect + exit

// In a page that displays flash after redirect:
$flash = getFlash();  // returns ['message' => '...', 'type' => '...'] or null

// For htmx dual-path handlers (course.php pattern):
if (!$isHtmxPost) {
    redirectWithFlash($url, $message, $type);
}
// htmx path: message stays in local vars for fragment rendering
```

**Do not** create new per-page session keys (e.g., `$_SESSION['my_page_flash']`). All flash messages use the single `$_SESSION['_flash']` key managed by `setFlash()`/`getFlash()`.

### Input validation

Use the shared validation helpers (auto-loaded via `config.php`):

```php
// Check required fields — returns array of "Label is required." messages
$errors = requireFields($data, ['name' => 'Name', 'email' => 'Email']);

// Validate/cast an integer with optional bounds
$page = validateInt($_GET['page'] ?? '', 1, 100);  // returns int or null

// Validate email format
$email = validateEmail($input);  // returns clean email or null

// Validate URL is safe HTTP(S)
$url = validateUrl($input);  // returns trimmed URL or null

// Validate min/max range pair
$errors = array_merge($errors, validateIntRange($min, $max, 'Min enrollment', 'Max enrollment'));
```

### Secondary databases

Use `getSecondaryDb($name)` from `includes/secondary_db.php` for new secondary databases. Existing convenience wrappers (`getNewsletterDb()`, `getContentInventoryDb()`, `getSurveysDb()`, `getAnalyticsDb()`) delegate to this function.

### Adding new scheduled tasks

1. Add a row to the `scheduled_tasks` seed data in `database/schema.sql`
2. Register the task command in the `TASK_REGISTRY` array in `includes/scheduler.php`
3. Add the same seed row to `tests/setup.sql`
4. Create the CLI script in `tools/` with `require_once __DIR__ . '/../includes/runtime_guard.php'` at the top
