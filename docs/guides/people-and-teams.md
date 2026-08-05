# People and Teams

This guide covers the people directory, person profiles, profile photos, teams, branch mapping, sub-team preservation, and organizational functions. People are the staff and instructors who deliver, develop, and manage courses.

## People Directory

### Browsing the Directory

Navigate to **People** from the main navigation to see all staff and instructors.

![People directory with search and filters](../screenshots/people/people-list.png)

The directory uses the standard sidebar-and-table layout. The table shows each person's name, title, team (linked — branch teams open the filtered Teams view; "Internal" and "External" render as plain text), account status, when they last signed in, and access level. The **Account** column shows the account state (Active / Inactive / On Hold / Requested) plus contractor and audit flags. The **Last signed in** column shows either the date, a "6+ months ago" warning badge for dormant accounts, or a "never" badge for people who have never loaded the app — this is deliberately a separate column from Account so the two concepts don't collide.

### Search and Filter

The sidebar provides:

- **Search** -- search by name or IDIR
- **Team** -- filter by team assignment (Operations, Leaders, Governance, etc.)
- **Status** -- Active or Inactive

### Access Requests

When new users complete the onboarding flow, their pending access requests appear as a card above the people table. Admins and Supers can:

- **Approve** -- creates their account and profile
- **Deny** -- records the denial with a reason

Corporate Learning staff are auto-approved during onboarding and do not appear here.

### Access Column and Role Levels

The people table includes a sortable **Access** column showing each person's permission level:

- **User** (level 0) -- default for all authenticated staff
- **Admin** (level 1) -- operational management privileges (courses, classes, people, taxonomy, teams, partners, newsletters, email templates, links, audit log)
- **Super** (level 2) -- system administration (settings, sync, content inventory, saved queries, role assignment)

The column is sortable, so you can quickly find all admins or supers. The header bar also shows a coloured badge next to the logged-in user's name: red for Super, amber for Admin, no badge for User.

To change a person's access level, open their profile, click **Edit**, and set the **Access Level** dropdown. Only Super users can change permission levels.

### Batch Audit

Supers see an **Audit Batch** button in the page header (it renders for Admins too, but the batch only runs for Supers). Clicking it runs a rate-limited batch of the people audit from the browser, checking a batch of people against the PSA demographic API and reporting how many records were updated, unchanged, or flagged. See [Application Settings](admin/settings.md) for more on audit configuration.

## Person Profiles

### Viewing a Person

Click a name in the directory to open their full profile.

![Person profile page with details and associated courses](../screenshots/people/person-view.png)

The profile page shows:

- **Profile photo** (or coloured initials avatar) -- the colour is consistent per person
- **Name, preferred name, and pronouns**
- **Job title and classification** (from the demographic API)
- **Team assignment** and organizational hierarchy (program, division, branch)
- **Email and phone**
- **IDIR** (shown to any authenticated viewer) and **GUID** (shown to Admins and up)
- **Associated courses** -- courses where this person is listed as instructor, developer, or other role
- **Associated classes** -- upcoming and recent classes
- **Open change requests** -- change requests assigned to this person
- **Access level** -- User, Admin, or Super (badge displayed for Admin and Super)
- **Last verified date** -- when their profile was last checked against the demographic API
- **Audit flag** -- if the person was not found in the API, a warning badge is displayed

### Refreshing a Profile

On any person's profile page, click **Refresh from Directory** to query the demographic API and update their name, email, title, branch, and team assignment. This is available to all authenticated users, not just superadmins.

If the person is not found in the API, their profile is flagged with a `not_found` warning. The flag is automatically cleared if a subsequent refresh finds them.

### Editing a Person

Click **Edit** on the profile page to modify a person's information.

![Person edit form with profile fields](../screenshots/people/person-edit.png)

Editable fields include:

- **Preferred name** -- this is never overwritten by the audit process
- **Pronouns**
- **Phone** and **email** (though these are also updated by audit)
- **Status** -- Active or Inactive
- **Access Level** -- User, Admin, or Super (visible and editable by Super users only; replaces the old Super user checkbox)
- **Team assignment** -- can be changed manually, though the audit process may reassign it based on branch data
- **Profile photo** -- upload, crop, or remove (see below)
- **Email notifications** -- choose between receiving internal notifications as they happen (default) or receiving one end-of-day digest. Only internal FYI templates that admins have flagged as digest-eligible are ever deferred; confirmations and action-required emails always send immediately. The configured send time is app-wide and lives in **Settings > Daily Digest**. See [Auto Email System](auto-email-system.md) for routing details.

### Renaming an IDIR

Superadmins only. When the directory changes a person's IDIR (rare but it happens), the **Rename IDIR** panel at the bottom of the edit page applies the rename across the application in one transaction:

- `people.IDIR` is updated by surrogate `id`
- `partner_contacts.idir` is updated for rows linked by `person_id`. Course and class person references are now `*_person_id` FKs, so they are rename-immune — no `courses` or `classes` update is needed
- An audit row (`action = rename_idir`) is written with the old and new values
- Audit history (`audit_log.actor` and similar historical attribution columns) is intentionally **not** rewritten — past actions remain attributed to the IDIR that performed them

You must check the confirmation box and the new IDIR must be unique (case-insensitive) and use only letters, digits, dot, underscore, or hyphen. The page redirects to the new IDIR's edit URL on success.

### Profile Photos

People can upload a profile photo from the edit page. The upload process:

1. Select a JPEG, PNG, or WebP image (maximum 5 MB)
2. A crop UI appears -- drag to reposition the image, scroll or use the slider to zoom in/out
3. The visible square area becomes the cropped photo
4. On save, the photo is automatically resized to 420 x 420 pixels and converted to JPEG

Profile photos appear in several places:

- **Person profile page** -- 120px display
- **Navigation bar** -- 24px avatar for the logged-in user
- **Team cards** on the dashboard and teams page -- small avatars in a grid
- **Anywhere the person's avatar is shown** throughout the application

People without a photo get a coloured circle with their initials. The colour is deterministic -- the same person always gets the same colour.

To remove a photo, check "Remove current photo" on the edit page and save.

## Adding a Person

Admins can create a person record directly at **person_add.php** (linked from the People area). Enter the IDIR and any details you know — if the person exists in the government directory, a lookup pre-fills the blanks (name, email, title, branch). The form is the record: what you save is what the profile shows, and the nightly people audit keeps directory-sourced fields current afterwards.

## Teams

### Viewing Teams

Navigate to **Teams** to see all teams and their members.

![Teams page showing team cards with member avatars](../screenshots/teams/teams.png)

Each team card shows:

- Team name and description
- Member count
- A grid of profile avatars (photos or initials)
- Hovering an avatar shows the person's name and job title
- Directors get a green badge with their director title, plus featured placement

Click a team card to see its full member list.

### Branch Mapping

Teams are mapped to `level3_branch` values from the PSA demographic API. This mapping allows the system to automatically assign people to teams during onboarding and audits.

| Team | Display Name | API Branch Value |
|------|-------------|-----------------|
| Operations | Operations & Technology | Corp Learning - Ops & Tech |
| Employees | Corp Learning All Employees | Corp Learning - All EEs |
| Leaders | Corp Learning People Leaders | Corp Learning - People Leaders |
| Governance | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |
| Coaching | Coaching Services | *(sub-team of Leaders)* |
| LeadershipDev | Leadership Development | *(sub-team of Leaders)* |

When the demographic API reports a person's `level3_branch`, the system looks up the matching team and assigns the person accordingly.

### Sub-Team Preservation

Coaching and LeadershipDev are child teams of Leaders (via the `parent_team_id` relationship). In the demographic API, staff in these sub-teams all appear as `level3_branch = "Corp Learning - People Leaders"` -- the same value as the parent Leaders team.

When the system audits a person and the API reports "Corp Learning - People Leaders", it checks whether the person is already assigned to Coaching or LeadershipDev. If so, their sub-team assignment is preserved. If not (or if they are on a different team), they are assigned to the parent Leaders team.

This means:

- **Sub-team assignments must be set manually** by an administrator
- The audit process will **never overwrite** a sub-team assignment with the parent team
- New people or those transferring from other teams get assigned to Leaders, not a sub-team
- A person on Coaching whose branch changes to something other than "Corp Learning - People Leaders" will be moved to the new matching team

### Managing Teams (Admin)

Navigate to **Admin > Manage Teams** to manage team definitions.

![Teams admin page for creating and editing teams](../screenshots/teams/teams-admin.png)

From this page, admins can:

- **View** all teams with their member counts
- **Add** a new team with name, description, branch mapping, and parent team
- **Edit** existing team details including the `level3_branch` mapping
- **Delete** teams (only if they have no members)
- **Reassign** people between teams
- **Configure parent team relationships** for sub-team preservation

## Organizational Functions

### Function Map

The function map at `/function-map.php` assigns people to operational roles independent of team membership. Functions represent responsibilities like "Sync coordinator", "Facilities contact", or "Communications lead".

![Function map showing categories and assigned people](../screenshots/teams/function-map.png)

Functions are grouped by category in the sidebar. Each function can have multiple people assigned. This is distinct from team membership -- a person on the Operations team might also be assigned to a Communications function.

### Working with Functions

- Browse functions by category using the sidebar
- Click a function to see who is assigned
- **Assign people** using the IDIR lookup field
- **Remove assignments** by clicking the remove button next to a person's name
- **Create, edit, and delete** function definitions (admin only)

### Related Documentation

A function can point at one or more documentation pages, so anyone viewing it can find the docs that govern its work. Each selected function shows a **Related Documentation** list; admins link pages with a searchable picker (type to filter the docs mirror, then Add) and unlink them with the ✕. Linking is admin-only, and if a linked page is later renamed the link follows it.

### Functions and Email Routing

Functions are used for role-based email notifications. When an event triggers an email (such as a new partner request), the system can route the notification to everyone assigned to a specific function rather than to named individuals. This means email routing updates automatically when function assignments change. See [Auto Email System](auto-email-system.md) for more on how email templates use function groups.

## People Audit

The people audit system periodically checks people records against the PSA employee directory to keep profiles current. It updates name, email, title, branch, and team assignment, and flags records that are no longer found in the directory.

### What Gets Updated

| Field | Source |
|-------|--------|
| Name | API `name` field (formatted from "Last,First" to "First Last") |
| Email | The API's `email` field (falls back to constructing `First.Last@gov.bc.ca` from the name only when the record has no email) |
| Title | API `position_title` |
| Branch | API `level3_branch` (stored on people record) |
| Team (Role) | Resolved from branch via team mapping |

The `preferred_name` field is never touched by the audit -- it is user-managed.

### Running an Audit

There are three ways to trigger an audit:

1. **Scheduled (CLI)** -- designed for daily cron. Each run processes 10 people with 1.5-second delays between API calls. At this rate, a team of 300 people is fully audited every 30 days.
2. **Batch Audit (UI)** -- the button on the People page, available to superadmins.
3. **Single Person Refresh (UI)** -- the "Refresh from Directory" button on any person's profile, available to all authenticated users.

### Flagging

People not found in the API are flagged with `not_found`. The flag is automatically cleared if the API returns data on a subsequent audit. Flagged records appear with a warning badge on the person's profile and in the People directory.

## Cross-References

- Team membership is displayed on the [Dashboard](dashboard.md)
- People are linked to courses on the [Course Detail](courses.md) page
- The demographic API is configured in [Application Settings](admin/settings.md)
- Newsletter subscriber audit (a related but separate process) is covered in [Newsletter Emailer](newsletter-emailer.md)
