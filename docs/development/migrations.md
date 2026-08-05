# Migration & Tools Runbook

All scripts live in `tools/` and are CLI-only (enforced by `runtime_guard.php`).

## Fresh setup

For a new install, `scripts/setup.sh` does everything: it creates the database from `database/schema.sql`, imports seed data, and runs taxonomy normalization. **Never run individual migrations against a fresh database** — `schema.sql` already reflects every migration that has landed. Migrations are only for upgrading a database that already has data.

## Upgrading an existing database

Migrations are numerous (200+ `migrate_*.php` scripts and growing) and there is no value in cataloguing them all here — the list would be stale the day it was written. Instead, find the ones you actually need and run them in the order they were committed.

1. **Identify what's new since your last deploy.** Each migration is added in a commit, so git tells you the order and what's new:

   ```bash
   # Migrations added since the ref you last deployed:
   git log --oneline --diff-filter=A --reverse <last-deployed-ref>..HEAD -- 'tools/migrate_*.php'
   ```

   The `--reverse` output is in commit order — run them top to bottom.

2. **Run each one.** They print what they changed or skipped:

   ```bash
   php tools/migrate_something.php
   ```

3. **Read each migration's header first.** Most scripts document their purpose, prerequisites, and any `--dry-run` / `--apply` flags in a top-of-file comment. A few take data-affecting flags — read before running.

Release-specific migrations that must run on the next production deploy are also called out in the change notes and issue threads; when in doubt, grep the codebase and commit history for `PROD TODO`.

## Conventions

- **Idempotent.** Migrations check whether their change already exists before applying it, so re-running is safe. If one fails midway, re-running skips the completed steps.
- **Not always additive.** Most migrations add columns, tables, or triggers — but not all. There are table rebuilds (SQLite can't drop a column in place), `migrate_drop_*.php` scripts that remove columns or views, and one-time data rewrites. **There is no automatic rollback.** Back up the database before a deploy (the `sqlite_backup` task does this) so you can restore if a destructive migration goes wrong.
- **Audit triggers travel with columns.** Any migration that adds or removes a column on an audited table must drop and recreate that table's `audit_*` triggers — the triggers use explicit `json_object()` column lists and silently miss new columns otherwise. See [Invariants](invariants.md).
- **Secondary databases.** Migrations that touch the newsletter, content-inventory, or surveys databases connect through `getSecondaryDb()` (`includes/secondary_db.php`), not the main connection.

## Data import scripts

| Script | Purpose | When |
|--------|---------|------|
| `clean_and_import.php` | Imports CSV/JSON seed data into an empty database (encoding detection + normalization). Called by `setup.sh`. | Fresh setup |
| `import_csv_data.php` | Main import: CSV data, function descriptions, team associations, and change requests | After a database reset or re-import |
| `import_change_requests.php` | Imports change requests from `legacy-data/` JSON (called by `import_csv_data.php`) | Automatic, within the standard import |
| `import_content_inventory_csv.php` | Seeds the content inventory database from a PowerShell-generated CSV | Initial content-inventory setup |

**After any re-import** (for example after `seed-lighthouse-data.php` for screenshots), run `php tools/import_csv_data.php` to restore function descriptions, team associations, and change requests, then `php tools/migrate_role_level.php` to restore role levels from the legacy `Super` column.

## Utility scripts

| Script | Purpose |
|--------|---------|
| `wipe_database.php` | Drops all data and recreates empty tables. **Destructive** — development/testing only. |
| `gen_schema_doc.php` | Regenerates [the schema reference](../reference/schema.md) from `database/schema.sql`. Run after a schema change. |

## Scheduled maintenance

Recurring jobs (people audit, subscriber audit, content scans, backups, and the rest) are **not** run as ad-hoc migrations — they are unified scheduler tasks. Manage them at `/settings/scheduler.php`; see the [Scheduled Tasks Reference](../reference/scheduled-tasks.md) for the full catalog and cadences.

## Related

- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [Database Schema](../reference/schema.md)
- [Invariants](invariants.md)
