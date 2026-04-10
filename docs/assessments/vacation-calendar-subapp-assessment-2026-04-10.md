# Vacation Calendar Sub-App Assessment

Date: 2026-04-10

## Executive Summary

The existing vacation spreadsheet at `../Corporate_Learning_Branch_staff vacation.xlsx` should not be replicated as-is inside LSApp. Its core problem is not visual styling alone. It combines roster management, leave entry, leave policy, historical archive, and manager coverage planning into one oversized grid with weak validation and inconsistent conventions.

LSApp already has most of the foundation needed to replace it properly:

- authenticated users
- an authoritative `people` directory
- team metadata
- shared navigation and layout patterns
- API and CRUD conventions
- SQLite-backed operational data

The recommended direction is a dedicated vacation and absence-management sub-app inside LSApp, built around normalized leave data and two primary workflows:

1. fast self-service entry for employees
2. clear team coverage planning for managers

This should be implemented as a true sub-app, not a spreadsheet facsimile.

## Scope Of Review

This assessment is based on:

- inspection of the workbook `../Corporate_Learning_Branch_staff vacation.xlsx`
- inspection of LSApp application structure and schema
- review of comparable modern absence-calendar patterns used in commercial HR tooling

Relevant LSApp references reviewed:

- [`README.md`](../../README.md)
- [`database/schema.sql`](../../database/schema.sql)
- [`people.php`](../../people.php)
- [`person.php`](../../person.php)
- [`api/people.php`](../../api/people.php)
- [`scheduling/my-schedule.php`](../../scheduling/my-schedule.php)

External product references reviewed:

- Factorial time-off calendar: <https://help.factorialhr.com/en_US/absences-approvals/about-time-off-calendar>
- Factorial absences and approvals: <https://help.factorialhr.com/en_US/absences-approvals/about-absences-and-approvals>
- Factorial manager inbox guidance: <https://help.factorialhr.com/en_US/managing-my-company-account/smart-decision-making-in-the-inbox>
- BambooHR PTO overview: <https://www.bamboohr.com/paid-time-off>

## Current Spreadsheet Findings

### Workbook Structure

The workbook contains these sheets:

- `2018`
- `Sheet1`
- `Instructions`
- `Calendar`

The `Calendar` sheet is the active operational artifact. It spans from December 2019 through February 2027 in a repeating monthly-block format.

Each monthly block contains:

- month header rows
- weekday labels
- repeated person rows
- leave codes entered directly into day cells
- summary columns on the right for entitlement and remaining balances

### What The Spreadsheet Is Trying To Do

The workbook appears intended to support:

- manager visibility into who is away
- annual vacation tracking
- stat holiday and weekend visibility
- notation for different leave types
- rough remaining-balance calculation

In practice it also contains:

- staffing notes
- vacancy placeholders
- temporary assignment notes
- effective-date annotations embedded directly in staff names
- manual exceptions and ad hoc codes

### Concrete Observations

Key observed characteristics from the workbook:

- The `Calendar` sheet contains 6,488 rows and 41 columns.
- Monthly roster size varies from roughly 35 to 51 people.
- Across the workbook history there are 247 unique name strings.
- The current LSApp database contains 127 people, 96 of them marked `Active`.
- A sample current block for April 2026 contains 45 roster rows.
- Of those April 2026 names, 39 matched the LSApp `people` table exactly and 40 matched after light normalization.
- Remaining unmatched names indicate migration cleanup will be required.

Example unmatched or hard-to-map names from the workbook sample:

- `David Sandor`
- `Greg Moran`
- `Godofredo Lanuza`
- `Ben Novak`
- `Claire Lan (Oct 25/25 - Apr 23/27)`

### Leave Code Problems

The workbook uses a mix of clean codes and ad hoc free text. Canonical codes exist, but they are not enforced consistently.

Frequent codes observed:

- `VAC`
- `STAT`
- `WE`
- `M/P/A`
- `EDO`
- `OTH`
- `SUP`
- `BILL66`
- `ETO`

But the workbook also contains inconsistent variants and ambiguous entries such as:

- `vac`
- `1/2 VAC`
- `.5 VAC`
- `1/2vAC`
- `VAC?`
- `half day`
- `VAC (AM only)`
- `1/2OTH`
- `.5SUP`
- `PDO`
- `PM`
- `MOVE`
- `tent`
- `upd`
- `?`

This confirms the spreadsheet is acting as a weakly-governed database, not a reliable transactional system.

### Data Quality Risks

The highest-risk characteristics are:

- person identity is name-based, not ID-based
- names contain staffing annotations and vacancy notes
- leave type entry is not controlled
- half-day handling is inconsistent
- balance logic is only partially formula-driven
- historical and operational data are mixed together in one giant view
- manual edits can silently break conventions

## LSApp Fit Assessment

### Existing Strengths

LSApp is already a good host for this functionality.

The application already provides:

- authenticated user identity
- an authoritative `people` table keyed by `IDIR`
- team metadata through `Role` and the `teams` table
- navigation and layout patterns for sub-app pages
- API endpoint conventions
- SQLite-backed CRUD workflows
- CSRF handling
- audit patterns

This means the vacation tool can be built as a native operational feature rather than an isolated side system.

### Relevant Reusable Application Elements

Most relevant existing building blocks:

- `people` as the source of staff identity
- team membership already attached to people
- authenticated request patterns already used across the app
- server-rendered Bootstrap views suitable for fast internal tooling
- calendar-adjacent UX precedent in scheduling pages

### Important Constraint

The current spreadsheet roster and the current LSApp `people` table are not perfectly aligned. That is manageable, but it means migration should not assume clean one-to-one name mapping.

Any production design should make `IDIR` the real person key and treat workbook names as import aliases only.

## Product Direction Recommendation

### Recommended Product Shape

Build a dedicated vacation and absence-management sub-app inside LSApp.

The sub-app should focus on two main user experiences:

1. employee self-service leave entry
2. manager coverage visibility and approvals

### What It Should Not Be

It should not be:

- a direct month-by-month spreadsheet clone
- a giant editable table of repeated staff rows
- a system where balances depend on manual cell conventions
- a second disconnected employee directory

### What It Should Be

It should be:

- calendar-first
- identity-based, using `IDIR`
- team-aware
- rules-driven
- optimized for quick entry
- clear for managers at a glance
- tolerant of migration imperfections

## Recommended User Experience

### 1. My Time Off

Primary audience: all staff

Purpose:

- enter vacation and leave quickly
- review upcoming absences
- understand remaining balances

Recommended features:

- prominent `Add time off` action
- single date or date-range picker
- leave type selector with plain-language labels
- half-day support using explicit `AM` and `PM`
- live balance impact preview
- simple list of upcoming and past leave requests
- edit and cancel for future requests

Design goal:

Entering a standard vacation range should take less than ten seconds.

### 2. Team Calendar

Primary audience: managers and staff viewing team availability

Purpose:

- see who is away
- see overlap and coverage issues
- scan by month or quarter

Recommended features:

- one row per person
- sticky name column
- color-coded leave bars or pills
- weekends and stat holidays rendered automatically
- team and leave-type filters
- compact month view
- expanded quarter planning view

Design goal:

This should feel like an operational planning board, not a form with a calendar attached.

### 3. Approvals

Primary audience: managers and delegated approvers

Purpose:

- review pending requests with useful context

Recommended features:

- inbox-style pending list
- per-request impact notes
- approve or decline without opening a separate edit screen
- note entry for exceptions
- delegated approver support

Useful context to show inline:

- how many teammates are already away on those dates
- whether dates fall in blocked periods
- whether the request overlaps known branch events or heavy delivery periods

### 4. Coverage Board

Primary audience: managers and operational leads

Purpose:

- identify thin coverage periods quickly

Recommended features:

- day or week heatmap
- team-level absence counts
- warnings where configured minimum coverage is breached
- filters by team or function

This is the feature that most directly replaces the spreadsheet's intended "at a glance" management utility.

## Design Direction

The current spreadsheet fails partly because it is visually dense without being meaningfully structured. The replacement should keep density where useful, but make the information hierarchy explicit.

Recommended UI characteristics:

- calendar-forward layout rather than dashboard-card overload
- clear leave-type color system with accessible contrast
- distinct visual treatment for weekends and stat holidays
- fast inline editing patterns
- compact manager views and calmer personal views
- mobile-safe interaction for personal entry, even if manager views remain desktop-first

The app should preserve LSApp's existing conventions for auth, navigation, and general layout, but this sub-app should have a more intentional visual identity than a generic table page.

## Proposed Data Model

The spreadsheet's monthly-grid data structure should not be copied into the database. Leave should be stored in normalized records.

Recommended tables:

### `leave_types`

Purpose:

- canonical leave definitions

Suggested fields:

- `id`
- `code`
- `name`
- `color`
- `counts_against_balance`
- `default_unit`
- `active`
- `display_order`

### `leave_policies`

Purpose:

- per-person annual entitlement and carryover

Suggested fields:

- `id`
- `person_idir`
- `year`
- `allotted_hours`
- `carryover_hours`
- `adjustment_hours`
- `notes`

### `leave_requests`

Purpose:

- the user-facing leave record

Suggested fields:

- `id`
- `person_idir`
- `leave_type_id`
- `start_date`
- `end_date`
- `start_portion`
- `end_portion`
- `hours_override`
- `status`
- `notes`
- `created_by`
- `approved_by`
- `approved_at`
- `source`
- `created_at`
- `updated_at`

### `leave_request_days`

Purpose:

- pre-expanded daily rows for fast rendering and reporting

Suggested fields:

- `id`
- `leave_request_id`
- `person_idir`
- `date`
- `leave_type_id`
- `day_portion`
- `hours`

### `holiday_calendar`

Purpose:

- stat holidays rendered automatically rather than entered manually per person

Suggested fields:

- `date`
- `name`
- `region`
- `active`

### Optional Supporting Tables

- `leave_blocked_periods`
- `leave_approver_delegations`
- `leave_balance_adjustments`

## Recommended Leave-Type Canonicalization

The live app should use a small controlled set of leave types, not free text.

Suggested initial canonical set:

- Vacation
- Carry-Over Vacation
- EDO or Flex Day
- Earned Time Off
- Other Out Of Office
- Parental Leave
- Supplemental Leave
- Leave Without Pay

Suggested treatment:

- weekends are derived, not stored as leave
- stat holidays are derived from `holiday_calendar`, not manually entered on each record
- half days are explicit portions, not textual variants
- ambiguous workbook entries are imported into a review queue, not silently mapped

## Migration Strategy

### Core Principle

The spreadsheet should be treated as a migration source, not a permanent operating format.

### Recommended Migration Steps

1. Import the workbook into a staging representation.
2. Parse each monthly block into normalized day-level records.
3. Normalize names by removing staffing annotations and temporary notes.
4. Match imported names to `people.IDIR`.
5. Map known leave-code variants into canonical leave types.
6. Flag ambiguous entries for manual review.
7. Import only the operationally relevant date range into production.
8. Freeze the spreadsheet once the app is accepted.

### Name Matching Rules

Suggested matching order:

1. exact person-name match
2. normalized match after removing parenthetical notes
3. curated alias table
4. manual resolution queue

### Code Mapping Rules

Safe automatic mappings are appropriate for entries like:

- `VAC`, `vac`, `.5VAC`, `1/2 VAC`, `VAC (AM only)`
- `EDO`, `1/2 EDO`
- `OTH`, `1/2 OTH`
- `SUP`, `1/2 SUP`
- `BILL66`
- `ETO`, `1/2 ETO`

Entries that should be reviewed manually:

- `VAC?`
- `tent`
- `MOVE`
- `upd`
- `?`
- any entry with custom time text such as `VAC 2 hrs`

### Historical Scope Recommendation

Do not import the workbook's full historical span into the operational interface by default.

Recommended live scope:

- current year
- next year
- optional read-only history for prior years if operationally useful

This reduces noise and avoids dragging low-confidence historical data into the daily workflow.

## MVP Recommendation

The strongest first version is not a full leave platform. It is a clean operational replacement for the spreadsheet's most important use cases.

Recommended MVP:

- authenticated vacation sub-app under `/vacation/`
- `My Time Off` page
- `Team Calendar` page
- `Approvals` page
- canonical leave types
- annual balance support for current year
- stat-holiday overlay
- import of current and next year workbook data
- manager approval workflow

This is enough to replace the spreadsheet without overbuilding.

## Proposed Route Structure

Suggested route layout:

- `/vacation/`
- `/vacation/my.php`
- `/vacation/calendar.php`
- `/vacation/approvals.php`
- `/vacation/admin.php`

Suggested API layout:

- `/api/leave-requests.php`
- `/api/leave-balances.php`
- `/api/leave-types.php`
- `/api/leave-coverage.php`

## Phased Delivery Plan

### Phase 1: Discovery And Foundation

- confirm desired leave types and approval rules
- define schema
- build workbook staging importer
- validate person matching and code mapping
- create wireframes for main screens

### Phase 2: MVP Build

- create schema and migration
- implement `My Time Off`
- implement `Team Calendar`
- implement leave request CRUD
- implement basic approvals
- import operational data set

### Phase 3: Manager Planning Features

- add coverage warnings
- add blocked periods
- add delegated approvals
- add team and function heatmaps

### Phase 4: Refinement

- add reporting and exports
- add scheduling conflict overlays if useful
- add notifications and optional calendar feeds
- improve mobile entry interactions

## Risks And Mitigations

### Risk: Dirty Source Data

Mitigation:

- use staging imports
- create canonical code mappings
- require manual review for ambiguous values

### Risk: Person Mismatch Between Workbook And LSApp

Mitigation:

- use `IDIR` as the only production identity key
- add alias or manual mapping support during import

### Risk: Recreating Spreadsheet Complexity In A New UI

Mitigation:

- design around workflows, not around monthly grid replication
- separate personal entry from manager planning

### Risk: Balance Logic Becomes Opaque

Mitigation:

- make entitlement and adjustments explicit in dedicated tables
- compute derived balances from normalized records

## Final Recommendation

Proceed with a dedicated vacation calendar sub-app inside LSApp.

The correct implementation strategy is:

- normalized leave records
- strict leave types
- `people`-based identity
- self-service request flow
- manager-facing team calendar and approvals
- spreadsheet migration as a one-time bridge

The spreadsheet demonstrates a real operational need, but it also demonstrates why this should be treated as an application problem rather than a document-formatting problem.

The best next step is to convert this assessment into a build specification covering:

- database DDL
- import and mapping rules
- route and page definitions
- MVP interaction details
- approval and balance rules
