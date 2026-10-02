# Courses

Courses are the core catalog records in LSApp. A course stores descriptive, taxonomy, ownership, publishing, and delivery information and can have many scheduled classes.

## Browsing Courses

Open **Courses > Catalog**. The page shows filters in a sidebar and course results in a table.

![Course catalog with sidebar filters](../screenshots/courses/courses-list.png)

Active courses appear by default. Each row shows the course name, status, delivery method, audience, topic, platform, and partner. Select a row for a summary or the course name for the full detail page.

## Filtering and Searching

Available filters include:

- full-text search across names, descriptions, topics, and keywords
- status
- LearningHUB publication
- delivery method
- audience
- topic
- learning partner
- platform

![Courses filtered by topic and delivery method](../screenshots/courses/courses-filtered.png)

Sort by recent modification, name, or search relevance. Method, topic, audience, and partner values in the results also link to their filtered catalog view.

## Exporting Courses

Use **Export CSV** or **Export Excel** above the table. Both exports use the current search, filters, and sort order. Excel output includes a formatted filterable table; CSV includes a UTF-8 BOM for Excel compatibility.

## Course Details

![Course detail page showing metadata and associated classes](../screenshots/courses/course-view.png)

The course page can include:

- name, status, description, abstract, prerequisites, and launch link
- topic, audience, delivery method, platform, and partner
- delivery model, repository, publishing, and legacy content information
- course-team roles and development partners
- scheduled classes and calendar
- scheduling configuration and terms
- surveys, resource reviews, notes, and change requests

The page is organized into sections along the top. Sections with more than one
view show a second, lighter row of links beneath them:

| Section | Views |
|---|---|
| **Course Info** | Key details, team, links, outcomes and notes |
| **Classes** | **Upcoming**, **Past**, **Calendar** — only for classroom, webinar and blended courses |
| **Feedback** | **Survey** (when the course has one) and **Reviews** |
| **Scheduling** | Tentative scheduling, when the feature is enabled |
| **Course Changes** | **Active**, **Completed**, **Timeline** |

Every view has its own address, so you can bookmark or share a link straight to,
for example, a course's past classes.

## Editing Courses

Admins can select **Edit** from the course page.

![Course edit form](../screenshots/courses/course-edit.png)

The editor covers identity and status, taxonomy, descriptions, enrolment defaults, LearningHUB behavior, delivery model, repository and course-site publishing, legacy content, open access, partners, and launch settings. ELM-managed fields are locked where the synchronization process is authoritative.

Changes are recorded in the [Audit Log](admin/audit-log.md).

For repository and publishing workflows, see:

- [Completion Models](completion-models.md)
- [Course Repo Scaffolding](course-repo-scaffolding.md)
- [Course Repo Publishing](course-repo-publishing.md)
- [Open Access](open-access.md)

## Requesting a Course

Use the course request form to propose a new catalog entry.

![Course request form](../screenshots/courses/course-request.png)

The form collects the course name, description, delivery method, audience, topic, and request notes. Submitted requests appear in **Requested Courses**, the [Curriculum Manager](curriculum-manager.md), and the [Admin Dashboard](admin/dashboard.md).

![Requested courses list](../screenshots/courses/requested-courses.png)

Admins can review the request, fill in missing details, and change its status when it is ready to proceed.

## Related

- [Request a New Course](request-new-course.md)
- [Classes](classes.md)
- [Calendar and iCalendar Subscriptions](calendar.md)
- [Course Team Roles](course-team-roles.md)
- [Change Requests](change-requests.md)
- [Data Sync](data-sync.md)
- [Taxonomy Management](admin/taxonomy.md)
