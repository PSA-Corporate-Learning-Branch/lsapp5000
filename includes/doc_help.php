<?php

/**
 * Central registry of help-popover blurbs for docInfoIcon().
 *
 * Maps a docs/ path to a short, human-readable link title and a 1-2 sentence
 * plain-language blurb. docInfoIcon() shows the blurb in an in-place popover so
 * users get a quick preview without leaving the page, with a "read more" link to
 * the full documentation page.
 *
 * Auto-loaded via config.php.
 *
 * When you add a docInfoIcon() call that points at a doc not listed here, add an
 * entry so the popover shows a preview. If a path is missing, the icon still
 * works — it just degrades to a plain link to the documentation page.
 *
 * Blurbs are plain text (no markup); they are HTML-attribute-encoded at render
 * time. Keep them to ~1-2 sentences describing what the thing IS.
 */

/**
 * Look up the help entry for a docs/ path.
 *
 * @return array{title: string, blurb: string}|null
 */
function docHelpEntry(string $docPath): ?array
{
    static $map = null;
    if ($map === null) {
        $map = [
            'docs/guides/courses.md' => [
                'title' => 'About Courses',
                'blurb' => "Courses are the core catalog records that hold a learning offering's description, taxonomy, ownership, delivery, and publishing details. Each course can have many scheduled classes, and this is where you browse, filter, and manage your catalog.",
            ],
            'docs/guides/classes.md' => [
                'title' => 'About Classes',
                'blurb' => "A class is a scheduled offering of a course — its dates, times, venue, facilitators, status, capacity, and enrolment counts — so you can see exactly when and where a course runs.",
            ],
            'docs/guides/venues.md' => [
                'title' => 'About Venues',
                'blurb' => "Venues are reusable training locations you assign to classes, storing address, contact, and policy details in one shared record so an update appears on every class held there. Inactive venues stay in history but drop off assignment lists.",
            ],
            'docs/guides/partners.md' => [
                'title' => 'Learning Partners',
                'blurb' => "Partners are external learning organizations that offer courses through the LearningHUB. This area handles their full lifecycle: self-service requests, admin approval, course management, and contact access.",
            ],
            'docs/guides/development-partners.md' => [
                'title' => 'Development Partners',
                'blurb' => "Development partners are organizations that helped build or maintain course content. This reusable directory links those organizations to courses, kept separate from delivery or learning partners.",
            ],
            'docs/guides/people-and-teams.md' => [
                'title' => 'People and Teams',
                'blurb' => "A directory of the staff and instructors who deliver, develop, and manage courses, organized into teams and functions. Profiles stay current by syncing with the PSA employee directory.",
            ],
            'docs/guides/people-picker.md' => [
                'title' => 'The People Picker',
                'blurb' => "A type-ahead field for finding and attaching people — start typing a name and choose from live matches. Some pickers take a single person; others let you add several.",
            ],
            'docs/guides/course-team-roles.md' => [
                'title' => 'Course Team Roles',
                'blurb' => "The course team is the people responsible for a course and the roles they hold, like Steward, Developer, or Facilitator. It shows who owns, builds, delivers, and schedules each course, and flags gaps.",
            ],
            'docs/guides/change-requests.md' => [
                'title' => 'Change a Course',
                'blurb' => "Request changes to an existing course's content, description, audience, or other course details. Choose the course to begin a request tracked through assignment, progress, and approval.",
            ],
            'docs/guides/request-new-course.md' => [
                'title' => 'Request a New Course',
                'blurb' => "Propose a course that does not yet exist in the catalog. The form guides you through its name, classification, details, content, team, and notes before you review and submit it.",
            ],
            'docs/guides/request-class-offerings.md' => [
                'title' => 'New Class Offering',
                'blurb' => "Request one or more new dates for an existing Classroom, Webinar, or Blended course. Enter the offering details, review them, and confirm submission to the Learning Support Team.",
            ],
            'docs/guides/class-service-requests.md' => [
                'title' => 'Change a Class',
                'blurb' => "Request a cancellation, date change, venue change, or other update to a specific class offering. Choose the course and class, describe the change, and submit; you will return to the class page.",
            ],
            'docs/guides/completion-models.md' => [
                'title' => 'Completion Models',
                'blurb' => "A course's completion model is its core classifier, defining how the course is built, published, and tracked — including whether learners enrol, how completion is measured, and what repository is scaffolded. Every course has exactly one.",
            ],
            'docs/guides/open-access.md' => [
                'title' => 'Open Access',
                'blurb' => "Open Access lets people outside the system view a specific opted-in course through a public link gated by a single shared access code, showing upcoming offerings and webinar links without exposing the full system.",
            ],
            'docs/guides/calendar.md' => [
                'title' => 'Calendars and Subscriptions',
                'blurb' => "A month view of scheduled classes, plus live iCalendar feeds you can subscribe to in Outlook, Apple, or Google Calendar so class dates stay up to date automatically. Each subscription uses a private, revocable link.",
            ],
            'docs/guides/analytics-and-reports.md' => [
                'title' => 'Analytics and Reports',
                'blurb' => "Reporting views across the app: dashboard leaderboards and widgets, a full-screen presentation dashboard, and saved-query exports. Numbers reflect the latest synced data, so keep sync current for accurate reporting.",
            ],
            'docs/guides/analytics.md' => [
                'title' => 'Front-end Analytics',
                'blurb' => "Traffic to the learning content we serve, read from the web server's access logs (plus a drop-in for content hosted elsewhere): a Front-end Stats tab on every course, site-wide pages, ministry participation, and real usage data in the content inventory. Visitors are counted with an anonymous key; the IDIR is deleted once its ministry is looked up.",
            ],
            'docs/guides/documentation-hub.md' => [
                'title' => 'The Documentation Hub',
                'blurb' => "A searchable, GitHub-synced viewer for the app's docs. Anyone can browse, search, and read pages; admins can edit, create, rename, and delete them in-app, committing changes straight back to the repository.",
            ],
            'docs/guides/page-feedback.md' => [
                'title' => 'Page Feedback',
                'blurb' => "Page feedback lets any signed-in user pin a note to an exact spot on a page (or file general site-wide feedback), so reviewers can triage it on a dashboard, reply back and forth, attach screenshots, and optionally sync it to a GitHub issue.",
            ],
            'docs/guides/permission-levels.md' => [
                'title' => 'Permission Levels',
                'blurb' => "A three-tier access system controlling what each person can do: User (browse and view), Admin (edit courses, people, and taxonomy), and Super (system settings, data sync, and permission management). Only Super users can change someone's level.",
            ],
            'docs/guides/class-scheduling.md' => [
                'title' => 'Tentative Class Scheduling',
                'blurb' => "A planning workspace where coordinators build tentative term schedules, facilitators confirm or decline their assignments, and confirmed sessions are submitted to Operations as real classes with one click. It replaces the old spreadsheet workflow.",
            ],
            'docs/guides/leave-calendar.md' => [
                'title' => 'The Leave Calendar',
                'blurb' => "A team-visibility tool where staff log their time off so everyone can see who's away at a glance. It's for coordination and planning, not an official HR record — leave balances still live in MyHR.",
            ],
            'docs/guides/content-inventory.md' => [
                'title' => 'Content Inventory',
                'blurb' => "Content Inventory tracks files and folders in production content sources, so you can browse them, spot duplicates and stale material, and flag items for a reviewed deletion process kept separate from the course catalog.",
            ],
            'docs/guides/data-sync.md' => [
                'title' => 'Data Sync',
                'blurb' => "Data Sync imports course and enrolment data from ELM (PeopleSoft) and publishes the JSON feeds the LearningHUB website reads, keeping course listings and class numbers up to date.",
            ],
            'docs/guides/link-manager.md' => [
                'title' => 'The Link Manager',
                'blurb' => "The Link Manager organizes the curated categories and links shown in footer-style navigation, letting admins create nested categories, add links, and control their display order.",
            ],
            'docs/guides/newsletter-emailer.md' => [
                'title' => 'The Emailer',
                'blurb' => "A dedicated tool for composing and sending email campaigns to managed subscriber lists, with its own templates, scheduling, subscriber audits, and delivery tracking through the government email service.",
            ],
            'docs/guides/resource-reviews.md' => [
                'title' => 'Resource Reviews',
                'blurb' => "A structured assessment that scores a learning resource against the seven BCPS learning principles, so you can gauge how well it aligns with the Corporate Learning Framework and where it needs improvement.",
            ],
            'docs/guides/surveys.md' => [
                'title' => 'Surveys',
                'blurb' => "Surveys link course evaluation forms in CHEFS to the app, syncing questions and responses so you can view aggregated reports, chart results, filter by class or date, and export the data.",
            ],
            'docs/guides/curriculum-manager.md' => [
                'title' => 'The Catalog Manager',
                'blurb' => "An admin-only, read-only dashboard that surfaces catalog gaps and operational work — courses missing taxonomy, stewards, or repositories, plus pending requests, reviews, and change activity — then links you where to act.",
            ],
            'docs/guides/video-embedding.md' => [
                'title' => 'Video Embedding',
                'blurb' => "Hosting videos on the Kepler server and embedding them in a web page with a caption file, so viewers get an accessible, captioned player instead of a bare download link.",
            ],
            'docs/guides/course-repo-publishing.md' => [
                'title' => 'Course Repo Publishing',
                'blurb' => "Publishes a course's GitHub repository as a browsable course site, served either to IDIR-protected staff or the public web. A course lives on one side at a time, and syncing pulls the latest repo contents.",
            ],
            'docs/guides/course-repo-scaffolding.md' => [
                'title' => 'Course Repo Scaffolding',
                'blurb' => "Creates a new GitHub repository for a course from a standard template — or converts a legacy content folder into one — so the course has a versioned home that's ready to publish as a course site.",
            ],
            'docs/guides/auto-email-system.md' => [
                'title' => 'Automatic Emails',
                'blurb' => "Notification emails the system sends on its own when events happen, like a partner request or approval. They fire automatically through the government email service and never block the action that triggered them.",
            ],
            'docs/guides/admin/taxonomy.md' => [
                'title' => 'Taxonomy Management',
                'blurb' => "Taxonomy is the set of categories used to classify courses — topics, audiences, delivery methods, completion models, hosting platforms, and course technologies. Editing terms here instantly updates every filter and dropdown across the app.",
            ],
            'docs/guides/admin/search.md' => [
                'title' => 'Global Search',
                'blurb' => "Global search finds courses, people, and classes at once, ranking the most relevant matches first and grouping results by type so you can jump straight to any detail page.",
            ],
            'docs/guides/admin/dashboard.md' => [
                'title' => 'The Admin Dashboard',
                'blurb' => "A central workspace for admins showing new class service requests to claim and pending class changes colour-coded by urgency, plus summary counts and the admin team roster.",
            ],
            'docs/guides/admin/onboarding.md' => [
                'title' => 'Onboarding and Access',
                'blurb' => "When someone signs in with IDIR but has no account yet, they land on an onboarding page that looks up their details. Corporate Learning staff are approved automatically; others can request access for an admin to review.",
            ],
            'docs/guides/admin/saved-queries.md' => [
                'title' => 'Saved Queries',
                'blurb' => "Reusable, read-only SQL reports you can name, parameterize, run, and export to CSV or Excel. Only SELECT queries are allowed, so they safely pull live data without changing anything. Super users only.",
            ],
            'docs/guides/admin/audit-log.md' => [
                'title' => 'The Audit Log',
                'blurb' => "An append-only record of every database change, automatically capturing who changed what and when. Filter by entity, actor, or date to investigate unexpected edits, verify syncs, and maintain accountability.",
            ],
            'docs/guides/admin/settings.md' => [
                'title' => 'Application Settings',
                'blurb' => "The central hub for configuring the app's integrations and behaviour — demographic API, CHES email, GitHub access, the daily digest send time, the task scheduler, and backup status — stored securely and editable by super users.",
            ],
            'docs/guides/admin-and-settings.md' => [
                'title' => 'Admin and Settings',
                'blurb' => "The admin and super-user tools for running the app: dashboards, records, sync, audit, and links for admins, plus super-only integration settings, scheduled tasks, saved queries, and backup health.",
            ],
            'docs/guides/email/overview.md' => [
                'title' => 'Email Notifications',
                'blurb' => "The settings hub for the app's email: CHES credentials, a test-redirect safety net, the daily digest schedule, editable templates, and the delivery log — controlling how and when automated messages go out.",
            ],
            'docs/guides/email/daily-digest.md' => [
                'title' => 'The Daily Digest',
                'blurb' => "Instead of an email per event, opted-in people get one bundled summary at a set time each day. This controls the send time and which notifications are eligible to be rolled into the digest.",
            ],
            'docs/guides/email/templates.md' => [
                'title' => 'Email Templates',
                'blurb' => "The editable content behind every automated message, using {{placeholder}} tokens that fill in names, dates, and links at send time. Adjust the wording here without touching code.",
            ],
            // New docs authored alongside this help-popover work:
            'docs/guides/course-relationships.md' => [
                'title' => 'Course Relationships',
                'blurb' => "Typed links between courses: a directional Prerequisite (one course should come before another) or a symmetric Series (courses that belong together as a set). They show how offerings connect.",
            ],
            'docs/guides/course-technologies.md' => [
                'title' => 'Course Technologies',
                'blurb' => "A taxonomy tag for the technical building blocks a course uses — like SCORM, video, or H5P — separate from where it's hosted or how completion is tracked. It helps classify and find courses by their technology.",
            ],
            'docs/guides/import-verification.md' => [
                'title' => 'Import Verification',
                'blurb' => "A read-only checking tool that compares imported data against its source — source CSV/JSON versus the database, and the database versus legacy production — to surface mismatches, duplicates, and broken references.",
            ],
        ];
    }
    return $map[$docPath] ?? null;
}
