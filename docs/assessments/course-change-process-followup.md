# Course Change Process — Follow-up Assessment

**Date:** 2026-03-27
**Predecessor:** [Initial Assessment](course-change-process-assessment.md)

## What Was Implemented

All six issues from the initial assessment were addressed:

| Issue | Status | What Was Done |
|-------|--------|---------------|
| Issue 1: Legacy import | Verified | Import runs via `clean_and_import.php` during setup.sh. 361 records confirmed. |
| Issue 2: Create form bug | **Fixed** | Removed `required` from EasyMDE textarea, removed dead custom toolbar JS. Same fix applied to edit.php. |
| Issue 3: No email notifications | **Fixed** | 7 email templates created. Wired into controller (create), update-claim, update-progress, add-comment. Developer Pool function used for pool notifications. |
| Issue 4: Category selection UX | **Fixed** | Two-step create flow: Step 1 (category browser with summaries + expandable guidance), Step 2 (form with locked category + guidance banner). Course.php simplified to single button. |
| Issue 5: Missing field guidance | **Fixed** | All form fields now have `form-text` help: scope definitions, urgency guidance, assign-to instructions, approval status explanation, CRM ticket context. |
| Issue 6: Meeting action items | Partial | See "Remaining Items" below. |

### Remaining Items from Issue 6

| Item | Status | Notes |
|------|--------|-------|
| Category change after creation | Already works | Edit form allows category changes with timeline logging. Could be made more prominent. |
| Course activity consolidation | **Not yet built** | Unified timeline aggregating change requests, class notes, and audit entries on course.php. Deferred to future sprint. |
| Approval status not updating | **Mitigated** | Email notifications now fire on status changes, which should improve follow-through. A dedicated `course.change.approval-needed` trigger could be added. |
| Person dashboard for changes | Already works | person_view.php shows open change requests assigned to the person. |
| Pre-send review screen | **Not yet built** | Deferred. Notifications currently fire automatically. Users can disable individual templates via the email admin UI. |

---

## Process Document Alignment Analysis

The formal process in **CL-course-change-process.docx** describes a detailed, role-based workflow. Below is a gap analysis comparing what the document prescribes against what LSApp now supports.

### Roles and Responsibilities

| Role (per doc) | LSApp Support | Gap |
|----------------|--------------|-----|
| Course Steward / Program Lead | Can create requests, assign to developers, track progress, close | No formal "steward" role in the system — assignment is by name/IDIR, not by role. Consider linking courses to a steward via a `courses_people` Role. |
| Developer | Can claim requests, update progress, add comments | Supported via claim + progress workflow. Developer Pool function exists for notifications. |
| Leadership | Approves major/moderate changes, assigns developers | Approval status field exists. No dedicated leadership notification trigger yet — currently goes to superusers or Developer Pool. |
| Learning Support Team (LST) | Creates requests from CRM tickets, assigns to leadership | Supported. CRM ticket reference field exists. Unassigned requests are reviewed weekly (documented in form guidance). |
| Operations and Technology | Maintains LSApp | N/A — infrastructure role |

**Gap:** The doc emphasizes a "Course Steward" role that doesn't have a formal designation in LSApp. People can be associated with courses via `courses_people`, but there's no "Steward" role type that the system uses for routing or notifications. Consider adding a "Course Steward" role to `courses_people` and using it to auto-resolve notification recipients.

### Change Request Categories

| Category (doc) | LSApp Category | Aligned? |
|----------------|---------------|----------|
| Content Update | Content Update | Yes |
| Course Info Change | Course Info Change | Yes |
| Open Course | Open Course | Yes |
| New Moodle Cohort | New Moodle Cohort | Yes |
| Close Course | Close Course | Yes |
| Course Delivery Method Update | Course Delivery Method Update | Yes |
| Curated Pathway Update | Curated Pathway Update | Yes |

All 7 categories from the process doc are present in LSApp with matching guidance.

### Form Fields

| Field (doc) | LSApp Field | Aligned? | Notes |
|-------------|------------|----------|-------|
| Scope (Minor/Moderate/Major) | scope | Yes | Definitions now shown inline on form |
| Urgency (Urgent/Not urgent) | urgent | Yes | Now with guidance text |
| Description | description | Yes | Markdown editor with help text |
| Approval Status | approval_status | Partial | Doc lists: Approved, Pending Approval, Denied, On Hold. LSApp has: Approved, Pending Approval, Rejected, Not Required. **Missing: On Hold.** "Rejected" should be "Denied" to match doc. "Not Required" is useful but not in doc. |
| Progress | progress | Yes | Not Started, In Progress, In Review, Ready to Publish, Closed — matches doc exactly |
| Assign To | assign_to | Yes | Now with "leave blank" guidance |
| CRM Ticket Reference | crm_ticket_reference | Partial | Doc also mentions "resource review reference" — could expand field label |
| Hyperlinks | hyperlinks[] | Yes | |
| Upload Files | uploaded_files[] | Yes | |
| Comments | timeline (comment entries) | Yes | Comments are timeline entries with notifications |

**Gaps:**
1. **Missing "On Hold" approval status.** The doc defines it as "work has been temporarily paused." LSApp should add this option.
2. **"Rejected" vs "Denied."** The doc uses "Denied" — LSApp uses "Rejected." Should align terminology.
3. **CRM field label.** Doc says "CRM ticket reference # or resource review reference" — could update the label.

### Notification Workflow

The doc's notification model is based on "Email this Request" — a manual action where the user chooses to send after creating or updating. Our implementation fires notifications automatically on lifecycle events.

| Doc Expectation | LSApp Implementation | Gap |
|-----------------|---------------------|-----|
| "Select 'Email this Request' to send notification" | Notifications fire automatically on create/assign/progress/comment/close | Different model — automatic vs. manual. The doc expects user control over when notifications send. |
| "Add or remove any additional people who need to be notified" | Not yet implemented | **Pre-send review screen** is the gap. Users should see who will be notified and edit the list. |
| "By default, Course Steward, Developer, Business Owner and Requestor receive notification" | Creator + assignee + Developer Pool receive notifications | Close, but no "Course Steward" or "Business Owner" resolution. |
| "When a new comment is added, make sure to select Email this Request" | Comment notifications fire automatically (excluding self) | Automatic is better UX, but user loses control. |

**Key misalignment:** The process doc expects manual notification control ("Email this Request" button with recipient editing). LSApp sends automatically. The **pre-send review screen** from the initial assessment would bridge this gap — it should be the next priority.

### Process Pathways

| Pathway | Doc Description | LSApp Support | Gap |
|---------|----------------|--------------|-----|
| Pathway 1: Course Steward | Steward creates request → seeks approval → assigns developer → developer works → review → close | Fully supported via create → approval status → assign → progress → close. Notifications now fire at each step. | No formal "steward" resolution — relies on manual assignment. |
| Pathway 2: Leadership | Leadership creates request → assigns steward or developer → tracks progress | Supported. Leadership can create and assign. | No "leadership group" notification — could add a Leadership function. |
| Pathway 3: LST | LST creates from CRM → leaves unassigned → leadership reviews weekly | Supported. CRM ticket field exists. Unassigned requests noted in form guidance. | No automated weekly review reminder. Could add a scheduled notification for unassigned requests. |

### Course Name Change Process

The doc has a detailed "Course Name Change Recommendations" section with specific considerations for stewards, developers, and Ops & Tech. This is excellent operational guidance but is not reflected in the LSApp guidance for the "Course Info Change" category.

**Recommendation:** Add the course name change recommendations to the "Course Info Change" category guidance in LSApp (via guidance.php admin UI). This makes the guidance available in-context during the two-step create flow.

### Open Course Process

The doc describes an 11-step process for opening a course involving ELM setup, Moodle enrollment bridges, developer testing, and LST activation. The "Open Course" guidance in LSApp covers some of this but could be expanded with the full step-by-step from the doc.

---

## Recommended Next Steps

### Priority 1: Pre-Send Review Screen
The biggest remaining gap. When creating a change request, after filling the form, show a confirmation page with:
- Request summary
- Who will be notified (resolved from templates)
- Ability to add/remove recipients
- Option to skip notifications
This matches the "Email this Request" pattern from the process doc.

### Priority 2: Align Terminology
- Add "On Hold" to approval status options
- Rename "Rejected" to "Denied" to match the process doc
- Update CRM field label to "CRM Ticket / Resource Review Reference"

### Priority 3: Course Steward Role
Add a "Course Steward" role type to `courses_people`. When resolving notification recipients, check if the course has a steward and include them automatically. This replaces the manual "assign to steward" step.

### Priority 4: Weekly Unassigned Review Reminder
Add a scheduled notification (CLI tool or cron) that emails leadership with a list of unassigned change requests. This supports Pathway 3 where LST creates requests and leadership reviews weekly.

### Priority 5: Enrich Category Guidance
Copy the detailed Course Name Change and Open Course procedures from the process doc into the corresponding LSApp category guidance (editable via guidance.php).

### Priority 6: Course Activity Timeline
Build the consolidated activity view on course.php (deferred from initial assessment).
