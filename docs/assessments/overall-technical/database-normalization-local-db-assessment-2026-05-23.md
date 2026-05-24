# Database Normalization Assessment Against Live Local DB

**Date:** 2026-05-23  
**Scope reviewed:** `docs/assessments/overall-technical/database-normalization-summary-2026-05-23.md`, `docs/assessments/migration-and-platform/postgresql-migration.md`, `database/schema.sql`, and the live local SQLite database at `storage/course_management.db`

## Bottom line

The database is in a better place than it was before the normalization work, especially in the core `courses` / `classes` / `people` area. The main wins are real:

- person references have largely moved from loose text identifiers to integer foreign keys
- the primary course and class tables are now mostly snake_case
- several status and boolean-like columns are constrained
- the major lookup tables (`topics`, `audiences`, `delivery_methods`) are now first-class relations

That said, the executive summary is more optimistic than the live database warrants. The current local database is **not yet in a fully trustworthy normalized state** because it still contains **3,567 foreign key violations** and a meaningful amount of residual semantic ambiguity, mixed timestamp formats, and denormalized snapshot data. For PostgreSQL readiness, this is better than the old Access-shaped schema, but not yet clean enough to call “migration-ready.”

## What is genuinely better now

### 1. The person-reference cleanup appears to have paid off

All sampled `*_person_id` references in the normalized core tables resolve correctly to `people.id`, and `people.id` itself is fully populated and unique in the live database (`129/129` rows populated, `129` distinct values).

This is a substantial improvement over text-based IDIR joins because:

- join logic is simpler
- referential integrity is expressible in the schema
- PostgreSQL migration will not have to preserve text identifiers as pseudo-keys everywhere

### 2. Core naming consistency is materially better

The main legacy tables do now use snake_case. Across the live database, only three tables still expose mixed-case columns:

- `course_scheduling_config.CourseID`
- `course_scheduling_notes.CourseID`, `course_scheduling_notes.Note`
- `scheduling_classes.CourseID`

That is a much better state than a schema where `CourseID`, `course_id`, and `courseId` all coexist in the same domain.

### 3. Constraint coverage is better on the headline tables

The live schema now enforces meaningful enumerations on core entities, for example:

- `courses.status`
- `classes.status`
- `people.status`
- `partners.status`
- `courses_changes.progress`

These are populated cleanly in the live DB with no nulls in the sampled status columns.

### 4. Lookup normalization is real

`courses.topic_id`, `courses.audience_id`, and `courses.delivery_method_id` are proper foreign keys. This is structurally better than storing free-text taxonomy values everywhere. The FTS table is also in sync with `courses` in the local DB (`865` `courses`, `865` `courses_fts`, `0` missing).

## What is still weak or incomplete

### 1. The live DB still has 3,567 foreign key violations

This is the most important finding.

`PRAGMA foreign_key_check` on `storage/course_management.db` reports:

- `classes_changes -> classes`: `2,305` violations
- `classes_notes -> classes`: `1,153` violations
- `courses_people -> courses`: `84` violations
- `classes -> courses`: `25` violations

That means the normalization work improved the schema definition more than it improved the actual persistent data. A normalized schema with thousands of orphaned rows is still operationally weak.

This also undercuts the summary’s claim that orphaned records were fully reconciled. At minimum, that statement is not true for the current local database file.

### 2. Some denormalized fields remain and are still actively populated

The remaining “low priority” items in the summary are not theoretical. They are present in the live DB:

- `courses.min_max` still populated in `7` rows
- `classes.times` plus `start_time` / `end_time` populated together in `3,579` rows
- `courses.path_*` columns populated in `44` rows
- `courses.class_times` / `class_days` / `min_max` legacy text fields populated in `565` course rows

These are not catastrophic, but they mean the schema is still carrying parallel representations of scheduling and delivery facts.

### 3. Typing is still loose in ways PostgreSQL will expose

Many date and timestamp fields are still plain `TEXT`, and the data is not consistently formatted.

Examples from the live DB:

- `courses.requested` mixes `date_only` values (`391` rows) with ISO timestamps (`388` rows), plus blanks
- `courses.modified_at` is mostly ISO timestamps (`668`), but includes blanks (`195`) and at least two space-separated timestamp values
- `classes.modified` is especially loose: most values fall into an “other” bucket (`3,440`) with additional `YYYY-MM-DD-HHMM` (`122`) and compact `YYYYMMDDHHMMSS` (`18`) formats

This is one of the main places where SQLite tolerance hides design debt. PostgreSQL will force sharper choices around `date`, `timestamp`, and input normalization.

### 4. Some columns still encode multi-valued or weakly-defined facts as free text

`classes.course_category` is the clearest example. It has `135` distinct values in the live DB, many of which are comma-delimited combinations rather than atomic categories.

That is not normalized. If those values matter structurally, they should move to:

- a lookup table for categories
- a junction table between classes and categories

If they are just display snapshots, that should be stated explicitly and treated as such.

### 5. Snapshot semantics are still carrying a lot of redundancy

The `classes` table stores duplicated course and venue data. Some of that is intentional and defensible if classes are meant to preserve point-in-time snapshots. But the live DB shows substantial divergence:

- `999` classes have `course_name` different from the current `courses.course_name`
- `3,385` classes have `item_code` different from the current `courses.item_code`
- `133` classes differ from their linked `venues` row on sampled venue snapshot fields

This is not automatically wrong. Historical snapshots are a valid design. But if that is the intent, it needs to be treated as a deliberate pattern, not as partial normalization. Snapshot columns should be documented as immutable historical fields, with application code preventing accidental “sync back” behaviour.

### 6. The schema is not globally normalized to the same standard

The summary reads as if the whole database is now uniformly normalized. The live DB says otherwise.

The database now contains:

- `83` tables
- `104` indexes
- `182` triggers

The normalization effort clearly improved the original course-management core, but the wider application has grown into a much larger schema surface. Some newer or adjacent subsystems still use legacy naming (`CourseID`), free-text actor fields (`created_by`, `assign_to`), or stand-alone tables without relational structure beyond a single domain table.

That is not unusual for an app this size, but it means the summary should be read as a **core-domain cleanup**, not as a complete database normalization.

### 7. `people` still uses a dual-key pattern

`people` has:

- `idir TEXT PRIMARY KEY`
- `id INTEGER UNIQUE`

The new foreign keys correctly point at `people.id`, which is good. But keeping `idir` as the primary key while using `id` as the relational join key is awkward long-term.

This is workable in SQLite and PostgreSQL, but it creates unnecessary ambiguity:

- which identifier is canonical at the data model level?
- which one should downstream systems reference?
- which one should future tables use by default?

For a future PostgreSQL migration, a cleaner design would be:

- `people.id` as the primary key
- `people.idir` as a `UNIQUE NOT NULL` natural key where applicable

### 8. `partner_contacts` still has a dual identity path

The summary notes that `partner_contacts.idir` was retained intentionally. The live DB supports the idea that this is not fully clean yet:

- `3` rows have both `idir` and `person_id`
- `0` rows have neither

This is acceptable if the table intentionally supports both employees and non-employees. But then the model should make that explicit, for example by documenting the allowable states:

- employee contact: `person_id` set, optional cached `idir` null
- non-employee contact: `person_id` null, free-text identity fields populated

Right now it still reads like a transitional dual-key design.

## PostgreSQL implications

The PostgreSQL migration assessment in `docs/assessments/migration-and-platform/postgresql-migration.md` is now materially stale.

It describes a database of roughly:

- `17` core tables
- `24` indexes
- `3` triggers

The live local DB now has:

- `83` tables
- `104` indexes
- `182` triggers

That does not mean the migration is impossible, but it does mean the original effort estimate is no longer reliable. The migration problem is now larger in at least four ways:

1. There is much more schema surface to translate.
2. There is much more trigger logic, especially audit and FTS-related behaviour.
3. There are still SQLite-native features in active use (`PRAGMA`, FTS5, `datetime('now', 'localtime')`, `AUTOINCREMENT`, `INSERT OR ...` patterns elsewhere in the codebase).
4. The live data still contains referential-integrity failures that PostgreSQL import will not tolerate.

The good news is that the normalization work reduced some of the worst blockers:

- fewer text-based pseudo-foreign-keys
- better naming consistency in the core domain
- better lookup-table structure
- cleaner enum-like constraints

So the migration is easier than it would have been before Phase A-E. It is just not as close to “drop-in portable” as the executive summary suggests.

## Overall judgment

**Yes, the database is in a better place now, but only if “better” is interpreted as “structurally improved in the core domain,” not “finished” or “fully normalized.”**

My assessment by category:

- **Schema direction:** better
- **Naming consistency:** much better in the core domain
- **Referential design:** better on paper, but not yet clean in persisted data
- **Type discipline:** improved, still weak for dates/timestamps and several text fields
- **True normalization level:** improved to a mixed state, not consistently 3NF-quality across the live app
- **PostgreSQL readiness:** better than before, but still blocked by data cleanup and SQLite-specific behaviour

## Recommended next steps

1. Treat foreign key cleanup as unfinished work, not as a closed item.
   The `3,567` current FK violations should be eliminated before calling the core schema normalized.

2. Promote timestamp/date normalization to a first-class migration task.
   Pick canonical types and formats now for `requested`, `modified`, `effective_date`, `start_date`, `end_date`, and related fields.

3. Decide which duplicated class fields are historical snapshots versus accidental redundancy.
   Then document and enforce that decision in schema comments and write paths.

4. Normalize or explicitly de-scope `classes.course_category`.
   A multi-valued free-text category column will become a recurring source of query and migration pain.

5. Finish the naming cleanup outside the original core tables.
   The remaining `CourseID` / `Note` mixed-case columns are small, but they are exactly the kind of residue that complicates PostgreSQL cutover and long-term maintenance.

6. Update the PostgreSQL migration assessment.
   It should be re-baselined against the actual 2026-05-23 schema and current data-quality state, not the smaller earlier schema.

7. Consider converging `people` onto a single canonical primary key.
   Keeping `id` as the relational key and `idir` as a unique business identifier would be cleaner.

## Final answer

The normalization work was worthwhile and materially improved the database design in the course-management core. But the live local database does not yet support the stronger claims in the executive summary. The biggest gap is operational integrity: thousands of FK violations still exist, and several legacy text and snapshot patterns remain active. For PostgreSQL planning, the correct conclusion is: **good progress, incomplete cleanup, and migration effort still materially larger than the existing migration memo suggests.**
