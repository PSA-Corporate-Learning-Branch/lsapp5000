# Change Requests

This guide covers the course change request system -- creating requests, managing them through workflow states, adding comments and files, and using the guidance page. Change requests provide a structured way to track and manage modifications to courses.

## Overview

The change request system lives at `/course-changes/` and tracks modifications to courses through a defined workflow. Each request has a category, scope, assignee, and progress state. Comments, files, and a timeline of field-level changes provide a full audit trail.

This is distinct from class-level change tracking (`classes_changes`), which records changes to individual class instances.

## Browsing Change Requests

Navigate to **Course Changes** to see all open and recent change requests.

![Change requests list with filters](../screenshots/change-requests/change-requests-list.png)

The list page uses the standard sidebar-and-table layout. Each row shows:

- Course name
- Category (e.g., Content Update, Platform Migration)
- Scope (Minor, Moderate, Major)
- Progress state
- Assignee
- Urgent flag (if set)
- Date created

### Filtering

The sidebar provides filters for:

- **Status** -- Pending, Approved, Rejected
- **Progress** -- Not Started, In Progress, Under Review, Completed
- **Category** -- Content Update, Schedule Change, Platform Migration, etc.
- **Assignee** -- who is working on the request
- **Urgent** -- show only urgent requests

## Creating a Change Request

Navigate to **Course Changes > Create New** to start a new request.

![Create change request form](../screenshots/change-requests/change-request-create.png)

Fill in the following fields:

1. **Course** -- select the course to modify from the dropdown. The course name auto-fills related fields.
2. **Category** -- choose the type of change:
   - Content Update
   - Schedule Change
   - Instructor Change
   - Platform Migration
   - Course Retirement
   - New Course Request
   - Technical Issue
   - Access Request
   - General Update
3. **Description** -- provide a detailed description of what needs to change and why. This field supports Markdown.
4. **Scope** -- set the scope of the change:
   - **Minor** -- small corrections, typo fixes, minor updates
   - **Moderate** -- significant content changes, schedule adjustments
   - **Major** -- complete overhauls, platform migrations, retirements
5. **Urgent** -- check this flag if the request needs immediate attention
6. **CRM Reference** -- optionally link to an external ticket number (e.g., from a CRM system)
7. **Submit** the request

After submission, the request enters the workflow with status "Pending" and progress "Not Started".

## Category Guidance

Each category has associated guidance text that helps the requester understand what information to provide and what the process involves.

![Change request guidance page](../screenshots/change-requests/change-request-guidance.png)

The guidance page at `/course-changes/guidance.php` lists all categories with their descriptions and expected information. This is a useful reference when deciding which category to use or what details to include in the description.

## Workflow States

### Progress States

Each change request moves through four progress states:

| State | Meaning |
|-------|---------|
| Not Started | Request has been submitted but no work has begun |
| In Progress | Someone is actively working on the change |
| Under Review | The change has been made and is being reviewed |
| Completed | The change is finished and verified |

### Approval Status

Separately from progress, each request has an approval status:

| Status | Meaning |
|--------|---------|
| Pending | Awaiting review and approval |
| Approved | The change has been approved to proceed |
| Rejected | The change has been declined |

Progress and approval are independent -- a request can be "In Progress" while still "Pending" approval, or "Approved" but "Not Started" if it has been approved but work has not begun.

## Managing a Change Request

### Viewing a Request

Click any request in the list to open its detail view.

![Change request detail view with comments and timeline](../screenshots/change-requests/change-request-view.png)

The detail view shows:

- **Header** -- course name, category badge, scope badge, urgent flag, status, and progress
- **Description** -- the full description with Markdown rendering
- **CRM Reference** -- external ticket link (if provided)
- **Assigned to** -- who is responsible for the change
- **Timeline** -- a chronological list of all field-level changes made to the request (who changed what, when)
- **Comments** -- discussion thread with timestamps and authors
- **Files** -- attached documents and supporting materials
- **Links** -- URLs associated with the request

### Claiming and Assigning

- **Claim** -- click "Claim" to assign the request to yourself
- **Assign** -- superadmins can assign the request to any team member

When a request is claimed or assigned, it appears in the assignee's work queue.

### Updating Status and Progress

Use the status and progress controls on the request detail page:

- **Update Progress** -- move the request through Not Started, In Progress, Under Review, Completed
- **Update Status** -- change the approval status (Pending, Approved, Rejected)

Each status change is recorded in the timeline with the actor and timestamp.

### Adding Comments

The comments section at the bottom of the detail page allows anyone to add discussion notes. Comments support plain text and are timestamped with the author's name.

To add a comment:

1. Type your comment in the text field
2. Click **Add Comment**
3. The comment appears immediately in the thread

### Attaching Files

Upload supporting documents (screenshots, specifications, PDFs) to a change request:

1. Click **Attach File** or use the file upload area
2. Select the file from your computer
3. The file is uploaded and listed in the Files section

Attached files can be downloaded by anyone viewing the request.

### Adding Links

Add URLs to reference external resources, documentation, or related pages:

1. Enter the URL in the Links section
2. Provide an optional label
3. The link is saved and displayed with the request

## Change Request Fields Reference

| Field | Description |
|-------|-------------|
| Category | Type of change being requested |
| Description | Detailed explanation of what needs to change |
| Scope | Minor, Moderate, or Major |
| Urgent | Priority flag for immediate attention |
| Progress | Current workflow state (Not Started through Completed) |
| Status | Approval state (Pending, Approved, Rejected) |
| Assigned To | Person responsible for the change |
| CRM Reference | External ticket or reference number |
| Created By | Person who submitted the request |
| Created At | Date and time of submission |

## Tips

- **Be specific in descriptions.** Include what needs to change, why, and any dependencies or deadlines.
- **Set scope appropriately.** Minor changes are fast-tracked; major changes may need more review.
- **Use the urgent flag sparingly.** Reserve it for time-sensitive changes that affect active classes or learners.
- **Update progress regularly.** This keeps the team informed and helps track workload.
- **Close completed requests promptly.** Move to "Completed" when the work is done and verified.
- **Check the guidance page** if you are unsure which category to use.

## Cross-References

- Change requests are linked to courses in the [Course Catalog](courses-and-classes.md)
- Open change requests appear on the [Admin Dashboard](admin/dashboard.md)
- Change requests assigned to a person appear on their profile in [People and Teams](people-and-teams.md)
- All changes are recorded in the [Audit Log](admin/audit-log.md)
