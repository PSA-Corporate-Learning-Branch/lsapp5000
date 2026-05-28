# Database Normalization — Executive Summary

**Date:** 2026-05-23
**Issue:** [#83 Database normalization cleanup](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/83)
**Status:** Complete (phases A–J shipped)
**Detailed history:** [Normalization Review (2026-05-10)](database-normalization-review-2026-05-10.md), [Addendum (2026-05-19)](database-normalization-review-addendum-2026-05-19.md), and [Codex Local DB Assessment (2026-05-23)](database-normalization-local-db-assessment-2026-05-23.md)

## What is database normalization?

Database normalization is the process of organizing a database to reduce redundancy and enforce data integrity. In practice, this means:

- **Each fact is stored once.** A person's name lives in the `people` table, not repeated across every course and class they touch. Changes propagate automatically through foreign key relationships instead of needing manual updates in multiple places.
- **Columns have defined types and constraints.** A status field only accepts valid values like "Active" or "Inactive" — not free-form text that accumulates typos and inconsistencies over time.
- **Naming is consistent.** Column names follow a single convention (`snake_case`) so developers don't have to guess whether the field is called `CourseID`, `courseId`, `course_id`, or `courseid`.

A normalized database is easier to query, harder to corrupt, and safer to migrate to a different database engine (e.g., PostgreSQL) in the future.

## Why this work mattered

LSApp's database originated as a Microsoft Access export. The schema carried forward several legacy patterns:

- **No referential integrity.** Foreign key declarations existed in the schema but weren't enforced. The database had accumulated hundreds of orphaned records — classes pointing to courses that no longer existed, people references pointing to employees who had never been entered.
- **Duplicate data paths.** Topic names were stored as both free-text columns and foreign key references to a lookup table. Both could be edited independently, and they frequently disagreed.
- **No type safety.** Boolean flags were stored as text strings with values like "Yes", "No", "on", "true", "0", and empty strings — sometimes all within the same column. Status fields accepted any string without validation.
- **Mixed naming conventions.** Tables inherited from Access used `PascalCase` (`CourseID`, `StartDate`); tables added later used `snake_case` (`course_id`, `start_date`). Both conventions coexisted within the same table.

These issues compounded: code had to handle every variation, queries were fragile, and a future migration to PostgreSQL would have been blocked by case-sensitivity differences between the two engines.

## What we did

The normalization work was organized into five phases, executed over May 2026 across 50+ pull requests.

### Phase A — Referential integrity

Turned on `PRAGMA foreign_keys = ON` so the database engine enforces all declared foreign key relationships. Reconciled existing orphaned records first, then added an integrity regression guard to prevent new orphans. Dropped empty and obsolete columns.

### Phase B — Collapse dual representations

Eliminated columns that stored the same information in two places. Topic, audience, and delivery method text columns were dropped in favour of their foreign key counterparts. The `partner_contacts.idir` column was evaluated through a demographic API audit tool and retained as an optional field for contacts that aren't employees.

### Phase C — Foreign key conversion

Converted person references from text-based IDIR lookups to integer foreign keys pointing to `people.id`. This affected columns on `courses`, `classes`, `classes_changes`, `classes_notes`, and `courses_links`. Created the `classes_people` junction table to replace a comma-delimited text field. Updated the CSV import pipeline to populate the new FK columns.

### Phase D — Type safety

Added `CHECK` constraints to enforce valid values on 20+ columns across 13 tables. Enum-like text columns (status, progress, importance) now reject invalid values at the database level. Boolean integer columns are constrained to 0/1. Two text columns storing boolean-like values (`courses.open_access_optin`, `courses.hub_include_sync`) were converted to proper integers with all read/write sites updated.

### Phase E — Naming conventions

Renamed all columns to `snake_case` across every major table: `courses` (50+ columns), `classes` (52 columns), `venues`, `people` (13 columns), and all junction/change-tracking tables. Used a shadow-table-plus-compatibility-view migration pattern for high-traffic tables, allowing readers to be migrated incrementally across multiple PRs without downtime. Updated the API response shape and audit trigger JSON keys to match.

## Current state

The database now has:

- **Enforced foreign keys** — orphaned records are rejected at write time; `classes_changes` and `classes_notes` use ON DELETE CASCADE
- **Zero FK violations** — 3,567 orphaned rows cleaned up (Phase F)
- **Consistent snake_case naming** — all tables including scheduling subsystem use snake_case (Phase H completed the last 3 tables)
- **Canonical timestamps** — all `classes.modified` and `classes.requested` values normalized to `YYYY-MM-DD HH:MM:SS` (Phase G)
- **Type-safe constraints** — status fields, boolean flags, and enum columns all validate at the schema level
- **No dead columns** — 6 legacy columns dropped: `classes.course_category`, `courses.min_max`, `courses.class_times`, `courses.path_lan`, `courses.path_staging`, `courses.path_nik` (Phase I)
- **Single source of truth** — no duplicate text/FK columns storing the same relationship
- **Documented snapshot semantics** — class snapshot columns and `partner_contacts` dual-identity design documented in `schema.sql` (Phase J)

### Phases F–J (Codex review remediation)

A [Codex review of the live database](database-normalization-local-db-assessment-2026-05-23.md) identified gaps between the executive summary claims and reality. Phases F–J addressed those findings:

| Phase | Description |
|---|---|
| F | Eliminated 3,567 FK orphans (ran cleanup script) and added ON DELETE CASCADE to `classes_changes`/`classes_notes` |
| G | Fixed compact timestamp write paths in `class-bulk-insert.php` and `scheduling_service.php`; migrated ~3,700 non-canonical timestamps to ISO format |
| H | Renamed `CourseID`/`Note` to `course_id`/`note` in 3 scheduling tables (~100 PHP references updated) |
| I | Dropped 6 dead columns from `classes` and `courses` (audit triggers updated) |
| J | Documented snapshot semantics, `partner_contacts` dual-identity, and updated this summary |

### Remaining items (low priority, optional)

| Item | Description |
|---|---|
| `classes` ItemCode outliers | 4 rows with typos in item codes |
| `classes.times` dual population | `times` text field and `start_time`/`end_time` both populated; actively used, keep both for now |
| `courses.path_live` | Single remaining `path_*` column; still read by `course.php` for launch URL |
| `venue_contacts` | Future table if venues need multiple contacts |
| `people` dual-key | `idir` as PK, `id` as relational key — tracked separately in issue #78 |
| PostgreSQL migration doc | Assessment at `docs/assessments/migration-and-platform/postgresql-migration.md` needs re-baselining (17→83 tables, 3→182 triggers) |
