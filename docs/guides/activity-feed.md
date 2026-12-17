# Activity feed

The activity feed shows what has been happening across LSApp: classes scheduled, change requests opened and moved along, courses edited, doc pages updated, and what the overnight syncs did. Each change isn't listed separately. Related changes are grouped into short posts, like a social media feed.

- **On the dashboard:** the **Activity feed** widget shows the newest eight posts. It's opt-in, so add it from **Customize** on the dashboard (see [Dashboard](dashboard.md)).
- **The full feed:** `/activity.php` (the widget's **View all activity** link) shows everything, with filters.

Everyone who can sign in to LSApp can see the feed.

## How changes become posts

LSApp records every change in an audit log, which is far too detailed to read directly. A single run of the ELM enrolment sync writes a row for every class it touches. The feed turns that log into posts in three steps:

1. **Only certain records are included.** Courses, classes, course change requests, page feedback, documentation pages, and new people added to the directory. Everything else is left out. See [What's left out](#whats-left-out).
2. **Each change is attached to the thing it's about.** A class's sessions, its facilitators, its notes and its service requests all belong to that class. A comment belongs to its change request.
3. **Changes are grouped by who made them and what they were working on.**
   - **People:** a post collects one person's work on one kind of record (classes, say) until they've been quiet for 30 minutes. Scheduling three classes in a row becomes "scheduled 3 classes".
   - **Automated work** (syncs, scheduled tasks, data migrations): each run becomes one post, such as "ELM enrolment sync updated enrolment on 33 classes".

Each post links to what changed. Open the **N changes** disclosure to see the individual changes, with before and after values where they're short enough to show. Long text such as descriptions and notes is shown as "Edited description" rather than quoted.

## Timelines on course and change request pages

Two other pages show their history the same way, with the same look and wording:

- **A course's Timeline** (the course's **Course Changes** tab, then **Timeline**) shows that course's own history: edits, team changes, notes and links. It also shows comments on the course's change requests and notes on its classes, with their text. It lists the latest 50 entries, newest first.
- **A change request's Timeline** shows every change to the request: progress, approval, assignment, links, files, notifications sent and GitHub issues created. Comments stay in their own section on the page.

Unlike the feed, these timelines aren't limited to recent weeks. A change request's timeline comes from the request's own history table, so it goes back further than the audit log (which began on 22 July 2026).

## What's left out

- **Changes that change nothing.** For example, the stamp recorded each time someone signs in, or an edit that only touched a "last modified" date. Saving a course re-saves its hosting platform, and saving a class re-saves its facilitators, even when nothing about them changed. A record removed and put back identically within a few seconds is left out too.
- **Views and downloads**, such as opening a file or exporting a query.
- **Anything personal or administrative:** leave entries, edits to people's records (title, email, team), settings, saved queries, access tokens, email templates, and partner contacts.
- **Page feedback that isn't visible to everyone.**

The full, unfiltered record is still in the audit log, which admins can open. Admins also see an **Audit rows** link on each post that opens the audit log filtered to that post's actor and dates.

## Filters on the full feed

- **Window:** the last 7, 14 (default), 30 or 90 days.
- **Who:** one person or one automated job.
- **What:** one or more kinds of record. If none are checked, everything is shown.
- **Include automated activity:** turn this off to see only people's work.

The dashboard widget always shows the latest posts. If the last 14 days were quiet, it looks back further rather than showing nothing.

## For operators

- Posts are built when the page loads, from the most recent rows of `audit_log` (capped at 5,000 per request). Nothing is stored.
- The tables that can appear in the feed, and how each maps to a subject, are listed in `activityEntityRegistry()` in `includes/activity_feed_service.php`. `ActivityFeedServiceTest` makes sure that leave entries, people-record edits, settings and similar tables are never added to it.
- A post's id is made from its actor, kind and first audit row, so it doesn't change when later rows join the post.
- Every view renders through `renderActivityEntries()` in `includes/activity_feed_render.php`. The course timeline is built in `courseTimelineLoad()` (`includes/course/_changes.php`), which calls `activityFeedLoad()` with a `subject` option to get one course's whole history. The change request timeline is built in `includes/course_change_timeline_service.php` from `courses_changes_timeline`.
- Four course link tables (hosting platforms, technologies, learning outcomes, related courses) write their audit rows under `entity_type = 'courses'`. Only `event_type` names the real table. The feed reads these rows as edits to the course, never as the course being created or deleted.
