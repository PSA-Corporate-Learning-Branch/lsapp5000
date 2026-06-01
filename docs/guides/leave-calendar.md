# Leave Calendar

The leave calendar sub-app (`/timeoff/`) replaces the branch's Excel vacation spreadsheet with a team visibility tool. Staff enter their time off, and the calendar shows who's away at a glance. It is not an HR system of record — official leave balances live in MyHR/PeopleSoft. This tool is for coordination and planning.

## Concepts

### Leave Types

Each leave entry is categorized by type. The default set:

| Code | Name | Color | Counts Against Vacation |
|------|------|-------|------------------------|
| VAC | Vacation | Blue | Yes |
| EDO | EDO / Flex Day | Purple | No |
| OTH | Other Leave | Gray | No |
| SUP | Supplemental Leave | Orange | No |
| BILL66 | Bill 66 | Pink | No |
| PAR | Parental Leave | Rose | No |
| LWOP | Leave Without Pay | Dark gray | No |

Leave types are managed by admins on the Admin page. Types can be renamed, recolored, reordered, or deactivated.

**Type privacy.** From the team's perspective everyone is simply *out of office* — the **team calendar never shows the leave type**. The specific type is only visible to (a) the person themselves on their own profile and (b) directors and super users (on the Vacation Dashboard and on any person's profile). See [Access Control](#access-control).

### Vacation Allotment

Each person has an **annual vacation allotment** (`people.annual_vacation_days`, default **20 working days = 4 weeks**). The [Vacation Dashboard](#vacation-dashboard-timeoffdashboardphp) tracks how much of each person's allotment has been used in a year (counting only leave types flagged *counts against vacation*, in working days, excluding weekends and stat holidays, with half-days counting as 0.5). Unused vacation is surfaced as a liability so leaders can encourage staff to take their owed time off. Allotments are edited inline on the dashboard.

### Leave Entries

A leave entry records that a person is away for a date range with a specific leave type. Entries support:

- **Date range** — single day or multi-day
- **Half-day portions** — start day and end day can be Full, AM only, or PM only
- **Notes** — optional free-text context
- **Source** — `manual` (entered in the app) or `import` (loaded from spreadsheet data)

### Flex Schedules (EDO)

Rather than manually entering recurring EDO days, each person can have a **flex schedule** set on their profile. The calendar auto-renders EDO on the matching day. Format: a weekday + a week cycle.

| Week Cycle | Meaning |
|------------|---------|
| Odd | Odd ISO week numbers only |
| Even | Even ISO week numbers only |
| Every | Every week (4-day work week) |

Example: "Friday (odd weeks)" means every other Friday is an EDO. Flex schedules are managed by admins on the Admin > Flex Schedules tab.

If a person has actual leave entered on their flex day, the leave entry takes precedence — the flex EDO is not shown.

### Stat Holidays

BC statutory holidays are auto-rendered on the calendar (shaded yellow). Holidays are stored in the `holiday_calendar` table and seeded for 2025-2027. Admins can add individual holidays or bulk-seed an entire year of BC holidays.

### Payday Indicator

Odd-week Fridays (BC government paydays) show a small green `$` indicator in the calendar header.

## Pages

### Team Calendar (`/timeoff/`)

The primary view — one row per person, one column per day of the month.

- **Month navigation** — prev/next arrows, htmx-enhanced for fast switching
- **Team filter** — sidebar dropdown filters to a specific branch team
- **Name sort** — clickable column header toggles A-Z / Z-A
- **Out-of-office cells** — every leave entry renders as a single neutral "OOO" marker regardless of type; half-day leave shades half the cell. Leave types are **not** shown here.
- **Flex days** — auto-rendered from the person's flex schedule, shown with the same neutral "OOO" marker (no type distinction)
- **Weekends** — shaded gray
- **Stat holidays** — shaded yellow with tooltip showing the holiday name
- **Row hover** — highlights the current row for easy reading
- **Name links** — click a name to visit their person profile
- **Legend** — sidebar shows the out-of-office, weekend, holiday, and payday indicators

Only people on a defined branch team appear (Operations, Employees, Leaders, Governance, Coaching, LeadershipDev), and **only active branch-team members can open the calendar at all** — others get an access-denied page. External and Internal roles are excluded.

### My Time Off (`/timeoff/my.php`)

Personal leave management for the logged-in user.

- **Add form** — leave type, start/end date, start/end portion, notes
- **Year navigation** — browse leave by year
- **Upcoming section** — future entries with edit/delete actions
- **Past section** — historical entries (read-only appearance)
- **Edit mode** — `?edit=ID` pre-fills the form for updating an existing entry

Any authenticated user can access this page. Users can only edit/delete their own entries; admins can edit anyone's.

### Admin (`/timeoff/admin.php`)

Admin-only (role level 1+). Three tabbed sections:

**Flex Schedules** — set each person's flex day from a dropdown. Changes take effect immediately on the calendar.

**Stat Holidays** — add/delete individual holidays, or bulk-seed a year's BC statutory holidays. The seeder computes correct dates for floating holidays (Family Day, Good Friday, Victoria Day, etc.) and skips duplicates.

**Leave Types** — edit name, code, color, display order, active/inactive status, and whether the type counts against vacation balance.

### Vacation Dashboard (`/timeoff/dashboard.php`)

Visible only to **directors** (`people.director` = `Director` or `Executive Director`) and **super users** (role level 2). This is the one place where leave *types* are enumerated.

- **Org summary cards** — headcount, total vacation used vs. allotment, unused-vacation liability, and a count of people who are well behind their year-to-date pace
- **Vacation progress table** — one row per person, sorted least-used-first to surface liability. Each row shows a progress bar coloured by pace (green = on track, amber = behind, red = well behind / at risk of losing vacation), days used, days remaining, and an inline editor for the person's annual allotment
- **Leave by type** — total working days taken across all staff for the year, broken down by leave type

The "pace" colour compares each person's used days against the fraction of the year elapsed (for the current year), so a low-usage person early in the year reads differently than one in December.

## Person Profile Widget

Each person's profile page (`/person.php`) includes a Leave widget in the sidebar showing:

- **Away today** — prominent badge if the person is currently on leave, with return date
- **Flex day today** — EDO badge if today is their flex day
- **Upcoming leave** — up to 5 entries in the next 60 days
- **Vacation progress** — a "used X of Y days this year" bar
- **Calendar link** — quick link to the team calendar

The **leave type** (and the vacation progress bar) is shown only to the person viewing **their own** profile or to a **director/super**. Everyone else sees a neutral "OOO" / "Out of office" with no type.

## Access Control

| Action | Required Level |
|--------|---------------|
| View team calendar | Active branch-team member |
| View leave *types* (vs. generic OOO) | The person themselves, or a director / super (2) |
| View Vacation Dashboard | Director or super (2) |
| Edit vacation allotments | Director or super (2) (inline on the dashboard) |
| View My Time Off | Any authenticated user (0) |
| Add/edit/delete own leave | Any authenticated user (0) |
| Edit another person's leave | Admin (1) |
| Manage leave types | Admin (1) |
| Manage holidays | Admin (1) |
| Manage flex schedules | Admin (1) |

## Spreadsheet Import

The import tool (`tools/import_vacation_data.php`) parses the legacy Excel spreadsheet and loads future leave data:

```bash
# Dry run — preview what would be imported
php tools/import_vacation_data.php --dry-run --from=2026-04

# Import and write a seed file for persistence
php tools/import_vacation_data.php --from=2026-04 --seed-file
```

- Parses the `Calendar` sheet from the xlsx workbook
- Matches spreadsheet names to `people.IDIR` via normalized name matching
- Maps leave codes (VAC, OTH, SUP, BILL66, M/P/A, LWOP) to leave types
- Skips WE (weekends), STAT (holidays), and EDO (auto-derived from flex schedules)
- Consolidates consecutive same-type days into date ranges
- Imported entries are tagged with `source = 'import'`

The seed file (`import-data/vacation_seed.sql`) preserves imported data across database resets. It is loaded by `tools/import_vacation_seed.php`, which runs automatically during `scripts/setup.sh`.

## Database Tables

| Table | Purpose |
|-------|---------|
| `leave_types` | Canonical leave type definitions (code, name, color, active) |
| `leave_entries` | Leave records — person, type, dates, portions, notes, source |
| `holiday_calendar` | Stat holidays for calendar rendering |

The `people` table stores two per-person leave settings: `flex_schedule` (flex day configuration) and `annual_vacation_days` (yearly vacation allotment, default 20).

All three leave tables have full audit triggers (insert/update/delete).

## Key Files

| File | Purpose |
|------|---------|
| `timeoff/index.php` | Team calendar page |
| `timeoff/my.php` | Personal leave entry/management |
| `timeoff/dashboard.php` | Director/super vacation dashboard (allotment + usage) |
| `timeoff/admin.php` | Leave type, holiday, and flex schedule admin |
| `includes/vacation_service.php` | All business logic |
| `tools/import_vacation_data.php` | Spreadsheet import tool |
| `tools/import_vacation_seed.php` | Seed file loader (for DB reset persistence) |
| `tools/migrate_vacation.php` | Migration: creates leave tables on existing DB |
| `tools/migrate_flex_schedule.php` | Migration: adds flex_schedule column to people |
| `tools/migrate_add_annual_vacation_days.php` | Migration: adds annual_vacation_days column to people |
| `import-data/vacation_seed.sql` | Imported leave data for persistence |
| `tests/Unit/VacationServiceTest.php` | Unit tests covering all service functions |
| `tests/fixtures/vacation_data.sql` | Test fixture data |
