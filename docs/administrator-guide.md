# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials.

If your account does not exist in the system yet, you will be directed to an onboarding page where you can request access. See [Onboarding and Access Requests](#onboarding-and-access-requests) for details.

### Dashboard

The dashboard (`/index.php`) provides an overview of the branch:

- **Teams**: Card for each team showing name, description, member count, and a grid of profile avatars (initials-based, with photos where uploaded). Hovering an avatar shows the person's name and job title. Directors have a star indicator. Each card links to the full team view.
- **Classes**: Upcoming classes, recent classes, and a 12-month enrolment bar chart
- **Courses**: Active/inactive counts, upcoming class counts, topics with course counts, delivery methods, audiences
- **Partners and Platforms**: With course counts

A global search bar on the dashboard searches across courses, people, and classes using full-text search.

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
- Profile photo (or coloured initials avatar)
- Name, preferred name, and pronouns
- Job title and classification
- Team assignment and organizational hierarchy (branch, division, program)
- Email and phone
- IDIR and GUID (superadmin)
- Associated courses and classes
- Open change requests assigned to them
- Super user status (admin privileges)
- Last verified date and audit flag (if applicable)

### Profile Photos

People can upload a profile photo from the edit page. The upload process:

1. Select a JPEG, PNG, or WebP image (max 5 MB)
2. A crop UI appears — drag to reposition, scroll or use the slider to zoom
3. The visible square area becomes the cropped photo
4. On save, the photo is automatically resized to 420 x 420 pixels and converted to JPEG

Profile photos appear on the person's profile page (120px), in the navigation bar (24px), on team cards on the dashboard and teams page, and anywhere the person's avatar is shown. People without a photo get a coloured circle with their initials — the colour is consistent per person.

To remove a photo, check "Remove current photo" on the edit page and save.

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

### LearningHUB Partners

Navigate to **Partners** to view all learning partners. Each partner page shows:
- Partner name, description, and website link
- Employee-facing contact information
- Admin contacts (superadmin only)
- All associated courses with status and HUB inclusion flag

Partners are imported from JSON seed data and linked to courses via the course edit page. The partner list is published as part of the JSON feed for the LearningHUB website.

### Development Partners

Development partners (`/partners-development/`) are organizations that develop course content. These are distinct from LearningHUB delivery partners.

- Browse and search development partners with filters for status and type
- View partner details with contact information and linked courses
- Create, edit, and delete partners (superadmin)
- Link partners to courses from the course edit page

Development partners are included in the published JSON feed alongside course data.

### Platforms

Navigate to the dashboard to see learning platforms with course counts. Platforms include PSA Learning System (ELM), Moodle, and external platforms. Courses are assigned to platforms via the course edit page.

## Data Synchronization

The sync system (`/sync/`) imports course and enrolment data from the Enterprise Learning Management system (ELM/PeopleSoft) and publishes a JSON feed for the LearningHUB website.

### Course Catalog Sync

The course sync is a two-step process:

**Step 1: Download from ELM.** Run both queries on the ELM system and save the results as CSV files:
- **GBC_LEARNINGHUB_SYNC2** — course data including status, partner, platform, and LearningHUB fields
- **GBC_ATWORK_CATALOG_KEYWORDS** — search keywords associated with each course

Links to both queries are provided on the sync dashboard. Choose "CSV Text File" format when downloading.

**Step 2: Upload and Process.** Upload both CSV files on the sync dashboard. The system runs three stages automatically:
1. **Merge and Filter** — combines the two CSVs, groups keywords by course, maps partner codes, filters to government-accessible courses, normalizes delivery methods
2. **Sync to Database** — matches courses by ELM Course ID, updates changed fields, inserts new courses, removes courses no longer in the feed from the LearningHUB listing (unless flagged as persistent)
3. **Publish JSON Feeds** — generates three JSON files for the LearningHUB: course catalog, active partners, and development partners

All changes are logged to a sync log file and recorded in the audit trail.

### Enrolment Number Sync

The enrolment sync updates class enrolment numbers (enrolled, reserved, pending approval, waitlisted, dropped) from a separate ELM query:
- **GBC_CURRENT_COURSE_INFO** — all upcoming classes with enrolment numbers

Upload the CSV on the Enrolment Sync tab. Classes are matched by Item Code.

### Sync History

Navigate to **Sync > History** to review all sync runs with date, status, and change counts (new, updated, reactivated, unchanged, removed). Click a run to view its detailed log.

### Manual Processing

The manual processing panel (collapsed by default on the sync dashboard) allows re-running individual stages without re-uploading files — useful for debugging or re-publishing feeds after a data correction.

## Reports and Data

### Dashboard Metrics

The dashboard provides real-time counts of team membership, active courses, upcoming classes, enrolment trends (12-month bar chart), topics with course counts, delivery methods, audiences, partners, and platforms.

### Analytics Dashboard

The presentation dashboard (`/bythenumbers.php`) provides a full-screen, scroll-snap view designed for sharing in meetings or presentations. Slides include:

- Course and class totals with active/inactive breakdowns
- Team member counts with initials avatars
- 12-month enrolment trend chart
- Word clouds for topics, delivery methods, audiences, partners, and platforms — each term links to the filtered course catalog

Navigate between slides by scrolling or using keyboard arrows.

### Saved Queries

Superadmins can create, save, and run SQL queries against the database at `/queries/`. Queries execute against a **read-only** database connection for safety.

- **Create** a query with a name, description, and SQL (only SELECT statements accepted)
- **Parameters** — use `{param_name}` placeholders in SQL that become form fields at run time. Parameters can be text, date, or dropdown with predefined options.
- **Run** a query with its parameter form and view results in a table (up to 1,000 rows)
- **Export** results as CSV
- **Newsletter attachment** — when composing a newsletter send, a saved query's CSV can be attached to each outgoing email (query runs at send time for fresh data)

For details, see [Saved Queries](saved-queries.md).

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

Navigate to **Admin > Settings** (`/settings/`) to configure system integrations. The settings hub links to each configuration area.

### Demographic API

The demographic API connection is used for onboarding and people audit. Configuration requires:

1. **API URL** — the base URL of the PSA Analytics employee demographic endpoint
2. **API Token** — the `x-cdata-authtoken` value for authentication

The token is stored encrypted in the database using libsodium. Encryption requires the `LSAPP_ENCRYPTION_KEY` environment variable to be set. If it is not configured, the settings page will display a warning with instructions.

**Test Connection** allows you to verify the API is working by looking up a known IDIR.

### CHES Email

The CHES (Common Hosted Email Service) connection is used for sending email notifications. Configuration requires:

1. **Token Endpoint** — the OAuth2 token URL
2. **API Base URL** — the CHES API base URL
3. **Client ID** — the OAuth2 client ID
4. **Client Secret** — stored encrypted

**Test Connection** sends a test email to your address to verify the integration is working. For details on email templates and the notification system, see [Email Notifications](email-notifications.md).

## Search

The global search (`/search.php`) uses SQLite FTS5 full-text search to find results across courses, people, and classes. Access it from the search bar on the dashboard or by navigating directly. Results are ranked by BM25 relevance.

## Taxonomy Management (Superadmin)

Superadmins can manage the three taxonomies — **Topics**, **Audiences**, and **Delivery Methods** — via `/taxonomy.php`. Each term has a name, description, slug, and display order. These taxonomies are used for course categorization and filtering throughout the application.

## Organizational Functions

The function map (`/function-map.php`) assigns people to operational roles independent of team membership. Functions are grouped by category (e.g., "Sync", "Facilities", "Communications") and each function can have multiple people assigned.

- Browse functions by category in the sidebar
- Assign people to functions using the IDIR lookup
- Remove assignments
- Create, edit, and delete function definitions (superadmin)

Functions are used for role-based email notifications — when an event triggers an email, the system can route it to everyone assigned to a specific function rather than to named individuals.

## Audit Log

All database changes are automatically tracked via SQLite triggers. Navigate to `/audit/` to browse the audit trail.

**Filtering:**
- **Entity type** — people, courses, classes, teams, partners, etc.
- **Actor** — who made the change (IDIR)
- **Date range** — from/to date

Each entry shows:
- What changed (entity type and ID)
- Who changed it and from what IP
- For updates: a JSON diff showing old and new values for each changed field
- For inserts/deletes: a full snapshot of the row

The audit log is append-only and cannot be modified through the application.

## Kepler Server

The Kepler page (`/kepler.php`) provides reference information for the production KEPLER Windows server:

- Server access details and connection instructions
- List of people with Kepler access (from the `kepler` flag on people records)
- List of iStore designees
- Designee management (add/remove)

## Snowplow Analytics

The Snowplow page (`/snowplow.php`) documents the GDX Analytics integration:

- What Snowplow tracks (page views, events)
- How to access GDX dashboards
- JavaScript snippet for implementing tracking on LearningHUB pages
- Links to BC Government analytics resources

## Video Embedding Guide

The video embedding guide (`/video-embedding-guide.php`) provides step-by-step instructions for:

- Hosting video files on the Kepler server
- Embedding videos in course content
- Adding caption/subtitle files (WebVTT format)
- Setting poster frame images
- Responsive video containers

## Newsletters

The newsletter system (`/newsletters/`) manages email campaigns with a separate SQLite database to avoid lock contention during sends.

- **Newsletter management** — create newsletters with API credentials for subscriber form sync, toggle active/inactive
- **Subscriber dashboard** — view, search, add, and remove subscribers. Import from CSV. Track subscription history.
- **Email campaigns** — compose and send emails with HTML/text body, optional saved query CSV attachment. Campaign monitor shows real-time send progress with pause/resume/cancel.
- **Subscriber audit** — automated verification of subscriber email addresses against the demographic API. Inactive/terminated employees are automatically unsubscribed. See [People Audit & Team Sync](people-audit.md) for details.

## Service Requests

The requests page (`/requests.php`) routes users to available service request forms based on context:

- **Course change requests** — structured modification requests for existing courses
- **Class date requests** — bulk insert new class dates for a course

This page is linked from the navigation bar and serves as the entry point for all request workflows.

## Getting Help

For technical issues or access requests, contact:
- Your system administrator
- Submit a change request through the application
- Check the sync logs for data-related issues
