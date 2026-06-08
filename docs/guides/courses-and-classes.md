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

Classes can be subscribed to as live internet calendars (iCal/ICS) that auto-update in Outlook, Apple Calendar, Google Calendar, and other calendar apps. The calendar app polls the feed URL periodically, so new and changed classes appear automatically.

Subscriptions are protected by a **per-user, revocable token** -- never an IDIR or network password. Each user creates and manages their own subscription links from the in-app manager at `/documentation/ical-subscribe.php` (linked from the Classes calendar tab and from each course page). Links can be revoked individually at any time without affecting anyone else's, and tokens carry a rolling 12-month expiry.

Feed scopes (the scope is baked into the token, so the URL carries only the opaque token):

- **All upcoming classes** -- the firehose
- **Per course** -- classes for a specific course
- **Per team** -- classes for courses staffed by a team

Each event includes the course name, delivery method, venue/city, and a link back to the class detail page; webinars are labelled "Online (Webinar)". The feed is deliberately minimal -- **no** enrolment numbers, item codes, street addresses, or attendee names.

**Event times.** A class with a start and end time appears as a **timed** event, converted from Vancouver local time to UTC so it lands correctly regardless of the subscriber's own timezone; a multi-day class becomes **one timed event per day** (the single stored start/end pair applies to each day). A class with no usable time falls back to an **all-day** event spanning its dates. The legacy `start_time`/`end_time` columns are free-text (`"9:00"`, `"10:00AM"`, and afternoon values written as low 24h like `"04:30"` meaning 16:30); they were normalized once to 24-hour `HH:MM` by `tools/migrate_normalize_class_times.php`, and the feed also normalizes defensively at read time via `parseClassTime()` (`includes/helpers.php`) so a messy value can never reach the calendar.

**How it works.** A publisher (`includes/ical_publish_service.php`, run by the `ical_publish` scheduler task every 5 minutes, and again the moment a token is created or revoked) rebuilds a single self-contained artifact -- `feed-data.json` -- from the live `calendar_tokens` table and current class data, and writes it atomically into the **storage publish directory** (`ICAL_PUBLISH_DIR`). The public endpoint `ical/feed.php` on the unauthenticated NonSSO host reads **only that file**: it hashes the presented token, looks it up, and streams the matching pre-built scope body. It loads no application code, opens **no database**, and writes nothing. A revoked / expired / departed-person token simply isn't in the next rebuilt artifact (a uniform `404`); calendar apps keep showing already-downloaded events until their next refresh. Feed generation lives in `includes/ical_service.php`; token issue/revoke/list in `includes/calendar_token_service.php`.

Because the artifact is rebuilt wholesale on every publish, there is **nothing to prune** -- there are no per-token or per-scope files that can be orphaned, and a revoked token cannot outlive its next publish.

> **History:** This replaced an earlier design where the only feed (`classes-ical.php`) sat behind IIS Windows authentication and users were told to embed `IDIR:password@host` in the subscription URL -- disclosing a reusable network credential (security finding LSA-01). That endpoint and that guidance have been removed.

#### Calendar feed deployment (admin)

Deployment follows the same model as [course-repo publishing](course-repo-publishing.md) and open access: **the lsapp5000 side publishes into a storage directory, and the NonSSO host junctions to that directory** -- never to the app code tree. The public side reads **files only**: no database access, no write access anywhere.

The one difference from open access (whose published `.php` files are self-contained and self-gating) is that this feed publishes a tiny reader (`feed.php`) plus a data file (`feed-data.json`) that must **not** be directly downloadable -- so the publish dir's `web.config` blocks `feed-data.json` over HTTP while `feed.php` still reads it from the filesystem.

1. **Create the publish directory** in storage (e.g. `E:\WebSites\lsapp-data\ical\`) and set `ICAL_PUBLISH_DIR` to it (env var or `config.local.php`). It defaults to `<STORAGE_DIR>/ical-publish` in dev.
2. **Deploy the static served files once** into that directory -- copy the repo's `ical/{feed.php, index.php, web.config}` into `ICAL_PUBLISH_DIR` (these are reserved files, analogous to open access's `index.php`/`web.config`; the publisher never overwrites them).
3. **Junction** the NonSSO web root at that publish directory (run as administrator):
   ```
   mklink /J E:\WebSites\NonSSOLearning\ical E:\WebSites\lsapp-data\ical
   ```
4. **Grant the NonSSO app-pool identity NTFS `Read`** on the publish directory (read-only is sufficient -- the public side never writes and never touches the database):
   ```
   icacls "E:\WebSites\lsapp-data\ical" /grant "IIS AppPool\NonSSO:(OI)(CI)(R)"
   ```
5. **Set `ICAL_PUBLIC_URL`** on the **intranet app** (e.g. `https://learn.bcpublicservice.gov.bc.ca/ical`) -- used to build the subscription links shown to users.
6. **Run the migration** (`php tools/migrate_calendar_tokens.php`) to create `calendar_tokens` and its triggers. The `ical_publish` scheduled task then keeps `feed-data.json` fresh (and token create/revoke republishes immediately).

> **The data file must stay un-downloadable.** `feed-data.json` holds every scope's body, so serving it directly would bypass the token gate. The shipped `web.config` blocks it (IIS request filtering) and disables directory browsing. For defence-in-depth you may instead place `feed-data.json` in a **separate, non-junctioned** storage subdirectory and point `ICAL_PUBLISH_DIR` there -- then the data file is never under any web root at all. Either way, the database is never reachable from the public side.

## Cross-References

- Course and class data is imported and updated via [Data Sync](data-sync.md)
- Course modifications are tracked through [Change Requests](change-requests.md)
- People associated with courses are managed in [People and Teams](people-and-teams.md)
- Course taxonomy (topics, audiences, delivery methods) is managed in [Taxonomy Management](admin/taxonomy.md)
- Dashboard metrics and enrolment charts are covered in [Analytics and Reports](analytics-and-reports.md)
