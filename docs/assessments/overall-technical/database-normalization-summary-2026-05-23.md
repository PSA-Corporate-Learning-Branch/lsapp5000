# Database Normalization — Executive Summary

**Date:** 2026-05-23
**Issue:** [#83 Database normalization cleanup](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/83)
**Status:** Complete (phases A–E shipped; 6 minor out-of-scope items remain)
**Detailed history:** [Normalization Review (2026-05-10)](database-normalization-review-2026-05-10.md) and [Addendum (2026-05-19)](database-normalization-review-addendum-2026-05-19.md)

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

- **Enforced foreign keys** — orphaned records are rejected at write time
- **Consistent snake_case naming** — no more guessing which convention a column uses
- **Type-safe constraints** — status fields, boolean flags, and enum columns all validate at the schema level
- **Single source of truth** — no duplicate text/FK columns storing the same relationship
- **Clean migration path** — the schema is PostgreSQL-compatible without case-folding workarounds

### Remaining items (low priority, optional)

These are minor data quality items from the original review that don't affect application correctness:

| Item | Description |
|---|---|
| `classes` ItemCode outliers | 4 rows with typos in item codes |
| `classes.times` dual population | `times` text field and `start_time`/`end_time` both populated; pick one |
| `courses.min_max` | Legacy text field alongside proper `min_enroll`/`max_enroll` integer columns |
| `path_*` columns | 4 legacy file path columns — audit usage and drop if unused |
| `venue_contacts` | Future table if venues need multiple contacts |
| Classes snapshot comment | Document the "do not sync from courses" rule in `schema.sql` |
