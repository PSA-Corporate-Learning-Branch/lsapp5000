# course_management.db — Normalization Review

**Date:** 2026-05-10
**Source:** `storage/course_management.db`
**Scope:** Snapshot of the main course management SQLite database with concrete normalization observations and recommended changes. Row counts and drift checks queried live; intentional venue snapshot pattern preserved per project guidance.

## Database at a glance

| Metric | Count |
|---|---|
| courses | 864 |
| classes | 3,570 |
| people | 128 |
| venues | 306 |
| partners | 32 |
| course–person links | 1,123 |
| tables total | ~85 |

The schema spans three eras layered on top of each other:

1. **Legacy MS Access tables** — `courses`, `classes`, `venues`, `people` — PascalCase columns, TEXT for everything, no real types or constraints.
2. **Modern lookups added later** — `topics`, `audiences`, `delivery_methods`, `course_team_roles`, `partners`, `platforms`, `teams` — clean snake_case, autoincrement PKs, slugs, `display_order`.
3. **Active migrations in flight** — `people.id` surrogate (issue #78), denormalized text columns (`Topics`/`Audience`) running in parallel with their FK columns, dual `idir`/`person_id` on `partner_contacts`.

## What's already healthy

- **Audit logging.** Insert/update/delete triggers on the major tables write structured JSON diffs to `audit_log`.
- **Lookup tables.** `topics`, `audiences`, `delivery_methods`, `platforms` are well-shaped (id, name, description, slug, display_order).
- **Junction tables.** `courses_people`, `courses_development_partners`, `functions_people`, `functions_teams` follow standard many-to-many patterns.
- **Sub-entity tables.** `courses_notes` and `courses_links` are extracted cleanly with `created_by_id` already pointing at `people.id`.
- **FTS indexes.** `courses_fts` kept in sync via triggers.
- **Surrogate-PK migration on people.** 128/128 rows have `people.id` populated — phase 4 is in place.

## Findings — ranked by impact

Severity legend: **High** = integrity-affecting · **Med** = drift / consistency · **Low** = tidy-up

### 1. [High] Foreign keys are declared but not enforced

`PRAGMA foreign_keys` returns `0`. The `FOREIGN KEY (...)` clauses on `courses`, `classes`, `partner_contacts`, etc. are documentation only — nothing is being checked at write time. Concrete drift this has allowed:

| Check | Bad rows |
|---|---|
| `classes.CourseID` → missing `courses` row | **25** |
| `courses.CourseOwner` (IDIR text) → missing `people.IDIR` | **9** |
| `courses.Developer` (IDIR text) → missing `people.IDIR` | **4** |
| `courses.RequestedBy` (IDIR text) → missing `people.IDIR` | **290** |
| `classes.VenueID` → missing `venues.VenueID` | 0 |

> Note: turning on `PRAGMA foreign_keys = ON` blindly will fail on the orphans above; they need to be reconciled first.

### 2. [High] Person references stored as IDIR strings

Across `courses` and `classes`, person fields are stored as raw IDIR text instead of FK references to `people.id` (or even `people.IDIR`):

| Column | Populated rows | Distinct values | Note |
|---|---|---|---|
| `courses.CourseOwner` | 494 | 61 | single IDIR |
| `courses.Developer` | — | 44 | single IDIR |
| `courses.RequestedBy` | — | 51 | single IDIR (290 orphans — many requesters aren't in `people`) |
| `courses.modifiedby` | — | 12 | single IDIR — lower-case column name vs `RequestedBy` |
| `courses.TaxProcessedBy` | — | 4 | single IDIR |
| `classes.Facilitating` | 3,570 | — | **comma-separated list of IDIRs** (e.g. `srose, abarthor`) — 6 rows have multiple |
| `classes.Assigned` | — | — | single IDIR |
| `classes.avAssigned` | — | — | can also be comma-separated |
| `classes.CheckedBy`, `classes.ModifiedBy`, `classes.RequestedBy`, `classes.Shipper` | — | — | single IDIR text |

The phase-4 migration of `people.id` already gives you the integer surrogate. The next two natural extensions:

- `courses` single-person fields → nullable `*_person_id` FK columns (and drop the IDIR text once cut over).
- `classes.Facilitating` / `avAssigned` → a `classes_people` junction with `(class_id, person_id, role)`. Same shape as `courses_people`. Removes the comma-split-and-trim every read does today.

### 3. [High] Comma-separated tag lists in TEXT columns

Several columns store multi-valued data as comma-joined strings:

| Column | Distinct values | Example | Replacement |
|---|---|---|---|
| `courses.Topics` | — | `Culture Building,Diversity and Inclusion` | junction `courses_topics(course_id, topic_id)` |
| `courses.Audience` | — | `All Employees, Core, Mandatory` | junction `courses_audiences` |
| `courses.Category` | **82** | `Health, Safety and Well-Being, Core` — commas inside categories *and* as separators | kill it — same data lives in `Topics`/`Audience` |
| `courses.Levels` | 5 | `Core`, `Mandatory`, `Executive` | FK to a `course_levels` lookup, or single enum column |
| `classes.Facilitating` | — | `srose, abarthor` | covered in finding #2 |

`Category` in particular is a mess: 82 distinct values, mixed delimiters, and trailing commas (`Workplace Culture ,`) — not safely splittable without manual cleanup.

### 4. [Med] Dual representation: text + FK held in parallel

Three taxonomies have *both* the legacy text column and the new FK column populated for nearly every row:

| Pair | Text populated | FK populated |
|---|---|---|
| `Topics` / `topic_id` | 675 | 675 |
| `Audience` / `audience_id` | 666 | 662 |
| `Method` / `delivery_method_id` | 758 | 758 |

If the FK is the source of truth, drop the text columns (and remove them from the audit triggers and FTS). If the text is still being read by some pages, do an audit-and-cut pass before deleting.

`partner_contacts` has the same pattern (`idir` + `person_id` both present) — same fix applies once the rename-IDIR work in phase 5 lands.

### 5. [Note] `classes` is a delivery-event log, not a normalized child of `courses`

> **By design — leave alone.** The denormalization in `classes` is the feature, not the bug. A class row records what was actually delivered on a given date: which venue (and the venue's contact details that day), what the course was called at the time, what category it was filed under, how it was delivered, what days it ran on. If the course gets renamed or recategorized later, the delivery history stays intact. Same rationale as the venue snapshot.

Columns that fall under this "state at time of delivery" pattern and should be left as-is:

- **Venue block** — `VenueName, VenueCity, VenueAddress, VenuePostalCode, VenueContactName, VenuePhone, VenueEmail, VenueAttention`
- **Course identity at delivery** — `CourseName` (999 of 3,570 already differ from the current course title), `CourseColor`, `CourseCategory`
- **Delivery details** — `DeliveryMethod`, `CourseDays`, `StartTime`/`EndTime`, `Times`

The 0-mismatch columns (`CourseColor`, `CourseCategory`) just mean nothing has been changed on the parent course yet for those values — they're still serving the snapshot role.

> **By design — leave alone.** `classes.ItemCode` is the class's *own* identifier, derived from the course's base code plus a per-class incrementer (course `ITEM-2089` → class `ITEM-2089-3`). 3,366 of 3,370 populated rows match the `<course-code>-N` pattern.

Things worth doing in this area, all small:

- Codify the intent. A short comment block in `schema.sql` above the `classes` definition saying "these fields are point-in-time snapshots, do not sync from `courses`" prevents future readers from "fixing" them. Names like `course_name_at_delivery` would be even clearer, but renaming columns has higher cost.
- Clean up 4 outlier `ItemCode` values: two `TEM-2004-24` rows missing the leading `I`, and two `ITEM-2446-x` classes sitting on a course whose code is `ITEM-2366` (likely a wrong `CourseID`).
- `Times` vs `StartTime`/`EndTime` is still real redundancy — 3,569 rows have both populated. Pick one. (`Times` looks like the rendered `"9:00am - 4:30pm"` string — derive it on read.)

### 6. [Med] Booleans and enums stored as TEXT

Pervasive across the legacy tables. Same column often mixes encodings (`"Yes"`, `"No"`, `"1"`, `"0"`, `""`, `NULL`):

| Column | Distinct values | Sample |
|---|---|---|
| `courses.Featured` | 4 | `0`, `Yes`, `""`, `1`, `No` |
| `courses.WeShip` | 2 | Yes/No |
| `courses.elearning` | **332** | looks like a misused boolean — column got reused for free text |
| `courses.isMoodle` | 4 | mixed |
| `courses.HUBInclude` | 3 | … |
| `courses.Status` | 4 | Active, Draft, Inactive, Requested |
| `courses.Levels` | 5 | Core, Complementary, Mandatory, All Employees, Executive |
| `courses.Method` | 6 | Classroom, eLearning, Blended, Webinar, Curated Pathway, Blended Format |
| `classes.Status` | 7 | … |
| `venues.Active` | — | TEXT instead of INTEGER |

The `courses.elearning = 332 distinct values` row is worth investigating — that column has been overloaded.

### 7. [Med] HUB include state spread across 4–5 columns

Every course has values populated in:

- `HUBInclude` (864 rows)
- `HubIncludeSync` (864)
- `HubIncludePersist` (864)
- `HubIncludePersistState` (754)
- `HubPersistMessage` — free text, only on a few
- `HubExpirationDate` (5)

This is a state machine encoded as parallel columns. Consolidating into `hub_state` (enum) + `hub_state_message` + `hub_expires_at` would be much easier to reason about. The previous-state values are already in `audit_log` if you need history.

### 8. [Med] Redundant time/path columns

- **Times in classes:** `Times` populated on 3,570 rows, `StartTime` on 3,569, both populated on 3,569. `Times` looks like a derived "9:00am - 4:30pm" string — pick one.
- **MinMax in courses:** string column alongside the `MinEnroll`/`MaxEnroll` integers. Derived — drop.
- **Path columns in courses:** `PathLAN` (19), `PathStaging` (7), `PathLive` (32), `PathNIK` (17), `PathTeams` (0) plus `folder_path` (0), `legacy_content_folder`. Five mostly-empty columns; either an EAV-style `course_paths(course_id, kind, path)` or just delete the unused ones.

### 9. [Low] Naming inconsistency

The schema mixes conventions in the same table:

- `CourseID` (PascalCase) sits next to `topic_id`, `audience_id`, `delivery_method_id`, `folder_path`, `course_model`.
- `RequestedBy` sits next to `modifiedby` (no caps) sits next to `ModifiedBy` (in `classes`).
- Plural/singular: `Topics` vs `Audience` vs `delivery_methods`.
- Date columns: `Modified`, `EffectiveDate`, `created_at`, `updated_at`, `last_audited_at`, `added_at` — a mix of capitalized verbs and snake_case timestamps.

This is mostly cosmetic, but it does make every JOIN read like a translation puzzle. A renaming pass paired with a view layer for backwards compatibility would help future-you.

### 10. [Low] `venues` table inherits the same legacy patterns

- PascalCase columns mirror the `classes` snapshot exactly — useful, but consider giving `venues` a parallel snake_case set so new code doesn't propagate the legacy style.
- `Active` stored as TEXT.
- `ContactName`/`BusinessPhone`/`email` on `venues` imply a single contact, but real venues often have several — if that becomes a need, a `venue_contacts` table mirrors what `partner_contacts` already does for partners.

## Recommended sequencing

Roughly increasing risk and effort. Each step is independently shippable.

### Phase A — cheap wins, no schema change

- Reconcile the 25 orphan `classes.CourseID` rows and the 303 orphan IDIR refs. Once clean, turn on `PRAGMA foreign_keys = ON` at connection time and add it to `db_connection.php`.
- Drop unused/empty columns: `PathTeams`, `folder_path` (currently 0 populated), and any of the other Path* columns no longer in use.
- Audit what reads `courses.elearning` (332 distinct values) and `courses.Category` — both look stale.

### Phase B — collapse dual representations (low risk, mostly delete)

- Grep the codebase for reads of `courses.Topics`/`Audience`/`Method`; if all reads are via the FK, drop the text columns. Same for `partner_contacts.idir` after the phase-5 IDIR rename ships.
- Decide the role of `classes.CourseName`/`ItemCode`/`CourseDays`/`DeliveryMethod`: rename to `*_at_booking` if intentional snapshot, drop and join through `CourseID` if not.

### Phase C — finish the people-as-FK migration

- Add `course_owner_id`, `developer_id`, `requested_by_id`, `modified_by_id`, `tax_processed_by_id` on `courses` (FK → `people.id`); backfill from IDIR; switch reads/writes; drop the IDIR columns.
- Same on `classes` for the single-person columns.
- New table `classes_people(class_id, person_id, role, ...)` to replace the comma-separated `Facilitating` and `avAssigned` — mirrors `courses_people`.

### Phase D — type the enums

- Add `CHECK` constraints on the small enums (`Status`, `Levels`, `Method`, classes `Status`, `Region`) and normalize the existing values in one pass.
- Convert TEXT "Yes/No" flags to `INTEGER` 0/1 with defaults, behind one migration script.
- Consolidate the HUB include state into a single status enum + message + expires_at.

### Phase E — cosmetics, optional

- Lower-case-and-snake_case rename pass on `courses`/`classes`/`venues`/`people`, behind compatibility views (`CREATE VIEW courses_legacy AS SELECT * FROM courses`) so no app code changes the day it ships.

## One concrete migration to start with

If you want a single, low-risk first move that returns immediate value: **turn on FK enforcement**. The orphan list is small enough to fix by hand or by script, and once it's on, every subsequent migration in this list becomes safer because the database will catch broken refs at write time instead of at *read* time three months later.

```sql
-- 1. Reconcile orphans
DELETE FROM classes WHERE CourseID NOT IN (SELECT CourseID FROM courses);
UPDATE courses SET CourseOwner = NULL
  WHERE CourseOwner IS NOT NULL
    AND CourseOwner NOT IN (SELECT IDIR FROM people);
-- ...same for Developer, RequestedBy, modifiedby, TaxProcessedBy

-- 2. Enable in includes/db_connection.php (per connection):
$db->exec('PRAGMA foreign_keys = ON');
```
