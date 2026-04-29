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
| `learninghub/partners/new-partner-form.php` | Public/partner-side request submission flow |
| `learninghub/partners/dashboard.php` | Partner-facing dashboard for approved partners |
| `partner_view.php` | Course/partner relationship display surface used elsewhere in the app |

## Access Model

- any authenticated user can view active partner records
- admin-level users can approve, reject, create, update, and delete
- non-admin users do not see requested or rejected partner records in normal partner listing flows

## Core Data

Main tables involved:

- `partners`
- `partner_contacts`
- `courses` via `LearningHubPartner`

### `partners`

Important fields used by the UI and APIs:

- `id`
- `name`
- `slug`
- `description`
- `link`
- `employee_facing_contact`
- `status`

Observed statuses:

- `requested`
- `active`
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

- sets `courses.Status` to `Active`
- loads the linked partner and contacts
- triggers `partner.course_approved`

Rejecting a submitted course returns it to `Draft`.

## API Surface

The REST endpoint is [api/partners.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/api/partners.php#L1).

Supported methods:

- `GET /api/partners.php`
- `GET /api/partners.php?id=X`
- `PUT/PATCH /api/partners.php?id=X`

Behavior notes:

- non-admin callers only see active partners in list/detail flows
- single-partner responses include embedded contacts
- update operations allow edits to core partner fields only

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

A partner cannot be deleted while courses still reference it through `courses.LearningHubPartner`.

Deletion logic in [partners/index.php](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/partners/index.php#L1):

- checks linked course count
- deletes partner contacts first
- deletes the partner record last

## Security / Permission Notes

- partner admin actions are CSRF-protected POST operations
- status filtering is stricter for non-admin users
- contact email addresses are operationally significant because they drive partner-facing notifications

## Related

- [Partners Guide](../guides/partners.md)
- [Development Partners](development-partners.md)
- [API Reference](api.md)
