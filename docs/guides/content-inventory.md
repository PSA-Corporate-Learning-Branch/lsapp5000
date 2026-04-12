# Content Inventory

This guide covers the **Content Inventory** subsystem at `/content-inventory/`.

## What It Is For

Content Inventory is the operational tool for reviewing and cleaning up the production learning-content filesystem. It is separate from the main course catalog because it deals with raw files and folders, not course metadata alone.

Use it to:

- inspect the size and age of production content
- browse files by folder, extension, and age
- identify junk and dead technology
- flag items for deletion
- review and approve deletion batches

## Access

Super-only.

## Main Screens

### Dashboard

The dashboard gives summary views of:

- total files and total size
- junk files
- dead technology
- stale files by modified/accessed dates
- folder and extension breakdowns

### File Browser

Use the file browser when you need record-level investigation. It supports filters for:

- size
- extension
- root folder
- category such as junk/dead tech
- directory prefix
- file-name search

### Folder Detail

Use this page to drill into a specific folder and understand:

- subdirectories
- file counts
- total size
- direct file contents

### Deletion Queue

This is the review stage of the cleanup workflow. Pending batches can be:

- approved
- rejected
- inspected before action

## Workflow

1. Files are scanned into `content_inventory.db`
2. Staff flag candidate files or folders
3. Pending items land in the deletion queue
4. Approved items are moved to trash by a scheduled task
5. Old trash items are purged later by another scheduled task

Nothing is permanently deleted at the initial flagging step.

## Troubleshooting

### The dashboard says no data loaded

The content inventory database may not be seeded yet, or the scanner may not have run.

### Approved items did not move

Check the scheduled task status for:

- `content_inventory_trash`
- `content_inventory_purge`

### File metadata looks stale

Check `content_folder_scan` in the scheduler.

## Related

- [Content Inventory Reference](../reference/content-inventory.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [Application Settings](admin/settings.md)
