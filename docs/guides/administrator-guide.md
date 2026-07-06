# Administrator Guide

Use this guide to find LSApp features, understand access levels, and open the right task guide.

## What LSApp Covers

- courses, completion models, repositories, and publishing.
- curriculum health, course requests, changes, and resource reviews.
- classes, venues, scheduling, and calendar feeds.
- people, teams, functions, partners, and leave.
- ELM/PeopleSoft and LearningHUB synchronization.
- email notifications, daily digests, and newsletters.
- surveys, saved queries, search, and analytics.
- content inventory, documentation, and page feedback.
- settings, scheduled tasks, backups, audit logs, and API access.

## Access Levels

- **User**: uses most day-to-day tools
- **Admin**: manages operational records and workflows
- **Super**: manages integrations, saved queries, scheduler settings, backups, and other elevated tools

See [Permission Levels](permission-levels.md) for the detailed permission matrix.

## Navigation

### Dashboard

The branch dashboard combines upcoming classes, leave, people and team summaries, course categorization, partner information, and operational links.

### Classes

Browse upcoming or past classes and use the calendar view. Class records include course, venue, dates, facilitators, enrolment, status, and completion details.

See [Classes](classes.md), [Calendar and iCalendar Subscriptions](calendar.md), and [Class Scheduling](class-scheduling.md).

### Courses

- **Catalog**: browse, filter, export, view, and edit courses
- **Curriculum Manager**: review catalog gaps and operational workload; admin-only
- **Surveys**: configure CHEFS forms, sync responses, and view reports
- **Course Team Roles**: review role assignments and coverage
- **Change Requests**: create and process governed course changes
- **Change Request Guidance**: review current workflow instructions

See [Courses](courses.md), [Curriculum Manager](curriculum-manager.md), [Surveys](surveys.md), [Course Team Roles](course-team-roles.md), and [Change Requests](change-requests.md).

### Colleagues

- **All People**: directory, profiles, access, and demographic audits
- **CLB Teams**: team membership and branch mapping
- **Corporate Partners**: partner requests, records, contacts, and courses
- **Development Partners**: organizations involved in course development

See [People and Teams](people-and-teams.md), [Partners](partners.md), and [Development Partners](development-partners.md).

### More

- **Documentation**: search, read, create, and edit GitHub-backed documentation
- **Content Inventory**: inspect production content, duplicates, folders, and cleanup queues
- **Functions**: maintain operational responsibility assignments
- **Emailer**: manage newsletters and campaigns
- **Page Feedback**: triage pinned feedback and GitHub-synced issues
- **Resource Reviews**: assess learning resources against BCPS principles
- **Taxonomy**: manage topics, audiences, delivery methods, and platforms
- **Completion Models**: manage how courses are completed and repository templates
- **Venues**: maintain class locations

See [Documentation Hub](documentation-hub.md), [Content Inventory](content-inventory.md), [Newsletter Emailer](newsletter-emailer.md), [Page Feedback](page-feedback.md), [Resource Reviews](resource-reviews.md), and [Completion Models](completion-models.md).

### Admin

Admins can access the LST dashboard, team administration, course-team role definitions, synchronization, open-access codes, the audit log, and the link manager. Superusers also see Saved Queries and Settings.

See [Admin and Settings](admin-and-settings.md), [Data Sync](data-sync.md), [Open Access](open-access.md), [Audit Log](admin/audit-log.md), [Saved Queries](admin/saved-queries.md), and [Application Settings](admin/settings.md).

### Search

Global search covers courses, people, and classes. See [Global Search](admin/search.md).

## Common Tasks

| Task | Guide |
|------|-------|
| Approve access or change a permission level | [Onboarding](admin/onboarding.md), [Permission Levels](permission-levels.md) |
| Refresh people or maintain teams and functions | [People and Teams](people-and-teams.md) |
| Review curriculum gaps and workload | [Curriculum Manager](curriculum-manager.md) |
| Edit, publish, or scaffold a course | [Courses](courses.md), [Course Repo Publishing](course-repo-publishing.md), [Course Repo Scaffolding](course-repo-scaffolding.md) |
| Process course requests or changes | [Courses](courses.md), [Change Requests](change-requests.md) |
| Manage partners or public access | [Partners](partners.md), [Development Partners](development-partners.md), [Open Access](open-access.md) |
| Configure notifications or send a campaign | [Auto Email System](auto-email-system.md), [Newsletter Emailer](newsletter-emailer.md) |
| Run sync, reports, or cleanup operations | [Data Sync](data-sync.md), [Saved Queries](admin/saved-queries.md), [Content Inventory](content-inventory.md) |
| Review scheduler or backup health | [Application Settings](admin/settings.md), [Scheduled Tasks](../reference/scheduled-tasks.md) |

## Troubleshooting

**A page is missing:** Check your access level. Page Feedback also depends on its feature setting, and some operational tools are admin- or super-only.

**You need a task walkthrough:** Use a guide under `docs/guides/`.

**You need schema or implementation detail:** Use the [Subsystem Inventory](../reference/subsystem-inventory.md), [API Reference](../reference/api.md), or [Database Schema](../reference/schema.md).

## Related

- [Documentation Index](../README.md)
- [Admin and Settings](admin-and-settings.md)
- [Subsystem Inventory](../reference/subsystem-inventory.md)
