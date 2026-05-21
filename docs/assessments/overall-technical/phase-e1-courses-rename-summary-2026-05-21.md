# Phase E.1 — `courses` Snake-Case Rename: Summary

**Date:** 2026-05-21
**Companion to:**
- [Database Normalization Review (2026-05-10)](database-normalization-review-2026-05-10.md) — original report; Phase E is finding #9
- [Database Normalization Review — Addendum (2026-05-19)](database-normalization-review-addendum-2026-05-19.md) — pre-flight status and rationale for taking the rename pass seriously now
- [Issue #83](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/83) — umbrella tracking issue, still open for Phases D/E.2/E.3

Phase E.1 is the first sub-phase of the naming-convention pass called for in the original review: rename the PascalCase columns on the `courses` table to snake_case, behind a compatibility shim, so the rest of the codebase can migrate one entrypoint at a time. This document captures what shipped, how it was sequenced, and what it cost.

## What shipped

The `courses` table is now fully snake_case:

- `CourseID` → `course_id`, `CourseName` → `course_name`, `CourseShort` → `course_short`, `ItemCode` → `item_code`, `ClassTimes` → `class_times`, `ClassDays` → `class_days`, `ELM` → `elm`, `PreWork` → `pre_work`, `PostWork` → `post_work`, `MinMax` → `min_max`, `CourseNotes` → `course_notes`, `Requested` → `requested`, `EffectiveDate` → `effective_date`, `CourseDescription` → `course_description`, `CourseAbstract` → `course_abstract`, `Prerequisites` → `prerequisites`, `Keywords` → `keywords`, `ProjectNumber` → `project_number`, `Responsibility` → `responsibility`, `ServiceLine` → `service_line`, `STOB` → `stob`, `MinEnroll` → `min_enroll`, `MaxEnroll` → `max_enroll`, `StartTime` → `start_time`, `EndTime` → `end_time`, `Color` → `color`, `Status` → `status`, `Featured` → `featured`, …and so on across every column on the table.
- The FTS shadow table (`courses_fts`) and its INSERT/UPDATE/DELETE triggers run on the snake_case columns.
- The audit triggers fire directly on `courses` and emit JSON with the snake_case keys.
- Every reader in the codebase — root pages, sub-apps, CLI tools, services, the CSV importer, and the test suite — has been updated to query the snake_case columns.
- The `api/` folder (23 files) has been retired in this closeout. It had no remaining production consumers and was the last meaningful reader of the legacy column names. The `api_tokens` + `api_rate_limits` tables (and their audit triggers) have been dropped alongside it.

## How it was sequenced

The rename was shipped as **fourteen** independently-mergeable PRs against `main`, each scoped narrowly enough that any one could be reverted without unwinding the others:

| PR | Scope |
|---|---|
| [#109](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/109) | Create `_courses` snake_case shadow table; rewrite `courses` as a `CREATE VIEW … AS SELECT … FROM _courses` compatibility view with `INSTEAD OF` triggers for INSERT/UPDATE/DELETE; keep PascalCase FTS shadow running off the view |
| [#110](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/110) | Batch 1 — five CLI tools migrated to `_courses` + snake_case |
| [#111](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/111) | Batch 3 — ten sub-app + admin pages |
| [#112](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/112) | Batch 4 — five browse/list pages |
| [#113](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/113) | Batch 5 — course/class detail + taxonomy |
| [#114](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/114) | Batch 6 — `course-changes/` sub-app |
| [#115](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/115) | Batch 7 — `resource-review/` sub-app |
| [#116](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/116) | Batch 8 — `scheduling/` + `sync/` |
| [#117](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/117) | Batch 9 — `surveys/` + `learninghub/` |
| [#118](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/118) | Batch 10 — root edit/write pages |
| [#119](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/119) | Batch 11 — services + lighthouse seed |
| [#120](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/120) | Batch 12 — CSV importer + verifier |
| [#121](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/pull/121) | Batch 13 — PHPUnit suite |
| **closeout** (this branch) | Drop the compatibility view; rename `_courses` → `courses`; move FTS shadow + audit triggers + audit-trigger tests to the real table; retire `api/` folder + `api_tokens` / `api_rate_limits` tables + matching tests |

(There is no "batch 2" in the public numbering — an earlier draft batch was rolled into batch 3 before merge.)

Each batch landed against the compatibility view, so the application stayed working at every step. The closeout PR only became safe to merge once batch 13 had updated the test suite — without that, the audit-trigger tests would have been asserting against PascalCase JSON keys after the triggers had moved to snake_case.

## Cost / footprint

Branch `phase-e1-closeout-drop-view` at the time of writing:

- **128 files changed** — 337 insertions, 7,424 deletions
- **35 files deleted** — the entire `api/` folder (23 PHP files), ten `tests/Integration/Api*` files, and two `tests/Unit/` files that existed only to test the migration scaffolding (`CoursesPascalCaseCompatibilityViewTest`, `MigrateRenameCoursesPascalCaseTest`) plus the now-redundant `CrudOperationsTest`
- **`database/schema.sql`** — 224-line reduction (300 changes, mostly deletions: the view + INSTEAD OF triggers + PascalCase FTS shadow + `api_tokens`/`api_rate_limits` tables are all gone)
- **`tests/setup.sql`** — 250-line reduction (parallel cleanup for the in-memory test schema)

CI status: `composer ci` is green end-to-end (PHPCS, PHPStan, security scan, 1,188 PHPUnit tests / 3,507 assertions). UI smoke-tested locally against `storage/course_management.db` (864 courses, 3,570 classes, FTS rebuilt) — root, courses list, classes list, search, partners, sync, people, course detail, class detail, scheduling, admin, teams all render 200 with no PHP/SQL errors.

## What this unlocks

- **Phase E.2** can now begin: same rename pass for `classes`, `venues`, and `people`. The mechanics are now proven; the only judgement call left is sequencing.
- **Postgres exploration** is no longer blocked by the case-folding landmine identified in the original review. `SELECT course_id FROM courses` works identically in SQLite and Postgres, with or without identifier quoting.
- **The `_courses` / view / INSTEAD OF trigger pattern is retired.** Future rename phases can reuse the same playbook (rename behind a view, migrate readers in batches, drop the view in a closeout PR) without carrying any of E.1's scaffolding forward.

## Workflow notes

- The GitHub Actions push triggers on the backstop workflows were [temporarily disabled](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/commit/8076653) (commit `8076653`, 2026-05-20) during the high-churn reader-migration window. The pre-push hook and `composer ci` carried the full CI safety net locally; this matches the local-first CI model documented in [`docs/development/ci-cd.md`](../../development/ci-cd.md). Re-enabling the push triggers is a follow-up — not blocking on Phase E.1 closeout, but worth doing before E.2 starts.
- The compatibility view was the safety mechanism that made the staged migration possible. It is gone now. Any code merged into `main` after this closeout that still references PascalCase columns on `courses` will fail at SQL prepare time — there is no longer a silent fallback.

## Out of scope (intentionally deferred to E.2 / E.3)

- `classes` PascalCase columns (`ClassID`, `CourseID`, `VenueID`, `Status`, `Region`, …)
- `venues` PascalCase columns (`VenueID`, `VenueName`, `Active`, …)
- `people` mixed conventions (`Role`, `IDIR`, `Active`, alongside the already-snake_case `email_notification_mode`, `flex_schedule`, etc.)
- The other findings from the 2026-05-10 review that the addendum lists as still open (Phase D leftovers, `Path*` columns, `MinMax` vs `MinEnroll`/`MaxEnroll`, `Times` vs `StartTime`/`EndTime`, `ItemCode` outliers, etc.)
