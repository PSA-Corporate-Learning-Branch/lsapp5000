# Evaluation: Merging KeplerLMS into LSApp

**2026-04-05**

The strategic proposal recommends merging LSApp into KeplerLMS. This evaluation considers the reverse: bringing KeplerLMS's features under the LSApp roof.

---

## The Honest Assessment

The proposal frames this as "KeplerLMS absorbs LSApp" but the reality is simpler: one app has course delivery and the other has everything else. The merge direction barely matters architecturally — what matters is which codebase has more gravity, and that's LSApp by a wide margin.

| Dimension | LSApp | KeplerLMS |
|-----------|-------|-----------|
| Tables | 39 | 15 |
| PHP files | 300+ | ~40 |
| Lines of schema SQL | 2,000 | 680 |
| Audit triggers | 20+ tables | 0 |
| Test suite | 446 tests | Basic |
| CI pipelines | 7 workflows | Basic |
| Sub-applications | 14 | 1 (admin) |
| Active development | Heavy | Proof-of-concept |

LSApp is the mature, tested, production-ready system. KeplerLMS is a focused prototype that does one thing well: deliver SCORM/H5P content and sync enrollments with ELM. The proposal's framing — "LSApp is legacy CSV files" — describes the *old* LSApp, not lsapp5000 which is already SQLite with a modern schema, FTS5 search, RBAC, REST API, audit trails, and 14 sub-applications.

---

## What KeplerLMS Actually Brings

Strip away the overlap (both have CHES email, SQLite, Bootstrap 5.3, REMOTE_USER auth, GitHub sync) and KeplerLMS contributes four genuinely new capabilities:

### 1. Course Content Delivery
A gate system (`course_gate.php`) that protects course content behind authentication + enrollment checks, making `$KEPLER_USER` and `$KEPLER_ENROLLMENT` available to course HTML.

### 2. SCORM 1.2 / H5P Tracking
A `scorm_api.php` endpoint with a JavaScript shim that bridges SCORM 1.2 calls to a JSON API backed by a `scorm_data` table. A similar `h5p-shim.js` captures xAPI events. This is the hard part — it works, and writing it from scratch would be nontrivial.

### 3. Enrollment Sync from ELM
Pulls enrollment records from CData/PeopleSoft, creates user/enrollment records, and posts completions back. LSApp already syncs *course catalog* data from ELM; KeplerLMS syncs *enrollment* data. Different direction, same integration pattern.

### 4. Cohort/Session Management
Groups of learners with facilitators, sessions, attendance tracking, and hybrid completion modes (content + attendance). LSApp has `classes` (scheduled offerings) but not learner-level enrollment or attendance.

---

## What Would Change in LSApp

### New Tables (7)
These come over wholesale with no conflicts:

- `enrollments` — individual course enrollments (user + course + status)
- `completions` — course completion records with ELM posting status
- `cohorts` — groups of learners with completion modes
- `cohort_sessions` — individual meetings within a cohort (renamed from `sessions` to avoid conflict with LSApp's HTTP sessions table)
- `cohort_enrollments` — user-cohort assignments
- `session_attendance` — per-session attendance tracking
- `cohort_completions` — cohort completion records
- `scorm_data` — SCORM 1.2 tracking data (lesson_status, score, suspend_data)

### New Includes (3-4 files)
- `includes/course_gate.php` — enrollment gate for course content
- `includes/scorm_api.php` — SCORM 1.2 endpoint (could be `api/scorm.php`)
- `assets/js/scorm-shim.js` and `assets/js/h5p-shim.js` — content tracking shims

### Modified Tables
- `people` gains nothing — it already has more fields than KeplerLMS's `users` table. KeplerLMS `users.idir` maps directly to `people.IDIR`.
- `courses` gains `course_model` (simple/advanced/cohort), `folder_path`, `revoke_access_on_completion`. The rest of KeplerLMS's course fields are already covered by LSApp's richer schema.

### Enrollment Sync
KeplerLMS's `sync.php` (enrollment sync from ELM) becomes a new CLI tool alongside the existing `tools/` scripts, following the same patterns as `people-audit.php` and the course sync tools.

---

## Conflicts and How to Resolve Them

| Conflict | Resolution |
|----------|------------|
| Both have `sessions` table | LSApp's is HTTP sessions; keep it. Rename KeplerLMS's to `cohort_sessions` |
| Both have `courses` table | LSApp's is the superset. Add 3 columns from KeplerLMS |
| Both have `sync_runs` | Different purposes (catalog vs enrollment). Add `sync_type` column or use `enrollment_sync_runs` |
| Both have CHES email | LSApp has templates + log; KeplerLMS has queue + retry. Merge: add queue/retry to LSApp's email service |
| Timestamps | LSApp uses `datetime('now')` strings; KeplerLMS uses Unix integers. Standardize on LSApp's format when importing |
| Auth patterns | Both use REMOTE_USER. LSApp has 3-tier RBAC; KeplerLMS has admin allowlist. LSApp's system is more mature — KeplerLMS admin functions map to `isAdmin()` |

---

## What LSApp Already Has That the Proposal Ignores

The proposal describes lsapp5000 as "attempted rewrite, not deployed." In reality it has:

- 446 passing tests with CI
- 14 sub-applications (resource reviews, course changes, newsletters, content inventory, saved queries, partners, links, settings, sync, audit, documentation hub, API, open access, emails)
- REST API with 23+ endpoints and bearer token auth
- 3-tier RBAC with audit triggers on every business table
- FTS5 search across courses, people, classes, and documentation
- Progressive enhancement with htmx
- WCAG 2.1 AA accessibility (88/88 axe audit)
- XLSX export, iCal feeds, Parsedown markdown, EasyMDE editors
- GitHub docs mirror with sync and image proxy
- Content inventory scanner for 260,000+ files
- Scheduled newsletter campaigns with subscriber audit

None of this exists in KeplerLMS. Merging LSApp *into* KeplerLMS would mean rebuilding all of it.

---

## The Realistic Work Estimate

### Bringing KeplerLMS features into LSApp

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

### Bringing LSApp features into KeplerLMS (the proposal's approach)

Everything above, plus rebuilding: 14 sub-applications, 39 database tables with triggers, 446 tests, 7 CI pipelines, REST API, RBAC, FTS5, newsletter system, content inventory, resource reviews, course change workflows, partner management, team/function mapping, documentation hub, saved queries, open access portal, audit system...

**Total: 3-6 months, optimistically.**

---

## What We Can Do Now to Prepare

These changes to LSApp would make the eventual merge smoother, and are useful regardless:

### 1. Add `course_model` and `folder_path` columns to courses
```sql
ALTER TABLE courses ADD COLUMN course_model TEXT DEFAULT 'catalog'
    CHECK(course_model IN ('catalog', 'simple', 'advanced', 'cohort'));
ALTER TABLE courses ADD COLUMN folder_path TEXT;
ALTER TABLE courses ADD COLUMN revoke_access_on_completion INTEGER DEFAULT 0;
```
Most LSApp courses are `catalog` (metadata only, no hosted content). Courses that will be delivered get `simple`, `advanced`, or `cohort`. The `folder_path` points to content on Kepler's `/Learning/` directory — which LSApp already tracks via `legacy_content_folder`.

### 2. Create the enrollment schema
Add the tables now (empty), so the schema is ready and migrations are written. The enrollment sync tool can come later.

### 3. Unify the email queue
LSApp's `email_service.php` sends inline via CHES. Adding a queue table with retry logic (from KeplerLMS's pattern) would improve reliability and respect CHES rate limits. This is independently useful.

### 4. Add a `facilitators` concept to courses_people
KeplerLMS has a separate `facilitators` table. LSApp already has `courses_people` with roles including "Facilitator" and "Instructor." No schema change needed — just ensure the role semantics match.

### 5. Vendor the SCORM/H5P shims
Copy `scorm-shim.js` and `h5p-shim.js` into `assets/vendor/` now. They're standalone files with no dependencies. Having them in the repo means course content on Kepler can start referencing them immediately.

---

## Recommendation

Go with LSApp as the surviving codebase. The work to bring KeplerLMS's four features (content gate, SCORM/H5P, enrollment sync, cohorts) into LSApp is measured in weeks. The work to rebuild LSApp's 14 sub-applications and infrastructure in KeplerLMS is measured in months.

The name is just a name. If "KeplerLMS" is preferred over "LSApp", rename the deployment. The codebase doesn't care.
