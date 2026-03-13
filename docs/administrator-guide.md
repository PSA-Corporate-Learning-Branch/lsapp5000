# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials. Your user account must exist in the People table to access the application.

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

### Roles

| Role | Description |
|------|-------------|
| Instructor | Facilitates course delivery |
| Developer | Creates course content |
| Admin | Application administrator |
| SME | Subject Matter Expert |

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

- Verify your IDIR exists in the People table
- Contact an administrator to add your account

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

## Getting Help

For technical issues or access requests, contact:
- Your system administrator
- Submit a change request through the application
- Check the sync logs for data-related issues
