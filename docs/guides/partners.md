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
- approve, reject, create, edit, delete, migrate courses: **Admin** actions (role level 1 or 2)

## Key Pages

| Page | Purpose |
|------|---------|
| `/partners/` | Partner list with admin tabs for Partners, Aliases, Course Submissions, Requests, and Migrate Courses |
| `/partners/migrate.php` | Select source partners, review, and migrate their courses to one destination |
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

### Migrating Courses Between Partners

Any LSApp administrator (role level 1 or 2) can open **Partners → Migrate Courses** at `/partners/migrate.php`.

The panel defaults to **Active partners only**. Use **Source partner status → All statuses** when you need to move courses from an already-inactive partner. The destination must always be active. The source list shows both total course counts and PSA Learning System (PSALS) counts.

1. Choose the active destination learning partner.
2. Check each source partner. All its courses will move, including drafts, requests, inactive courses, and courses outside LearningHUB.
3. For a source continuing as a development partner, check **Keep as development partner**. The migration creates a development partner with the same name, description, and website, or reuses an existing same-name record. It credits that development partner on every course moved from that source, preserving other development credits.
4. Optionally select **Email retired admins about the merge** (off by default). Each person receives one personalized email naming their former partner and the destination, explaining that their admin access has been turned off, and linking to the destination's LearningHUB dashboard to re-request access. People with memberships on multiple selected partners receive one email naming all those partners.
5. Click **Review migration** to see the exact course and contact counts, destination, and development partner changes. When emails are selected, review the recipients and example message; missing or invalid email addresses are listed for manual follow-up. Review the **PSALS: ELM follow-up** checklist and download its CSV for the ELM administrator. Expand **View all courses** to inspect the full selection. Review and download make no changes.
6. Click **Move courses**. If a selection, recipient, or other reviewed data has changed, review it again before proceeding.

The move marks source learning partners inactive and retires all their active contact memberships, regardless of role. Contact records remain as history. Administrators must request access to the destination through LearningHUB and receive approval. Their people records and independently granted memberships on other partners stay intact. An inactive partner's old portal URL no longer accepts course changes or new access requests.

Optional notifications use the existing email queue and normal CHES delivery process. Emails become available for delivery only when the migration commits; a queue failure rolls back the migration. The receipt records who was queued and who needs manual follow-up. Already-retired contacts and contacts on unselected partners are not notified. The notification option requires no additional database migration.

The same retirement rule applies when an administrator manually changes a partner to inactive. Contacts cannot be added or restored on a decommissioned partner, and pending requests for it cannot be approved. Reactivating the partner does not automatically restore its old contacts.

The source partner's detail page displays **Decommissioned**, with the date, administrator, successor partner, and number of courses transferred. This is recorded even for partners with no courses. Earlier migrations can recover their successor from course-history entries matching the decommissioning audit event. If an older inactive partner has no recorded details, the page says **Not recorded** rather than inventing a date or successor.

Old partner names and import aliases are redirected to the destination so later ELM imports retain the new assignment. Ambiguous aliases or duplicate development partner names must be resolved before migration. Everything is saved in one transaction; a failure leaves the original data intact.

Each course shows **Partner assignment history** below its partner details in the sidebar. It records the previous partner, new partner, date, and actor for migrations and subsequent individual reassignments. Names are saved as they were at the time, so history stays readable after a partner is renamed or deleted. History begins when the schema migration is installed; it does not reconstruct earlier changes.

For the Connected Services BC Learning transition, choose destination **897**, select the retiring partners, and retain **Service BC** and **Behavioural Insights** as development partners. In the October 29 snapshot, eight matching source partners own 156 courses; 76 currently qualify for the LearningHUB feed. There is no separate **Service Content Design** partner in that snapshot; confirm its ownership before treating the transition as complete.

### Updating PSA Learning System Courses in ELM

LSApp migration changes course ownership and redirects the old partner names and aliases. It does not edit ELM. The review enumerates every PSALS course in the selection, including inactive courses and those with **Include in sync** disabled. It gives the previous partner, status, Item Code, ELM Course ID, sync setting, and an ELM edit link when the ID is available. Missing identifiers are flagged for confirmation.

1. Confirm the destination's **Learning Partner keyword** in ELM. Map its exact text to the destination in **Partners → Aliases**, adding an alias first if needed.
2. Open each listed course in ELM and replace its old **Learning Partner keyword (keyword type 1039)** with the destination keyword. Leave exactly one keyword of that type. Preserve other keyword types and the existing Item Code and ELM Course ID.
3. Keep the redirected old aliases during the transition. Old keyword values continue to resolve to the destination, but a course with no type-1039 keyword is excluded by the catalog processor. Multiple partner keywords are ambiguous: the current processor takes the last one in the keyword export.
4. Re-export both `GBC_ATWORK_CATALOG_KEYWORDS` and `GBC_LEARNINGHUB_SYNC2`, then run **Course Catalog Sync** with the fresh files. Check unresolved aliases and confirm the expected courses still sync under the new partner. Preserve intentional sync exclusions and review inactive courses before reactivation.

The completed migration page retains the checklist and CSV. Reopen it through **Recent migration checklists** on the migration panel. These snapshots preserve the reviewed course names, identifiers, source partners, and sync settings; they do not claim that the ELM work has been completed. Saved checklists are available for migrations performed after this feature was installed. No additional database migration is needed.

### Publishing After a Migration

The next normal `sync/feed-publish.php` run exports the new `_learning_partner` and `author`, omits inactive partners from the learning partner feed, and includes the development credits. Course IDs, slugs, registration links, statuses, and publishing flags are preserved. The WordPress LearningHUB **Systems Sync** then updates the existing course taxonomy assignments and cleans up retired source-backed partner terms. Publishing and WordPress sync are separate from saving the migration; the UI does not run either automatically.

WordPress terms without an LSApp source ID are not removed by that cleanup. After the updated feeds are published and a fresh WordPress sync finishes, verify the successor's courses and manually delete any remaining retired **Learning Partners**. Preserve **Service BC** and **Behavioural Insights** under **Development Partners**.

For deployment, back up the database and install the history and contact retirement rules before using the UI:

```bash
php tools/migrate_course_partner_history.php
php tools/migrate_partner_decommission_access.php
```

Both commands are safe to repeat and do not reassign courses. The access migration also retires active contact memberships on all already-inactive partners. It audits those retirements at the time they occur and preserves existing retirement dates. No WordPress plugin change or feed format change is required.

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
- **Restore** — brings a retired contact back to active from the Retired contacts list, provided the partner is not decommissioned.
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
