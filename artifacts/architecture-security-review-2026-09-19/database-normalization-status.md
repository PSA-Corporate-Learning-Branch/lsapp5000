# Main database normalization: current status

Reviewed 2026-09-19 against the archived May assessments, current source and Git history, and the local `storage/course_management.db`.

**Assessment: the principal schema refactoring is implemented, including improvements beyond the May plan. The local database still fails the plan's data-cleanliness criteria. Treat implementation and operational closeout as separate statuses.**

This is a read-only assessment of the local database, not a production verification. No application code or database data was changed. Database inspection used SQLite URI `mode=ro` and `PRAGMA query_only=ON`; canonical schema comparisons used a separate in-memory database. The observations cannot establish whether cleanup was never applied locally or whether a later import/restore reintroduced the data.

## What is complete

| Area | Current evidence | Assessment |
| --- | --- | --- |
| Application FK enforcement | `includes/db_connection.php:32` enables `foreign_keys` on the main application connection | Implemented; enabling it does not retroactively remove existing violations |
| Course taxonomies | `topic_id`, `audience_id`, `delivery_method_id` reference lookup tables; old parallel taxonomy columns are gone | Original dual-representation cleanup implemented |
| Person references | 29 declared FK relationships reference `people.id`; none reference `people.idir` | Core conversion implemented |
| People primary key | Local `people.id` is the integer PK; all 166 IDs and case-insensitive IDIRs are distinct | May's optional issue #78 work is now implemented; Git records phase 6 on June 4 (`fe86830`) |
| Class assignments | `classes_people` replaces the former comma-separated person lists | Implemented; 4,710 assignment rows locally |
| Naming | No uppercase column names in local user tables; scheduling columns also converted | Naming migration implemented |
| Class child deletion | Both `classes_notes.class_id` and `classes_changes.class_id` have `ON DELETE CASCADE` | Implemented, although pre-existing orphans remain |
| Partner contacts | Contact rows now contain `person_id`, partner relationship, role, and retirement metadata; no copied name/email/IDIR columns | Beyond May's scope: normalized person edges shipped in August (`b334dd3`, `35cf14c`) |
| Active relationship uniqueness | No duplicate active course/person/role, class/person/role, or partner/person combinations in local data | Current data passes these checks; partial unique indexes are present |
| Constraints and audit infrastructure | 96 local CHECK clauses; 225 trigger names match the canonical schema's trigger names | Substantially implemented, with one CHECK discrepancy described below; trigger-name agreement is not a full trigger-body comparison |

Current local inventory: **889 courses, 3,659 classes, 166 people, 1,246 course-person rows, and 45 partner contacts**. There are **95 ordinary user tables, 3 FTS virtual tables, 13 FTS shadow tables, and 1 view**. SQLite also has its internal sequence table. `PRAGMA quick_check` returns `ok`; that structural result does not imply referential integrity. Course and course-FTS row counts both equal 889.

The code also added normalized course relationships, learning outcomes, hosting platforms, and technologies after the May review. This is continued relational modeling, not a codebase still stuck at the original Access schema.

## Where the May completion claims do not hold locally

### 1. Phase F: 3,587 foreign-key violations remain

The May executive summary says 3,567 violations were eliminated. Today's read-only `PRAGMA foreign_key_check` reports:

| Child → missing parent | Violations | Comparison with May 23 assessment |
| --- | ---: | --- |
| `classes_changes` → `classes` | 2,305 | Same count |
| `classes_notes` → `classes` | 1,153 | Same count |
| `courses_people` → `courses` | 84 | Same count |
| `classes` → `courses` | 25 | Same count |
| `classes_people` → `classes` | 13 | Additional category |
| `courses_hosting_platforms` → `courses` | 3 | Additional category |
| `courses_course_technologies` → `courses` | 2 | Additional category |
| `course_changes` → `courses` | 2 | Additional category |
| **Total** | **3,587** | **3,567 in the original four categories, plus 20** |

Matching counts do not prove that every underlying row is identical to May's snapshot. They do demonstrate that the current local database does not satisfy the claimed zero-violation outcome. None of the reported violations targets `people`.

`tools/cleanup_fk_orphans.php` still addresses the original four categories and children of classes it deletes. It does not address the four additional categories above. It also commits its main-database cleanup **before** checking whether violations remain. Running it unchanged is therefore not a complete closeout procedure. It also touches the newsletter database; it should not be treated as a main-database-only repair command.

Before deleting historical records, inspect recoverable parent records and choose restoration, remapping, or archival/deletion explicitly. The original script deletes history; this review did not run it.

### 2. Phase G: timestamp cleanup is incomplete and can recur through import

- All 3,659 `classes.requested` values have the documented `YYYY-MM-DD HH:MM:SS` shape.
- **101 `classes.modified` values still use `YYYY-MM-DD-HHMM`.** The other 3,558 have the documented shape.
- All 695 nonblank `courses.modified_at` values have the documented shape.
- `courses.requested` mixes 409 datetime values, 395 date-only values, and 85 blanks. That requires an explicit date-versus-timestamp policy; date-only historical values are not automatically wrong.

The existing `tools/migrate_normalize_timestamps.php` handles the remaining class modification format. However, `normalizeImportDatetime()` in `includes/import_helpers.php` does not handle that format. A direct, side-effect-free call with `2026-06-26-1350` returns the original string unchanged. `tools/import_csv_data.php` uses that helper for `modified`, and `scripts/setup.sh` does not call the timestamp migration. This is a concrete way for the gap to recur, not proof of the history of this particular database file.

Class/course clock times also still have legacy formats: **115 class start values, 38 class end values, and 1 course end value** are nonblank and outside `HH:MM`. These are counts of column values, not distinct classes. Examples include unpadded hours, AM/PM strings, and `N/A`. `tools/migrate_normalize_class_times.php`, introduced after the May assessment, exists to normalize them, but is not wired into `scripts/setup.sh`. This format check does not detect ambiguous but syntactically valid values such as `04:30` intended to mean afternoon.

### 3. Phase I: three obsolete path columns remain

`classes.course_category`, `courses.min_max`, and `courses.class_times` are absent. The remaining three supposedly dropped columns are present locally:

| Column | Nonblank rows |
| --- | ---: |
| `courses.path_lan` | 21 |
| `courses.path_staging` | 7 |
| `courses.path_nik` | 18 |

There is an intentional bootstrap detail: `database/schema.sql` retains these columns so the legacy import and `migrate_existing_links.php` can read them; `scripts/setup.sh` subsequently invokes `migrate_drop_dead_columns.php`. Their presence in the SQL source is therefore explained, but their presence in the current local database does not match the documented final state. Verify conversion into `courses_links` before dropping them.

`courses.path_live` remains intentionally, with 32 populated rows.

### 4. Small local/canonical discrepancies remain

Local and canonical table names, column names, column types/defaults/nullability/PK metadata agree. FK definitions also agree when SQLite's arbitrary FK numbering is ignored. However:

- Local `cohort_completions.posted_to_elm` lacks the canonical `CHECK(posted_to_elm IN (0, 1))` clause: 96 CHECK clauses locally versus 97 canonically.
- Five canonical index names are absent locally: `idx_comments_changeid`, `idx_files_changeid`, `idx_links_changeid`, `idx_timeline_changeid`, and `idx_partner_contacts_partner_id`. These are secondary indexes, not missing primary keys.
- No migration-history table was found under migration/schema-version naming patterns. The many individual scripts and a schema bootstrap do not by themselves establish which data migrations a particular database has received.

## Status of the May optional follow-ups

| May follow-up | Current status |
| --- | --- |
| Four class item-code outliers | **All four conditions remain:** two `TEM-2004-24` values, and two `ITEM-2446-*` class codes attached to a course with item code `ITEM-2366`. Verify history before correcting the latter. |
| `classes.times` redundancy | Still present and populated on all 3,659 classes. The class-creation service derives it from start/end values, and readers still consume it. A later simplification can derive display text at read time. |
| `courses.path_live` | Still intentionally retained. |
| Multiple venue contacts | Still an optional product requirement, not an unfinished mandatory normalization phase. |
| People integer primary key | Implemented June 4; remove this from a new outstanding-work list. |
| Partner dual identity | Superseded by the August person-edge model; May's description is now historical. |
| PostgreSQL assessment rebaseline | The archived assessment **was updated May 30**, after the summary. Its 74 ordinary tables / 182 triggers baseline is now behind the current 95 ordinary tables / 225 triggers. Normalization completion alone would not prove PostgreSQL readiness. |

Class names, venue/contact details, and delivery details recorded at the time of a class are deliberate historical snapshots. Keep that design. Differences from today's parent course or venue are not automatically normalization defects.

## Why passing tests can coexist with this state

`tests/Unit/ForeignKeyIntegrityTest.php` checks a freshly created test database, not `storage/course_management.db`. It is useful fixture coverage, but cannot certify the operational data.

`tools/import_csv_data.php` disables FK enforcement for import, commits, then re-enables it without a whole-database FK check at that boundary. Turning enforcement back on does not validate previously inserted rows. `scripts/setup.sh` runs the old cleanup later, but does not stop on every intermediate PHP failure and can reach its success message after one. Neither timestamp nor class-time normalization is called there. These are concrete gaps in preserving the normalized state after bootstrap/import.

## Recommended closeout

1. **Establish the authoritative deployment's state.** Repeat the read-only checks on production or a current production backup. The local findings do not establish production's condition.
2. **Prepare a reviewed repair on a copy.** Reconcile all eight orphan categories; normalize the remaining timestamp/time formats; verify path-to-link migration before removing dead columns; restore the missing constraint/indexes. Preserve delivery snapshots.
3. **Fix the import/setup verification boundary.** Handle the remaining legacy datetime format, normalize times, check return codes, and require a clean whole-database FK check before declaring success. Prove the fresh import and the upgrade of an existing database both finish in the intended state.
4. **Record a new closure assessment with execution evidence.** Track schema implementation, data repair, and deployment verification separately. Retain the May documents as historical reports. Address the four item-code outliers and optional `times` simplification after the integrity gaps.

The next work is a bounded integrity and migration closeout. The major person/taxonomy/junction-table redesign has already happened; the evidence does not support calling the local database fully finished.

## Sources reviewed

- `/Users/ahaggett/LSApp/docs-assessments-archive/overall-technical/database-normalization-review-2026-05-10.md`
- `/Users/ahaggett/LSApp/docs-assessments-archive/overall-technical/database-normalization-review-addendum-2026-05-19.md`
- `/Users/ahaggett/LSApp/docs-assessments-archive/overall-technical/database-normalization-local-db-assessment-2026-05-23.md`
- `/Users/ahaggett/LSApp/docs-assessments-archive/overall-technical/database-normalization-summary-2026-05-23.md`
- `/Users/ahaggett/LSApp/docs-assessments-archive/migration-and-platform/postgresql-migration.md` (dated May 30)
- Current `database/schema.sql`, the local database, Git history, connection/import helpers, setup script, relevant normalization migrations, and integrity/migration tests.
