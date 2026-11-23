# Documentation

LSApp Course Management System documentation.

## User Guides

The [Administrator Guide](guides/administrator-guide.md) is the starting point, with detailed guides for each area:

| Guide | Description |
|-------|-------------|
| [Administrator Guide](guides/administrator-guide.md) | Feature map, access levels, common tasks, and troubleshooting |
| [Dashboard](guides/dashboard.md) | The landing page: choosing widgets and arranging your layout |
| [Courses](guides/courses.md) | Course catalog, filtering, editing, requests, repositories, and publishing |
| [Course Relationships](guides/course-relationships.md) | Linking related courses: prerequisites and series |
| [Course Technologies](guides/course-technologies.md) | The course technology taxonomy and where it appears |
| [Classes](guides/classes.md) | Class lists, details, enrolment, and date requests |
| [Venues](guides/venues.md) | Training locations and class assignment |
| [Calendar and iCalendar Subscriptions](guides/calendar.md) | Calendar views, subscription setup, security, publishing, and deployment |
| [Catalog Manager](guides/curriculum-manager.md) | Catalog gaps, requests, reviews, change activity, and partner changes |
| [Completion Models](guides/completion-models.md) | Course behavior, completion, publishing defaults, and repository templates |
| [Course Repo Scaffolding](guides/course-repo-scaffolding.md) | Create a GitHub repository from a course's delivery-model template |
| [Course Repo Publishing](guides/course-repo-publishing.md) | Publish a course's GitHub repo as a private/public course site — workflow, config, junctions |
| [People and Teams](guides/people-and-teams.md) | People directory, profiles, photos, teams, branch mapping, functions |
| [People Picker](guides/people-picker.md) | The person-selection control on course team and facilitator forms |
| [Course Team Roles](guides/course-team-roles.md) | Per-course team membership, role catalog, importance levels, dashboard, lifecycle |
| [Change Requests](guides/change-requests.md) | Course modification workflow, comments, files, timeline |
| [Request a New Course](guides/request-new-course.md) | Propose a new catalog entry using the course request wizard |
| [Request New Class Offerings](guides/request-class-offerings.md) | Enter, review, and submit new dates for an existing course |
| [Change a Class](guides/class-service-requests.md) | Request a cancellation, date change, venue change, or other class update |
| [Data Sync](guides/data-sync.md) | ELM course sync, enrolment sync, feed publishing |
| [Import Verification](guides/import-verification.md) | Read-only data checks after an import (verify-import.php) |
| [Auto Email System](guides/auto-email-system.md) | Automatic email notifications — index linking to per-section guides |
|     [Overview](guides/email/overview.md) | How the email system works and the settings panel layout |
|     [CHES Configuration](guides/email/ches-configuration.md) | OAuth2 credentials, encrypted secret storage, connection testing |
|     [Test Redirect](guides/email/test-redirect.md) | Diverting outbound emails to test addresses for dev/staging |
|     [Daily Digest](guides/email/daily-digest.md) | Per-person opt-in daily notification summary |
|     [Email Templates](guides/email/templates.md) | Managing and editing notification templates |
|     [Email Log](guides/email/email-log.md) | Filterable send history, statuses, troubleshooting |
| [Newsletter Emailer](guides/newsletter-emailer.md) | Newsletter campaigns, subscriber management, subscriber audit |
| [Newsletter Reporting](guides/newsletter-reporting.md) | Stats to pull from Matomo, the Emailer and CHEFS for evaluating a newsletter campaign and its website |
| [Partners](guides/partners.md) | Corporate partner request approval and partner record management |
| [CLP Admin Guide](guides/clp-admin-guide.md) | Partner portal access, course submissions, editing, and active/inactive availability |
| [Development Partners](guides/development-partners.md) | Development partner directory and course-link management |
| [Resource Reviews](guides/resource-reviews.md) | BCPS learning principle alignment reviews |
| [Class Scheduling](guides/class-scheduling.md) | Tentative scheduling, series, facilitator confirmation, term submission |
| [Leave Calendar](guides/leave-calendar.md) | Team leave visibility, personal time-off entry, flex schedules, stat holidays |
| [Open Access](guides/open-access.md) | Shared-code public course pages and open access code rotation |
| [Link Manager](guides/link-manager.md) | Curated link categories and managed links |
| [Content Inventory](guides/content-inventory.md) | Recursive folder browser, duplicates, course assignments, and cleanup workflow |
| [Content Search & Link Reports](guides/content-search-and-link-reports.md) | Full-text search over production content, dead-URL reports, and the who-links-here lookup |
| [Surveys](guides/surveys.md) | CHEFS survey configuration, sync, reports, and export |
| [Creating Surveys](guides/creating-surveys.md) | Starting a CHEFS survey (early notes) |
| [Documentation Hub](guides/documentation-hub.md) | Search, read, create, and edit GitHub-synced documentation |
| [Page Feedback](guides/page-feedback.md) | Pinned page feedback drawer, review dashboard, GitHub-issue mirror |
| [Admin and Settings Overview](guides/admin-and-settings.md) | High-level map of admin-only tools and settings areas |
| [Admin Dashboard](guides/admin/dashboard.md) | Admin dashboard, requested classes, pending changes |
| [Application Settings](guides/admin/settings.md) | Demographic API, CHES email, GitHub, scheduler, and backup status |
| [Taxonomy Management](guides/admin/taxonomy.md) | Topics, audiences, delivery methods, platforms |
| [Audit Log](guides/admin/audit-log.md) | Automatic change tracking and audit trail |
| [Saved Queries](guides/admin/saved-queries.md) | SQL editor, cross-database reports, CSV/XLSX export, newsletter attachments |
| [Deleting Records](guides/admin/deleting-records.md) | Super-only hard deletion: the plan, blockers, and typed confirmation |
| [Global Search](guides/admin/search.md) | Full-text search across courses, people, and classes |
| [Onboarding](guides/admin/onboarding.md) | New user onboarding and access requests |
| [Permission Levels](guides/permission-levels.md) | User, Admin, and Super access tiers |
| [Kepler / LMS Notes](guides/kepler.md) | Legacy/Kepler-specific operational notes and context |
| [Snowplow Guide](guides/snowplow.md) | Snowplow event tracking and analytics notes |
| [Survey Migration Guide](guides/survey-migration-guide.md) | Survey migration process and considerations |
| [Video Embedding Guide](guides/video-embedding.md) | Video embed patterns and implementation notes |
| [ELM Query Consolidation](guides/elm-query-consolidation-build.md) | Consolidating the two ELM catalog queries into one, in PeopleSoft Query Manager |
| [PHP Upgrade Guide](guides/php-upgrade.md) | Step-by-step PHP upgrade on Windows Server / IIS |
| [SSL/CSR Renewal](guides/SSL-CSR-Renewal-Process.md) | Certificate renewal runbook for the production hosts |

## Developer Guides

| Document | Audience | Description |
|----------|----------|-------------|
| [Codebase Guide](development/codebase-guide.md) | Developers | Junior-friendly walkthrough of page structure, auth, includes, services, controllers, and test patterns |
| [Invariants](development/invariants.md) | Developers | What the app holds always-true, sorted by what actually enforces it — DB constraints, per-file conventions, and unenforced assumptions |
| [Development](development/development.md) | Developers | Container-based dev setup, code quality tools, project structure |
| [Development (Native)](development/development-native.md) | Developers | Local PHP dev setup without containers |
| [Deployment](development/deployment.md) | DevOps, sysadmins | Container, IIS, Apache, and Nginx deployment instructions |
| [Production Deployment](development/production-deployment.md) | DevOps, sysadmins | Production-specific deployment and operational guidance |
| [Windows Environment Config](development/windows-environment-config.md) | DevOps, sysadmins | Managing config via machine env vars / FastCGI instead of config.local.php |
| [CI/CD & Developer Tooling](development/ci-cd.md) | Developers | GitHub workflows, accessibility testing, security scanning, screenshots |
| [Testing](development/testing.md) | Developers | PHPUnit setup, running tests, test structure |
| [Manual Accessibility Test Plan](development/manual-accessibility-test-plan.md) | Developers, QA | WCAG 2.2 AA manual release checks that automation cannot cover |
| [Migration Runbook](development/migrations.md) | Developers, DevOps | All migration scripts: purpose, order, dependencies, operational tools |
| [Course Models Deployment](guides/course-models-deployment.md) | DevOps, admins | Production migration and verification runbook for completion models and repo scaffolding |
| [Content Index & Link Fixer Roadmap](development/content-index-roadmap.md) | Developers, leadership | Status and roadmap for the two-plane content/link index (issue #307) |
| [Learner Roster Design](development/learner-roster-design.md) | Developers | Persisted learner roster system design — data model, manual upload (Phase 1), automated ELM sync (Phase 2) |
| [Legacy Cutover Runbook](development/legacy-cutover.md) | DevOps | Legacy system cutover procedures |
| [Verify Import Follow-up](development/verify-import-followup-prompt.md) | Developers | Post-import verification prompt and checklist |

## Reference

| Document | Audience | Description |
|----------|----------|-------------|
| [Database Schema](reference/schema.md) | Developers | Complete schema: all tables, columns, relationships, and separate databases |
| [Application Dependencies](reference/application-dependencies.md) | Developers, DevOps | Production runtime, PHP extensions, external services, bundled libraries, and development tooling |
| [Systems Map](reference/systems-map.md) | Everyone | Mermaid map of the systems CLB relies on, who supports each, and how they interconnect |
| [CSRF Protection](reference/CSRF_IMPLEMENTATION_SUMMARY.md) | Developers | How CSRF protection is implemented across forms and controllers |
| [Email Notifications](reference/email-notifications.md) | Developers, admins | Email reference — index linking to per-topic reference pages |
|     [Architecture](reference/email/architecture.md) | Developers | Trigger flow, key files, recipient resolution, delivery modes |
|     [CHES Client](reference/email/ches-client.md) | Developers | OAuth2 client, config options, key functions |
|     [Template Catalog](reference/email/template-catalog.md) | Developers, admins | All templates — slugs, events, recipients, placeholders |
|     [Change Request Bundles](reference/email/change-request-bundles.md) | Developers, admins | Ten-minute summaries, recipient deduplication, and delivery processing |
|     [Daily Digest Internals](reference/email/daily-digest-internals.md) | Developers | Routing logic, processor behavior, staging table |
|     [Email Schema](reference/email/schema.md) | Developers | email_templates, email_log, email_queue, notification_digest_items |
|     [Adding New Events](reference/email/adding-events.md) | Developers | Step-by-step checklist for new email event triggers |
| [People Audit & Team Sync](reference/people-audit.md) | Developers, admins | Demographic API audit, automatic team assignment, subscriber verification, cron |
| [ELM Query Definitions](reference/elm-queries/README.md) | Developers | Verbatim PeopleSoft Query Manager SQL for the ELM catalog queries — the live query and the consolidated target |
| [Logging Architecture](development/logging-architecture.md) | Developers | Three logging layers (file logs, sync DB tables, audit triggers), rationale |
| [Content Inventory](reference/content-inventory.md) | Developers, admins | Sources, recursive folders, duplicates, course assignment, deletion pipeline, scanner |
| [Partners](reference/partners.md) | Developers, admins | Learning partner approval workflow, contacts, and related APIs |
| [Development Partners](reference/development-partners.md) | Developers, admins | Development partner data model, UI, and API behavior |
| [Open Access](reference/open-access.md) | Developers, admins | Shared-code public course access model and admin controls |
| [Links](reference/links.md) | Developers, admins | Link manager hierarchy, controller actions, and data model |
| [Saved Queries](reference/saved-queries.md) | Developers, admins | SQL editor, attached databases, parameterized execution, CSV/XLSX export |
| [Newsletter Sync](reference/newsletter-sync.md) | Developers, admins | Submission deduplication, subscription activity, and historical repair |
| [Course Surveys](reference/surveys.md) | Developers, admins | Survey sub-app, data migration, analytics |
| [Scheduled Tasks](reference/scheduled-tasks.md) | Developers, admins | Background tasks, scheduler cadence, and operational notes |
| [Subsystem Inventory](reference/subsystem-inventory.md) | Developers, admins | High-level inventory of scheduled tasks, sub-apps, integrations, and CLI tooling |
| [Documentation Hub](reference/documentation-hub.md) | Developers, admins | GitHub-synced docs mirror, rendered markdown viewer, and search behavior |
| [Page Feedback](reference/page-feedback.md) | Developers, admins | Schema, scope normalization, GitHub sync internals, CLI tools, API endpoints |
| [Leave Calendar](reference/leave-calendar.md) | Developers, admins | Leave calendar schema, service functions, import pipeline, flex schedules |
| [Statement on Accessibility](reference/statement-on-a11y.md) | Everyone | Accessibility principles and WCAG compliance statement |

## Assessments and Reports

The assessment collection (strategic evaluations, migration plans, and architectural analyses) has been removed from this repository. Historical copies are kept offline, and selected assessments may return here later. A few superseded items remain under [archive/](archive/) for reference.

## Other

- **[Changelog](../CHANGELOG.md)** — Notable user-facing and operational changes, grouped by date
- **[CL-course-change-process.docx](CL-course-change-process.docx)** — Legacy Word document artifact for the course change process
- **[screenshots/](screenshots/)** — Application screenshots (auto-generated), with a [set index](screenshots/README.md) and per-area indexes
- **[screencasts/](screencasts/)** — Recorded walkthrough videos and caption files
- **[archive/](archive/)** — Superseded or historical documents retained for reference
