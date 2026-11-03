# Partners Reference

This reference covers the learning partner subsystem centered on `/partners/`.

## Scope

The partners subsystem handles:

- partner request review and approval
- persistent partner records
- partner contact records
- partner-submitted course approval flow
- partner-related notification events

It is distinct from [Development Partners](development-partners.md), which track organizations involved in building content rather than delivering or requesting partnership.

## Main Pages

| Surface | Purpose |
|---------|---------|
| `partners/index.php` | Main browser/admin workflow for partners, pending requests, and partner-submitted courses |
| `partners/migrate.php` | Admin selection, review, and bulk course migration to a single partner |
| `learninghub/partners/new-partner-form.php` | Public/partner-side request submission flow |
| `learninghub/partners/dashboard.php` | Partner-facing dashboard for approved partners |
| `partner_view.php` | Course/partner relationship display surface used elsewhere in the app |

## Access Model

- any authenticated user can view active partner records
- admins (role level 1 or 2) can approve, reject, create, update, delete, and migrate partner courses
- ordinary staff have read-only access to active partners; partner accounts use the LearningHUB portal

## Core Data

Main tables involved:

- `partners`
- `partner_contacts`
- `courses` via `learninghub_partner_id`
- `partner_aliases` for ELM name/code resolution, redirected by partner migrations
- `course_partner_history` for assignment changes, with saved names, timestamp, and actor

### Migration and History

`includes/partner_migration_service.php` validates and previews migrations, signs the review using the session CSRF secret, and revalidates the complete plan inside the write transaction. The plan includes active contact memberships, so changes to access require another review. It updates course ownership and modification metadata, decommissions sources, redirects their names and aliases, and optionally creates/reuses development partners and course credits. Source contacts retire within the same transaction. Destination access requires a separate request and approval.

Each source also receives a `partners.decommissioned` audit event containing the successor ID/name, transferred course count, and retired contact count, including zero-course sources. `partnerDecommissionDetails()` in `includes/partner_service.php` supplies the timestamp, actor, and successor for `partner_view.php`. For older migrations it can recover transfer details from course history matching the actual inactive-status audit event's timestamp and actor. Later manual decommissioning supersedes an earlier migration; missing evidence remains unknown. No additional schema migration is needed for these partner-level details.

The `course_partner_assignment_history` SQLite trigger records changes to `courses.learninghub_partner_id`, including changes made outside the bulk UI. History has nullable partner foreign keys with `ON DELETE SET NULL` and immutable name snapshots; deleting a partner does not erase its historical name. History rows cascade only when their course is deleted. The table is itself a history ledger rather than another audited business table.

The `partner_decommission_retire_contacts` SQLite trigger retires all active source memberships whenever a partner is set inactive, including ordinary partner edits. The `partner_contacts_reject_inactive_insert` and `partner_contacts_reject_inactive_restore` triggers prevent active grants on inactive partners. Existing contact audit triggers record each retirement. People records and memberships on other partners are unaffected. Service guards provide friendly errors for adding, restoring, or approving contacts on inactive partners.

`partnerMigrationOptions()` defaults to active partners; preview validation explicitly loads all statuses so an administrator can opt into older source partners. The review includes each course's platform, Item Code, ELM Course ID, and sync flag in its signed plan. PSALS courses are enumerated separately across all statuses. Changing these fields after review requires a fresh review.

`includes/partner_migration_report.php` builds and exports the ELM checklist. A `partners.courses_migrated` audit event stores the snapshot in the migration transaction. Its audit ID opens the admin-only receipt at `partners/migrate.php?report=<id>`; `&download=psals` exports the stored CSV. Preview downloads require CSRF and the current review signature. The CSV uses the shared formula-escaping helper. `partners/includes/migration_psals.php` renders the same instructions and course inventory before and after migration.

`includes/partner_migration_notifications.php` captures active source contacts before retirement and groups them by person. Identity comes from `people`, with the shared preferred-name convention. Opt-in notifications, recipient identities, source names, and the absolute destination dashboard URL are signed into the review and saved in the receipt. Missing or invalid addresses are recorded for manual follow-up. `queueEmail()` runs on the migration's PDO connection inside its transaction; failures roll back both the merge and every queued message. The shared queue processor handles CHES delivery and retries. Each queue row carries `partners.admin_retired` context with the person, source partners, destination, and actor. HTML values are escaped separately from the plain-text message. Older receipts without this snapshot remain readable.

The ELM handoff documents the type-1039 Learning Partner keyword requirement in `sync/process.php`, the aliases retained for continuity, and the fresh catalog/keyword exports needed to verify the update. It never edits ELM, changes sync exclusions, or treats a partner alias as evidence of a course's current ELM keyword. Integration coverage runs the actual CSV processor and course sync after migration with both legacy and replacement keywords.

Existing databases need `php tools/migrate_course_partner_history.php` and `php tools/migrate_partner_decommission_access.php`. The second migration also retires active memberships on already-inactive partners, without backdating or overwriting earlier retirement dates. Fresh databases and tests include the same definitions. The course sidebar reads history through `includes/course/_partner_history.php`. See the [migration workflow](../guides/partners.md#migrating-courses-between-partners) for publishing and operating instructions.

### `partners`

Important fields used by the UI and APIs:

- `id`
- `name`
- `slug`
- `description`
- `link`
- `employee_facing_contact`
- `status`

Statuses (`CHECK` constraint, `schema.sql`):

- `requested`
- `active`
- `inactive`
- `rejected`

### `partner_contacts`

Stores partner-specific contacts for:

- operational display
- approval-related communication
- course approval communication

Important fields:

- `partner_id`
- `name`
- `email`
- `title`
- `role`
- `idir`
- `added_at`

## Partner Approval Workflow

In [partners/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/partners/index.php#L1), approval:

1. sets partner status to `active`
2. loads partner contacts
3. triggers `partner.approved` email events through `triggerEmailEvent()`

Rejection sets status to `rejected` without deleting the record.

## Partner Course Approval Workflow

The same subsystem also handles review of partner-submitted courses.

Approving a partner-submitted course:

- sets `courses.status` to `Active`
- loads the linked partner and contacts
- triggers `partner.course_approved`

Rejecting a submitted course returns it to `Draft`.

## Related Email Events

Partner workflows integrate with the event-driven email system through:

- `partner.requested`
- `partner.approved`
- `partner.course_submitted`
- `partner.course_approved`

See:

- [Email Notifications Reference](email-notifications.md)
- [Auto Email System Guide](../guides/auto-email-system.md)

## Deletion Rules

A partner cannot be deleted while courses still reference it through `courses.learninghub_partner_id`.

Deletion is handled by `deletePartner()` in `includes/partner_service.php`:

- checks the linked course count and refuses if any remain
- removes `partner_aliases`, then `partner_contacts`
- deletes the partner record last

## Security / Permission Notes

- partner admin actions are CSRF-protected POST operations
- status filtering is stricter for non-admin users
- contact email addresses are operationally significant because they drive partner-facing notifications

## Related

- [Partners Guide](../guides/partners.md)
- [Development Partners](development-partners.md)
