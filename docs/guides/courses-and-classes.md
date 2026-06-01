# Courses and Classes

This guide covers the course catalog, class scheduling, venue management, and requesting new courses. Courses are the core entity in the system -- each course can have many scheduled classes, and classes take place at venues.

## Course Catalog

### Browsing Courses

Navigate to **Courses** from the main navigation to access the full catalog. The page uses a sidebar-and-table layout: filters on the left, course listings on the right.

![Course catalog with sidebar filters](../screenshots/courses/courses-list.png)

The course list shows each course's name, status, delivery method, audience, topic, and platform. Active courses are displayed by default. Click any course row to expand an inline summary, or click the course name link to open its full detail page.

### Filtering and Searching

The sidebar provides several ways to narrow down the catalog:

- **Search** -- full-text search across course names, descriptions, topics, and keywords. When a search term is active, results can be sorted by **Relevance** (BM25 ranking) in addition to the standard sort options.
- **Status** -- Active, Inactive, or Requested. Most day-to-day work uses Active.
- **LearningHUB** -- filter to courses that are published to the LearningHUB website.
- **Delivery Method** -- Blended, Classroom, eLearning, Webinar, and others.
- **Audience** -- All Employees, Executive, People Leaders, Senior Leaders.
- **Topics** -- subject area categories managed via [Taxonomy](admin/taxonomy.md).
- **Partner** -- filter by the learning partner associated with the course.
- **Platform** -- filter by hosting platform (ELM, Moodle, etc.).

![Courses filtered by topic and delivery method](../screenshots/courses/courses-filtered.png)

Sorting options include **Recent First** (default, by last modification date), **Alphabetical**, and **Relevance** (when searching).

**Tip:** Combine filters to find exactly what you need. For example, select "eLearning" delivery method and "All Employees" audience to find self-paced courses available to the whole organization.

**Tip:** In the results table, Method, Topics, Audience, and Partner each link back to the same filtered view for that value — click a partner name or topic name in a row to narrow the list to that facet.

### Exporting the Filtered List

Above the courses table there are **Export CSV** and **Export Excel** buttons. Both exports honour the currently-applied search, filters, and sort order. The Excel file uses a formatted table with sortable/filterable header dropdowns so you can continue slicing the data in Excel. Columns exported: Course ID, Course Name, Method, Topics, Audience, Partner, and Status. CSV includes a UTF-8 BOM so Excel opens it cleanly.

### Viewing Course Details

Click a course name to open its full detail page. This shows all metadata associated with the course.

![Course detail page showing metadata and associated classes](../screenshots/courses/course-view.png)

The course detail page includes:

- **Course information** -- name, short name, status, description (with Markdown rendering), abstract, and prerequisites
- **Categorization** -- topic, audience, delivery method
![Delivery method, topic, and audience displayed as taxonomy widgets on a course page](../screenshots/courses/course-taxonomy-widgets.png)
- **Platform and partner** -- where the course is hosted and which partner delivers it
- **Associated people** -- instructors, developers, and other roles linked to the course
- **Scheduled classes** -- a list of all classes for this course, with dates, venues, and enrolment numbers
- **Change requests** -- any open or recent change requests filed against the course
- **Scheduling** -- scheduling configuration (who schedules, frequency, tech support rules, webinar platform) and terms containing this course. See [Class Scheduling](class-scheduling.md).
- **Development partners** -- organizations involved in building the course content
- **Launch button** -- links directly to the course registration page or content (when a launch URL is configured)

![Course sidebar action buttons](../screenshots/courses/course-sidebar-actions.png)

### Editing Courses

From the course detail page, click **Edit** to modify course information. The edit page provides form fields for all course metadata.

![Course edit form](../screenshots/courses/course-edit.png)

Editable fields include:

| Field | Description |
|-------|-------------|
| Course Name | Official title displayed everywhere |
| Course Short | Abbreviated name used in compact views |
| Status | Active, Inactive, or Requested |
| Description | Full description (supports Markdown) |
| Abstract | Brief summary for catalog listings |
| Prerequisites | Required prior learning |
| Topic | Subject area category |
| Audience | Target learners |
| Delivery Method | How the course is delivered |
| Platform | Where the course is hosted |
| Partner | Associated learning partner |
| Development Partners | Organizations that developed the content |
| Featured | Highlighted on the dashboard |
| LearningHUB | Whether the course is published to the HUB |
| Launch URL | Direct link to registration or content |
| Repository URL | GitHub repo for the course content |
| Publish course site | Publish the repo as a private/public [course site](course-repo-publishing.md) (enabled once a Repository URL is set) |

Changes are saved immediately and recorded in the [Audit Log](admin/audit-log.md).

> **Course sites:** when a course has a GitHub Repository URL, admins can publish
> its contents as a browsable course site (IDIR-protected or public) and sync it
> from the course detail page. See [Course Repo Publishing](course-repo-publishing.md).

### Requesting a New Course

Users can submit a request for a new course to be added to the catalog. Navigate to **Requests > Course Request** or use the direct link.

![Course request form](../screenshots/courses/course-request.png)

The request form captures the essential information needed to evaluate and set up a new course: name, description, delivery method, audience, topic, and any notes about the request. Submitted requests appear on the **Requested Courses** page and on the [Admin Dashboard](admin/dashboard.md).

### Requested Courses

Navigate to **Requested Courses** to see all courses with a status of "Requested". This page provides a focused view for reviewing and acting on course requests.

![Requested courses list](../screenshots/courses/requested-courses.png)

From this page, superadmins can open a requested course and either approve it (changing status to Active) or edit it to add missing details before activation.

## Class Management

### Upcoming Classes

Navigate to **Upcoming Classes** to see all scheduled course instances with future dates.

![Upcoming classes list](../screenshots/classes/upcoming-classes.png)

The list shows:

- Course name and class date
- Venue name and location
- Facilitator assignment
- Enrolment numbers (enrolled, waitlisted, pending)
- Class status

Use the search field to find classes by course name or venue. Filter by date range to focus on a specific period.

### Class Details

Click a class to view its full details.

![Class detail page with enrolment breakdown](../screenshots/classes/class-detail.png)

Each class record shows:

| Field | Description |
|-------|-------------|
| Class ID | Unique identifier from ELM |
| Course | Associated course (links to course detail) |
| Start/End Date | When the class runs |
| Venue | Training location (links to venue detail) |
| Facilitator | Lead instructor |
| Min/Max Enrollment | Capacity limits |
| Enrolled | Current enrolment count |
| Waitlisted | Overflow waitlist count |
| Pending Approval | Enrolments awaiting approval |
| Reserved | Reserved seats |
| Dropped | Dropped enrolments |

The enrolment breakdown is updated during [Data Sync](data-sync.md) from the ELM system.

### Bulk Inserting Class Dates

For courses that run on a regular schedule, use **Bulk Insert** to create multiple class dates at once rather than adding them one by one.

![Bulk insert class dates form](../screenshots/classes/class-bulk-insert.png)

To bulk insert class dates:

1. Select the course from the dropdown
2. Choose the venue
3. Assign a facilitator (optional)
4. Enter the class dates -- one date per line, or use the date picker to add multiple dates
5. Set capacity (min/max enrolment)
6. Submit to create all classes at once

This is accessible from the **Requests** page or directly at `/class-bulk-insert.php`.

## Venue Management

### Browsing Venues

Navigate to **Venues** to see all training locations in the system.

![Venues list](../screenshots/venues/venues-list.png)

Each venue record includes:

- **Name** and **address** (street, city, region)
- **Contact person** and **phone/email**
- **Cancellation policy**
- **Active status** -- inactive venues are hidden from class assignment dropdowns
- **Region** -- geographic region for filtering
- **Union status**

Click a venue name to see its full details and a list of all classes that have been held or are scheduled at that location.

### Venue and Class Relationship

Venues are linked to classes, not directly to courses. When creating or editing a class, you select the venue from a dropdown of active venues. The venue's contact information is displayed on the class detail page for quick reference.

## Calendar View

The **Calendar** tab on the classes page shows a month-view calendar with classes displayed as colored pills on their start dates. Navigate between months with the arrow buttons.

- **Green** pills are Active classes, **yellow** are Pending, **red** are Cancelled
- **Today** is highlighted in blue
- Each day shows up to 3 classes with a "+N more" overflow link
- Click any class to view its details

### iCalendar Subscriptions

Classes can be subscribed to as live internet calendars (iCal/ICS format) that auto-update in Outlook, Apple Calendar, Google Calendar, and other calendar apps. The feed URL is polled by the calendar app periodically so new and changed classes appear automatically.

Available feeds:

- **All classes** -- `classes-ical.php` (the firehose)
- **Per course** -- `classes-ical.php?course_id=88` (classes for a specific course)
- **Per team** -- `classes-ical.php?team=Operations` (classes for courses staffed by a team)

Each calendar event includes the course name, delivery method, enrollment numbers, venue/location, and a link back to the class detail page. Webinars are automatically labeled "Online (Webinar)".

The feeds are designed for subscription, not download -- calendar apps poll the URL to pick up changes as they happen. Because the application is behind authentication, users need to include credentials in the subscription URL. An in-app guide at `/documentation/ical-subscribe.php` walks users through the setup for each calendar app.

## Cross-References

- Course and class data is imported and updated via [Data Sync](data-sync.md)
- Course modifications are tracked through [Change Requests](change-requests.md)
- People associated with courses are managed in [People and Teams](people-and-teams.md)
- Course taxonomy (topics, audiences, delivery methods) is managed in [Taxonomy Management](admin/taxonomy.md)
- Dashboard metrics and enrolment charts are covered in [Analytics and Reports](analytics-and-reports.md)
