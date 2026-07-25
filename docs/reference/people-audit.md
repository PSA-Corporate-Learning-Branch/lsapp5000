# People Audit & Team Sync

The people audit system periodically reconciles staff records against the PSA demographic API (`Datamart_ELM_peoplesoft_employee_demographic`). It syncs profile fields, resolves team assignments from organizational branch data, and flags people who are no longer in the directory.

## What Gets Synced

When the demographic API returns data for a person, these fields are updated:

| Field | Source | Notes |
|-------|--------|-------|
| Name | `name` (formatted from first/last) | Display name |
| first_name | `first_name` | |
| last_name | `last_name` | |
| Email | `email` (derived from name) | |
| Title | `position_title` | Job title |
| level1_program | `level1_program` | Org hierarchy level 1 |
| level2_division | `level2_division` | Org hierarchy level 2 |
| level3_branch | `level3_branch` | Org hierarchy level 3 — drives team assignment |
| jobcode_desc | `jobcode_desc` | Classification |
| GUID | `GUID` | Employee GUID |
| **Role** | Resolved from `level3_branch` | **Team assignment — see below** |

Fields use `COALESCE` — empty API values don't overwrite existing data. The `preferred_name` and `contractor_org` fields are never touched by the audit (they are user-managed).

### GitHub Activity Stats

For people with a `github_handle` set, the audit also syncs GitHub activity stats from the GitHub search API, scoped to the configured org. Three fields are updated:

| Field | Source | Notes |
|-------|--------|-------|
| github_commits | GitHub search API (`/search/commits`) | Commit count in org repos (all time) |
| github_prs | GitHub search API (`/search/issues?type=pr`) | Pull request count in org |
| github_issues | GitHub search API (`/search/issues?type=issue`) | Issue count in org |
| github_last_synced | Set to current timestamp | When stats were last fetched |

These stats are displayed on the person profile page and power the "Top Contributors" card on the dashboard. The stats are also refreshed when using "Refresh from Directory" on an individual person page.

**Migration**: `php tools/migrate_github_stats.php` — adds the four columns to the people table.

## Team Auto-Assignment

The audit process automatically assigns people to teams based on the `level3_branch` value returned by the demographic API. This is the mechanism that keeps team membership in sync with the org chart.

### How It Works

1. The API returns the person's `level3_branch` (e.g., `"Corp Learning - Ops & Tech"`)
2. The function `resolveTeamFromBranch()` in `includes/demographic_client.php` looks up the team whose `level3_branch` column matches:

    ```sql
    SELECT id FROM teams WHERE level3_branch = :branch
    ```

3. If a matching team is found, the person's `Role` is updated to that team's `id`
4. The SQL uses `COALESCE(:role, Role)` — if no mapping exists, the current team is preserved

### Branch-to-Team Mapping

| Team ID | Display Name | API `level3_branch` value |
|---------|-------------|--------------------------|
| Operations | Operations & Technology | Corp Learning - Ops & Tech |
| Employees | Corp Learning All Employees | Corp Learning - All EEs |
| Leaders | Corp Learning People Leaders | Corp Learning - People Leaders |
| Governance | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |

Teams without a `level3_branch` value (Coaching, LeadershipDev, Internal, External) cannot be auto-assigned — they are managed manually.

### Sub-Team Preservation

Coaching and LeadershipDev are child teams of Leaders (`parent_team_id = 'Leaders'`). When the API reports `level3_branch = "Corp Learning - People Leaders"` for someone already assigned to Coaching or LeadershipDev, their sub-team is preserved rather than being moved to the parent Leaders team.

The logic checks:

```sql
SELECT COUNT(*) FROM teams WHERE id = :currentRole AND parent_team_id = :mappedTeam
```

If the person's current Role is a child of the mapped team, the current Role is kept. Otherwise, the mapped team is assigned.

**Example:** A person on the Coaching team whose API branch resolves to Leaders stays on Coaching. A person on the Employees team whose branch changes to "Corp Learning - People Leaders" gets moved to Leaders (not Coaching — that requires manual assignment).

### What Triggers a Team Change

A person's team changes automatically when:
- Their `level3_branch` in PeopleSoft/ELM changes (e.g., they transfer between branches)
- They had no team and the API now provides a mapped branch
- They were on a team that doesn't match their current branch

A person's team is NOT changed when:
- The API doesn't return a `level3_branch` value
- Their branch doesn't map to any team (no `teams.level3_branch` match)
- They are already on a child team of the mapped team (sub-team preservation)

## Contractor Skipping

People with a `contractor_org` value (e.g., TES contractors) are excluded from the audit batch query entirely. The WHERE clause filters them out:

```sql
WHERE Status IN ('Active', 'On Hold') AND contractor_org IS NULL AND ...
```

Contractors are not government employees and would not be found in the PSA demographic API. Their records are maintained manually. The `contractor_org` field is set via `person_edit.php` and displayed as a badge on `person.php`.

## EMPL_STATUS Detection

The audit checks the `EMPL_STATUS` field from the demographic API response to detect employment status changes. The logic is handled by `resolveEmplStatus()` in `includes/demographic_client.php`:

| EMPL_STATUS | Meaning | Result |
|-------------|---------|--------|
| `A` | Active | Status set to "Active", flag cleared |
| `P` | On Hold (paid leave, secondment, etc.) | Status set to "On Hold", flag cleared |
| Other values | Terminated, inactive, etc. | Status kept as "Active", flag set to `empl_status_<value>` |

People with `Status = 'On Hold'` remain in the audit batch but are treated as valid. The On Hold status is a normal employment state (parental leave, secondment) and should not trigger removal or warnings.

## Flagging

People not found in the API are flagged with `audit_flag = 'not_found'`. People with unexpected `EMPL_STATUS` values are flagged as `empl_status_<value>` (e.g., `empl_status_T` for terminated). Flags are cleared automatically if the API returns data with Active or On Hold status on a subsequent audit. On the first failure, a person who was previously clean gets flagged; subsequent failures preserve whatever flag was already set (gives transient API errors a pass).

Flagged people appear with a warning badge on `person.php` and in the People directory.

## Entry Points

All three entry points use the same logic — the same `resolveTeamFromBranch()` function and the same UPDATE statement pattern.

### CLI Tool (unified scheduler)

```bash
php tools/people-audit.php
```

Runs under the unified task scheduler as the `people_audit` task (`0 6 * * *`), not an individual crontab (`subscriber_audit` runs `0 * * * *`). Processes a batch of stale records (default: 10 people per run, 1.5s delay between API calls). Prioritizes never-audited records, then oldest-audited.

| Flag | Default | Description |
|------|---------|-------------|
| `--batch=N` | 10 | People to audit per run (max 50) |
| `--delay=N` | 1.5 | Seconds between API requests |
| `--stale-days=N` | 30 | Re-audit people not checked in N days |
| `--dry-run` | off | Preview changes without writing |

**Cron example** (daily at 6am):
```
0 6 * * * cd /path/to/lsapp5000 && php tools/people-audit.php >> storage/sync/logs/people-audit.log 2>&1
```

At 10 people/day, a team of 300 is fully audited every 30 days.

### Batch Audit Button (people.php)

Superadmin-only button on the People directory. Runs the same rate-limited batch from the browser. Uses the same field sync and team resolution logic.

### Refresh from Directory (person.php)

Available to all authenticated users. Audits a single person on demand — queries the API immediately and updates all fields including team assignment. Shows a success/warning message with the result.

## Newsletter Subscriber Audit

A related but separate process verifies newsletter subscriber email addresses against the same demographic API.

```bash
php tools/newsletter-subscriber-audit.php
```

This checks `EMPL_STATUS` — only `'A'` (Active) passes. Inactive, terminated, or not-found employees are automatically unsubscribed. Runs against the separate `newsletters.db` database.

| Flag | Default | Description |
|------|---------|-------------|
| `--batch=N` | 15 | Emails to audit per run |
| `--delay=N` | 0.3 | Seconds between API requests |
| `--stale-days=N` | 30 | Re-audit interval |
| `--dry-run` | off | Preview without changes |

Only audits `@gov.bc.ca` addresses on `type='newsletter'` lists. One-off email lists and non-government addresses are skipped.

**Cron example** (hourly):
```
0 * * * * cd /path/to/lsapp5000 && php tools/newsletter-subscriber-audit.php >> storage/sync/logs/subscriber-audit.log 2>&1
```

## API Configuration

Both audit tools require the demographic API to be configured in Settings (`/settings/demographic-api.php`):

- **API URL** — OData endpoint for the PSA Analytics demographic datamart
- **API Token** — Stored encrypted in `app_settings` (libsodium). Uses the `x-cdata-authtoken` header for authentication.

The API uses OData `$filter` syntax: `IDIR eq 'username'` for people audit, `email eq 'address@gov.bc.ca'` for subscriber audit.

## Key Files

| File | Purpose |
|------|---------|
| `includes/demographic_client.php` | API client, field extraction, `resolveTeamFromBranch()`, `resolveEmplStatus()` |
| `tools/people-audit.php` | CLI batch audit tool |
| `tools/newsletter-subscriber-audit.php` | CLI subscriber audit tool |
| `person.php` | Single-person "Refresh from Directory" handler |
| `people.php` | Batch audit button handler |
| `settings/demographic-api.php` | API credential configuration UI |

## Database Columns

On the `people` table:
- `last_audited_at` — timestamp of last successful API check
- `audit_flag` — null (clean), `'not_found'` (API lookup failed), or `'empl_status_<value>'` (unexpected employment status)
- `level3_branch` — raw branch value from API (stored for reference)
- `Role` — team assignment (FK to `teams.id`) — updated by `resolveTeamFromBranch()`
- `contractor_org` — null for employees, or the contracting organization name (e.g., "TES"). People with this set are excluded from the audit batch.

On the `subscriptions` table (newsletters.db):
- `last_audited_at` — timestamp of last API check
- `audit_flag` — null (clean), `'not_found'`, or `EMPL_STATUS` value (e.g., `'I'`, `'T'`)
