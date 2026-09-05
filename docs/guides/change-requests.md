# Change Requests

The course change request system at `/course-changes/` tracks modifications to courses through a defined workflow — each request has a category, scope, assignee, progress state, and approval state, plus comments, files, links, and a field-level timeline for a full audit trail.

This is distinct from class-level change tracking (`classes_changes`), which records changes to individual class instances.

## Start from Service Requests

The **Service Requests** page at `/requests.php` separates work into two sections:

- **Courses** — request a new course, or select an existing course to change its title, description, audience, content, or other course details.
- **Classes** — request a new classroom, webinar, or blended offering, or change an existing class.

To **Change a Class**, choose a Webinar, Classroom, or Blended course and then choose a row in the class offerings table. eLearning courses are excluded from this picker. The table lists only **Active** and **Requested** classes starting today or later, ordered by date with the earliest first. Past and undated offerings are excluded. It has separate Item code, Date, and Location columns. Requested classes show a Requested badge in place of the item code. Webinar locations show the platform (such as Microsoft Teams or Zoom), matching the upcoming classes list. Selecting a course loads the table inline; long tables scroll within a panel with fixed column headings, a visible scrollbar, and a total count below the list. A bottom fade and scroll hint indicate more dates below and disappear at the end. The **Choose** button on each row opens the request form inline and brings it into view. The **Show Class Offerings** and **Choose** buttons also work without JavaScript.

After selecting an offering, use the same Service Request form available on the class page: choose Cancellation, Date change, Venue change, or Other; enter the details; optionally set **Do not action until**; and submit. You are then taken to that class page, where the new request appears. Active classes require cancellation and a new offering to change a start date; the form explains this when Date change is selected.

## Browsing

Navigate to **Course Changes** to see open and recent requests in the standard sidebar-and-table layout.

![Change requests list with filters](../screenshots/change-requests/change-requests-list.png)

The sidebar filters are:

- **Search** — free text across requests
- **Progress** — defaults to the four open states (everything except Closed)
- **Category** — filter by change category
- **Scope** — Minor, Moderate, Major, Unknown
- **Assigned to** — a specific person, or **Unassigned**
- **Urgent only** — show only flagged requests

There is no approval-status filter in the sidebar; approval is shown per row and set on the detail page.

## Creating a request

Course change requests start **from a course** — open the course and choose to raise a change request, or select it under **Change a Course** on the Service Requests page. Creation is an **8-step wizard** with a POST-redirect-GET pattern, so your progress is saved in a draft between steps and a refresh won't lose it:

1. **Category** — the type of change
2. **Scope** — Minor, Moderate, Major, or Unknown (choose Unknown if unsure and the team will assess)
3. **Describe** — what needs to change and why (Markdown, via the EasyMDE editor)
4. **Approval** — initial approval state
5. **Assignment** — who will own it
6. **Links & Files** — supporting URLs and attachments
7. **Directions** — routing / notification choices
8. **Review** — confirm and submit

Each step shows a stepper so you can see where you are in the sequence.

## Categories

Categories are **admin-managed data** (`courses_changes_categories`), so the exact set changes over time — recent examples include Open Course, Content Update, New Moodle Cohort, Close Course, Course Delivery Method Update, and Curated Pathway Update. Each category carries guidance text.

![Change request guidance page](../screenshots/change-requests/change-request-guidance.png)

The guidance page at `/course-changes/guidance.php` lists every category with its description and the information to provide — a useful reference when deciding which category fits.

## Workflow states

A request tracks two **independent** axes: how far the work has progressed, and whether it is approved.

**Progress** (`progress`):

| State | Meaning |
|-------|---------|
| Not Started | Submitted, no work begun |
| In Progress | Actively being worked |
| In Review | Change made, under review |
| Ready to Publish | Reviewed and ready to go live |
| Closed | Done, or otherwise concluded |

**Approval** (`approval_status`): Pending, Approved, On Hold, Not Required, or Denied.

The two are independent — a request can be In Progress while still Pending, or Approved but Not Started.

## Managing a request

Click any request to open its detail view.

![Change request detail view with comments and timeline](../screenshots/change-requests/change-request-view.png)

The detail page shows the header (course, category, scope, urgent flag, progress, approval), the Markdown-rendered description, assignee, a field-level **timeline** of who changed what, and the **comments**, **files**, and **links** sections.

- **Claim / assign** — any user can claim a request to themselves; supers can assign it to anyone.
- **Update progress and approval** — the controls on the detail page; every change is recorded in the timeline with actor and timestamp.
- **Comments** — Markdown (EasyMDE editor, rendered with Parsedown), timestamped by author.
- **Files and links** — attach supporting documents and reference URLs; files can be downloaded by anyone viewing the request.

### Attachments

Accepted formats: PDF, Word, Excel, PowerPoint, HTML, saved Outlook messages (`.msg`/`.eml`), CSV, TXT, PNG, JPG, GIF — 10 MB per file. Both the extension and the file's actual contents are checked, so a file renamed to get past the list is still refused.

Attachments always download rather than opening in the browser. This is deliberate: an uploaded HTML page rendered in place would run in the app's own origin, with the viewer's session.

To remove an attachment, edit the request, tick **Remove** beside the file, and save. Removal is recorded on the timeline and in the audit log, and cannot be undone.

If an attachment can't be accepted, the rest of the request is still saved and the skipped file is named — you never lose a description or a draft to a rejected upload.

Some requests created before the move to this system show attachments marked **File missing**. Those records list a file that was never copied across from the previous system; the reference is kept so the history stays accurate, but there is nothing to download. See `tools/migrate_legacy_change_files.php`.

## Cross-references

- Change requests link to courses in the [Course Catalog](courses.md)
- Open requests appear on the [Admin Dashboard](admin/dashboard.md)
- Requests assigned to a person show on their profile in [People and Teams](people-and-teams.md)
- All changes are recorded in the [Audit Log](admin/audit-log.md)
