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
- **Color-coded cells** — full-day leave shows the type's color with its code label; half-day leave splits the cell
- **Flex days** — auto-rendered from the person's flex schedule (slightly transparent purple)
- **Weekends** — shaded gray
- **Stat holidays** — shaded yellow with tooltip showing the holiday name
- **Row hover** — highlights the current row for easy reading
- **Name links** — click a name to visit their person profile
- **Legend** — sidebar shows all leave type colors, weekend, holiday, and payday indicators

Only people on a defined branch team appear (Operations, Employees, Leaders, Governance, Coaching, LeadershipDev). External and Internal roles are excluded.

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

## Person Profile Widget

Each person's profile page (`/person.php`) includes a Leave widget in the sidebar showing:

- **Away today** — prominent colored badge if the person is currently on leave, with return date
- **Flex day today** — purple EDO badge if today is their flex day
- **Upcoming leave** — up to 5 entries in the next 60 days
- **Calendar link** — quick link to the team calendar

## Access Control

| Action | Required Level |
|--------|---------------|
| View team calendar | Any authenticated user (0) |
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

The `flex_schedule` column on the `people` table stores per-person flex day configuration.

All three leave tables have full audit triggers (insert/update/delete).

## Key Files

| File | Purpose |
|------|---------|
| `timeoff/index.php` | Team calendar page |
| `timeoff/my.php` | Personal leave entry/management |
| `timeoff/admin.php` | Leave type, holiday, and flex schedule admin |
| `includes/vacation_service.php` | All business logic |
| `tools/import_vacation_data.php` | Spreadsheet import tool |
| `tools/import_vacation_seed.php` | Seed file loader (for DB reset persistence) |
| `tools/migrate_vacation.php` | Migration: creates leave tables on existing DB |
| `tools/migrate_flex_schedule.php` | Migration: adds flex_schedule column to people |
| `import-data/vacation_seed.sql` | Imported leave data for persistence |
| `tests/Unit/VacationServiceTest.php` | 44 tests covering all service functions |
| `tests/fixtures/vacation_data.sql` | Test fixture data |
