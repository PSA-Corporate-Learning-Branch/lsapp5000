# Content Inventory

Content Inventory tracks configured production content sources separately from the course catalog. Open **More > Content Inventory**.

## Access

- **Users** can browse, export, inspect duplicates, and flag files or folders for deletion.
- **Admins** can also assign or unassign a content folder to a course, search indexed content, run link reports, and review, approve, or reject deletion batches.

No part of Content Inventory requires superuser access.

## Main Views

### Dashboard

Shows file counts, storage size, junk and legacy-technology indicators, file age, folder sizes, extensions, and recent scans. Use the source selector to view one configured filesystem or all sources.

### Browse Files

Filter by source, folder, directory, name, extension, size, age, category, or duplicate status. Results include queue state and duplicate-copy counts.

### Folder View

Folder pages provide recursive navigation at any depth. Each page shows immediate subfolders, direct files, subtree totals, breadcrumbs, and links back to filtered file results.

Admins can associate the current folder with a course. That assignment becomes the course's legacy content folder and enables related repository-conversion workflows.

### Duplicates

The duplicate report groups live files with the same source, filename, and size. Treat it as an investigation list, not proof that file contents are identical.

### Deletion Queue

Users flag individual files or an entire folder subtree and provide a reason. Admins review the resulting batch before any filesystem action occurs.

## Deletion Workflow

1. A scheduled scan records files in `content_inventory.db`.
2. A user flags files or a folder subtree.
3. An admin approves or rejects the batch.
4. The trash task moves approved files to dated staging.
5. The purge task permanently removes staged files after the retention period.

Flagging does not delete files. Check `content_folder_scan`, `content_inventory_trash`, and `content_inventory_purge` under **Settings > Scheduled Tasks** when inventory data or queue processing is stale.

## Related

- [Content Inventory Reference](../reference/content-inventory.md)
- [Course Repo Publishing](course-repo-publishing.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md)
