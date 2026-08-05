# Content Inventory

The content inventory tool manages the production `/Learning` folder on the KEPLER Windows server — a 48GB directory of 260,000+ files containing static courses, media, and development artifacts accumulated over more than a decade. It provides a database-backed dashboard for analyzing what's in the folder and a safe, auditable process for cleaning up files that are no longer needed, in preparation for migrating the server to OpenShift.

## Overview

- **Separate database** — file metadata is stored in `content_inventory.db`, isolated from the main application database to avoid lock contention during nightly scans
- **Scan once, query instantly** — a CLI scanner runs nightly and populates the database; the dashboard queries pre-computed summaries instead of hitting the filesystem on every page load
- **Soft-delete pipeline** — files go through a flag → review → trash → purge workflow so nothing is permanently deleted without deliberate approval
- **No JavaScript** — all interactions use standard HTML forms with CSRF protection

## Architecture

```
PowerShell CSV export (initial seed)
    |
    v
import_content_inventory_csv.php  -->  content_inventory.db
                                             |
Nightly scanner                              |
content-folder-scan.php  ----------> files, scan_runs, summaries
                                             |
Dashboard (browser)                          |
content-inventory/*.php  <-----------  queries DB, shows results
                                             |
Soft-delete pipeline                         |
controller.php  ---------> deletion_queue    |
content-inventory-trash.php  ----> moves files to _trash/
content-inventory-purge.php  ----> permanently deletes after N days
```

### Key Files

| File | Purpose |
|------|---------|
| `includes/content_inventory_db.php` | Database connection helper (separate SQLite DB) |
| `includes/config.php` | Configuration constants (DB path, scan root, trash root, base URL) |
| `content-inventory/index.php` | Dashboard — summary cards, folder/type/year breakdowns |
| `content-inventory/files.php` | Filterable, paginated file browser with checkboxes |
| `content-inventory/folder-detail.php` | Folder drill-down with subdirectory sizes |
| `content-inventory/queue.php` | Deletion queue review — approve/reject batches |
| `content-inventory/controller.php` | POST action handler for flag/approve/reject |
| `content-inventory/export.php` | CSV export of filtered file data |
| `content-inventory/includes/sidebar_nav.php` | Shared sidebar navigation partial |
| `tools/content-folder-scan.php` | CLI nightly filesystem scanner |
| `tools/import_content_inventory_csv.php` | CSV importer for initial data seeding |
| `tools/content-inventory-trash.php` | CLI tool to move approved files to trash |
| `tools/content-inventory-purge.php` | CLI tool to permanently delete old trash |
| `tools/migrate_learning_inventory.php` | Migration — creates base tables |
| `tools/migrate_learning_inventory_deletion_queue.php` | Migration — adds deletion queue |

## Database Tables

All tables are in `content_inventory.db` (separate from `course_management.db`).

### `files`

One row per file discovered during a scan.

| Column | Description |
|--------|-------------|
| `full_path` | Full Windows filesystem path (unique) |
| `directory` | Parent directory path |
| `name` | Filename |
| `extension` | Lowercase extension (e.g., `.pdf`, `.swf`) |
| `size_bytes` | File size in bytes |
| `created_at` | File creation timestamp (ISO 8601) |
| `modified_at` | Last modified timestamp |
| `accessed_at` | Last accessed timestamp |
| `root_folder` | First directory segment below the scan root (e.g., `time-leave`) |
| `depth` | Directory nesting depth from scan root |
| `is_junk` | `1` if the file is classified as junk (Thumbs.db, .DS_Store, etc.) |
| `is_dead_tech` | `1` if the file uses dead technology (.swf, .flv, etc.) |
| `queue_status` | Deletion pipeline status: `pending`, `approved`, `completed`, or `NULL` |
| `first_seen_at` | When the file was first recorded in the database |
| `last_scanned_at` | When the file was last seen by the scanner |

### `deletion_queue`

Tracks files through the soft-delete pipeline.

| Column | Description |
|--------|-------------|
| `file_id` | FK to `files.id` |
| `original_path` | Denormalized copy of the full path (self-contained even if file record is purged) |
| `trash_path` | Where the file was moved to in the trash folder |
| `size_bytes` | File size (denormalized for queue stats) |
| `status` | `pending` → `approved`/`rejected` → `completed`/`failed` |
| `reason` | Free-text reason provided when flagging (e.g., "Obsolete Flash content") |
| `flagged_by` | IDIR of the person who flagged the file |
| `flagged_at` | When the file was flagged |
| `reviewed_by` | IDIR of the person who approved/rejected |
| `reviewed_at` | When the review decision was made |
| `completed_at` | When the file was physically moved to trash |
| `error_message` | Error detail if the move failed |
| `batch_id` | Groups files flagged in a single operation (e.g., `DEL20260324_A1B2C3`) |

### Summary tables

Pre-computed aggregations rebuilt after each scan for instant dashboard loading:

- `summary_by_extension` — file count and size per extension
- `summary_by_folder` — file count and size per root folder
- `summary_by_modified_year` — file count and size per year last modified
- `summary_by_accessed_year` — file count and size per year last accessed

### `scan_runs`

History of scanner executions: start/end time, scan type, file counts (scanned, added, updated, removed), total size, status.

## Setup

### 1. Run migrations

```bash
php tools/migrate_learning_inventory.php
php tools/migrate_learning_inventory_deletion_queue.php
```

### 2. Generate inventory CSV on the production server

Run this in PowerShell on KEPLER:

```powershell
Get-ChildItem -Path "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "E:\content_inventory.csv" -NoTypeInformation
```

This generates a ~90MB CSV of file metadata. Transfer it to the project root.

### 3. Import the CSV

```bash
php tools/import_content_inventory_csv.php
# Or specify a custom path:
php tools/import_content_inventory_csv.php --csv=path/to/file.csv
```

### 4. Configure production paths

Add to `config.local.php` on the production server:

```php
<?php
// The inventory is multi-source. Each source has its own scan root,
// public base URL, and trash root.
define('CONTENT_INVENTORY_SOURCES', [
    'learning' => [
        'label'      => 'Learning (Intranet)',
        'scan_root'  => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning',
        'base_url'   => 'https://gww.bcpublicservice.gov.bc.ca/learning/',
        'trash_root' => 'E:\\Learning\\_trash',
    ],
    'public' => [
        'label'      => 'Public (NonSSO)',
        'scan_root'  => 'E:/WebSites/NonSSOLearning',
        'base_url'   => 'https://learn.bcpublicservice.gov.bc.ca/',
        'trash_root' => 'E:\\NonSSOLearning\\_trash',
    ],
]);
```

The old flat `CONTENT_INVENTORY_SCAN_ROOT` / `CONTENT_INVENTORY_TRASH_ROOT` constants no longer exist — they were replaced by this per-source registry.

### 5. Set up the scanner (unified task scheduler)

The scanner is registered as the `content_folder_scan` task and runs every 5 minutes (`*/5 * * * *`). It does **not** need a dedicated cron/Task Scheduler entry when the unified scheduler is running. If you must run it directly:

```
php C:\path\to\lsapp5000\tools\content-folder-scan.php >> C:\path\to\storage\sync\logs\content-scan.log 2>&1
```

The scanner is **resumable**: each invocation processes directories for up to `--max-seconds` (default 40) and then exits, so a single process never has to finish the whole ~300k-file tree before the host's process timeout. The frequent cadence re-invokes it until the pass completes; a fresh full pass is started only once per day (default 02:00), and invocations in between no-op. It runs incrementally — only files whose modification time or size changed are rewritten. For a one-shot manual run to completion, add `--loop`.

## Dashboard

The dashboard is reached from the **More** menu at `/lsapp/content-inventory/`. Any authenticated user can browse it (`requireAuth(false)`); course-folder assignment is admin-level, and only deletion-queue approvals are super-only.

### Summary view

The main dashboard shows:

- **Summary cards** — total files, dead technology count/size, junk files, files not modified since 2020
- **Folders by size** — every root-level folder with file count, size, and percentage bar
- **File types by size** — top 20 extensions with dead tech badges (`.swf`, `.flv`)
- **Files by year modified/accessed** — two side-by-side tables showing when content was last touched

### File browser

Navigate to **Browse Files** to see a filterable, paginated list of all files. Filters include:

- Minimum file size (1MB to 1GB presets)
- File extension
- Root folder
- Category (junk files, dead technology)
- Directory prefix (for drilling into specific subdirectories)
- File name search

Results show checkboxes for flagging files for deletion. A reason field at the bottom is required before flagging.

**Breadcrumb navigation** appears when browsing within a directory, showing the full path back to the inventory root.

### Folder detail

Click any folder on the dashboard to see:

- Subdirectories with file counts and sizes
- Files directly in the folder root
- Extension breakdown in the sidebar
- A "Flag entire folder" action to queue all files in the folder for deletion

## Soft-Delete Pipeline

The deletion process has four stages with built-in safety:

### Stage 1: Flag

Users select files (checkboxes) or entire folders and provide a reason. This creates entries in the `deletion_queue` table with status `pending`. Files are grouped by a batch ID for easier review. The `queue_status` column on `files` is set to `pending`, which disables the checkbox and shows a "queued" badge.

Nothing is deleted or moved at this stage.

### Stage 2: Review and approve

A reviewer visits the **Deletion Queue** page, which shows pending batches with:

- How many files and total size
- Who flagged them and when
- The reason provided

The reviewer can **View** a batch to see individual files, then **Approve** or **Reject** the entire batch. Both actions show a confirmation page before executing — no JavaScript `confirm()` dialogs.

Rejected items are removed from the queue and the files return to normal status.

### Stage 3: Move to trash

Run the trash mover CLI tool (manually or via scheduled task):

```bash
php tools/content-inventory-trash.php
php tools/content-inventory-trash.php --dry-run    # Preview first
php tools/content-inventory-trash.php --batch=100  # Limit per run
```

This moves approved files to the trash folder, preserving the original directory structure:

```
E:\Learning\_trash\
  2026-03-24\              <-- date the batch was approved
    time-leave\
      short_courses\
        old_course\
          file.swf         <-- moved here from original location
```

The original path and trash path are both recorded in the `deletion_queue`, so files can be restored if needed by reversing the move.

### Stage 4: Permanent purge

After files have been in trash for a retention period (default 30 days), permanently delete them:

```bash
php tools/content-inventory-purge.php
php tools/content-inventory-purge.php --days=7     # Override retention
php tools/content-inventory-purge.php --dry-run    # Preview first
```

This deletes the physical files from the trash folder, removes the `deletion_queue` records, and removes the `files` table records. Empty directories in the trash folder are cleaned up automatically.

## Scanner

The filesystem scanner (`tools/content-folder-scan.php`) populates and maintains the database. Its engine lives in `includes/content_scan_service.php`; the standalone deployable copy is `tools/content-inventory-scanner-standalone.php` (dependency-free, mirrors the same engine).

### Resumable, budgeted scanning

The production tree (~70GB, 300k+ files) is too large to scan in one process before the host kills it, so the scan is broken into short, resumable invocations:

- A run seeds a **directory worklist** (`scan_dirs`) with the scan root; processing a directory upserts its files and enqueues its subdirectories (breadth-first). The resume unit is one directory, so a killed invocation just re-processes the directory it was in (upserts are idempotent).
- Each invocation processes directories until the `--max-seconds` budget (default 40) is reached, commits, and exits cleanly. Memory stays flat (one directory's files are loaded at a time, not the whole tree), and the WAL is checkpointed periodically.
- When the worklist drains, the run enters the **finalize** phase (tracked in `scan_runs.phase`): orphan removal + summary rebuild run inside a wrapped, idempotent step — never as uncaught work that can crash the process with no trace.
- A fresh full pass is gated to **once per day** (default trigger hour 02:00, `--hour`). Invocations in between resume an in-progress run or no-op. A run wedged past `--stale-hours` (default 3) is abandoned so a fresh pass can start.

### Incremental behaviour (default)

Compares each file's modification time and size against the database. Only new/changed files are rewritten; unchanged files just have their scan timestamp refreshed. Files in the database but missing from the filesystem are removed at finalize (orphan cleanup) — unless they have a `queue_status` set (in the deletion pipeline), which protects them.

### Full pass

```bash
php tools/content-folder-scan.php --full
```

Forces a fresh pass immediately (bypassing the daily gate) and re-stats every file; removals are handled at finalize. Unlike the old behaviour, it does **not** wipe the table up front, so an interrupted `--full` never leaves the dashboard empty.

### Options

| Flag | Description |
|------|-------------|
| `--full` | Force a fresh pass now (bypasses the daily gate) |
| `--force` | Start or resume now, ignoring the daily gate |
| `--loop` | Keep resuming until the run completes (manual one-shot) |
| `--max-seconds=N` | Per-invocation soft time budget (default 40) |
| `--hour=H` | Daily fresh-pass trigger hour (default 2) |
| `--stale-hours=N` | Abandon a run wedged longer than N hours (default 3) |
| `--source=learning\|public` | Which configured source to scan |
| `--scan-root=PATH` | Override the scan root directory |
| `--batch=N` | Commit every N files (default 1000) |
| `--delay=MS` | Milliseconds to sleep between directories (default 0) |
| `--dry-run` | Preview file count/size without writing |

### Trash awareness

The scanner automatically:

- Skips files that are in the deletion pipeline (`approved` or `completed` status)
- Preserves file records for queued items during orphan cleanup
- Rebuilds all summary tables after each scan

## File Classification

### Junk files (`is_junk = 1`)

Files that serve no purpose on a web server:

- `Thumbs.db`, `.DS_Store`, `desktop.ini`, `.thumbs` — OS metadata
- `~$*` — Microsoft Office temporary files
- `.tmp`, `.bak`, `.old` — temporary and backup files

### Dead technology (`is_dead_tech = 1`)

Files using technologies that no longer work in modern browsers:

- `.swf`, `.flv`, `.fla` — Adobe Flash (end of life December 2020)
- `.dcr`, `.dir` — Macromedia/Adobe Shockwave

## Configuration

All constants are defined in `includes/config.php` and can be overridden in `config.local.php`:

| Constant | Default | Description |
|----------|---------|-------------|
| `CONTENT_INVENTORY_DB_PATH` | `storage/content_inventory.db` | Path to the SQLite database |
| `CONTENT_INVENTORY_SOURCES` | two sources (`learning`, `public`), scan roots empty | Registry of content folders to inventory — each source carries its own `label`, `scan_root`, `base_url`, and `trash_root`. The `files`/`scan_runs` tables carry a `source` column so the two folders coexist |

## CSV Export

Any filtered view in the file browser can be exported as CSV via the **Export CSV** button. The export includes: full path, directory, name, extension, size, timestamps, root folder, junk flag, and dead tech flag. Files are exported with a UTF-8 BOM for Excel compatibility.
