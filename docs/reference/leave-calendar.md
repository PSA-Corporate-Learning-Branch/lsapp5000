# Leave Calendar — Technical Reference

Technical reference for the leave calendar sub-app. For user-facing documentation, see the [Leave Calendar Guide](../guides/leave-calendar.md).

## Database Schema

### leave_types

Canonical leave type definitions. Seeded with defaults on database creation.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK**, auto-increment |
| code | TEXT | Unique short code displayed in calendar cells (e.g., VAC, EDO) |
| name | TEXT | Human-readable name |
| color | TEXT | Hex color for calendar rendering (e.g., `#0d6efd`) |
| counts_against_vacation | INTEGER | 1 = deducted from vacation balance, 0 = other leave |
| active | INTEGER | 1 = available for new entries, 0 = hidden from dropdowns |
| display_order | INTEGER | Sort order in dropdowns and legend |

### leave_entries

Core leave records. One row per leave period per person.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK**, auto-increment |
| person_id | INTEGER | **NOT NULL**, FK to `people(id)` |
| leave_type_id | INTEGER | FK to `leave_types.id` |
| start_date | TEXT | `Y-m-d` format |
| end_date | TEXT | `Y-m-d` format (same as start_date for single-day) |
| start_portion | TEXT | `full`, `am`, or `pm` — portion of the start day |
| end_portion | TEXT | `full`, `am`, or `pm` — portion of the end day |
| notes | TEXT | Optional free-text |
| source | TEXT | `manual` (entered in app) or `import` (from spreadsheet) |
| created_by_id | INTEGER | FK to `people(id)` — who created the entry |
| created_at | TEXT | Auto-set to `datetime('now', 'localtime')` |
| updated_at | TEXT | Set on update |

**Indexes**: `person_id`, `created_by_id`, `(start_date, end_date)`, `leave_type_id`

**Overlap prevention**: The service layer rejects entries that overlap with existing entries for the same person (checked via date range intersection query).

### holiday_calendar

Statutory holidays rendered automatically on the calendar.

| Column | Type | Notes |
|--------|------|-------|
| id | INTEGER | **PK**, auto-increment |
| date | TEXT | `Y-m-d` format, **UNIQUE** |
| name | TEXT | Holiday name (e.g., "Good Friday") |
| active | INTEGER | 1 = rendered on calendar, 0 = hidden |

**Index**: `date`

Seeded with BC stat holidays for 2025-2027. Additional years can be bulk-seeded via the admin page or `seedBCHolidays()`.

### people columns

Added columns on the existing `people` table.

| Column | Type | Notes |
|--------|------|-------|
| flex_schedule | TEXT | Nullable. Format: `{day}-{week}` |
| annual_vacation_days | INTEGER | `NOT NULL DEFAULT 20`. Yearly vacation entitlement in working days (20 = 4 weeks) |

**flex_schedule day values**: `mon`, `tue`, `wed`, `thu`, `fri`

**flex_schedule week values**: `odd` (odd ISO weeks), `even` (even ISO weeks), `every` (all weeks)

Example: `fri-odd` = every other Friday (odd ISO week numbers). NULL = no flex schedule.

## Audit Triggers

All three leave tables (`leave_types`, `leave_entries`, `holiday_calendar`) have INSERT/UPDATE/DELETE audit triggers following the standard `json_object()` pattern. The `people` table triggers include both `flex_schedule` and `annual_vacation_days` — when adding either column to an existing DB, `tools/migrate_add_annual_vacation_days.php` reinstalls the people triggers from the canonical schema.

## Service Layer

All business logic is in `includes/vacation_service.php`. Functions follow the standard pattern: `PDO $db` as first parameter, returns `['message' => '...', 'type' => 'success|danger']`.

### Leave Entry Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `createLeaveEntry` | `(PDO, array, string): array` | Validates dates, checks overlap, verifies leave type active |
| `updateLeaveEntry` | `(PDO, int, array, string): array` | Owner or admin check, overlap check excluding self |
| `deleteLeaveEntry` | `(PDO, int, string): array` | Owner or admin check |
| `getLeaveEntry` | `(PDO, int): ?array` | Joins leave_types for code/name/color |
| `getMyLeaveEntries` | `(PDO, string, ?int): array` | Optional year filter |

### Calendar Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `getTeamLeaveEntries` | `(PDO, string, string, ?string): array` | Date range + optional team filter; joins people (branch teams only) |
| `getCalendarPeople` | `(PDO, ?string): array` | Active people on branch teams with flex_schedule |
| `getHolidays` | `(PDO, string, string): array` | Returns `[date => name]` lookup |
| `buildLeaveCalendarData` | `(array): array` | Expands entries into `[idir][date][]` for grid rendering |

### Flex Schedule Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `isFlexDay` | `(string, ?string): bool` | Checks date against flex_schedule using ISO week parity |
| `updateFlexSchedule` | `(PDO, string, ?string): array` | Validates against allowed values |
| `getPeopleFlexSchedules` | `(PDO): array` | All branch-team people with flex data |
| `getEdoLeaveType` | `(PDO): ?array` | Fetches the EDO leave type record for rendering |

### Leave Type & Access Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `getLeaveTypes` | `(PDO): array` | All leave-type records |
| `getLeaveType` | `(PDO, int): ?array` | A single leave type |
| `updateLeaveType` | `(PDO, int, array): array` | Admin edit of a leave type |
| `canViewTeamCalendar` | `(PDO, string): bool` | Whether the viewer may see the team calendar |
| `contrastTextColor` | `(string): string` | Readable text colour for a leave-type swatch |

### Weekly Digest Functions

Used by `tools/send_leave_digest.php`:

| Function | Signature | Notes |
|----------|-----------|-------|
| `buildWeeklyDigestData` | `(PDO, string): array` | Assembles the week's team leave for the digest |
| `renderDigestHtml` | `(array): string` | HTML digest body |
| `renderDigestText` | `(array): string` | Plain-text digest body |

This catalog is representative, not exhaustive — `includes/vacation_service.php` is the source of truth.

### Holiday Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `createHoliday` | `(PDO, array): array` | Rejects duplicate dates |
| `deleteHoliday` | `(PDO, int): array` | |
| `getAllHolidays` | `(PDO): array` | All holidays, all years |
| `seedBCHolidays` | `(PDO, int): array` | Computes all 12 BC stat holidays for a year; uses `INSERT OR IGNORE` |
| `getBCStatHolidayDates` | `(int): array` | Pure computation, no DB. Returns `[date => name]` |

### Vacation Dashboard / Visibility Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `isLeaveDirector` | `(PDO, string): bool` | True if `people.director` ∈ {Director, Executive Director} or `role_level >= 2`. Gates leave-type visibility and dashboard access |
| `getVacationSummary` | `(PDO, int, ?string): array` | Per-person usage vs. allotment for a year (+ optional team filter); returns `people`, `totals.by_type`, org totals |
| `getPersonVacationProgress` | `(PDO, string, int): array` | Single person's allotment / taken / remaining / percent for a year |
| `updateAnnualVacationDays` | `(PDO, string, int): array` | Sets `annual_vacation_days` (0–366); targets the `people` table directly |
| `leaveEntryWorkingDays` | `(array, array): float` | Working days for one entry, excluding weekends/holidays; half-day portions count 0.5 |
| `leaveEntryWorkingDaysInYear` | `(array, int, array): float` | As above, clamped to a calendar year (portions apply only on the entry's true boundary) |

### Helper Functions

| Function | Signature | Notes |
|----------|-----------|-------|
| `expandDateRange` | `(string, string): array` | Returns array of `Y-m-d` strings |
| `isWeekend` | `(string): bool` | Saturday or Sunday |
| `getWorkingDayCount` | `(string, string, array): int` | Excludes weekends and holidays |
| `checkLeaveOverlap` | `(PDO, string, string, string, ?int): ?string` | Returns overlap description or null |
| `getTeamsWithActivePeople` | `(PDO): array` | Branch teams with active members (for filter dropdown) |

## Type Visibility Model

The team calendar (`timeoff/index.php`) renders every leave entry — and auto-derived flex days — as a single neutral "OOO" marker; it never queries or displays the leave type. Type-level detail is gated behind `isLeaveDirector()`:

- **Vacation Dashboard** (`timeoff/dashboard.php`) — directors/supers only; the only page enumerating types and allotments.
- **Person profile** (`person.php`) — the leave-type badge/name and the vacation-progress bar render only when the viewer is the profile owner or `isLeaveDirector()` is true; otherwise a generic "OOO" is shown.

## Migration Scripts

| Script | Purpose |
|--------|---------|
| `tools/migrate_vacation.php` | Creates leave_types, leave_entries, holiday_calendar tables with indexes, seed data, and audit triggers |
| `tools/migrate_flex_schedule.php` | Adds `flex_schedule` column to people, rebuilds people audit triggers, removes ETO type, clears imported EDO entries |
| `tools/migrate_add_annual_vacation_days.php` | Adds `annual_vacation_days` column (default 20) to people and reinstalls the people audit triggers from the canonical schema |
| `tools/migrate_leave_entries_person_id.php` | Re-keys `leave_entries` from `person_idir`/`created_by` to integer `person_id`/`created_by_id` FKs |
| `tools/migrate_phase4_leave_entries.php` | Later `leave_entries` structural migration |

All are idempotent (safe to re-run).

## Import Pipeline

### Spreadsheet Import (`tools/import_vacation_data.php`)

Parses the Corporate Learning Branch staff vacation xlsx directly using PHP's `ZipArchive` and `SimpleXML`. No external libraries required.

**Parsing logic**:
1. Reads shared strings table and Calendar sheet (sheet4)
2. Identifies month blocks by scanning for header rows (`B=DATE`, `D=MONTH YEAR`)
3. Extracts day numbers from the header row (columns E onwards)
4. Extracts person names from column D, leave codes from day columns
5. Cleans names (strips parenthetical annotations like "(TA till Mar 31/20)")

**Name matching**: Normalizes to lowercase ASCII, matches against `people.Name` and `preferred_name + last_name`.

**Code mapping**: VAC, OTH, SUP, BILL66, M/P/A → PAR, LWOP. Half-day variants (`1/2 VAC`, `.5 VAC`, `VAC (AM only)`) are parsed with portion detection. EDO, WE, STAT are skipped.

**Consolidation**: Consecutive same-type working days are merged into date ranges (allowing weekend gaps of up to 3 days).

### Seed Persistence (`tools/import_vacation_seed.php`)

Loads `import-data/vacation_seed.sql` into the database. Called by `scripts/setup.sh` during database setup. The seed file is regenerated each time the import runs with `--seed-file`.

## Tests

`tests/Unit/VacationServiceTest.php` covers:

- CRUD operations (create, update, delete, get)
- Validation (required fields, invalid dates, inactive types)
- Overlap detection and rejection
- Team filtering (branch teams only)
- Date range boundary queries
- Half-day portion handling
- Calendar data building with portion expansion
- Flex schedule matching (day, odd/even/every week, null handling)
- Leave-director resolution (director column + super, case-insensitive)
- Working-day math with half-days and holiday exclusion
- Vacation summary / per-person progress and allotment updates

`tests/Integration/TimeoffAccessTest.php` additionally covers team-calendar access, that the calendar hides leave-type names, and Vacation Dashboard access (rejects regular users; allows directors and supers).
- Flex schedule update and clear
- Holiday CRUD and duplicate rejection
- BC stat holiday date computation (including floating holidays)
- Holiday seeding with idempotency
- Working day count with weekend/holiday exclusion
