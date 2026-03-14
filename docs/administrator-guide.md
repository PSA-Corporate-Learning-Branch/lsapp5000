# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials.

If your account does not exist in the system yet, you will be directed to an onboarding page where you can request access. See [Onboarding and Access Requests](#onboarding-and-access-requests) for details.

### Dashboard

The dashboard (`/index.php`) provides an overview of:
- Total courses, classes, venues, and people
- Upcoming classes in the next 30 days
- Past classes
- Featured courses
- Active courses (with upcoming classes)
- Courses without scheduled classes

## Course Management

### Browsing Courses

Navigate to **Courses** to access the full course catalog.

**Filtering Options:**
- **Search**: Full-text search across course names, descriptions, topics, and keywords
- **Status**: Active, Inactive, Requested
- **LearningHUB**: Filter courses included in Learning Hub
- **Delivery Method**: Blended, Classroom, eLearning, Webinar, etc.
- **Audience**: All Employees, Executive, People Leaders, Senior Leaders
- **Topics**: Filter by subject area

**Sorting:**
- Recent First (default)
- Alphabetical
- Relevance (when searching)

### Viewing Course Details

Click a course to expand its details:
- Description
- Platform information
- Corporate partner (if applicable)
- Launch button (links to registration or course content)

Click "Direct link to course" for the full course page with:
- Complete metadata
- Associated people (instructors, developers)
- Scheduled classes
- Change request history

### Course Information

Each course record includes:

| Field | Description |
|-------|-------------|
| Course Name | Official title |
| Course Short | Abbreviated name |
| Status | Active, Inactive, or Requested |
| Description | Full course description (supports Markdown) |
| Abstract | Brief summary |
| Prerequisites | Required prior learning |
| Topics | Subject area category |
| Audience | Target learners |
| Delivery Method | How the course is delivered |
| Platform | Where the course is hosted |
| Featured | Highlighted on the dashboard |
| Learning Hub Partner | Associated external partner |

### Editing Courses

From the course view page, click **Edit** to modify course information.

**Editable fields:**
- Status
- Course name and description
- Topics, audience, delivery method
- Platform and partner associations
- Featured flag

## Class Management

### Upcoming Classes

Navigate to **Upcoming Classes** to see all scheduled course instances.

**View Options:**
- List of classes with dates, venues, and enrollment
- Filter by date range
- Search by course name or venue

### Class Details

Each class record shows:
- Course information
- Date and time
- Venue details (name, address, contact)
- Enrollment status (enrolled, waitlisted, pending)
- Facilitator assignment
- Shipping and logistics status

### Class Information Fields

| Field | Description |
|-------|-------------|
| Class ID | Unique identifier |
| Course | Associated course |
| Start/End Date | When the class runs |
| Venue | Training location |
| Facilitator | Lead instructor |
| Min/Max Enrollment | Capacity limits |
| Enrolled | Current enrollment count |
| Waitlisted | Overflow waitlist count |

## Venue Management

### Viewing Venues

Access venue information through class details or direct database queries.

**Venue Information:**
- Name and address
- Contact person and phone
- Email
- Cancellation policy
- Active status
- Region
- Union status

## Onboarding and Access Requests

### How Onboarding Works

When a user authenticates with their IDIR but does not yet have an account in the system, they are automatically redirected to an onboarding page instead of being denied access.

The onboarding page looks up the user's information from the PSA employee directory (demographic API) and displays their name, email, position, organization, division, and branch.

### Corporate Learning Staff

Users whose `level2_division` is **Corporate Learning** are automatically approved. Their account is created immediately and they are redirected into the application with no waiting period. Their team assignment is set automatically based on their branch (see [Teams and Branch Mapping](#teams-and-branch-mapping)).

### Other Users

Users from other divisions see their profile information and can click **Request Access** to submit a request. Their request appears on the **People** page where any authenticated user can approve or deny it.

Pending requests are displayed in a card above the people table with the requester's name, email, division, and date. An **Approve** button creates their account and an active profile; a **Deny** button records the denial.

Users who have already submitted a request see a status message when they return to the onboarding page (either "pending" or "denied").

### When the API is Not Configured

If the demographic API credentials have not been set up in Settings, users who are not in the system see a fallback message directing them to contact the Corporate Learning team.

## People Management

### People Directory

Navigate to **People** to see all instructors and staff.

**Search and Filter:**
- Search by name or IDIR
- Filter by role
- Filter by status (Active/Inactive)

### Person Details

View individual profiles showing:
- Name and contact information
- Role (Instructor, Developer, Admin, etc.)
- Email and phone
- Associated courses
- Super user status (admin privileges)
- Last verified date and audit flag (if applicable)

### Refreshing a Profile from the Directory

On any person's profile page, click **Refresh from Directory** to query the demographic API and update their Name, Email, Title, Phone, branch, and team assignment. If the person is not found in the API, their profile is flagged with `not_found`.

### Roles

| Role | Description |
|------|-------------|
| Instructor | Facilitates course delivery |
| Developer | Creates course content |
| Admin | Application administrator |
| SME | Subject Matter Expert |

## Teams and Branch Mapping

### Team Structure

People are assigned to teams via their Role. Each team can be mapped to a `level3_branch` value from the PSA demographic API, allowing the system to automatically assign new users and keep team assignments current during audits.

| Team | Display Name | API Branch Value |
|------|-------------|-----------------|
| Operations | Operations & Technology | Corp Learning - Ops & Tech |
| Employees | Corp Learning All Employees | Corp Learning - All EEs |
| Leaders | Corp Learning People Leaders | Corp Learning - People Leaders |
| Governance | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |
| Coaching | Coaching Services | *(sub-team of Leaders)* |
| LeadershipDev | Leadership Development | *(sub-team of Leaders)* |

### Sub-Team Preservation

Coaching Services and Leadership Development are sub-teams of Corp Learning People Leaders. In the demographic API, staff in these teams all appear as `level3_branch = "Corp Learning - People Leaders"`.

When the system audits or refreshes a person and the API reports "Corp Learning - People Leaders", it checks whether the person is already assigned to Coaching or LeadershipDev. If so, their sub-team assignment is preserved. If not, they are assigned to the Leaders team.

This means sub-team assignments (Coaching, LeadershipDev) must be set manually by an administrator and will not be overwritten by the audit process.

### Managing Teams

Navigate to **Admin > Manage Teams** (superadmin only) to:
- View all teams and their member counts
- Add, edit, or delete teams
- Reassign people between teams
- Configure branch mappings and parent team relationships

## People Audit

### Overview

The people audit system periodically checks people records against the PSA employee directory to keep profiles current. It updates Name, Email, Title, Phone, branch, and team assignment, and flags records that are no longer found in the directory.

### Running an Audit

There are three ways to trigger an audit:

**1. Scheduled (CLI)**

The audit tool is designed to run as a daily cron job:

```
0 6 * * * cd /path/to/lsapp5000 && php tools/people-audit.php >> storage/sync/logs/people-audit.log 2>&1
```

Each run processes 10 people with 1.5-second delays between API calls. People who have never been audited are checked first, followed by those whose last audit is oldest. At this rate, a team of 300 people is fully audited every 30 days.

CLI options:
- `--batch=N` — number of people per run (default: 10, max: 50)
- `--delay=N` — seconds between API calls (default: 1.5, min: 0.5)
- `--stale-days=N` — re-audit interval in days (default: 30)
- `--dry-run` — preview changes without writing to the database

**2. Batch Audit (UI)**

On the **People** page, superadmins see an **Audit Batch** button in the page header. Clicking it runs the same rate-limited batch process from the browser and reports how many records were updated, unchanged, or flagged.

**3. Single Person Refresh (UI)**

On any person's profile page, click **Refresh from Directory** to audit that one person immediately.

### What Gets Updated

| Field | Source |
|-------|--------|
| Name | API `name` field (converted from "Last,First" to "First Last") |
| Email | Constructed from name (`First.Last@gov.bc.ca`) |
| Title | API `position_title` |
| Phone | API `phone` |
| Branch | API `level3_branch` (stored on people record) |
| Team (Role) | Resolved from branch via team mapping (see above) |

### Flagging

If the API returns no record for a person, their `audit_flag` is set to `not_found`. The flag is automatically cleared if the API returns data on a subsequent audit. Flagged records can be reviewed by filtering the people list or checking `last_audited_at` values.

## Change Request System

### Overview

The change request system tracks modifications to courses through a structured workflow.

### Creating a Change Request

1. Navigate to **Course Changes** → **Create New**
2. Select the course to modify
3. Choose a category:
   - Content Update
   - Schedule Change
   - Instructor Change
   - Platform Migration
   - Course Retirement
   - New Course Request
   - Technical Issue
   - Access Request
   - General Update
4. Provide description of the requested change
5. Set scope: Minor, Moderate, or Major
6. Mark as urgent if needed
7. Submit the request

### Change Request Workflow

**Progress States:**
1. Not Started
2. In Progress
3. Under Review
4. Completed

**Approval Status:**
- Pending
- Approved
- Rejected

### Managing Change Requests

**From the change requests list:**
- View all open requests
- Filter by status, category, or assignee
- Sort by date or priority

**From a change request:**
- View full details and history
- Add comments
- Attach files
- Update status
- Claim or assign to team member

### Change Request Fields

| Field | Description |
|-------|-------------|
| Category | Type of change |
| Description | What needs to change |
| Scope | Minor/Moderate/Major |
| Urgent | Priority flag |
| Progress | Current status |
| Assigned To | Who is working on it |
| CRM Reference | External ticket number |

## Partners and Platforms

### Learning Hub Partners

View corporate learning partners integrated with the system:
- Partner name and description
- Contact information
- Associated courses

### Platforms

View available learning platforms:
- PSA Learning System (ELM)
- Moodle
- External platforms

## Data Synchronization

### Sync Dashboard

The sync dashboard (`/sync/`) manages data imports from external systems.

**Capabilities:**
- Upload course data files
- Process and validate imports
- View sync history
- Review change logs

### ELM Course Sync

Synchronize course data with the Enterprise Learning Management system:
1. Upload the ELM export file
2. Review matched and new courses
3. Confirm changes
4. View sync report

### Sync History

Track all synchronization runs:
- Date and time
- Records processed
- Changes made
- Errors encountered

## Reports and Data

### Dashboard Metrics

The dashboard provides real-time counts of:
- Total courses by status
- Classes (upcoming and past)
- Active facilitators
- Venues by region

### Database Queries

For advanced reporting, use direct database access:

```sql
-- Courses by topic
SELECT Topics, COUNT(*) as count
FROM courses
WHERE Status = 'Active'
GROUP BY Topics;

-- Upcoming classes with enrollment
SELECT c.CourseName, cl.StartDate, cl.VenueName, cl.Enrolled, cl.MaxEnroll
FROM classes cl
JOIN courses c ON cl.CourseID = c.CourseID
WHERE cl.StartDate >= date('now')
ORDER BY cl.StartDate;

-- Instructors by course count
SELECT p.Name, COUNT(cp.CourseID) as courses
FROM people p
JOIN courses_people cp ON p.IDIR = cp.IDIR
WHERE cp.Role = 'Instructor'
GROUP BY p.IDIR
ORDER BY courses DESC;
```

## Best Practices

### Course Management

- Keep course descriptions up to date
- Use consistent naming conventions
- Mark inactive courses appropriately
- Associate instructors with their courses

### Change Requests

- Provide detailed descriptions
- Set appropriate scope levels
- Use categories consistently
- Update progress regularly
- Close completed requests promptly

### Data Quality

- Verify data after imports
- Review sync logs for errors
- Report discrepancies through change requests
- Maintain accurate contact information

## Troubleshooting

### Cannot Access Application

- If you are a new user, you should be redirected to the onboarding page to request access
- If the onboarding page says to contact an administrator, the demographic API may not be configured
- Contact a superadmin to check your account status or approve your access request

### Changes Not Saving

- Check for validation errors
- Verify you have edit permissions
- Try refreshing the page

### Search Not Finding Results

- Check spelling
- Try broader search terms
- Clear filters and try again

### Data Sync Issues

- Verify file format matches expected structure
- Check for encoding issues (use UTF-8)
- Review error logs in sync history

## Email Notifications

The system sends email notifications when key events occur, such as partner requests and approvals. Emails are sent through the BC Government's Common Hosted Email Service (CHES).

### Managing Templates

Navigate to **Admin > Email Templates** to view and edit notification templates.

- **Template list** — grouped by event trigger, shows send count and last sent date
- **Template editor** — edit subject, HTML/text body, recipient type, and active status
- **Email log** — searchable history of all sent, failed, and skipped emails

Templates use `{{placeholder}}` tokens that are replaced with actual values when the email is sent. Each template can be deactivated without deleting it.

For technical details, see [Email Notifications](email-notifications.md).

## Application Settings (Superadmin)

Navigate to **Admin > Settings** to configure system integrations.

### Demographic API

The demographic API connection is used for onboarding and people audit. Configuration requires:

1. **API URL** — the base URL of the PSA Analytics employee demographic endpoint
2. **API Token** — the `x-cdata-authtoken` value for authentication

The token is stored encrypted in the database using libsodium. Encryption requires an `APP_ENCRYPTION_KEY` constant in `config.local.php`. If the key is not configured, the settings page will display a warning with instructions.

**Test Connection** allows you to verify the API is working by looking up a known IDIR.

## Getting Help

For technical issues or access requests, contact:
- Your system administrator
- Submit a change request through the application
- Check the sync logs for data-related issues
