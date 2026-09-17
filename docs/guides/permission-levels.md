# Permission Levels

The application uses a three-tier role-based access control (RBAC) system. Permissions are stored as `role_level` on each person's profile.

## Tiers

| Level | Name | Description |
|-------|------|-------------|
| 0 | **User** | Any authenticated staff member. Can browse, search, view all content, edit own profile, submit course requests, add notes, and create resource reviews. |
| 1 | **Admin** | Operational management. Everything a User can do, plus: edit courses, classes, people profiles, taxonomy, teams, newsletters, email templates, links, function assignments, and view the audit log. Can approve/deny access requests, run data sync, and refresh people individually from the directory. |
| 2 | **Super** | System administration. Everything an Admin can do, plus: manage application settings (API credentials, CHES email), saved queries (direct SQL), partner management, batch people audits, and permission levels. Can grant/revoke Admin and Super access. |

## Visual Indicators

- **Header badge**: Super and Admin users see a neutral badge next to their name ("Super" or "Admin"); regular users see no badge.
- **People directory**: The sortable "Access" column shows role badges for each person.
- **Admin dropdown**: The Admin menu in the navigation bar is visible to Admins and Supers.

## Managing Permission Levels

Only Super users can change permission levels. Navigate to a person's profile, click **Edit Profile**, and use the **Permission Level** dropdown at the bottom of the form.

Permission changes take effect on the user's next request, including a form
submission from a page they already had open. LSApp checks the current account
record for each request, so demoted users cannot retain their previous access
through an existing session. They do not need to sign out and back in.

## What Each Level Can Access

### Admin-level pages (level 1+)
- Admin Dashboard (`admin.php`)
- Course Edit (`course_edit.php`)
- Class Edit (`class_edit.php`)
- Taxonomy Management (`taxonomy.php`)
- Team Management (`teams_admin.php`)
- Course Team Roles (`course_team_roles_admin.php`)
- Open Access Code Manager
- Audit Log (read-only)
- Link Manager
- Newsletter management (create, edit, send, import, templates)
- Email Templates
- Data Sync (course & enrolment sync)

### Super-level pages (level 2 only)
- Application Settings (API credentials, CHES email)
- Saved Queries (direct SQL execution)
- Partner management (create, approve, reject, edit, delete)
- Content Inventory approvals (any user can browse; deletion approvals are Super-only)
- Permission Level editing on profiles
- IDIR rename on profiles

## Related

- [People and Teams](people-and-teams.md) -- managing people profiles and team assignments
- [Admin Dashboard](admin/dashboard.md) -- the admin landing page
