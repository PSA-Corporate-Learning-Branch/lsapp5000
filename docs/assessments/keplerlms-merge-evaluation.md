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

## What Comes Next

With the scaffolding in place, the remaining work has a clear sequence:

### Step 1: Enrollment sync CLI tool
`tools/elm-enrollment-sync.php` — the keystone. Pulls enrollment records from CData/PeopleSoft (same API pattern as the existing people audit), upserts into `people` and `enrollments`, queues welcome emails. KeplerLMS's `sync.php` (~400 lines) is the reference. Without learners in the enrollments table, nothing else has data to work with.

### Step 2: SCORM API endpoint
`api/scorm.php` — the backend for the shim already in `assets/vendor/kepler/`. Handles LMSInitialize, LMSGetValue, LMSSetValue, LMSCommit against the `scorm_data` table. KeplerLMS's `scorm_api.php` (~300 lines) is the reference.

### Step 3: Course gate
`includes/course_gate.php` — the enrollment check that protects course content. Verifies authentication + active enrollment, makes user/enrollment data available to the course HTML. Adapts KeplerLMS's gate to use LSApp's `people` table and RBAC.

### Step 4: Completion handler
`api/complete.php` or similar — records completion in the `completions` table, posts back to ELM via CData, queues confirmation email. KeplerLMS's `complete.php` (~400 lines) is the reference.

### Step 5: Cohort admin pages
UI for creating cohorts, defining sessions, assigning facilitators, marking attendance. This is the largest task but the tables and audit triggers are already in place.
