# Tentative Class Scheduling

This guide covers the scheduling sub-app, which replaces the Excel-based class scheduling workflow. Coordinators build tentative term schedules, facilitators confirm their availability, and confirmed classes are submitted to Operations with one click.

The sub-app also ships with a **three-tier course-level auto-scheduler** that lets coordinators generate an entire series of tentative classes directly from a course page, honouring stat holidays and avoiding slot collisions automatically.

---

## Table of contents

- [Concepts](#concepts)
- [Term lifecycle](#term-lifecycle)
- [Coordinator workflow](#coordinator-workflow)
- [Auto-scheduling from course.php](#auto-scheduling-from-coursephp)
- [Smart placement (holidays + slot conflicts)](#smart-placement-holidays--slot-conflicts)
- [Calendar views](#calendar-views-week--month)
- [Course scheduling tab](#course-scheduling-tab)
- [Facilitator workflow](#facilitator-workflow)
- [Scheduling Frequencies admin](#scheduling-frequencies-admin)
- [Access control](#access-control)
- [Database schema](#database-schema)
- [Service functions](#service-functions)
- [Email templates](#email-templates)

---

## Enabling scheduling (feature flag)

The whole scheduling area ships switched **off**. A super user turns it on at **Settings → Scheduling** (`settings/scheduling.php`); until then the navbar link and the course page's Scheduling tab are hidden for everyone except supers, who always see it so they can preview. If colleagues report they "can't see Scheduling", check the flag first.

## Concepts

### Terms

A **scheduling term** represents a planning period (e.g. "2026 May-Aug"). Terms move through four statuses; only draft and open terms are editable.

| Status | Description |
|--------|-------------|
| **Draft** | Coordinator is building the schedule. Facilitators cannot see it yet. |
| **Open** | Facilitators receive an email and can confirm or decline their assignments. |
| **Finalized** | All responses are in. Coordinator reviews before submitting. |
| **Submitted** | Classes have been pushed to LSApp as Requested classes. Read-only. |

### Tentative classes

Each tentative class is a single session on a specific date, linked to a course. They live in `scheduling_classes` and are **not** real LSApp classes until the term is submitted.

### Time slots

Each day has **5 positional ordinal slots** (1–5). Slots are *not* time windows — two classes can run simultaneously and just occupy different slots. The week grid shows slots as rows so you can see, at a glance, how full a day is. When a class is added with a slot that's already taken, the system automatically bumps it to the next free slot (see [Smart placement](#smart-placement-holidays--slot-conflicts)).

### Series

When a class is created with a recurrence pattern (weekly, bi-weekly, monthly, or daily), all generated classes share a **series ID** (`SER-YYYYMMDDHHMMSS-xxxxxxxx`). Series can be managed as a group — shift dates, change times, add/remove facilitators, or delete the whole series at once.

### Scheduling frequencies

Frequencies used to be free-text on `course_scheduling_config` (e.g. "1x per month", "quarterly"). They are now normalized in a lookup table `scheduling_frequencies` with a required `recurrence_pattern` that maps directly to the recurrence engine (`daily` / `weekly` / `biweekly` / `monthly`). This is what lets the auto-scheduler translate a course's stated frequency into a real series. See [Scheduling Frequencies admin](#scheduling-frequencies-admin).

### Facilitator assignments

Each tentative class can have facilitators, tech support, and onboard staff assigned. Each assignment has a status: **pending**, **confirmed**, or **declined**. When a course is selected, facilitators from the course team auto-populate the assignment list, and the series creators also auto-assign them across every class.

### Tech support tracking

Tech assignments carry two extra fields:

- **Tech Type** — `full` (support for the entire session) or `start` (setup/teardown only)
- **Tech Hours** — decimal hours (e.g. 1.0, 3.5) for workload tracking

The term view sidebar shows a **Tech Workload** summary card with each tech person's total hours and class count across the term.

### Course scheduling configuration

Each course has a single row in `course_scheduling_config` capturing scheduling preferences:

- **Frequency** — FK to `scheduling_frequencies`, which drives the auto-scheduler's recurrence pattern
- **Webinar platform** — Teams / Zoom radio button (distinct from the LMS platform taxonomy)
- **Tech support** — free text: when and how tech support is needed

Who schedules a course is **not** stored in this row. Schedulers are the people holding the **Scheduler** role on the course team (`courses_people`), surfaced via `getCourseSchedulers()`.
- **Facilitator signup** — free text: how facilitators get assigned for this course

All of these are editable inline on the **Scheduling tab** of the course detail page.

### Scheduling notes (historical)

Separate from the config row, `course_scheduling_notes` stores an append-only history of free-text notes on a course (parallel to `courses_notes`). Any coordinator can add a note; notes can be edited or deleted by their author or any admin. Used to track "why we scheduled X this way" decisions over time.

### Stat holidays

BC stat holidays are seeded in `holiday_calendar` (2025-2027). They appear in both the week-view header and the month view, and they drive the auto-scheduler's holiday-bump logic.

---

## Term lifecycle

```mermaid
stateDiagram-v2
    [*] --> Draft: Coordinator creates term
    Draft --> Draft: Add/edit classes + series
    Draft --> Open: "Open for Responses" (sends email)
    Open --> Open: Facilitators confirm / decline
    Open --> Finalized: "Finalize Schedule"
    Finalized --> Submitted: "Submit as Requested"
    Submitted --> [*]: Read-only<br/>Classes live in LSApp
    Draft --> [*]: Delete (creator/super)
    Open --> [*]: Delete (creator/super)
```

Finalizing or submitting is irreversible; only draft and open terms can be edited or deleted.

---

## Coordinator workflow

### Creating a term

1. Navigate to **Classes → Scheduling** from the main nav
2. Click **New Term**
3. Enter a name (e.g. "2026 Sep-Dec"), start date, end date, and optional notes
4. Click **Create Term** — you're taken to the week grid view

### Adding classes (manual, via slot click)

From the week grid view:

1. Click the **+** in any empty slot on any day
2. Select a **course** from the dropdown — times, enrollment, delivery method, facilitators, and recurrence auto-populate from the course record (and its `course_scheduling_config` frequency)
3. Adjust **start/end times** if needed
4. Optionally set a **recurrence** (weekly, bi-weekly, monthly, or daily weekdays) to create a series spanning the term
5. Add or remove **facilitators** using the badge picker
6. Click **Add Class**

The slot strip at the top of the form shows what's already scheduled on that day so you can see context.

> **Slot collisions are handled automatically.** If you pick a recurring series that would land on an already-occupied slot on any of its dates, each affected class moves to the next free slot (1..5) on that date. If all five slots are full on a date, the whole series insert rolls back with an error naming the date.

### Adding classes (standalone, via course tab)

Admins can also initiate a series from the **course detail → Scheduling tab**. See [Auto-scheduling from course.php](#auto-scheduling-from-coursephp) below.

### Managing series

When editing a class that's part of a series, you'll see a **"Part of a series (N classes) — Edit Series"** link. The series editor supports:

- **Shift dates** — move the entire series forward or back by 1 day or 1 week (weekend-safe: Fri + 1 → Mon)
- **Change times** — update start/end time for all classes at once
- **Add/remove facilitators** — assign or remove someone across every class in the series
- **Delete series** — remove all classes and their assignments

Shifting dates or changing times **resets all facilitator confirmations** back to pending, since the schedule they confirmed has changed.

### Opening for responses

When the draft schedule is ready:

1. Click **Open for Responses** in the term sidebar
2. Every facilitator with an assignment receives an email: *"Action Required: Confirm Your Class Schedule"*
3. The email links to their **My Assignments** page
4. The email template is editable at **Settings → Email Notifications → Templates** (`scheduling.term_opened`)

### Finalizing and submitting

1. Monitor confirmation progress in the term sidebar (confirmed / pending / declined counts)
2. When satisfied, click **Finalize Schedule** — signals that responses are complete
3. Click **Submit as Requested** — creates real LSApp class records with `Status = 'Requested'`
4. Submitted classes appear in the main Classes list and on the Admin dashboard under "New Class Service Requests"
5. The term becomes read-only after submission

---

## Auto-scheduling from course.php

The course detail page's **Scheduling tab** is gated to courses with delivery method `classroom`, `webinar`, or `blended` — regardless of which learning partner owns the course — subject to the `scheduling_enabled` feature flag.

When the tab is visible and the course has a `frequency_id` set in its scheduling config, each draft/open term in the sidebar shows a "Create <frequency> series" button. The button triggers one of three tiers depending on context.

### Three tiers at a glance

| Tier | Entry point | What it does |
|------|-------------|--------------|
| **1 — Prefill** | `Customize…` link next to the create button, or tab's empty-term link | Opens `scheduling/add-class.php` with the course, frequency, times, enrollment, delivery method, and facilitators pre-populated. Admin picks the start date and hits Save. |
| **2 — One-click** | `Create <frequency> series` button | Calls `createCourseSeriesInTerm()` directly. Picks a sane default start date (first weekday of term, or a weekday you select via the "Start on" dropdown), generates the full series, auto-assigns facilitators, done. |
| **3 — Smart placement** | Same button as tier 2 | Tier 2 **plus** holiday bumping and slot-conflict resolution. This is always on — there's no separate toggle. |

### Series creation pipeline

```mermaid
flowchart TD
    A[Admin clicks<br/>Create monthly series] --> B{Frequency set<br/>on course?}
    B -- No --> X[Link: Add tentative<br/>class series<br/>→ tier 1 form]
    B -- Yes --> C[createCourseSeriesInTerm]
    C --> D[Validate term is<br/>draft or open]
    D --> E[Load course row +<br/>config frequency]
    E --> F[Pick start date:<br/>pickDefaultSeriesStartDate<br/>term.start_date, preferredWeekday]
    F --> G[generateRecurrenceDates<br/>→ candidate dates]
    G --> H[Loop: resolve each<br/>date via smart placement]
    H --> I[Insert classes in<br/>one transaction<br/>shared series_id]
    I --> J[Auto-assign facilitators<br/>from course team]
    J --> K[Return placed /<br/>bumped / skipped counts]
```

### The "Start on" weekday selector

By default, the one-click button starts the series on the first Mon-Fri of the term. Admins can override via a `<select>` on the term card:

- *Auto (first weekday of term)* — default
- *1st Monday of term*
- *1st Tuesday of term*
- *1st Wednesday of term*
- *1st Thursday of term*
- *1st Friday of term*

The selected weekday is passed as `preferredWeekday` (1–5) to `createCourseSeriesInTerm()`, which advances from the term start until it hits the first matching weekday. For monthly series, this anchors the pattern — e.g. picking "1st Thursday" on a term starting Tue 2026-09-01 produces first-Thursday-of-each-month: 2026-09-03, 2026-10-01, 2026-11-05, 2026-12-03.

### Result reporting

After running, the button returns an htmx fragment that swaps `#scheduling-terms-section` with a flash alert summarising:

> *"4 monthly classes created (monthly through 2026-08-07). 1 bumped (2026-06-05 → 2026-06-08)."*

The alert distinguishes three counts:

- **placed** — dates that landed on their original day in the preferred slot
- **bumped** — dates that moved to an adjacent weekday (holiday) or to an alternate slot
- **skipped** — dates that couldn't be resolved at all (every ±3 days blocked or every slot full)

---

## Smart placement (holidays + slot conflicts)

The auto-scheduler never blindly inserts a date — every candidate is run through a small decision tree before it hits `scheduling_classes`.

### Decision tree

```mermaid
flowchart TD
    A[Candidate date<br/>from recurrence] --> B{Is date a<br/>stat holiday?}
    B -- No --> D[findAvailableSlot<br/>for term+date]
    B -- Yes --> C[findNearestBusinessDay<br/>±3 days, forward-first]
    C --> C1{Found a<br/>non-holiday weekday<br/>in range?}
    C1 -- No --> SKIP[Skip<br/>report reason]
    C1 -- Yes --> D
    D --> D1{Preferred slot<br/>free?}
    D1 -- Yes --> INS[Insert<br/>mark as placed]
    D1 -- No --> D2{Any slot<br/>1..5 free?}
    D2 -- Yes --> INS2[Insert in<br/>next free slot<br/>mark as bumped]
    D2 -- No --> E[Try bumping<br/>day ±3 for space]
    E --> E1{Any adjacent<br/>weekday has a<br/>free slot?}
    E1 -- Yes --> INS3[Insert on<br/>alternate day<br/>mark as bumped]
    E1 -- No --> SKIP
```

### Helpers

Three small helpers in `includes/scheduling_service.php` and `includes/scheduling_config_service.php` make this tractable:

| Helper | Location | Purpose |
|--------|----------|---------|
| `isHolidayDate(PDO, string)` | `scheduling_config_service.php` | Single indexed lookup against `holiday_calendar.active = 1`. |
| `findNearestBusinessDay(PDO, string, int $maxOffset = 3)` | `scheduling_config_service.php` | Forward-first search: the date itself, then +1..+3, then -1..-3. Skips weekends *and* holidays. Returns `null` if nothing's free in range. |
| `findAvailableSlot(PDO, int $termId, string $date, int $preferredSlot = 1, int $durationDays = 1)` | `scheduling_service.php` | Returns the preferred slot if free, else the first free slot 1..5 for that (term, date); multi-day classes check every day they span. `null` if all 5 are taken. |

### Design choices baked in

- **Max bump distance ±3 days** — beyond that, skip and report. Keeps the series shape recognisable.
- **Forward-first** — a class slipping off a Monday holiday reads as a delay to Tuesday, not a backdate to the previous Friday.
- **Original rhythm preserved** — if May's first Monday gets bumped to Tuesday, June's first Monday still uses the normal monthly pattern. Individual dates are bumped, not the cadence.
- **Preferred slot preserved** — we only fall back to another slot on the same day when the preferred one is taken, keeping time-of-day consistent for learners.
- **No `course.ClassDays` parsing** — that field is free-text and parsing it reliably is its own subproject. Out of scope.
- **No facilitator leave check** — the existing decline/confirm workflow already handles this; auto-scheduling just books and lets facilitators respond.

### Slot collision resolution inside add-class.php

The same `findAvailableSlot()` is also wired into `addRecurringSchedulingClasses()`, so the manual *slot-click → add form* path gets the same protection. If you create a weekly series in slot 1 and one of the Mondays already has something in slot 1, that specific class silently lands in slot 2 while the rest of the series stays in slot 1. The return message notes "*(N moved to next free slot)*".

---

## Calendar views (week + month)

`scheduling/term.php` supports two views, toggled via `?view=week` or `?view=month`. The toggle sits centred above the prev/title/next nav.

### Week view (default)

- 5-row (slots) × 5-column (Mon–Fri) grid
- Each cell shows every class at that (date, slot) with its time, platform, and facilitator badges (colour-coded by status)
- The `+` in empty cells opens `add-class.php` with `date` and `slot` prefilled
- The header row highlights stat holidays: `bg-warning-subtle`, with a calendar-x icon and the holiday name underneath the day label
- Body cells on holiday days also get `bg-warning-subtle` so the column reads as non-working at a glance

### Month view

The big-picture grid for a whole month.

- 5-column (Mon–Fri) table with one row per week that intersects the month
- Each cell shows:
  - The day number, which is itself a drill-down link → week view for that week
  - Holiday icon + name (inside the current month), or icon only (outside)
  - Up to 5 compact class chips (start time + CourseShort), each linking to `edit-class.php`
  - `+` add-class link when the cell is empty, in-term, in-month, and the term isn't submitted
- Tints:
  - `bg-warning-subtle` — stat holiday
  - `bg-primary-subtle` — today
  - `bg-body-tertiary` + `opacity: 0.55` — day is in the grid but outside the current month
- **Prev / next navigation** steps by month (`?month=YYYY-MM`)
- Toggling between views is continuous — opening month view from week view lands on the month containing the current week, and vice versa

Both views use the same `#scheduling-week-grid` htmx target, so all prev/next/toggle buttons swap the grid in place without a full page reload.

---

## Course scheduling tab

Each course detail page has a **Scheduling** tab (gated to PSA Corporate Learning classroom/webinar/blended courses) containing:

### Scheduling Configuration

An **always-editable form for admins**, a **read-only view for non-admins**. The form has htmx inline-save: changes post to `course.php?action=save_scheduling_config`, the server upserts via `saveCourseSchedulingConfig()`, and the fragment swaps `#scheduling-config-section` in place.

Fields:

- **Frequency** — `<select>` populated from active `scheduling_frequencies` rows; a gear icon next to it links to `/scheduling/frequencies.php`
- **Webinar Platform** — Teams / Zoom / "— not set —" radio group
- **Tech Support** — free text
- **Facilitator Signup** — free text

Schedulers are not a form field here — they render read-only from the course team's **Scheduler** role, with a hint to assign or change them via that role.
- **Facilitator Signup** — free text

### Scheduling Notes (history)

A card below the config mirrors the `courses_notes` pattern: a `<details>` disclosure with a textarea + Save for adding a note, followed by a reverse-chronological history of all notes. Each note shows the author, timestamp, and an Edit/Delete pair when the viewer is the author or an admin. All inserts/edits/deletes are audited.

### Scheduled Terms

A sidebar column that lists any term that is either draft/open **or** already has a class for this course. Each term card shows its status badge and class count; for admins, empty draft/open term cards also show:

- The **"Start on" weekday selector** (described above)
- A primary **"Create <frequency> series"** button (tier 2/3 one-click) — only shown when the course has a frequency set
- A secondary **"Customize…"** link (tier 1) to the full `add-class.php` form

### htmx targets on the scheduling tab

Three nested htmx targets coexist on the tab:

- `#scheduling-config-section` — the config form
- `#scheduling-notes-section` — the notes card
- `#scheduling-terms-section` — the scheduled terms list

A POST with one of the scheduling actions temporarily disables `$isMainTabHtmx` so the outer main-tabs fragment flush in `course.php` doesn't swallow the inner section's buffer. Without that override, a scheduling POST with `&tab=scheduling` in the URL would get the whole course tabs container swapped instead of just the inner section.

---

## Facilitator workflow

### Viewing assignments

Navigate to **Classes → Scheduling** (non-admins go directly to My Assignments).

The page shows all tentative assignments across open and finalized terms:

- **Series** are grouped as cards showing the course name, class count, and time range
- **"Confirm All"** button confirms every class in a series with one click
- **Standalone classes** (not part of a series) appear in a separate table
- Each individual date row has its own Confirm / Decline buttons

### Responding

- **Confirm** — you're available for this class
- **Decline** — you're not available
- **Withdraw** — change a confirmed class back to declined
- **Re-confirm** — change a declined class back to confirmed

If a coordinator shifts dates or changes times on a series, all confirmations reset to pending and affected facilitators receive a new notification.

---

## Scheduling Frequencies admin

`/scheduling/frequencies.php` (admin-gated) is a small CRUD page for the `scheduling_frequencies` lookup.

Seeded rows:

| Slug | Label | Pattern |
|------|-------|---------|
| `weekly` | Weekly | weekly |
| `biweekly` | Bi-weekly | biweekly |
| `monthly` | Monthly | monthly |

Admins can:

- **Add** a new frequency — requires a unique slug, a label, and a `recurrence_pattern` restricted (via CHECK) to `daily` / `weekly` / `biweekly` / `monthly`
- **Edit** an existing frequency (label, pattern, description)
- **Reorder** via up/down arrow buttons that swap `display_order` with the neighbour (htmx form post, no JS)
- **Toggle active** — inactive frequencies are hidden from the course scheduling-tab picker but remain available on historical configs

The CHECK constraint keeps the list in sync with the recurrence engine — you can't add a frequency the auto-scheduler wouldn't know how to expand.

---

## Access control

| Action | Required Level |
|--------|---------------|
| View My Assignments | Any authenticated user (level 0) |
| Confirm / decline assignments | Any authenticated user (level 0) |
| Create / edit terms | Admin (level 1) |
| Add / edit / delete classes | Admin (level 1) |
| Open / finalize / submit terms | Admin (level 1) |
| Edit series | Admin (level 1) |
| Save course scheduling config | Admin (level 1) |
| Create course-level series (auto) | Admin (level 1) |
| Manage scheduling frequencies | Admin (level 1) |
| Delete draft / open term | Creator or super (level 2) |

---

## Database schema

All tables have full audit triggers. Cascade deletes ensure removing a term cleans up its classes and assignments.

| Table | Purpose |
|-------|---------|
| `scheduling_terms` | Term periods with lifecycle status (draft → open → finalized → submitted) |
| `scheduling_classes` | Tentative class sessions with `series_id` for recurrence grouping |
| `scheduling_assignments` | Facilitator / tech / onboard assignments with confirm/decline, `tech_type`, `tech_hours` |
| `scheduling_frequencies` | Normalized frequency lookup with a CHECK-constrained `recurrence_pattern` |
| `course_scheduling_config` | Course-level scheduling preferences (1:1 with courses). FK: `frequency_id` → `scheduling_frequencies`. Scheduler role stored in `courses_people`. |
| `course_scheduling_notes` | Append-only scheduling-decision history, parallel to `courses_notes` |
| `holiday_calendar` | BC stat holidays 2025-2027 (seeded). Drives holiday-bump logic. |

See `docs/reference/schema.md` for full column lists.

---

## Service functions

### `includes/scheduling_service.php`

Core CRUD and recurrence:

- `createSchedulingTerm` / `updateSchedulingTerm` / `deleteSchedulingTerm` / `getSchedulingTerm` / `listSchedulingTerms`
- `openTerm` / `finalizeTerm` / `submitTerm`
- `addSchedulingClass` / `updateSchedulingClass` / `deleteSchedulingClass`
- `addRecurringSchedulingClasses` — expands a recurrence into dated rows sharing a `series_id`; **resolves slot conflicts per date** via `findAvailableSlot` and reports bumps
- `generateRecurrenceDates` — the recurrence engine (weekdays-only, supports `daily`/`weekly`/`biweekly`/`monthly`)
- `findAvailableSlot` — preferred slot or first free slot 1..5 for (term, date)
- `shiftSeries` / `updateSeriesTimes` / `assignFacilitatorToSeries` / `deleteSeries`
- `assignFacilitator` / `respondToAssignment` / `respondToSeriesAssignments` (Confirm All) / `getMyAssignments` / `getTermAssignmentSummary` / `getTermTechSummary`
- `getSchedulingClassesForWeek` — returns `[date][slot][class]` for the 5-day grid

### `includes/scheduling_config_service.php`

Config, notes, frequencies, and the auto-scheduler:

- `getCourseSchedulingConfig` — joins `scheduling_frequencies` into a single row for rendering (schedulers come separately from `getCourseSchedulers()`)
- `saveCourseSchedulingConfig` — upsert; validates `frequency_id` and sanitizes the free-text fields
- `listSchedulingFrequencies` / `getSchedulingFrequency` / `createSchedulingFrequency` / `updateSchedulingFrequency` / `reorderSchedulingFrequency` / `toggleSchedulingFrequencyActive`
- `listCourseSchedulingNotes` / `addCourseSchedulingNote` / `editCourseSchedulingNote` / `deleteCourseSchedulingNote`
- `pickDefaultSeriesStartDate(string $termStart, ?int $preferredWeekday = null)` — first Mon-Fri of term (auto) or first occurrence of the chosen weekday
- `isHolidayDate` / `findNearestBusinessDay` — holiday helpers
- `createCourseSeriesInTerm(PDO, string $courseId, int $termId, string $userId, ?int $preferredWeekday = null)` — the one-click / smart-placement entry point. Returns `placed`, `bumped`, `skipped` counts plus an `error_code` on pre-condition failure (`no_term`, `term_locked`, `no_frequency`, `no_course`, `no_weekdays`)

---

## Email templates

| Slug | Event | Recipient |
|------|-------|-----------|
| `scheduling-term-opened` | `scheduling.term_opened` | Dynamic (assigned facilitators) |

Placeholders: `{{term_name}}`, `{{schedule_url}}`.

Edit at **Settings → Email Notifications → Templates**.
