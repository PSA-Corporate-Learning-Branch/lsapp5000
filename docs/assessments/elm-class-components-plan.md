# ELM Class Components Integration: Data Model & Sync Plan

## For Review by the Corporate Learning Team

*Prepared: March 2026*

---

## 1. Problem Statement

LSApp's data model has a flat `classes` table that treats each class offering as a single record with one start date, one end date, and one venue. This doesn't match how PeopleSoft ELM actually structures classes.

In ELM, a **class** is a container that can have multiple **components** (sessions, labs, web-based portions, etc.), each with its own dates, times, and locations. When a course like "Supervising in the BC Public Service" runs as 10 weekly 2-hour webinar sessions, ELM represents that as one class (ITEM-1102-10) with 10 session components.

LSApp currently hacks around this by creating **10 separate class records** all sharing the same ItemCode. This causes:

- **Enrollment data loss**: The enrollment sync collapses all rows for an ItemCode into one record, so only the last session's data survives, or enrollment numbers get applied to only one of the 10 class records while the others show stale data.
- **Display confusion**: The classes list shows 10 separate entries for what learners experience as one class offering.
- **No component awareness**: We can't distinguish a session (attend all) from parallel class offerings (attend one) — both look the same.
- **Sync fragility**: The enrollment sync matches by ItemCode, which maps 1:1 in ELM but 1:many in our hacked model.

### Real example in our data

`ITEM-1102-10` — "Supervising in the BC Public Service":
- 10 records in our `classes` table
- Weekly 2-hour sessions from Jan 27 to Apr 7, 2022
- All share one ItemCode, one enrollment pool
- ELM treats this as **one class with 10 session components**

---

## 2. How ELM Structures Classes

PeopleSoft ELM uses a three-level hierarchy:

```
Course (ITEM-1102)
└── Class (ITEM-1102-10)          ← one offering of the course
    ├── Component: Session 1      ← Jan 27, 10:00-12:00, Teams
    ├── Component: Session 2      ← Feb 3, 10:00-12:00, Teams
    ├── Component: Session 3      ← Feb 10, 10:00-12:00, Teams
    │   ... (7 more sessions)
    └── Component: Session 10     ← Apr 7, 10:00-12:00, Teams
```

**Key ELM concepts:**
- A **class** has one enrollment pool (Enrolled, Waitlisted, etc. are at the class level)
- A **component** has a type (Session, Lab, Web-Based, etc.), dates, times, and a facility
- Learners are enrolled in the **class** and attend all its components
- The **component number** distinguishes sessions within a class

### Component types in ELM

| Type | Meaning | Example |
|------|---------|---------|
| Session | In-person or virtual meeting | Webinar session, classroom day |
| Lab | Hands-on lab or workshop | Computer lab |
| Web-Based | Self-paced eLearning portion | Pre-work module |
| Discussion | Facilitated discussion | Post-course debrief |
| Activity | Practice activity | On-the-job assignment |

Most of our classes only use the **Session** type. Multi-component classes (e.g., a Blended course with Web-Based pre-work + Classroom sessions) are the primary use case for component types.

---

## 3. Proposed ELM Query: GBC_CLASS_COMPONENTS

To sync component data, we need a new ELM query that exposes the class → component hierarchy. The existing `GBC_CURRENT_COURSE_INFO` query only returns class-level data.

### 3.1 Query design

**Query name:** `GBC_CLASS_COMPONENTS`

**Data source:** PeopleSoft tables `PS_LM_ACT_OFFR` (class offerings) joined to `PS_LM_SESSON_TBL` (session/component details).

**Suggested PeopleSoft query structure:**

```
Records:
  LM_ACT_OFFR (class offerings)
    → LM_SESSON_TBL (session components)
    → LM_FACILITY_TBL (facility details, optional)

Criteria:
  LM_ACT_OFFR.CLASS_STATUS IN ('A')          -- Active classes only
  LM_ACT_OFFR.START_DT >= <current_date - 30> -- Recent and future
```

**Target output columns:**

| Column | Source Table | ELM Field | Example | Notes |
|--------|------------|-----------|---------|-------|
| Course Name | LM_ACT_OFFR | LM_CI_DESCR | "Supervising in the BC Public Service" | |
| Item Code | LM_ACT_OFFR | LM_ACT_ITEM + CLASS_SECTION | "ITEM-1102-10" | Composite: item + section |
| Class Status | LM_ACT_OFFR | CLASS_STATUS | "A" (Active) | |
| Min Enroll | LM_ACT_OFFR | MIN_ENROLL | 25 | |
| Max Enroll | LM_ACT_OFFR | MAX_ENROLL | 100 | |
| Component Number | LM_SESSON_TBL | SESSION_NBR | 1, 2, 3... | Unique within class |
| Component Type | LM_SESSON_TBL | LM_COMPONENT_TYPE | "SES", "LAB", "WEB" | Session, Lab, Web-Based |
| Session Date | LM_SESSON_TBL | START_DT | 2026-01-27 | Per-component |
| Session End Date | LM_SESSON_TBL | END_DT | 2026-01-27 | Per-component |
| Start Time | LM_SESSON_TBL | START_TIME | 10:00 | Per-component |
| End Time | LM_SESSON_TBL | END_TIME | 12:00 | Per-component |
| Facility | LM_SESSON_TBL | FACILITY_ID | "TEAMS01" | Per-component |
| Facility Name | LM_FACILITY_TBL | DESCR | "Webinar (Teams)" | Joined for display |
| City | LM_FACILITY_TBL | CITY | "Microsoft Teams" | |
| Delivery Method | LM_ACT_OFFR | DELIVERY_METHOD | "Webinar" | Class-level |
| Course ID | LM_ACT_OFFR | COURSE_ID | 1102 | Numeric ELM ID |

### 3.2 How to build this query in ELM Query Builder

1. Navigate to **Reporting Tools > Query > Query Manager** in ELM
2. Create a new query
3. Add record `LM_ACT_OFFR` as the primary record
4. Join `LM_SESSON_TBL` on `COURSE_ID = COURSE_ID AND CLASS_NBR = CLASS_NBR`
5. Optionally join `LM_FACILITY_TBL` on `FACILITY_ID = FACILITY_ID` for facility names
6. Add criteria: `CLASS_STATUS = 'A'` and `START_DT >= current date - 30 days`
7. Select the columns listed above
8. Save as `GBC_CLASS_COMPONENTS`
9. Export as CSV with date format YYYY/MM/DD (matching existing convention)

### 3.3 Validating the query

Before building the sync, run the query and spot-check against known multi-session classes:
- "Supervising in the BC Public Service" should show 10 rows per class offering (one per session)
- Simple webinars should show 1 row per class offering
- Blended courses may show mixed component types (Session + Web-Based)

### 3.4 Important caveat

**We don't yet know the exact PeopleSoft record/field names.** The names above (`LM_ACT_OFFR`, `LM_SESSON_TBL`, `SESSION_NBR`, `LM_COMPONENT_TYPE`) are based on standard PeopleSoft ELM 9.2 documentation. Your instance may use different field names.

**Recommended approach:**
1. In ELM Query Builder, browse available records — search for `LM_SESSON` or `SESSION`
2. Find the record that contains session-level detail for class offerings
3. Look for fields that contain: session number, component type, per-session dates/times, facility
4. Map those to the columns above
5. Run a test export and verify against a known multi-session class

---

## 4. Proposed Data Model Changes

### 4.1 New tables

```
class_components
├── id                INTEGER PK AUTOINCREMENT
├── class_id          TEXT NOT NULL  → FK to classes.ClassID
├── component_number  INTEGER NOT NULL  (session sequence: 1, 2, 3...)
├── component_type_id INTEGER          → FK to component_types.id
├── start_date        TEXT             (YYYY-MM-DD)
├── end_date          TEXT             (YYYY-MM-DD)
├── start_time        TEXT             (HH:MM)
├── end_time          TEXT             (HH:MM)
├── facility          TEXT             (venue name or identifier)
├── city              TEXT
├── venue_id          INTEGER          → FK to venues.VenueID (nullable)
├── notes             TEXT
├── UNIQUE(class_id, component_number)

component_types
├── id                INTEGER PK AUTOINCREMENT
├── code              TEXT NOT NULL UNIQUE  (e.g., "SES", "LAB", "WEB")
├── name              TEXT NOT NULL         (e.g., "Session", "Lab", "Web-Based")
├── display_order     INTEGER DEFAULT 0
```

### 4.2 Changes to existing tables

**`classes` table** — no columns removed, but some fields become "summary" fields derived from components:

| Current Column | Change | Rationale |
|---------------|--------|-----------|
| `StartDate` | Keep — becomes first component date | Quick filtering, backward compat |
| `EndDate` | Keep — becomes last component date | Quick filtering, backward compat |
| `StartTime` | Keep — first component time | Display convenience |
| `EndTime` | Keep — last component time | Display convenience |
| `VenueID` / `VenueName` / `VenueCity` etc. | Keep — primary venue | Many classes have one venue |
| `Enrolled`, `Waitlisted`, etc. | Keep — class-level enrollment | Enrollment is per-class, not per-component |

**No columns are removed.** The class record continues to hold enrollment data and summary scheduling info. Components add the detail.

**New column on `classes`:**
- `component_count INTEGER DEFAULT 0` — cached count of components for quick display (0 = legacy/simple class, 1+ = has components)

### 4.3 Entity relationship

```
courses (1) ──→ (many) classes (1) ──→ (many) class_components
                                                    │
                                        component_types (1) ──→ (many)
```

### 4.4 Seed data for component_types

| id | code | name | display_order |
|----|------|------|---------------|
| 1 | SES | Session | 1 |
| 2 | LAB | Lab | 2 |
| 3 | WEB | Web-Based | 3 |
| 4 | DIS | Discussion | 4 |
| 5 | ACT | Activity | 5 |

---

## 5. Sync Integration Plan

### 5.1 New sync stage: Component Sync

A new script `sync/elm-component-sync.php` processes the `GBC_CLASS_COMPONENTS.csv` export:

**Input:** CSV from the new ELM query (uploaded via the sync dashboard alongside existing files)

**Processing:**

1. Parse CSV into records grouped by ItemCode
2. For each ItemCode:
   a. Match to a `classes` record by `classes.ItemCode`
   b. If no match → log and skip (class not in our system)
   c. For each component row within that ItemCode:
      - UPSERT into `class_components` (match by `class_id + component_number`)
      - Set dates, times, facility, component type
      - Link `venue_id` if facility name matches a `venues` record
   d. Update the parent class's summary fields:
      - `StartDate` = MIN(component start dates)
      - `EndDate` = MAX(component end dates)
      - `StartTime` / `EndTime` from first component
      - `component_count` = count of components
3. Handle removed components: if the CSV has fewer components for a class than the DB, delete the extras
4. Log changes to `sync_runs` and a new `component_sync_runs` table or reuse existing logging

### 5.2 Migration of existing multi-session hack data

For the ~50+ classes that currently have multiple class records sharing an ItemCode:

**Migration script:** `tools/migrate_class_components.php`

1. Find all ItemCodes with count > 1 in the classes table
2. For each group:
   a. Sort by StartDate
   b. Keep the **first** class record as the canonical class
   c. For each other class record in the group:
      - Create a `class_components` row with that record's date/time/venue
      - Delete the duplicate class record
   d. Create a component row for the first record's date too
   e. Update the canonical class's `component_count`
3. Log all changes for audit

### 5.3 Integration with existing enrolment sync

`elm-enrolment-sync.php` continues to work as-is — enrollment is per-class (per ItemCode), not per-component. No changes needed to the enrollment sync. The ItemCode now correctly maps 1:1 to a class record after migration.

### 5.4 Sync dashboard UI changes

Add a third tab to `sync/index.php`:
- **Course Catalog Sync** (existing)
- **Enrolment Number Sync** (existing)
- **Class Component Sync** (new)

Upload `GBC_CLASS_COMPONENTS.csv`, process, view logs.

---

## 6. UI Changes

### 6.1 Class detail page (`class.php`)

Currently shows a flat set of fields. With components:

- If `component_count > 0`: show a **Sessions** section below the main class info
- Table: Component #, Type, Date, Time, Venue/Facility
- Each row shows one session with its specific details
- Enrollment numbers remain at the class level (shown once, not per-session)

### 6.2 Class listing (`classes.php`)

- Add a small indicator for multi-session classes (e.g., "4 sessions" badge)
- The StartDate shown is the first session; hover or expand to see all dates
- No change to filtering — filter by the class's StartDate (first session) as before

### 6.3 Class edit (`class_edit.php`)

- If components exist, show them in an editable list
- Allow adding/removing/reordering components
- Each component: date, start time, end time, venue (dropdown from venues table), type
- Summary fields (StartDate, EndDate) auto-derived from component dates

### 6.4 Class bulk insert (`class-bulk-insert.php`)

- Currently creates one class per date
- Update to create one class with multiple components when multiple dates are provided for the same offering
- Each date becomes a component rather than a separate class record

---

## 7. What We Need From ELM Before Proceeding

| # | Item | Who | Priority |
|---|------|-----|----------|
| 1 | **Confirm session-level records exist in Query Builder** — search for `LM_SESSON`, `SESSION_NBR`, or similar records | ELM Admin | Critical |
| 2 | **Build and test the GBC_CLASS_COMPONENTS query** — export CSV for a known multi-session class | ELM Admin | Critical |
| 3 | **Provide a sample CSV export** — 2-3 multi-session classes + a few simple ones | ELM Admin | Critical |
| 4 | **Confirm field names** — map the actual PeopleSoft field names to our proposed columns | ELM Admin | Critical |
| 5 | **Identify component types in use** — are we only using "Session" or also Lab/Web-Based? | Curriculum Team | Nice to have |

---

## 8. Implementation Phases

### Phase 1: ELM Query (requires ELM admin)
- Build `GBC_CLASS_COMPONENTS` query in ELM Query Builder
- Export sample CSV, validate against known multi-session classes
- Document actual field names

### Phase 2: Schema & Migration (LSApp development)
- Create `component_types` and `class_components` tables with audit triggers
- Add `component_count` to `classes` table
- Write and run migration script to convert existing multi-session hacks
- Write unit tests

### Phase 3: Sync Script (LSApp development)
- Build `sync/elm-component-sync.php`
- Add Component Sync tab to sync dashboard
- Test with sample CSV from Phase 1

### Phase 4: UI Updates (LSApp development)
- Update `class.php` to show components
- Update `class_edit.php` for component editing
- Update `classes.php` listing with session count badge
- Update `class-bulk-insert.php` to create components instead of duplicate classes

### Phase 5: Ongoing Sync
- Add `GBC_CLASS_COMPONENTS` to the regular sync workflow
- Run component sync after enrollment sync
- Monitor sync logs for mismatches

---

## 9. Risks and Considerations

| Risk | Impact | Mitigation |
|------|--------|------------|
| ELM Query Builder may not expose session-level records | Blocks the entire integration | Fall back to manual component entry in LSApp UI |
| PeopleSoft field names differ from documentation | Delays query building | Build query iteratively with ELM admin |
| Migration of existing hack data may lose manual edits | Data quality | Run migration in dry-run mode first; back up database |
| Not all classes need components | Complexity for simple classes | Components are optional — simple classes work as before |
| Enrollment sync assumes 1:1 ItemCode:class | Currently broken for multi-session | Migration fixes this — becomes a benefit, not a risk |

---

## 10. Out of Scope

- **Bi-directional sync** (pushing LSApp data back to ELM) — covered by the existing ELM XML Import Plan
- **Instructor assignment per component** — useful but separate effort
- **Attendance tracking per session** — future enhancement
- **Component-level enrollment** — ELM doesn't support this; enrollment is per-class
