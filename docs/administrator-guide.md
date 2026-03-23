# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials.

If your account does not exist in the system yet, you will be directed to an onboarding page where you can request access. See [Onboarding and Access Requests](#onboarding-and-access-requests) for details.

### Dashboard

The dashboard (`/index.php`) provides an overview of:
- **Teams**: Member counts per team
- **Classes**: Upcoming classes, recent classes, and a 12-month enrolment bar chart
- **Courses**: Active/inactive counts, topics, delivery methods, audiences
- **Partners and Platforms**: With course counts

There is also a presentation-style analytics dashboard at `/bythenumbers.php` with scroll-snap slides showing statistics, team breakdowns, enrolment trends, and word clouds for topics, delivery, audiences, partners, and platforms.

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

## Resource Reviews

### Overview

The resource review tool collects consistent data about learning resources across the catalogue and ensures they align with the [Corporate Learning Framework](https://learningcentre.gww.gov.bc.ca/learninghub/what-is-corp-learning-framework/) and its 7 BCPS learning principles.

The tool is accessed at `/resource-review/` (separate from the main app, similar to the LearningHUB partner portal).

### Creating a Review

1. Navigate to **Resource Review** → **New Review** (or click "New Review" from the dashboard)
2. Complete the four-part form:

**Part 1 — Overview:**
- Select the resource type (catalog course, external course, webinar, job aid, etc.)
- Optionally link to a course from the catalog (auto-fills name, topic, audience, partner)
- Provide resource name, topic, delivery method, audience, partner, and duration
- Document overall learning outcomes and notes

**Part 2 — Priorities and Impact:**
- Learning metrics used to measure success
- Measurable organizational outcomes
- Current measurement baselines
- Whether the resource supports changing workforce skills

**Part 3 — BCPS Principle Alignment:**
Evaluate the resource against each of the 7 BCPS learning principles:
1. Place learners at the centre
2. Aligned with business priorities
3. Available and just-in-time
4. Empower career growth
5. Promote connectedness
6. Anchor on established content
7. Encourage active reflection

For each principle, select Yes, No, or Yes & No and provide supporting context. Then set an overall alignment percentage (25%, 50%, 75%, or 100%).

**Part 4 — Continuous Improvement:**
- Accessibility standards compliance
- Missing key content or competencies
- Risk reduction value
- Audience reach
- Recommended improvements (Critical Updates or If Time Allows)
- Alternative resources if the learning were discontinued

3. Click **Save Draft** to save progress, or **Mark Complete** to finalize

### Reviewing and Editing

- **Dashboard**: Browse all reviews with filters for status, resource type, partner, and author
- **View**: Read-only display of the full review with Markdown rendering
- **Edit**: Modify a review (available to the author and super users)

### Access Control

- Any authenticated user can create reviews and view/edit their own
- Super users can view and edit all reviews
- The dashboard shows all reviews (not just the current user's)

### Linking to Courses

When creating a review, you can link it to a course from the catalog. Pass `?courseid=` in the URL to pre-fill the form with course data (name, topic, audience, delivery method, and partner).

### Migration from Legacy System

Legacy reviews were stored as individual JSON files. The migration script (`php tools/migrate_resource_reviews.php`) imports these into the `resource_reviews` database table. The import handles versioned backup files and normalizes field values.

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

### Pasting from Word/Outlook

Text pasted from Microsoft Word or Outlook is automatically cleaned when saved. The system normalizes smart quotes ("curly quotes") to straight quotes, em dashes to hyphens, and removes invisible characters that can cause display or search issues. You do not need to do anything special — just paste and save as normal.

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

The token is stored encrypted in the database using libsodium. Encryption requires the `LSAPP_ENCRYPTION_KEY` environment variable to be set. If it is not configured, the settings page will display a warning with instructions.

**Test Connection** allows you to verify the API is working by looking up a known IDIR.

## Search

The global search (`/search.php`) uses SQLite FTS5 full-text search to find results across courses, people, and classes. Access it from the search bar on the dashboard or by navigating directly. Results are ranked by BM25 relevance.

## Taxonomy Management (Superadmin)

Superadmins can manage the three taxonomies — **Topics**, **Audiences**, and **Delivery Methods** — via `/taxonomy.php`. Each term has a name, description, slug, and display order. These taxonomies are used for course categorization and filtering throughout the application.

## Organizational Functions

The function map (`/function-map.php`) assigns people to organizational functions (e.g., specific operational roles). This is separate from team membership and is used for role-based notifications and reporting.

## Development Partners

Development partners (`/partners-development/`) are organizations that develop course content. These are distinct from LearningHUB delivery partners. Each development partner has contact details and can be linked to courses via the course edit page.

## Audit Log

All database changes are automatically tracked. Superadmins can view the audit log at `/audit/` with filtering by entity type, actor, and date range. The log captures INSERT, UPDATE, and DELETE operations on all business tables.

## Analytics Dashboard

The presentation dashboard (`/bythenumbers.php`) provides a scroll-through view of system statistics including course counts, class enrolment trends, team breakdowns, and word clouds for topics, delivery methods, audiences, partners, and platforms. Each term in the word clouds links to its filtered course catalog view.

## Getting Help

For technical issues or access requests, contact:
- Your system administrator
- Submit a change request through the application
- Check the sync logs for data-related issues
