# Partners

This guide covers the **Corporate Partners** area at `/partners/` and the partner-facing **LearningHUB portal** at `/learninghub/`. Together they manage the lifecycle of learning partners: from self-service requests through approval, course management, and contact access.

## What This Area Is For

Use the Partners area to:

- review new partner requests and contact access requests
- approve or reject submissions
- maintain partner details after approval
- manage partner contacts
- trigger partner approval and notification emails automatically

This area is distinct from [Development Partners](development-partners.md), which tracks organizations involved in building course content.

## Access

- browse partner records and partner view pages: authenticated users
- approve, reject, create, edit, delete: **Super-only** actions (the page sets `$isAdmin = isSuperUser()`)

## Key Pages

| Page | Purpose |
|------|---------|
| `/partners/` | Super list with four tabs: Partners, Aliases, Course Submissions, Requests |
| `/partners/?edit=<id>` | Edit partner details, manage contacts |
| `/partners/?create` | Create a new partner (with optional primary contact) |
| `/partner_view.php?id=<id>` | Public-facing partner detail: courses grouped by platform, contacts, links |
| `/learninghub/` | Partner portal entry — redirects single-partner users to their dashboard |
| `/learninghub/partners/dashboard.php?partnerid=<id>` | Partner dashboard — course CRUD, access request flow |
| `/learninghub/partners/new-partner-form.php` | Self-service new partner request form |

## LearningHUB Partner Portal

The partner portal at `/learninghub/` uses a production-matching LearningHUB template (gov-blue header, full nav, gov footer) so partners cannot tell they have left the LearningHUB site.

### Partner Dashboard

For partner-facing instructions, see the [CLP Admin Guide](clp-admin-guide.md), also available from the dashboard inside `/learninghub/`.

Authorized contacts see their courses grouped by platform with create/edit capabilities. The dashboard supports:

- creating new courses (Draft or Request status)
- editing existing non-ELM courses
- submitting drafts for review
- making approved non-ELM courses inactive without an expiration date, and reactivating them later
- deleting draft courses

### Access Request Flow

Users who are not listed as a contact for a partner see an **Access Restricted** view with an access request workflow:

1. **Known contacts** (exist in `partner_contacts` for another partner): their info is pre-filled from the database immediately
2. **Known people** (exist in `people` table): pre-filled from the people record
3. **Unknown users**: the demographic API is queried asynchronously — htmx loads the info via `lookup-contact.php` on page load; without JS, a meta-refresh redirects to the lookup endpoint which caches in session and redirects back
4. The user reviews their info and clicks **Request Access**
5. The request is stored in `storage/partner_contact_requests.json`
6. Email notifications are sent: confirmation to the requester + team notification to the Partnership Management function group

### New Partner Request Form

The self-service form at `/learninghub/partners/new-partner-form.php` pre-fills the primary contact section using the same lookup pattern (partner_contacts → people table → session cache → async demographic API via `lookup-person.php`). Changing the IDIR field triggers a new lookup via htmx.

## Admin Workflows

### Requests Tab

The **Requests** tab on `/partners/` shows two sections:

- **Pending Partner Requests** — new partners awaiting approval (from the self-service form)
- **Contact Access Requests** — people requesting to be added as a contact for an existing partner

Contact access requests show the requester's name, IDIR, email, title, the target partner, and the request date. Actions:

- **Approve** — inserts the person into `partner_contacts`, removes from the JSON file, sends `partner.contact_approved` emails (welcome to requester + team notification)
- **Dismiss** — removes from the JSON file without adding as a contact

### Creating a Partner

The admin create form (`/partners/?create`) shows a warning recommending that partners fill out the self-service form instead. If creating manually, a **Primary Contact** section allows adding the first contact in a single step.

### Managing Contacts

On the partner edit page (`/partners/?edit=<id>`, super users) each active contact is shown as an inline, directly-editable row:

- **Edit** — change the Name, Email, IDIR, Title, or Role and click **Save**. IDIR is re-resolved to a `people` record on save (so internal staff contacts stay linked). Role is a fixed dropdown — **CLP Admin** or **CLP Committee member**, or *— None —*; any other legacy value shows as *— None —* and is cleared when the row is saved.
- **Retire** — soft-removes a contact: they drop out of course pages, `partner_view.php`, global search, partner-approval email recipients, the dashboards, and the LearningHUB partner portal (a retired contact can no longer manage the partner there), but the record is kept. Retired contacts collapse into a **Retired contacts** list.
- **Restore** — brings a retired contact back to active from the Retired contacts list.
- **Remove** — permanently deletes the contact (irreversible). Prefer **Retire** for anyone who may return.

All of these are handled by `includes/partner_service.php` and audited via the `partner_contacts` triggers.

### Partner View Page

`/partner_view.php?id=<id>` displays:

- Partner description (Markdown rendered)
- Contacts using the standard user widget (colored avatar, name, title, person link if in people table)
- Courses grouped by platform, with HUB badges and links to individual LearningHUB course pages
- Drafts/pending section at top, inactive courses collapsed at bottom
- Sidebar links: LearningHUB Partners page, Partner Website (from `link` field), Edit Partner (admin)

### Course Detail: Partner Contacts

On `course.php`, courses belonging to an external partner (not PSA Corporate Learning Branch) show **Partner Contacts** in the sidebar instead of the Course Team, with a note explaining the course is managed by the partner.

## Email Notifications

| Event | Templates | When |
|-------|-----------|------|
| `partner.requested` | Team notify + submitter confirmation | Self-service partner request submitted |
| `partner.approved` | Team notify + welcome to contacts | Admin approves a partner |
| `partner.contact_requested` | Team notify (function **Corporate Learning Partnership Management**) + requester confirmation | Contact access request submitted |
| `partner.contact_approved` | Team notify (function **Corporate Learning Partnership Management**) + welcome to requester | Admin approves a contact request |
| `partner.course_submitted` | Team notify (function **Corporate Learning Partnership Management**) + submitter confirmation | Partner submits course for review |
| `partner.course_approved` | Team notify (function **Corporate Learning Partnership Management**) + partner notification | Admin approves a partner course |

## Troubleshooting

### Approval email did not send

Check:

- CHES configuration in [Application Settings](admin/settings.md)
- `recipient_function_id` is set on `function`-type templates (the `repairDefaultEmailTemplates()` function in `email_service.php` will auto-fix known templates)
- active email templates for the relevant event in the [Auto Email System](auto-email-system.md)
- the email log and queue

### Contact request not visible

Contact access requests are stored in `storage/partner_contact_requests.json`. They appear on the **Requests** tab of `/partners/`. If the file is missing or empty, no requests have been submitted.

### Partner cannot be found in course editing

Confirm the partner exists and is in the expected status. Then re-open the course edit form.

## Related

- [Development Partners](development-partners.md)
- [Auto Email System](auto-email-system.md)
- [Email Notifications Reference](../reference/email-notifications.md)
