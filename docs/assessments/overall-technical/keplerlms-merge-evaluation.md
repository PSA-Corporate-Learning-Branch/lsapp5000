# KeplerLMS Integration Plan

**2026-04-05, updated 2026-04-06**

This document evaluates what it takes to bring KeplerLMS's course delivery features into LSApp and tracks progress on the integration.

---

## What KeplerLMS Brings

Strip away the overlap (both have CHES email, SQLite, Bootstrap 5.3, REMOTE_USER auth, GitHub sync) and KeplerLMS contributes four new capabilities:

### 1. Course Content Delivery
A gate system (`course_gate.php`) that protects course content behind authentication + enrollment checks, making user and enrollment data available to course HTML.

### 2. SCORM 1.2 / H5P Tracking
A `scorm_api.php` endpoint with a JavaScript shim that bridges SCORM 1.2 calls to a JSON API backed by a `scorm_data` table. A similar `h5p-shim.js` captures xAPI events.

### 3. Enrollment Sync from ELM
Pulls enrollment records from CData/PeopleSoft, creates user/enrollment records, and posts completions back. LSApp already syncs *course catalog* data from ELM; KeplerLMS syncs *enrollment* data. Different direction, same integration pattern.

### 4. Cohort/Session Management
Groups of learners with facilitators, sessions, attendance tracking, and hybrid completion modes (content + attendance). LSApp has `classes` (scheduled offerings) but not learner-level enrollment or attendance.

---

## What Changes in LSApp

### New Tables (9)

- `enrollments` — individual course enrollments (user + course + status)
- `completions` — course completion records with ELM posting status
- `cohorts` — groups of learners with completion modes
- `cohort_sessions` — individual meetings within a cohort (renamed from KeplerLMS `sessions` to avoid collision with LSApp's HTTP sessions table)
- `cohort_enrollments` — user-cohort assignments
- `session_attendance` — per-session attendance tracking
- `cohort_completions` — cohort completion records
- `scorm_data` — SCORM 1.2 tracking data (lesson_status, score, suspend_data)
- `facilitators` — cohort-level facilitator assignments

### New Includes
- `includes/course_gate.php` — enrollment gate for course content
- `api/scorm.php` — SCORM 1.2 endpoint
- `assets/vendor/kepler/scorm-shim.js` and `h5p-shim.js` — content tracking shims

### Modified Tables
- `people` needs no changes — it already has more fields than KeplerLMS's `users` table. KeplerLMS `users.idir` maps directly to `people.IDIR`.
- `courses` gains `course_model` (catalog/simple/advanced/cohort), `folder_path`, `revoke_access_on_completion`. The rest of KeplerLMS's course fields are already covered by LSApp's richer schema.

### Enrollment Sync
KeplerLMS's `sync.php` (enrollment sync from ELM) becomes a new CLI tool alongside the existing `tools/` scripts, following the same patterns as `people-audit.php` and the course sync tools.

---

## Schema Conflicts and Resolutions

| Conflict | Resolution |
|----------|------------|
| Both have `sessions` table | LSApp's is HTTP sessions; keep it. KeplerLMS's becomes `cohort_sessions` |
| Both have `courses` table | LSApp's is the superset. Add 3 columns from KeplerLMS |
| Both have `sync_runs` | Different purposes (catalog vs enrollment). Add `sync_type` column or use `enrollment_sync_runs` |
| Both have CHES email | LSApp has templates + log; KeplerLMS has queue + retry. Merge: add queue/retry to LSApp's email service |
| Timestamps | LSApp uses `datetime('now')` strings; KeplerLMS uses Unix integers. Standardize on LSApp's format |
| Auth patterns | Both use REMOTE_USER. LSApp has 3-tier RBAC; KeplerLMS has admin allowlist. KeplerLMS admin functions map to `isAdmin()` |

---

## Work Estimate

| Task | Effort | Risk |
|------|--------|------|
| Add enrollment/completion/cohort tables + migrations | Small | Low — clean new tables |
| Port SCORM API endpoint and JS shim | Small | Low — self-contained |
| Port H5P shim | Small | Low — self-contained |
| Port course gate include | Small | Low — adapt to LSApp auth |
| Add enrollment sync CLI tool | Medium | Low — follows existing patterns |
| Add completion posting to ELM | Medium | Low — similar to existing ELM sync |
| Merge email queue into email service | Small | Low — additive |
| Port cohort admin pages | Medium | Medium — need to match LSApp UI patterns |
| Add course delivery fields to courses table | Small | Low — 3 new columns |
| Audit triggers for new tables | Small | Low — established pattern |
| Tests for new functionality | Medium | Low |

**Total: 2-3 focused weeks of work.**

---

## Preparation Work Completed

All five preparatory tasks have been implemented and are live in LSApp (2026-04-06):

### 1. Course delivery columns — DONE
Added `course_model`, `folder_path`, and `revoke_access_on_completion` to the courses table. Existing courses default to `'catalog'`. Courses that will be delivered via the LMS get `'simple'`, `'advanced'`, or `'cohort'`. Also fixed a pre-existing bug where the `audit_courses_upd` trigger's OLD snapshot was missing `legacy_content_folder` and `legacy_content_source`.

- Migration: `php tools/migrate_courses_kepler_columns.php`
- Schema, test schema, and audit triggers all updated
- 4 new unit tests covering defaults, CHECK constraint, and all valid model values

### 2. Enrollment schema — DONE
Nine new tables, all empty and ready: `enrollments`, `completions`, `cohorts`, `cohort_sessions`, `cohort_enrollments`, `session_attendance`, `cohort_completions`, `scorm_data`, `facilitators`. Adapted to LSApp conventions — TEXT IDIRs referencing `people(IDIR)`, TEXT CourseIDs referencing `courses(CourseID)`, datetime text timestamps. All tables have audit triggers (25 total).

- Migration: `php tools/migrate_enrollment_schema.php`
- 35 new unit tests covering table existence, CRUD, CHECK constraints, UNIQUE constraints, foreign keys, and audit trigger verification

### 3. Email queue — DONE
Added `email_queue` table with `pending`/`sent`/`failed` status, retry logic (up to 3 attempts), and CHES transaction ID tracking. New `queueEmail()` and `processEmailQueue()` functions in `email_service.php`. CLI processor at `tools/process_email_queue.php` with `--batch` and `--dry-run` flags, designed for cron. Existing `triggerEmailEvent()` unchanged — callers opt-in to queueing.

- Migration: `php tools/migrate_email_queue.php`
- Cron: `* * * * * php tools/process_email_queue.php`
- 13 new unit tests covering schema, queueEmail(), processEmailQueue(), batch limits, and retry exhaustion

### 4. Facilitators — DONE (verified)
LSApp's `courses_people` already has "Facilitator" and "Instructor" roles for course-level assignment. The new `facilitators` table (from Task 2) handles cohort-level facilitator assignment. Both levels are covered.

### 5. SCORM/H5P shims — DONE
Copied `scorm-shim.js` and `h5p-shim.js` unmodified from KeplerLMS into `assets/vendor/kepler/`. Course content on Kepler can reference these immediately. The shims accept configuration via `window.KEPLER_SCORM_CONFIG` and `window.KEPLER_H5P_CONFIG` — no hardcoded paths.

**Test suite grew from 446 to 499 tests, all passing.**

---

## Reassessment: 2026-04-10

A detailed review of the KeplerLMS source (`../keplerlms/keplerlms/`) against the preparation work now in LSApp.

### Preparation Work — Verified Complete

All five preparatory tasks are confirmed present and functional in the LSApp codebase:

| Task | Status | Evidence |
|------|--------|---------|
| Course delivery columns | Done | `course_model`, `folder_path`, `revoke_access_on_completion` in schema, tests, audit triggers |
| Enrollment schema (9 tables) | Done | All tables with 25 audit triggers in schema and test schema |
| Email queue | Done | `email_queue` table, `queueEmail()`, `processEmailQueue()`, CLI processor |
| Facilitators | Done | Cohort-level `facilitators` table + existing course-level `courses_people` roles |
| SCORM/H5P shims | Done | Both JS files in `assets/vendor/kepler/` (endpoint URLs need updating when SCORM API is built) |

Test suite grew from 446 → 499 at time of prep work, now at 734 tests passing.

### KeplerLMS Source Inventory

The original estimates below underestimated several areas. Actual KeplerLMS source:

**Core entry points:**
- `sync.php` — 856 lines (not ~400). Enrollment sync from CData/PeopleSoft with exclusive lock, rate limiting, upsert logic.
- `scorm_api.php` — 323 lines (close to ~300 estimate). SCORM 1.2 JSON API.
- `course_gate.php` — 1,422 lines (was described as a small include). Auth/enrollment gating with kepler.json config parsing, multiple course model support, `$KEPLER_USER`/`$KEPLER_ENROLLMENT` globals.
- `complete.php` — 487 lines (not ~400). Completion recording + ELM posting + cohort attendance-based completion.

**The largest porting task — `includes/database.php` (2,317 lines):**
Contains 90+ helper functions (`get_enrollment()`, `log_sync()`, `update_completion()`, `get_cohort()`, etc.) that are the actual business logic. These need to be decomposed into LSApp service files — likely `includes/enrollment_service.php` and `includes/completion_service.php`. This was not called out in the original plan but is the bulk of the real work.

**Admin pages requiring rebuild in LSApp patterns:**
- `admin/cohort.php` — 1,444 lines (cohort CRUD, sessions, attendance config)
- `admin/attendance.php` — 992 lines (session attendance marking)
- `admin/enrollments.php` — 925 lines (direct enrollment management)
- `admin/course.php` — 845 lines (course creation/editing with delivery model config)
- `admin/user.php` — 822 lines (user management)
- `my-cohort.php` — 680 lines (learner-facing cohort dashboard)

**Subsystems not in the original plan:**
- `includes/github_sync.php` — 1,369 lines. Syncs course content from GitHub repos with file-hash diffing. Distinct from LSApp's existing `github_client.php` (which syncs docs). Needs evaluation — may not be needed if course content is served differently in LSApp.
- `includes/email_templates.php` — 478 lines. Includes per-course email template overrides (`course_email_templates` table). LSApp's email system doesn't have per-course overrides yet.
- `includes/audit.php` — 477 lines. KeplerLMS has its own audit logging; LSApp's `audit_service.php` covers this. Functions need mapping, not porting.

**Not needed (already covered by LSApp):**
- `includes/auth.php` (88 lines) — LSApp's auth is the superset
- `includes/security.php` (125 lines) — covered by LSApp's CSRF/auth
- `includes/config.php` (77 lines) — LSApp config patterns apply
- `includes/ches_client.php` (268 lines) — LSApp already has this
- `includes/encryption_helper.php` (186 lines) — LSApp uses libsodium (stronger)
- `includes/Parsedown.php` — LSApp already has this
- `admin/settings.php`, `admin/audit-log.php`, `admin/api-test.php` — LSApp equivalents exist
- Dev tooling (`dev_reset.php`, `dev_reseed.php`, `data/`) — not applicable
- Container files (`Containerfile`, `podman-compose.yml`) — not applicable
- Tests — will be rewritten for LSApp's test framework

### Readiness By Area

| Area | Ready? | Effort | Notes |
|------|--------|--------|-------|
| Schema & tables | Yes | — | Done |
| Audit triggers | Yes | — | Done |
| Email queue | Yes | — | Done |
| SCORM/H5P shims | Mostly | Small | Update endpoint URLs when SCORM API is built |
| Service layer extraction | No | Large | Decompose database.php's 90+ functions into LSApp service files |
| Enrollment sync CLI | No | Medium | Port sync.php (856 lines), adapt to LSApp patterns |
| SCORM API endpoint | No | Small | Port scorm_api.php (323 lines) to `api/scorm.php` |
| Course gate | No | Medium | Port + adapt 1,422 lines to LSApp auth/RBAC |
| Completion handler | No | Medium | Port complete.php (487 lines) + ELM posting |
| Cohort/enrollment admin UI | No | Large | ~4,000+ lines of admin pages to rebuild in LSApp layout patterns |
| Learner dashboard | No | Medium | Port my-cohort.php (680 lines) |
| GitHub content sync | No | TBD | 1,369 lines — evaluate whether this subsystem is needed |
| Per-course email overrides | No | Small | New capability for LSApp email system |

### Revised Sequencing

#### Phase 1: Service layer and data pipeline
The enrollment tables are empty shells without data flowing through them. Build the service layer first, then the sync tool to populate it.

1. **Enrollment service** (`includes/enrollment_service.php`) — Extract and adapt the enrollment/completion/cohort business logic from KeplerLMS's `database.php`. This is the foundation everything else calls.
2. **Enrollment sync CLI** (`tools/elm-enrollment-sync.php`) — Port `sync.php`, using the new service layer. Without learners in the tables, nothing else has data to work with.
3. **Completion handler** — Port `complete.php`, posts completions back to ELM.

#### Phase 2: Content delivery
With enrollments flowing, enable course content access.

4. **SCORM API endpoint** (`api/scorm.php`) — Port `scorm_api.php`, update shim endpoint URLs.
5. **Course gate** (`includes/course_gate.php`) — Port and adapt to LSApp auth. Decide on kepler.json config approach vs. database-driven config.

#### Phase 3: Admin and learner UI
With the backend working, build the management and learner-facing interfaces.

6. **Cohort admin pages** — Rebuild in LSApp layout (sidebar+filters, Bootstrap 5.3, htmx dual-path). Covers cohort CRUD, session management, attendance marking.
7. **Enrollment admin pages** — Direct enrollment management UI.
8. **Learner cohort dashboard** — Port `my-cohort.php` for the learner-facing view.

#### Phase 4: Evaluate and polish
9. **GitHub content sync** — Decide if this is needed or if course content is served differently in the merged app.
10. **Per-course email overrides** — Add to LSApp's email template system if needed.
11. **Update SCORM/H5P shim references** in any existing course content.
