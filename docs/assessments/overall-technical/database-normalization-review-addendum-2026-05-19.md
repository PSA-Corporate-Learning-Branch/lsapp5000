# Database Normalization Review — Addendum

**Date:** 2026-05-19
**Companion to:** [Database Normalization Review (2026-05-10)](database-normalization-review-2026-05-10.md)
**Tracking issue:** [#83 Database normalization cleanup (course_management.db)](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/83) — **keep open**

A material amount of the work proposed in the 2026-05-10 review has now shipped. This addendum reconciles what's done, what's partially done, and what remains, so the umbrella issue (#83) can stay open as a living checklist rather than be re-derived from the original report.

## Status at a glance

| Phase | Status | Notes |
|---|---|---|
| A — Cheap wins (FKs + empty columns) | **Done** | FK enforcement on; orphans reconciled; empty Path columns dropped |
| B — Collapse dual representations | **Mostly done** | Text columns dropped for Topics/Audience/Method; `partner_contacts.idir` still parked behind issue #78 phase 5 |
| C — People-as-FK on courses/classes | **Done** | All single-IDIR columns converted to FKs (#103, #104) and CSV import populates them (#107) |
| D — Type the enums + booleans | **Partial** | Major flags normalized; HUB state consolidated; several smaller TEXT columns remain |
| E — Naming convention pass | **E.1 done** | `courses` columns all renamed to snake_case; compatibility view dropped; `api/` folder retired as part of closeout. See b-novak's comment on #83. E.2 (classes/venues/people) still to come. |

## What's shipped since the original review

The commit history (2026-05-10 → 2026-05-19) has resolved most of phases A and B and made meaningful progress on C and D.

### Phase A — done

- **FK enforcement is on.** `PRAGMA foreign_keys = ON` is now set at connection time in `includes/db_connection.php` (line 32).
- **Orphans reconciled** with a regression guard (`16f25d9 Clean up FK orphans + add integrity regression guard`).
- **Empty columns dropped:** `courses.PathTeams`, `courses.folder_path` (`2dc08c5`).
- **Stale free-text overloaded column dropped:** `courses.elearning` (`8cf2a65`).

### Phase B — mostly done

- **Topics/Audience/Method text columns dropped** in favour of the FKs (`59d1cbd`, `42237f4`, `5eb35a8`).
- **`courses.Category` retired** (`ce41a5a`) — the unparseable 82-distinct-value column is gone.
- **`partner_contacts.idir` still present.** Cut-over is gated on the IDIR rename work in issue #78 phase 5, which has landed (`42425f0 Add IDIR rename admin workflow`). Worth a follow-up grep pass to confirm no readers remain before dropping the column.

### Phase C — done

- **`classes_people` junction landed** (`4d4247a Migrate classes.Facilitating to classes_people junction`) replacing the comma-split-and-trim pattern.
- **`classes.avAssigned` dropped** (`9f21082`).
- **`courses` person columns converted to FKs:** `CourseOwner` (`b3e1c40`), `Developer`, `TaxProcessedBy`, `TaxProcessed` (`eb978c3`), `RequestedBy` → `requested_by_person_id`, `modifiedby` → `modified_by_person_id` (`357a2e2`, merged via #103).
- **`classes` person columns converted to FKs:** `Assigned` → `assigned_person_id`, `RequestedBy` → `requested_by_person_id`, `ModifiedBy` → `modified_by_person_id`; the two vestigial `CheckedBy`/`Shipper` columns dropped (`4b0e001`, merged via #104).
- **CSV import path updated** to populate the new FK columns + `classes_people` junction (`6a923d8`, merged via #107).

### Phase D — partial

- **CHECK constraints added** on `courses.Status` (`480c39b`), `courses.Levels` (`ded9b76`), `classes.Status` (`186cc8b`), `classes.Region` (`2e9304f`).
- **Booleans normalized to INTEGER 0/1:** `courses.Featured` (`0fecdbd`), `courses.isMoodle` (`4d0e224`), `venues.Active` (`18f6abe`).
- **`courses.WeShip` dropped** (`48c5a2b`).
- **HUB state machine consolidated** — the parallel column quartet (`HUBInclude` / `HubIncludePersist` / `HubIncludePersistState` / `HubExpirationDate`) is now `hub_published` + `hub_persistent` + `hub_persist_state` + `hub_persist_message` + `hub_expires_at` (`2a9f017`, `531581e`, `9a917d0`). Finding #7 is closed.
- **Still pending:** the smaller remaining TEXT flags scattered through `courses`/`classes`, and the inconsistent date/timestamp column types (`Modified`, `EffectiveDate`, etc.).

### Out-of-scope items from the original review that remain open

These weren't in the "phase" sequencing but were called out in findings:

- **`classes` `ItemCode` outliers** — two `TEM-2004-24` rows missing the leading `I`, two `ITEM-2446-x` classes on a course coded `ITEM-2366`. Trivial data fix.
- **`classes.Times` vs `StartTime`/`EndTime`** still both populated on 3,569 rows. Pick one and derive the other.
- **`courses.MinMax`** string column alongside the `MinEnroll`/`MaxEnroll` integers. Drop.
- **Remaining `Path*` columns** (`PathLAN`, `PathStaging`, `PathLive`, `PathNIK`) — confirm usage and drop the unused ones.
- **`venue_contacts` table** if/when venues need more than one contact.
- **Snapshot intent comment in `schema.sql`** above the `classes` definition — codify the "do not sync from courses" rule for future readers.

## Phase E — naming conventions, and b-novak's comment on #83

b-novak [flagged on #83](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/83#issuecomment) that the legacy tables mix `PascalCase` and `snake_case` conventions, sometimes within the same table (`people`, `courses` are the cited examples), and noted that this *"will probably be easier to address at an earlier stage than down the road once there are more tables/data"* — and could cause issues in a future Postgres move.

This corresponds directly to **Phase E (finding #9)** in the original review, which has not been started.

The concern is real and worth taking seriously now that phases A–D have shrunk `courses` and `classes` enough to make a rename pass tractable:

- **Postgres case-folding gotcha.** Postgres folds unquoted identifiers to lowercase, so `CourseID` in DDL becomes `courseid` at query time unless every reference is double-quoted. PHP code that writes `SELECT CourseID FROM courses` works in SQLite (case-insensitive identifiers) but would silently break in Postgres unless every quoted identifier is preserved on the way out. Renaming to `course_id` now removes that landmine before it becomes a migration blocker.
- **The window is closing.** Every new junction table or service function written against the legacy columns multiplies the rename cost. `classes_people` already had to choose a side (it chose `person_id`, `class_id`). Future tables will face the same choice.
- **Compatibility views make this safer than it looks.** The original review's recommendation — rename the underlying columns/tables and add `CREATE VIEW courses_legacy AS SELECT CourseID, CourseName, ... FROM courses` — means application code can migrate in passes rather than all at once. The view layer can be peeled off page-by-page.

**Recommendation:** treat Phase E as a real phase, not optional cosmetic work, and sequence it before any serious Postgres exploration begins. A reasonable sub-phasing:

1. **E.1** — Rename pass on `courses` (largest blast radius, most rewarding) behind a compatibility view. Migrate readers one entrypoint at a time. **Status: done (2026-05-21).** Shipped as 13 incremental PRs (#109–#121) renaming readers behind a `_courses`-backed view, then a closeout PR that dropped the view, renamed `_courses` → `courses`, rebuilt FTS on the snake_case shadow, and retired the unused `api/` folder.
2. **E.2** — Same for `classes`, `venues`, `people`.
3. **E.3** — Drop the compatibility views once all readers are switched.

Each sub-phase is independently shippable and reversible until the view is dropped.

## Issue #83 — next checkpoint

Suggested updates to the umbrella issue:

- Tick off phases A and B as substantially complete.
- Carve out the remaining Phase C person-FK columns as a discrete sub-task (small, mechanical, can be one PR per table).
- Add a Phase E sub-task that explicitly references b-novak's comment and the Postgres rationale, so the naming-convention work isn't accidentally dropped as "cosmetic."
- Keep the issue open until Phase E is at least scheduled — closing it now would lose the through-line back to the original report.

---

## Phase E completion update — 2026-05-22

Phase E is fully landed. All sub-phases shipped today behind shadow+view migrations (large-blast-radius tables) or direct RENAME COLUMN (narrow-caller tables).

### Phase E completion timeline

| Sub-phase | Status | PRs |
|---|---|---|
| E.1 `courses` snake_case | Done (2026-05-21) | #109–#122 |
| E.2 `venues` snake_case | Done (pre-this-session) | commit a97aee6 |
| E.2 `classes` snake_case | Done (2026-05-22) | #126–#134 (7 reader batches + closeout) |
| E.3 classes junction tables (`classes_changes`, `classes_notes`, `classes_people`) — snake_case + person-FK conversion | Done (2026-05-22) | #135 |
| E people | Done (2026-05-22) | #136–#143 (8 PRs — schema + 6 reader batches + closeout) |
| E courses junction tables (`courses_people`, `courses_notes`, `courses_links`) | Done (2026-05-22) | #144 (bundled — narrow caller set) |
| E `creqID` PK rename on classes_changes/notes | Done (2026-05-22) | #145 |
| E `courses_links.created_by` → `created_by_id` INTEGER FK | Done (2026-05-22) | #146 |

### Column renames shipped in Phase E

- `people` (13 columns): IDIR→idir, Role→role, Name→name, Email→email, Status→status, Phone→phone, Title→title, Super→super, Director→director, Pronouns→pronouns, Colors→colors, iStore→istore, GUID→guid
- `courses` — 50+ columns renamed in E.1 (CourseID→course_id, etc.)
- `classes` — 52 columns renamed in E.2
- `venues` — full snake_case pass
- `classes_changes`: PascalCase columns + creqID→id; RequestedBy/CompletedBy TEXT → `requested_by_person_id`/`completed_by_person_id` INTEGER FKs
- `classes_notes`: creqID→id, NotedBy→`noted_by_person_id`
- `courses_people`: CourseID→course_id, Role→role, Date→date
- `courses_notes`: CourseID→course_id, Note→note
- `courses_links`: CourseID→course_id; `created_by` TEXT → `created_by_id` INTEGER FK

Migration pattern that proved out:

- **Tables with broad caller sets** (`courses`, `classes`, `people`): shadow-table + compatibility-view + INSTEAD OF triggers. Readers migrated in incremental PRs grouped by surface area; closeout PR drops the view and renames `_table` → `table`. Allowed bisecting and easy revert per batch.
- **Tables with narrow caller sets** (junction tables, `venues`): direct `ALTER TABLE … RENAME COLUMN`. SQLite ≥3.25 auto-rewrites references in PKs, indexes (including partial-index expressions), FK clauses, and trigger bodies — no manual rebuild needed except for audit triggers whose JSON keys must change to snake_case.
- **Audit triggers**: always recreated with snake_case JSON keys. Historical `audit_log` rows retain PascalCase keys indefinitely; templates that render them (e.g. `course.php` team-change timeline) read both keys for backward compat: `$ctx['role'] ?? $ctx['Role']`.

### Saved-query rewrite — closed as moot

Both dev and prod have **0 rows** in `saved_queries`. Nothing to rewrite. SQLite is case-insensitive for column lookups so even PascalCase-style writes like `SELECT Name FROM people` still resolve to snake_case columns — the actual risk was only on names with underscores added (`CourseID` → `course_id`), and there are no saved queries against the affected tables.

### Issues uncovered while validating Phase E (all fixed)

A `./scripts/setup.sh` from scratch surfaced several latent issues that hadn't been Phase E specifically but had been broken or inconsistent across all backup DBs going back months:

- **`tools/import_csv_data.php` gaps** (PR #147): `classes` table had no `csvAliases` entry, so all 38 PascalCase CSV headers (`ClassID`, `CourseID`, `StartDate`, …) were silently dropped after the Phase E.2 classes rename. Five `courses.hub_*` aliases (`HUBInclude`, `HubExpirationDate`, etc.) were also missing. `hub_persist_state` CHECK constraint rejected the 23 legacy `moallen` values — added a courses-block preprocessor that maps moallen → active (consistent with the Phase D consolidation).
- **`partner_contacts.person_id` never backfilled on fresh imports** (PR #148): partners JSON imported before people CSV, so the `(SELECT id FROM people WHERE idir = …)` subquery resolved to NULL for every contact. Pre-existing #78 phase 2b bug, not Phase E. Added a post-CSV backfill UPDATE at the same point where other normalizations run (role_level, course team role names).
- **Setup.sh migrations clobbering Phase-E triggers** (PR #149 — critical): `setup.sh` loaded `schema.sql` (which defines snake_case audit triggers) and then ran three legacy migrations (`migrate_class_evaluations_columns`, `migrate_courses_people_ended_at`, `migrate_people_id_surrogate`) that unconditionally dropped and recreated those triggers with stale PascalCase references — `NEW.ClassID`, `NEW.CourseID`, `NEW.IDIR`. Every insert/update/delete on those tables threw `no such column: NEW.ClassID`. Surfaced via `class-bulk-insert.php`. Each migration now short-circuits when it detects the post-Phase-E canonical schema.
- **Stale PascalCase `$row['X']` reads across 10 templates** (PR #150): PHP arrays are case-sensitive, so `$row['CourseName']` returns null when the query returns `course_name`. Affected `requests.php` (the request-kind picker), `learninghub/partners/dashboard.php` (entire edit-course form), `course.php` (delete-team-history form + scheduler card), `course-changes/view.php`, `scheduling/{edit-class,edit-series,my-schedule}.php`, `includes/email_service.php`, `includes/auth.php`. All silent — rendered as empty fields, broken links, or empty filters.
- **LearningHUB Status form: `'Request'` vs `'Requested'` CHECK constraint** (PR #151 — pre-dates Phase E): radio buttons submitted `value="Request"` but `courses.status` CHECK only accepts `Requested`. Surfaced when PR #150 fixed the read side of the form (making it actually editable). Both radio buttons now `value="Requested"` and the two strict `=== 'Request'` comparisons updated.

### Remaining work on issue #83

Phase E is done. The remaining items, all called out in the original review and the addendum above:

**Phase B tail — drop `partner_contacts.idir`** (not as cheap as originally framed). The column has 53 of 56 rows non-empty, but only 3 rows resolve to a `person_id`. The other ~50 are external contacts (placeholders like `'unknown'` or stale staff IDIRs). Multi-step migration:
1. ~~Migrate JOINs in `partner_view.php` and `course.php`~~ — **DONE (PR #152, 2026-05-22).** Both `LEFT JOIN people p ON LOWER(pc.idir) = LOWER(p.idir)` swaps converted to `LEFT JOIN people p ON p.id = pc.person_id`. Semantics preserved because PR #148 backfilled person_id for the same staff rows the LOWER-idir join used to find.
2. Migrate the remaining IDIR-only lookups (`learninghub/partners/lookup-person.php`, `learninghub/partners/new-partner-form.php`) to person_id (these are by-current-user searches, not JOINs).
3. Decide on a replacement for the `'unknown'` placeholders — keep a thinner `display_idir` text column? Drop entirely and rely on `name`?
4. Migrate INSERT paths in `partners/index.php` (3 places), `learninghub/partners/new-partner-form.php`, `tools/import_csv_data.php`.
5. Retire `includes/person_service.php`'s `partner_contacts.idir` rename-cascade.

**Phase D tail — smaller drift items:**
- Remaining TEXT flags scattered through `courses`/`classes`.
- Inconsistent date/timestamp column types (`Modified`, `EffectiveDate`, etc.).

**Out-of-scope items from the original review, still open:**
- `classes.ItemCode` outliers — 2× `TEM-2004-24` missing the `I`, 2× `ITEM-2446-x` on a course coded `ITEM-2366`. Trivial data fix.
- `classes.Times` vs `start_time`/`end_time` dual-populated on 3,569 rows — pick one and derive the other.
- `courses.MinMax` string column alongside `min_enroll`/`max_enroll` integers — drop.
- Remaining `path_*` columns (`path_lan`, `path_staging`, `path_live`, `path_nik`) — usage check + drop unused.
- `venue_contacts` table (if/when venues need more than one contact).
- Snapshot-intent comment in `schema.sql` above the `classes` definition — codify the "do not sync from courses" rule.
