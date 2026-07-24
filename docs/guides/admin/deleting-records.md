# Deleting Records (Super)

Hard deletion is a super-only action, reached from the Delete button on a record's page. It permanently removes the record and its dependent rows — there is no undo.

Seven record types can be deleted this way: courses, classes, venues, course change requests, access requests, resource reviews, and development partners. People and teams cannot be hard-deleted.

## How it works

1. **Plan** — the delete page first shows a read-only plan: everything that will be removed with the record (notes, links, files, junction rows, and so on).
2. **Blockers** — if something prevents a safe delete (for example, dependent records that must be handled first), the plan says so and the delete button stays disabled.
3. **Warnings** — non-blocking consequences are listed so you can decide with full information.
4. **Confirm** — type the record's ID exactly as shown to enable the delete. This is deliberate friction: it proves you are looking at the right record.

Every deletion is written to the [audit log](audit-log.md).

## If a delete is refused

A blocker means the record still has dependents the system will not remove automatically. The plan names them — resolve those first (reassign, close, or delete them), then return.
