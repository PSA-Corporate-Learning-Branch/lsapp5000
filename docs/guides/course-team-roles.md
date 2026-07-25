# Course Team Roles

This guide covers the **Course Team** — the people responsible for a given course — and the **role catalog** that defines what those responsibilities are. Course team roles answer "who owns this course?", "who develops it?", "who delivers it?", and "who schedules it?" for every active course in the catalog.

It is distinct from the [People and Teams](people-and-teams.md) guide, which covers the branch-wide directory and organizational teams. A person belongs to one branch team but can sit on the course team of any number of courses, in any number of role types.

## Concepts

There are two related tables that together describe course teams:

- **`course_team_roles`** — the catalog of role types (Course Steward, Developer, Facilitator, etc.). Each row has a name, description, **importance**, and a sort order. Editing this catalog is an admin task and changes the menu of roles available everywhere.
- **`courses_people`** — assignments of a specific person to a specific role on a specific course. The same person can hold multiple roles on the same course, and the same role can be held by multiple people. Soft-removal (`ended_at`) preserves history.

A "course team member" is a row in `courses_people` — a person + a role + a start date. The role string is the human-readable name from the catalog (e.g. `"Course Steward"`), so renaming a role updates every assignment that referenced it.

### Role importance

Each role in the catalog is marked with one of three importance levels:

| Importance | What it means | Surfaces as |
|---|---|---|
| **Required** | Every active course should have at least one person in this role. Missing → red warning on the course page. | Steward and Developer warnings on `course.php` |
| **Recommended** | Strongly suggested for most courses but not enforced. | A `*` next to the role name in the add-member dropdown is reserved for required; recommended roles surface only as the catalog ordering. |
| **Optional** | Nice-to-have, used when relevant. | No alerts. |

Importance only drives **warnings and ordering** — it does not block creating a course without the role, and it does not prevent assigning anyone to any role. The system trusts admins to assign appropriately.

## The seeded role catalog

Out of the box, the catalog contains seven roles. The defaults represent the Corporate Learning Branch's working model and are a reasonable starting point for any organization that maintains a course catalog.

| # | Role | Importance | Purpose |
|---|------|------------|---------|
| 1 | **Course Steward** | Required | Primary point of accountability. Ensures the course remains current, relevant, and aligned with organizational goals. |
| 2 | **Developer** | Required | Designs, builds, and maintains course content. Owns instructional design, media development, and content updates. |
| 3 | **Facilitator** | Recommended | Delivers the course in classroom or virtual settings. Leads discussions, activities, and group exercises. |
| 4 | **Instructor** | Recommended | Subject-matter teacher for instructor-led courses. Provides expertise and direct instruction. |
| 5 | **Subject Matter Expert** | Optional | Provides specialized knowledge to inform content. Reviews materials for accuracy and relevance. |
| 6 | **Program Lead** | Optional | Oversees a program of related courses. Coordinates across multiple courses and stakeholders. |
| 7 | **Scheduler** | Recommended | Owns the scheduling process for a course (term planning, session placement, facilitator coordination). |

Required roles are also given a hard-coded warning treatment on the course page — see "Required-role warnings" below.

### The Scheduler role is special

The **Scheduler** role is the only one that other parts of the app actively consult. The [Class Scheduling](class-scheduling.md) sub-app reads `courses_people` rows where `Role = 'Scheduler'` to determine who can schedule classes for the course and who receives scheduling-related notifications. Renaming this role in the catalog **will not** rename the Scheduler concept in the scheduling code — the role name is referenced as a string. Don't rename it; if you need a different label, change the description instead.

## Where course team roles appear

### On a course page (`course.php`)

The Course Team block in the right sidebar shows every active member, grouped by person, with their role badges. Each badge has a small ✕ for admins to retire that role. Below the active list, a **Former members** disclosure expands the soft-removed history with reinstate / permanently-delete actions.

The same block emits two warnings near the top when:

- **No Course Steward assigned** — danger alert (red).
- **No Developer assigned** — warning alert (amber).

These are the only two roles whose absence triggers an alert. The list is hard-coded — even if you re-mark another role as `required` in the catalog, it will not produce a similar warning until the alert logic is extended.

### On the dashboard (`course_roles.php`)

Navigate to **Course Team Roles** from the **Courses** menu for a branch-wide view of who holds which roles.

The dashboard has three drill-down modes:

- **Role view** (`?role=Course+Steward`) — every person currently in that role, with their course count, sorted by name or by course count. Helpful for "who are our stewards?" and "who is over-stretched?".
- **Person view** (`?role=Developer&person=jdoe`) — the courses that one person holds in one role. Helpful when reviewing a person's portfolio.
- **Unassigned view** (`?role=Facilitator&unassigned=1`) — every course that has **no** assignment for that role, split by course status (Active / Inactive). Helpful for finding gaps.

The dashboard ignores soft-retired rows (`ended_at IS NOT NULL`) — only active assignments count toward role headcounts and unassigned-course lists.

### On a person's profile (`person.php`)

A person's profile lists every course they're a member of, grouped by role, plus a "Course Team Roles" section that summarizes their role coverage. This is the easiest way to answer "what does Jordan own?" without leaving the person's page.

### Editing the role catalog (`course_team_roles_admin.php`)

Admins (`role_level >= 1`) can edit the catalog from the **Admin** menu or directly at `/course_team_roles_admin.php`. The page lets you:

- Add a new role with a name, description, and importance.
- Rename a role — the rename is **cascaded** into `courses_people` so every existing assignment moves with the new name. (This is why the Scheduler role should not be renamed: it survives technically, but everything else that knows about "Scheduler" by string will break.)
- Edit the description and importance.
- Reorder roles via the up/down controls — the dashboard, the course-page sidebar, and the add-member dropdown all use this order.
- Delete a role. Deleting a role does **not** remove existing `courses_people` rows that reference it; those assignments will simply no longer match the catalog. Prefer renaming over delete if any course currently uses the role.

## Lifecycle of an assignment

### Adding a team member

On `course.php`, expand **Add team member**, type or pick the person's IDIR, choose a role from the dropdown, and submit. The role dropdown lists the catalog in `sort_order`, with required roles flagged by `*`.

Adding writes a row to `courses_people` with the start `date` = today and `ended_at = NULL` (active). Adding the same person to the same active role is prevented by the `idx_courses_people_one_active` unique partial index (the primary key includes `date`, so it alone would admit a duplicate on a different day).

### Retiring (soft remove)

Click the ✕ on a role badge. This sets `ended_at = now()` and preserves the row, so the person's history of service on the course is not lost. Retired assignments move to **Former members** for the course and disappear from the dashboard's role headcounts.

### Reinstating

In **Former members**, the circle-arrow icon clears `ended_at`. The original `Date` (start) is preserved, so the assignment looks like it was continuous. Use this when an off-boarding was premature or someone returns to a role.

### Permanently deleting

The trash icon in **Former members** hard-deletes the row. This is intended for two cases only:

1. Undoing a just-added assignment that was a mistake.
2. Scrubbing an obsolete historical row at admin discretion.

Retiring is preferred over deletion in normal operation.

### Changes are audited

Inserts, updates, and deletes on both `courses_people` and `course_team_roles` are captured by triggers in `database/schema.sql` and surface in the [audit log](admin/audit-log.md). The trigger on `courses_people` keys the audit row by `course_id || ':' || person_id` (the numeric `people.id`), so filter the audit log by that composite key, not by IDIR.

## Data model

```sql
CREATE TABLE course_team_roles (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL UNIQUE,
    description TEXT,
    importance TEXT NOT NULL DEFAULT 'optional',  -- required | recommended | optional
    sort_order INTEGER DEFAULT 0
);

CREATE TABLE courses_people (
    course_id TEXT,
    role TEXT,             -- the role name from course_team_roles.name
    person_id INTEGER NOT NULL REFERENCES people(id),
    date TEXT,             -- start date (YYYY-MM-DD)
    ended_at TEXT,         -- NULL = active; non-NULL = retired
    PRIMARY KEY (course_id, person_id, role, date),
    FOREIGN KEY (course_id) REFERENCES courses(course_id)
);
-- Only one active (ended_at IS NULL) row per person+role+course:
CREATE UNIQUE INDEX idx_courses_people_one_active
    ON courses_people(course_id, person_id, role) WHERE ended_at IS NULL;
```

Note that **`courses_people.role` is not a foreign key** to `course_team_roles.name`. It's a soft reference — historical rows continue to display even if their role is no longer in the catalog. Renaming a role updates the live values; deleting a role leaves orphan rows pointing at a name that no longer exists.

The composite primary key includes `Date`, so the same person can be re-added to the same role on a later date without colliding with their historical assignment. This is intentional: it lets a single course tell a multi-year story like "Jordan was the Steward 2019-2021, then again from 2024".

## Permissions

| Action | Required level |
|---|---|
| View the Course Team block on a course | Any authenticated user |
| Use the Course Team Roles dashboard | Any authenticated user |
| Add / retire / reinstate team members | Admin (`role_level >= 1`) |
| Permanently delete a historical row | Admin |
| Edit the role catalog | Admin |

## Related

- [People and Teams](people-and-teams.md) — branch-wide directory and team membership
- [Courses](courses.md) — the catalog these roles attach to
- [Class Scheduling](class-scheduling.md) — consumes the Scheduler role
- [Audit Log](admin/audit-log.md) — change history for both tables
