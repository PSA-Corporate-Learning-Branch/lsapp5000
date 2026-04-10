# Tentative Class Scheduling

This guide covers the scheduling sub-app, which replaces the Excel-based class scheduling workflow. Coordinators build tentative term schedules, facilitators confirm their availability, and confirmed classes are submitted to operations with one click.

## Concepts

### Terms

A **scheduling term** represents a planning period (e.g., "2026 May-Aug"). Terms move through a lifecycle:

| Status | Description |
|--------|-------------|
| **Draft** | Coordinator is building the schedule. Facilitators cannot see it yet. |
| **Open** | Facilitators receive an email and can confirm or decline their assignments. |
| **Finalized** | All responses are in. Coordinator reviews before submitting. |
| **Submitted** | Classes have been pushed to LSApp as Requested classes. Read-only. |

### Tentative Classes

Each tentative class is a single session on a specific date, linked to a course. Classes are placed in **time slots** (1-5 per day) which correspond to the blocks in the week grid view. Classes are not real LSApp classes until the term is submitted.

### Series

When a class is created with a recurrence pattern (weekly, bi-weekly, monthly, or daily), all generated classes share a **series ID**. Series can be managed as a group — shift dates, change times, add/remove facilitators, or delete the entire series.

### Facilitator Assignments

Each tentative class can have facilitators, tech support, and onboard staff assigned. Each assignment has a status: **pending**, **confirmed**, or **declined**. When a course is selected, facilitators from the course team are auto-populated.

### Tech Support Tracking

Tech assignments carry two additional fields:

- **Tech Type** — `full` (support for the entire session) or `start` (setup/teardown only)
- **Tech Hours** — decimal hours (e.g., 1.0, 3.5) for workload tracking

The term view sidebar shows a **Tech Workload** summary card with each tech person's total hours and class count across the term.

### Course Scheduling Configuration

Each course can have scheduling preferences stored in the `course_scheduling_config` table:

- **Who Schedules** — the person or role responsible for scheduling this course
- **Frequency** — how often the course typically runs (e.g., "1x per month", "quarterly")
- **Webinar Platform** — the meeting tool used (Teams, Zoom) — distinct from the LMS platform taxonomy
- **Tech Support** — rules for when tech support is needed (e.g., "When class is over 50 attendees")
- **Facilitator Signup** — how facilitators get assigned (e.g., "Teams channel sign up first")
- **Notes** — any other scheduling context

This data is visible on the **Scheduling tab** of the course detail page and can inform scheduling decisions.

## Coordinator Workflow

### Creating a Term

1. Navigate to **Classes > Scheduling** from the main nav
2. Click **New Term**
3. Enter a name (e.g., "2026 Sep-Dec"), start date, end date, and optional notes
4. Click **Create Term** — you're taken to the week grid view

### Adding Classes

From the week grid view:

1. Click the **+** in any empty slot on any day
2. Select a **course** from the dropdown — times, enrollment, delivery method, and facilitators auto-populate from the course record
3. Adjust **start/end times** if needed
4. Optionally set a **recurrence** (weekly, bi-weekly, monthly, or daily weekdays) to create a series spanning the term
5. Add or remove **facilitators** using the badge picker
6. Click **Add Class**

The visual **slot strip** at the top shows what's already scheduled on that day so you can see context.

### Managing Series

When editing a class that's part of a series, you'll see a "Part of a series (N classes) — Edit Series" link. The series editor allows:

- **Shift dates** — move the entire series forward or back by 1 day or 1 week (weekend-safe: Fri+1 → Mon)
- **Change times** — update start/end time for all classes at once
- **Add/remove facilitators** — assign or remove someone across every class in the series
- **Delete series** — remove all classes and their assignments

Shifting dates or changing times **resets all facilitator confirmations** back to pending, since the schedule they confirmed has changed.

### Opening for Responses

When the draft schedule is ready:

1. Click **Open for Responses** in the term sidebar
2. Every facilitator with an assignment receives an email: "Action Required: Confirm Your Class Schedule"
3. The email links to their **My Assignments** page
4. The email template is editable via **Email Templates** (`scheduling.term_opened`)

### Finalizing and Submitting

1. Monitor confirmation progress in the term sidebar (confirmed/pending/declined counts)
2. When satisfied, click **Finalize Schedule** — this signals that responses are complete
3. Click **Submit as Requested** — this creates real LSApp class records with `Status = 'Requested'`
4. Submitted classes appear in the main Classes list and on the Admin dashboard under "New Class Service Requests"
5. The term becomes read-only after submission

## Facilitator Workflow

### Viewing Assignments

Navigate to **Classes > Scheduling** (non-admins go directly to My Assignments).

The page shows all tentative assignments across open and finalized terms:

- **Series** are grouped as cards showing the course name, class count, and time range
- **"Confirm All"** button confirms every class in a series with one click
- **Standalone classes** (not part of a series) appear in a separate table
- Each individual date row has its own Confirm/Decline buttons

### Responding

- **Confirm** — you're available for this class
- **Decline** — you're not available
- **Withdraw** — change a confirmed class back to declined
- **Re-confirm** — change a declined class back to confirmed

If a coordinator shifts dates or changes times on a series, all confirmations reset to pending and you may receive a new notification.

## Course Scheduling Tab

Each course's detail page has a **Scheduling** tab showing:

- **Scheduling Configuration** — the course's scheduling preferences (who schedules, frequency, platform, tech support rules, facilitator signup process, notes)
- **Scheduled Terms** — all scheduling terms that contain this course, with class counts and status badges linking to the term view

This gives coordinators and facilitators quick context about a course's scheduling patterns without leaving the course page.

## Access Control

| Action | Required Level |
|--------|---------------|
| View My Assignments | Any authenticated user (level 0) |
| Confirm/decline assignments | Any authenticated user (level 0) |
| Create/edit terms | Admin (level 1) |
| Add/edit/delete classes | Admin (level 1) |
| Open/finalize/submit terms | Admin (level 1) |
| Edit series | Admin (level 1) |

## Database Tables

| Table | Purpose |
|-------|---------|
| `scheduling_terms` | Term periods with lifecycle status (draft→open→finalized→submitted) |
| `scheduling_classes` | Tentative class sessions with `series_id` for recurrence grouping |
| `scheduling_assignments` | Facilitator/tech/onboard assignments with confirm/decline, `tech_type`, `tech_hours` |
| `course_scheduling_config` | Course-level scheduling preferences (1:1 with courses) |

All scheduling tables have full audit triggers. Cascade deletes ensure removing a term cleans up its classes and assignments.

## Email Template

| Slug | Event | Recipient |
|------|-------|-----------|
| `scheduling-term-opened` | `scheduling.term_opened` | Dynamic (assigned facilitators) |

Placeholders: `{{term_name}}`, `{{schedule_url}}`
