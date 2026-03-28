# Course Change Request Process Assessment

**Date:** 2026-03-27
**Context:** Meeting follow-up from Jeff's Intro to Facilitation scenario, process doc review, and system audit
**Follow-up:** [Implementation results and process doc alignment analysis](course-change-process-followup.md)

## Current State

The course change request system (`/course-changes/`) is functional for basic CRUD — creating requests, tracking progress, adding comments, attaching files — but has significant gaps between the formal process documented in CL-course-change-process.docx and what the software actually supports.

### What Works
- 7 categories with detailed Markdown guidance (imported from legacy)
- 361 legacy change requests imported from JSON
- Timeline tracking of all field changes
- File attachments and hyperlinks
- Claim/assign workflow
- Progress states (Not Started, In Progress, In Review, Ready to Publish, Closed)
- Approval status tracking
- API endpoint for programmatic access

### What's Broken or Missing

## Issue 1: Legacy Data Import Gap

**Status:** The 361 legacy JSON files ARE imported by `tools/import_change_requests.php`, which IS called by `tools/clean_and_import.php` during setup. However, testing reveals the import may be silently failing or the data isn't matching the current schema correctly. The import script expects a specific JSON structure with unix timestamps for `date_created`/`date_modified` and processes timeline, links, and files arrays.

**Action:** Verify the import runs successfully during `setup.sh` and that records appear in the database. Check for courseid mapping mismatches between legacy data and current course IDs.

## Issue 2: Create Form Bug

**Status:** BROKEN. The form submits but the browser reports "The invalid form control with name='description' is not focusable."

**Root Cause:** EasyMDE (Markdown editor) replaces the `<textarea id="description">` with a CodeMirror instance. The original textarea becomes hidden but still has `required` attribute. When the form submits, the browser tries to validate and focus the hidden textarea and fails.

**Fix:** Remove the `required` attribute from the textarea and validate in PHP on the server side (the controller already checks for empty description). The EasyMDE instance copies content back to the hidden textarea on submit, so server validation catches empty descriptions.

## Issue 3: No Email Notifications

**Status:** NOT IMPLEMENTED. This is the biggest gap.

The formal process describes a notification-driven workflow where Course Stewards, Developers, and Leadership are notified at each stage. The email infrastructure exists (`includes/email_service.php`, CHES client, template system, email log) but no course change event triggers are wired up.

**Notifications needed at minimum:**

| Event | Trigger | Recipients | Purpose |
|-------|---------|-----------|---------|
| Request created | `course.change.created` | Assigned person (if set) + Developer Pool function | New work alert |
| Request assigned | `course.change.assigned` | New assignee | Assignment notification |
| Request reassigned | `course.change.reassigned` | New assignee + previous assignee | Handoff |
| Progress updated | `course.change.progress` | Creator + assigned person | Status change |
| Comment added | `course.change.comment` | Creator + assigned person | Discussion |
| Approval needed | `course.change.approval-needed` | Leadership (superusers or function) | Approval workflow |
| Request closed | `course.change.closed` | Creator + assigned person | Completion |

The "Course Update Developer Pool" function is already created and populated. Templates should use `recipient_type='function'` pointing to this function for developer notifications, and `recipient_type='dynamic'` for person-specific notifications (assignee, creator).

**Pre-send review screen:** Before any notification fires, the user should see who will receive it and have the option to edit the recipient list or skip the notification entirely. This matches the legacy app pattern and was requested in the meeting.

## Issue 4: Category Selection UX

**Status:** POOR. Two problems:

1. **Course page:** Currently shows a dropdown of all 7 categories on the course detail page. The user must choose before even reading the guidance. This should be a simple "Request Change" button that goes to the form.

2. **Create form:** Currently shows category as a dropdown with no guidance visible. The user has to go to a separate guidance.php page to understand what each category means.

**Proposed two-step flow:**

**Step 1 — Category Selection Page:**
- Show all active categories with a new `summary` field (short one-liner explaining the category)
- Allow expanding each to see the full guidance without leaving the page
- User picks a category and proceeds to Step 2

**Step 2 — Request Form:**
- Category is locked in (shown at top with summary, expandable to full guidance)
- Rest of the form as today, but with field-level guidance (from legacy app patterns)
- Pre-send review screen before final submission

**Schema change needed:** Add `summary` column to `courses_changes_categories` table.

## Issue 5: Missing Field Guidance

**Status:** The legacy app had extensive inline guidance for each form field (scope descriptions, what to put in description, when to mark urgent, etc.). The current form has none of this — just bare labels and inputs.

**Action:** Add contextual help text under each form field, especially:
- **Description:** "Describe what needs to change and why. Include specific page/section references if applicable."
- **Scope:** Explain Minor (<1/2 day), Moderate (1/2 to 1 day), Major (>1 day) inline
- **Urgent:** "Only mark urgent if there is a time-sensitive deadline. Urgent requests are reviewed immediately."
- **Approval status:** Explain when approval is needed vs. "Not Required"
- **Assign to:** "Leave blank if you don't know who should do the work. Unassigned requests are reviewed weekly by leadership."

## Issue 6: Process Gaps from Meeting Notes

Several items raised in the meeting are not yet addressed:

### Category Change After Creation
> "Would it be difficult to allow for changing of a request category?"

Currently the edit form allows changing the category, but it's not obvious. The category should be changeable via the edit page with a timeline entry logging the change. This works today but should be documented and made more visible.

### Course Activity Consolidation
> "I wonder if some sort of space might exist that pulls in related course comments, change request comments, and class comments all in one place"

The course detail page (`course.php`) shows associated change requests but doesn't aggregate comments from change requests, class notes, and course notes into a unified activity timeline. This would be a valuable addition — a chronological "Activity" tab on the course page pulling from:
- `courses_changes` + `courses_changes_comments` for that course
- `classes_notes` for classes of that course
- `audit_log` entries for the course
- Course-level notes/comments

### Approval Status Not Updating
> "Pending approval isn't always getting updated"

This suggests the workflow for approval → approved/rejected isn't being followed consistently. The notification system would help here — when someone sets approval_status to "Pending Approval", leadership should be automatically notified.

### Person Dashboard for Changes
> "Dashboard for all changes linked to a person?"

Already exists on person_view.php — shows open change requests assigned to the person. Confirmed working.

## Recommendations

### Priority 1: Fix the Create Form Bug
Remove `required` from the EasyMDE textarea and rely on server-side validation. Quick fix.

### Priority 2: Wire Up Email Notifications
Create email templates for the 7 events listed above. Integrate `triggerEmailEvent()` calls into `controller.php`, `update-claim.php`, `update-progress.php`, `update-status.php`, and `add-comment.php`. Add pre-send review screen to create.php.

### Priority 3: Redesign Category Selection
Add `summary` column to categories. Build Step 1 category browser with expand/collapse guidance. Simplify course.php to a single "Request Change" button. Lock category into Step 2 form with persistent guidance display.

### Priority 4: Add Field Guidance
Add `form-text` help under each input field on the create and edit forms. Reference scope definitions, explain when fields apply.

### Priority 5: Course Activity Timeline
Build a consolidated activity view on the course detail page aggregating change requests, comments, class notes, and audit entries in chronological order.

### Priority 6: Verify Legacy Import
Run `setup.sh` from scratch and verify all 361 legacy change requests are present with their timelines, links, and files. Fix any courseid mapping issues.

## Implementation Order

1. Fix create form bug (minutes)
2. Add `summary` column to categories + migration (small)
3. Redesign category selection UX (Step 1/Step 2 flow) (medium)
4. Add field guidance to forms (small)
5. Create email templates and wire notifications (medium)
6. Add pre-send review screen (medium)
7. Simplify course.php "Request Change" button (small)
8. Course activity timeline on course.php (larger, can be separate sprint)
