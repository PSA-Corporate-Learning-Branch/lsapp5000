# Administrator Guide

This guide covers using the Course Management System to manage courses, classes, venues, and staff.

## Getting Started

### Logging In

The application uses Windows Authentication (IDIR). You are automatically logged in based on your network credentials.

If your account does not exist in the system yet, you will be directed to an onboarding page where you can request access. Corporate Learning staff are auto-approved; others submit a request for review. See [Onboarding](guides/admin/onboarding.md) for details.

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
| [Admin Dashboard](guides/admin/dashboard.md) | Admin dashboard, requested classes, pending changes |
| [Application Settings](guides/admin/settings.md) | Demographic API and CHES email configuration |
| [Taxonomy Management](guides/admin/taxonomy.md) | Topics, audiences, delivery methods, platforms |
| [Audit Log](guides/admin/audit-log.md) | Automatic change tracking and audit trail |
| [Saved Queries](guides/admin/saved-queries.md) | SQL query editor, CSV export, newsletter attachments |
| [Global Search](guides/admin/search.md) | Full-text search across courses, people, and classes |
| [Onboarding](guides/admin/onboarding.md) | New user onboarding and access requests |
| [Permission Levels](guides/permission-levels.md) | User, Admin, and Super access tiers |
| [Analytics and Reports](guides/analytics-and-reports.md) | Dashboard, presentation analytics, Kepler, Snowplow |

## Permission Levels

The system uses three permission tiers to control access to administrative features.

| Level | Label | What It Can Do |
|-------|-------|---------------|
| 0 -- User | *(no badge)* | Browse courses, classes, people. Create resource reviews. Submit course requests. View own data. |
| 1 -- Admin | Admin (amber badge) | Everything a User can do, plus: edit courses, classes, and people; manage taxonomy, teams, partners, newsletters, email templates, and footer links; approve/deny access requests; view the audit log. |
| 2 -- Super | Super (red badge) | Everything an Admin can do, plus: access Settings, Sync, Content Inventory, and Saved Queries; assign permission levels to other users; run destructive database operations. |

### How to Assign Permission Levels

Only Super users can change permission levels.

1. Navigate to **People** and find the person
2. Click their name to open their profile, then click **Edit**
3. Set the **Access Level** dropdown to User, Admin, or Super
4. Save

The header displays a coloured badge next to the user's name indicating their current level. The People directory includes a sortable **Access** column showing each person's tier.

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
