# Logging Architecture

The system uses three distinct logging layers. Each serves a different audience and purpose, though there is deliberate overlap in what they capture — particularly around sync operations.

## The Three Layers

|                            | File Logs (`.txt`)                      | `sync_runs` + `course_changes`              | `audit_log` Triggers                                  |
|----------------------------|-----------------------------------------|---------------------------------------------|-------------------------------------------------------|
| **Purpose**                | Operational debugging                   | Sync history UI                             | Universal change audit                                |
| **Scope**                  | Sync only                               | Sync only                                   | Everything (sync, manual edits, API, onboarding)      |
| **Format**                 | Narrative text                          | Structured SQL rows                         | JSON diffs                                            |
| **Captures unchanged**     | Yes (`UNCHANGED: ...`)                  | No                                          | No                                                    |
| **Change categorization**  | Yes (`NEW`/`UPDATED`/`REACTIVATED`/`REMOVED`) | Yes (`change_type` enum)               | No (just `update`)                                    |
| **Field old+new**          | Yes (text)                              | Yes (`old_value`/`new_value` columns)       | Yes (JSON diff)                                       |
| **Summary counts**         | Yes                                     | Yes (`sync_runs` columns)                   | No                                                    |

## Where the Overlap Is

**Field-level change data is recorded three times** during a sync:

1. `fwrite()` to the `.txt` log: `CourseName: 'Old' → 'New'`
2. `INSERT INTO course_changes`: `field_name='CourseName', old_value='Old', new_value='New'`
3. Audit trigger fires automatically: `changes_json = {"CourseName": {"old": "Old", "new": "New"}}`

**Summary counts are recorded twice**: in the `.txt` log narrative AND in `sync_runs` columns.

## What's Unique to Each

- **File logs only**: Unchanged course entries, step-by-step narrative, error output. Most useful for debugging a sync that just ran or failed.
- **`course_changes` only**: `change_type` categorization (`new`/`reactivated`/`removed`/`persisted`) and `sync_id` grouping. This is what powers the sync history UI.
- **`audit_log` only**: Captures non-sync changes (manual edits via `course_edit.php`, partner portal edits, people changes, taxonomy updates, etc.) and captures all columns on every audited table. This is the compliance/accountability layer.

## Why We Keep All Three

The storage cost is negligible, and each layer serves a distinct consumer:

| Layer | Primary Consumer | When You Reach for It |
|-------|------------------|-----------------------|
| File logs | Developer/operator | A sync just failed — read the narrative to see what happened step by step |
| `sync_runs` + `course_changes` | End users (sync history UI) | "What changed in last Tuesday's sync?" — queryable, browsable, filterable |
| `audit_log` | Compliance / superadmin | "Who changed this course's description and when?" — covers all edit sources |

### Consolidation Options Considered

If the duplication ever becomes a concern, these are the viable paths:

1. **Keep all three** (current state) — accept the duplication; each has a clear consumer (debugging / UI / compliance).
2. **Drop `course_changes`, enrich `audit_log`** — tag audit entries with a `sync_id` (or group by timestamp window + `actor='elm-course-sync'`). Trades the `change_type` categorization for a single source of truth. Most work to implement.
3. **Drop file logs, keep the two DB tables** — the file logs are the least useful long-term since they're not queryable. But they're the most useful in the moment when a sync fails and you need to see exactly what happened. Safest cut if slimming down.
4. **Keep file logs + `audit_log`, drop `course_changes`/`sync_runs`** — query `audit_log` for the history UI, keep text logs for debugging. Loses sync run grouping and `change_type` classification.

Option 1 (keep all three) was chosen. Each layer genuinely serves a different audience and the overlap is a reasonable trade-off for clarity.

## Key Files

### File Logs
- Written by: `sync/elm-course-sync.php`
- Stored in: `storage/sync/logs/`
- Format: timestamped `.txt` files with narrative output

### Sync Database Tables
- `sync_runs` — one row per sync execution with status and summary counts
- `course_changes` — one row per field change, linked to `sync_runs` via `sync_id`
- UI: `sync/history.php`, `sync/view_log.php`
- Schema: `database/schema.sql`

### Audit Log
- `audit_log` — one row per INSERT/UPDATE/DELETE on any audited table
- Populated by: SQLite triggers (defined in `database/schema.sql`)
- UI: `audit/index.php`
- Captures: event type, entity type, entity ID, actor, IP address, JSON diff of changes
