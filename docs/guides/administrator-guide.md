# Administrator Guide

This is the starting point for operating LSApp as an internal admin or superuser. It is intentionally broad: use it to understand what areas exist, who can access them, and which guide to open next for a specific task.

## What LSApp Covers

LSApp is not just a course catalog. It includes:

- course and class management
- people, teams, and function assignments
- course request and change-request workflows
- partner and development partner management
- event-driven email notifications and newsletter campaigns
- data sync from ELM/PeopleSoft
- content inventory and cleanup tooling
- surveys, saved queries, and documentation search
- operational settings, scheduler control, and backup monitoring

## Access Levels

See [Permission Levels](permission-levels.md) for the full breakdown. At a high level:

- **User** — browse and use most day-to-day tools
- **Admin** — manage operational content and workflows
- **Super** — manage settings, sync, content inventory, saved queries, and elevated system tools

## Main Navigation Map

The application is organized around the main navigation.

### Learn

- **Course Catalog** — browse and edit courses
- **Course Changes** — create and track change requests
- **Course Team Roles** — review role assignments by course
- **Classes** — upcoming and historical class records

Start with:

- [Courses and Classes](courses-and-classes.md)
- [Change Requests](change-requests.md)
- [Class Scheduling](class-scheduling.md)

### Colleagues

- **All People** — directory, profiles, access levels, audits
- **CLB Teams** — team cards and team membership
- **Corporate Partners** — partner approvals and partner records
- **Development Partners** — organizations involved in building course content
- **Leave Calendar** — team leave visibility and flex schedules

Start with:

- [People and Teams](people-and-teams.md)
- [Partners](partners.md)
- [Development Partners](development-partners.md)
- [Leave Calendar](leave-calendar.md)

### More

- **Functions** — functional assignments used for routing and operational responsibilities
- **Emailer** — newsletter and one-off campaign system
- **Resource Reviews** — learning resource review workflow
- **Taxonomy** — topics, audiences, delivery methods, platforms
- **Venues** — class venue records
- **Documentation** — searchable GitHub-synced docs browser

Start with:

- [People and Teams](people-and-teams.md)
- [Newsletter Emailer](newsletter-emailer.md)
- [Resource Reviews](resource-reviews.md)
- [Documentation Hub](documentation-hub.md)

### Admin Menu

Admins and supers see a separate Admin menu with operational tools:

- **LST Dashboard**
- **Manage Teams**
- **Course Team Roles**
- **Synchronize**
- **Open Access Code Manager**
- **Email Templates**
- **Audit Log**
- **Content Inventory**
- **Saved Queries**
- **Link Manager**
- **Settings**

Start with:

- [Admin and Settings](admin-and-settings.md)
- [Data Sync](data-sync.md)
- [Open Access](open-access.md)
- [Content Inventory](content-inventory.md)
- [Surveys](surveys.md)
- [Link Manager](link-manager.md)

## Common Admin Tasks

### People and access

- Approve or deny access requests
- Refresh people from the directory
- Assign Admin or Super access
- Maintain team and function assignments

Docs:

- [People and Teams](people-and-teams.md)
- [Onboarding](admin/onboarding.md)
- [Permission Levels](permission-levels.md)

### Course operations

- Edit course metadata
- Manage classes and venues
- Handle new course requests
- Process course change requests

Docs:

- [Courses and Classes](courses-and-classes.md)
- [Change Requests](change-requests.md)
- [Class Scheduling](class-scheduling.md)

### Partner and publication management

- Approve learning partners
- Maintain development partner records
- Manage public open-access links

Docs:

- [Partners](partners.md)
- [Development Partners](development-partners.md)
- [Open Access](open-access.md)

### Communications

- Manage event-triggered email templates
- Send newsletter or one-off campaigns
- Review notification logs

Docs:

- [Auto Email System](auto-email-system.md)
- [Newsletter Emailer](newsletter-emailer.md)

### Operations and reporting

- Run or monitor scheduler tasks
- Review backup status
- Run sync jobs
- Use saved queries
- Review content inventory cleanup queues

Docs:

- [Admin and Settings](admin-and-settings.md)
- [Data Sync](data-sync.md)
- [Saved Queries](admin/saved-queries.md)
- [Content Inventory](content-inventory.md)
- [Analytics and Reports](analytics-and-reports.md)

## Recommended Reading Path

For a new admin:

1. Read [Permission Levels](permission-levels.md)
2. Read [People and Teams](people-and-teams.md)
3. Read [Courses and Classes](courses-and-classes.md)
4. Read [Change Requests](change-requests.md)
5. Read [Admin and Settings](admin-and-settings.md)

For a new superuser:

1. Read [Administrator Guide](administrator-guide.md)
2. Read [Admin and Settings](admin-and-settings.md)
3. Read [Data Sync](data-sync.md)
4. Read [Content Inventory](content-inventory.md)
5. Read [Application Settings](admin/settings.md)

## Troubleshooting

### I cannot find a page someone mentioned

Check:

- your access level
- whether the page is in the main nav or Admin menu
- whether the feature lives in a sub-app such as `newsletters/`, `resource-review/`, `surveys/`, or `content-inventory/`

### I am not sure whether a doc is a guide or reference

- use a **guide** when you want to do a task in the UI
- use a **reference** when you need implementation or schema detail

### I need the system map, not a how-to

Open:

- [Subsystem Inventory](../reference/subsystem-inventory.md)
- [Scheduled Tasks](../reference/scheduled-tasks.md)
- [API Reference](../reference/api.md)
- [Database Schema](../reference/schema.md)

## Related

- [Documentation Index](../README.md)
- [Admin and Settings](admin-and-settings.md)
- [Subsystem Inventory](../reference/subsystem-inventory.md)
