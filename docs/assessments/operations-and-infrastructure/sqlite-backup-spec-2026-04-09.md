# SQLite Backup Specification

**Date:** 2026-04-09
**Status:** Approved for implementation

## Goal

Provide a high-confidence SQLite backup process for LSApp that:

- uses SQLite's official backup API
- runs automatically as a trusted scheduled task
- avoids unbounded backup growth through retention pruning
- verifies backup integrity and restore-readiness
- prepares for future off-host replication
- produces machine-readable health/status output
- alerts if no successful verified backup has completed within the expected window

## Scope

The backup system covers the app-owned SQLite databases:

- main application database
- newsletters database
- content inventory database
- surveys database

The main application database is required. Secondary databases are backed up when present.

## Backup Method

Backups must use SQLite's official backup API via `SQLite3::backup()`.

Plain file copies of live database files are not sufficient because LSApp uses WAL mode and may have active writers. The official backup API produces a consistent snapshot without requiring manual coordination of `.db`, `-wal`, and `-shm` files.

## Schedule

Two trusted scheduled tasks are introduced:

- `sqlite_backup`
  - daily
  - creates verified backups and prunes stale artifacts
- `sqlite_backup_health`
  - hourly
  - checks freshness/health of the most recent backup run and sends an alert if stale or failed

## Storage Layout

Backups live under:

`storage/backups/sqlite/`

Per-database buckets:

- `main/daily/`
- `main/weekly/`
- `main/monthly/`
- and the same for newsletters, content inventory, and surveys

Each backup file has an adjacent JSON manifest.

A top-level `backup-status.json` records the latest run summary and health/alert state.

## Retention Policy

Default retention:

- daily: 14
- weekly: 8
- monthly: 12

Weekly copies are created on Sundays.
Monthly copies are created on the first day of the month.

Retention pruning only happens **after** a new backup for that database is successfully created and verified.

## Verification Requirements

Each produced backup must pass:

1. SQLite integrity check
   - `PRAGMA integrity_check`
   - must return `ok`

2. Schema sanity check
   - required critical tables must exist for that database

3. Restore probe
   - the verified backup is restored into a temporary probe database using the same SQLite backup API
   - the restored probe must also pass integrity and required-table checks

This gives confidence that the backup is not only internally consistent but can also be used as a restore source.

## Manifest Requirements

Each backup manifest records:

- database key and label
- creation time
- source path and source size
- backup path and backup size
- SHA-256 hash of the backup file
- verification results
- restore-probe results
- optional mirror path and mirror hash

## Off-Host Preparation

The system supports an optional mirror directory via configuration:

`SQLITE_BACKUP_MIRROR_DIR`

If configured, verified backups and manifests are copied into the mirror tree after local verification. The mirrored copy is hashed and compared to the local backup to confirm the mirror copy is intact.

This does not decide the off-host destination yet, but it prepares the system for one cleanly.

## Health Monitoring

`backup-status.json` stores:

- last run status
- last successful verified backup completion time
- per-database results
- alert state metadata

The health monitor task alerts if:

- the last backup run failed, or
- no successful verified backup has completed within the configured threshold

Default alert threshold:

- 25 hours

This behaves like a daily backup freshness check while allowing minor scheduler drift.

## Alerting

Health alerts are emailed to active superusers using the existing CHES integration when available.

The monitor de-duplicates repeated alerts:

- same active failure reason is not re-emailed more than once every 12 hours
- alert state is cleared when backups return to healthy status

## Failure Behavior

- one database failing does not stop the task from attempting the others
- overall task exits non-zero if any required backup or configured mirror copy fails
- missing optional database files are recorded as skipped, not failed

## Future Extensions

Not required for the first implementation, but supported by the design:

- admin UI display of last backup success/failure
- backup download or restore tooling for admins
- encrypted archives for mirrored/off-host copies
- periodic full restore drills into a disposable app environment
