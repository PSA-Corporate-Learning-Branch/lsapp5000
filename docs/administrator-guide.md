# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials.

If your account does not exist in the system yet, you will be directed to an onboarding page where you can request access. Corporate Learning staff are auto-approved; others submit a request for review. See [Admin & Settings](guides/admin-and-settings.md#onboarding-and-access-requests) for details.

### Dashboard

![Dashboard](screenshots/dashboard.png)

The dashboard provides an overview of the branch: team cards with member avatars, upcoming and recent classes with a 12-month enrolment chart, course counts with topic breakdowns, and partner/platform summaries. A global search bar finds courses, people, and classes.

## Guide Pages

| Guide | What It Covers |
|-------|---------------|
| [Courses and Classes](guides/courses-and-classes.md) | Course catalog, filtering, editing, class scheduling, bulk insert, venues |
| [People and Teams](guides/people-and-teams.md) | People directory, profiles, photos, teams, branch mapping, functions |
| [Change Requests](guides/change-requests.md) | Course modification workflow, comments, files, timeline |
| [Data Sync](guides/data-sync.md) | ELM course sync, enrolment sync, feed publishing |
| [Auto Email System](guides/auto-email-system.md) | Automatic email notifications, templates, function-based routing |
| [Newsletter Emailer](guides/newsletter-emailer.md) | Newsletter campaigns, subscriber management, subscriber audit |
| [Resource Reviews](guides/resource-reviews.md) | BCPS learning principle alignment reviews |
| [Admin and Settings](guides/admin-and-settings.md) | Settings, taxonomy, audit log, saved queries, onboarding |
| [Analytics and Reports](guides/analytics-and-reports.md) | Dashboard, presentation analytics, Kepler, Snowplow |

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
Text pasted from Microsoft Word or Outlook is automatically cleaned when saved. The system normalizes smart quotes to straight quotes, em dashes to hyphens, and removes invisible characters. Just paste and save as normal.

### Data Sync Issues
- Verify file format matches expected structure
- Check for encoding issues (use UTF-8)
- Review error logs in sync history

## Getting Help

For technical issues or access requests, contact:
- Your system administrator
- Submit a change request through the application
- Check the sync logs for data-related issues
