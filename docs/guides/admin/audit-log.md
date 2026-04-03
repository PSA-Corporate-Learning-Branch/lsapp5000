# Audit Log

Navigate to **Admin > Audit Log** to browse the complete change history. This requires admin (level 1) access.

![Audit log with entity type and date filters](../../screenshots/admin/audit-log.png)

All database changes are automatically tracked via SQLite triggers on business tables (INSERT, UPDATE, DELETE). The audit log is append-only and cannot be modified through the application.

## Filtering

- **Entity type** -- filter by what was changed: people, courses, classes, teams, partners, change requests, etc.
- **Actor** -- filter by who made the change (IDIR)
- **Date range** -- from and to date

## What Each Entry Shows

- **Event type** -- INSERT, UPDATE, or DELETE
- **Entity type and ID** -- what was changed (e.g., "course #142")
- **Actor** -- who made the change (IDIR) and from what IP address
- **Timestamp**
- **For updates** -- a JSON diff showing old and new values for each changed field
- **For inserts** -- a full snapshot of the new row
- **For deletes** -- a full snapshot of the deleted row

## Practical Uses

- **Investigating unexpected changes** -- filter by entity type and date to find who changed what
- **Verifying sync results** -- after a data sync, check the audit log for the sync actor to see all changes made
- **Compliance and accountability** -- the audit trail provides a permanent record of who did what and when
- **Troubleshooting** -- if a record looks wrong, check the audit log to see what changed and when
