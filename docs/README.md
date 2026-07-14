# Documentation

LSApp Course Management System documentation.

## User Guides

The [Administrator Guide](guides/administrator-guide.md) is the starting point, with detailed guides for each area:

| Guide | Description |
|-------|-------------|
| [Administrator Guide](guides/administrator-guide.md) | Feature map, access levels, common tasks, and troubleshooting |
| [Courses](guides/courses.md) | Course catalog, filtering, editing, requests, repositories, and publishing |
| [Classes](guides/classes.md) | Class lists, details, enrolment, and date requests |
| [Venues](guides/venues.md) | Training locations and class assignment |
| [Calendar and iCalendar Subscriptions](guides/calendar.md) | Calendar views, subscription setup, security, publishing, and deployment |
| [Curriculum Manager](guides/curriculum-manager.md) | Catalog gaps, requests, reviews, change activity, and partner changes |
| [Completion Models](guides/completion-models.md) | Course behavior, completion, publishing defaults, and repository templates |
| [Course Repo Scaffolding](guides/course-repo-scaffolding.md) | Create a GitHub repository from a course's delivery-model template |
| [Course Repo Publishing](guides/course-repo-publishing.md) | Publish a course's GitHub repo as a private/public course site — workflow, config, junctions |
| [People and Teams](guides/people-and-teams.md) | People directory, profiles, photos, teams, branch mapping, functions |
| [Course Team Roles](guides/course-team-roles.md) | Per-course team membership, role catalog, importance levels, dashboard, lifecycle |
| [Change Requests](guides/change-requests.md) | Course modification workflow, comments, files, timeline |
| [Data Sync](guides/data-sync.md) | ELM course sync, enrolment sync, feed publishing |
| [Auto Email System](guides/auto-email-system.md) | Automatic email notifications — index linking to per-section guides |
|     [Overview](guides/email/overview.md) | How the email system works and the settings panel layout |
|     [CHES Configuration](guides/email/ches-configuration.md) | OAuth2 credentials, encrypted secret storage, connection testing |
|     [Test Redirect](guides/email/test-redirect.md) | Diverting outbound emails to test addresses for dev/staging |
|     [Daily Digest](guides/email/daily-digest.md) | Per-person opt-in daily notification summary |
|     [Email Templates](guides/email/templates.md) | Managing and editing notification templates |
|     [Email Log](guides/email/email-log.md) | Filterable send history, statuses, troubleshooting |
| [Newsletter Emailer](guides/newsletter-emailer.md) | Newsletter campaigns, subscriber management, subscriber audit |
| [Partners](guides/partners.md) | Corporate partner request approval and partner record management |
| [Development Partners](guides/development-partners.md) | Development partner directory and course-link management |
| [Resource Reviews](guides/resource-reviews.md) | BCPS learning principle alignment reviews |
| [Class Scheduling](guides/class-scheduling.md) | Tentative scheduling, series, facilitator confirmation, term submission |
| [Leave Calendar](guides/leave-calendar.md) | Team leave visibility, personal time-off entry, flex schedules, stat holidays |
| [Open Access](guides/open-access.md) | Shared-code public course pages and open access code rotation |
| [Link Manager](guides/link-manager.md) | Curated link categories and managed links |
| [Content Inventory](guides/content-inventory.md) | Recursive folder browser, duplicates, course assignments, and cleanup workflow |
| [Surveys](guides/surveys.md) | CHEFS survey configuration, sync, reports, and export |
| [Documentation Hub](guides/documentation-hub.md) | Search, read, create, and edit GitHub-synced documentation |
| [Page Feedback](guides/page-feedback.md) | Pinned page feedback drawer, review dashboard, GitHub-issue mirror |
| [Admin and Settings Overview](guides/admin-and-settings.md) | High-level map of admin-only tools and settings areas |
| [Admin Dashboard](guides/admin/dashboard.md) | Admin dashboard, requested classes, pending changes |
| [Application Settings](guides/admin/settings.md) | Demographic API, CHES email, GitHub, scheduler, and backup status |
| [Taxonomy Management](guides/admin/taxonomy.md) | Topics, audiences, delivery methods, platforms |
| [Audit Log](guides/admin/audit-log.md) | Automatic change tracking and audit trail |
| [Saved Queries](guides/admin/saved-queries.md) | SQL editor, cross-database reports, CSV/XLSX export, newsletter attachments |
| [Global Search](guides/admin/search.md) | Full-text search across courses, people, and classes |
| [Onboarding](guides/admin/onboarding.md) | New user onboarding and access requests |
| [Permission Levels](guides/permission-levels.md) | User, Admin, and Super access tiers |
| [Analytics and Reports](guides/analytics-and-reports.md) | Dashboard, presentation analytics, Kepler, Snowplow |
| [Kepler / LMS Notes](guides/kepler.md) | Legacy/Kepler-specific operational notes and context |
| [Snowplow Guide](guides/snowplow.md) | Snowplow event tracking and analytics notes |
| [Survey Migration Guide](guides/survey-migration-guide.md) | Survey migration process and considerations |
| [Video Embedding Guide](guides/video-embedding.md) | Video embed patterns and implementation notes |
| [ELM Query Rebuild](guides/elm-query-rebuild.md) | Rebuilding the ELM Catalog Query in PeopleSoft Query Manager |
| [PHP Upgrade Guide](guides/php-upgrade.md) | Step-by-step PHP upgrade on Windows Server / IIS |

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
| [Migration Runbook](development/migrations.md) | Developers, DevOps | All 30+ migration scripts: purpose, order, dependencies, operational tools |
| [Course Models Deployment](guides/course-models-deployment.md) | DevOps, admins | Production migration and verification runbook for completion models and repo scaffolding |
| [Course Models and Repo Scaffolding Spec](specs/course-models-and-repo-scaffolding.md) | Developers | Architecture and implementation specification |
| [Legacy Cutover Runbook](development/legacy-cutover.md) | DevOps | Legacy system cutover procedures |
| [Verify Import Follow-up](development/verify-import-followup-prompt.md) | Developers | Post-import verification prompt and checklist |

## Reference

| Document | Audience | Description |
|----------|----------|-------------|
| [API Reference](reference/api.md) | Developers | REST API: 22 endpoints, token auth, rate limiting, pagination, filtering |
| [Database Schema](reference/schema.md) | Developers | Complete schema: all tables, columns, relationships, and separate databases |
| [Email Notifications](reference/email-notifications.md) | Developers, admins | Email reference — index linking to per-topic reference pages |
|     [Architecture](reference/email/architecture.md) | Developers | Trigger flow, key files, recipient resolution, delivery modes |
|     [CHES Client](reference/email/ches-client.md) | Developers | OAuth2 client, config options, key functions |
|     [Template Catalog](reference/email/template-catalog.md) | Developers, admins | All 31 templates — slugs, events, recipients, placeholders |
|     [Daily Digest Internals](reference/email/daily-digest-internals.md) | Developers | Routing logic, processor behavior, staging table |
|     [Email Schema](reference/email/schema.md) | Developers | email_templates, email_log, email_queue, notification_digest_items |
|     [Adding New Events](reference/email/adding-events.md) | Developers | Step-by-step checklist for new email event triggers |
| [People Audit & Team Sync](reference/people-audit.md) | Developers, admins | Demographic API audit, automatic team assignment, subscriber verification, cron |
| [Logging Architecture](development/logging-architecture.md) | Developers | Three logging layers (file logs, sync DB tables, audit triggers), rationale |
| [Content Inventory](reference/content-inventory.md) | Developers, admins | Sources, recursive folders, duplicates, course assignment, deletion pipeline, scanner |
| [Partners](reference/partners.md) | Developers, admins | Learning partner approval workflow, contacts, and related APIs |
| [Development Partners](reference/development-partners.md) | Developers, admins | Development partner data model, UI, and API behavior |
| [Open Access](reference/open-access.md) | Developers, admins | Shared-code public course access model and admin controls |
| [Links](reference/links.md) | Developers, admins | Link manager hierarchy, controller actions, and data model |
| [Saved Queries](reference/saved-queries.md) | Developers, admins | SQL editor, attached databases, parameterized execution, CSV/XLSX export |
| [Course Surveys](reference/surveys.md) | Developers, admins | Survey sub-app, data migration, analytics |
| [Scheduled Tasks](reference/scheduled-tasks.md) | Developers, admins | Background tasks, scheduler cadence, and operational notes |
| [Subsystem Inventory](reference/subsystem-inventory.md) | Developers, admins | High-level inventory of scheduled tasks, sub-apps, integrations, and CLI tooling |
| [Documentation Hub](reference/documentation-hub.md) | Developers, admins | GitHub-synced docs mirror, rendered markdown viewer, and search behavior |
| [Page Feedback](reference/page-feedback.md) | Developers, admins | Schema, scope normalization, GitHub sync internals, CLI tools, API endpoints |
| [Leave Calendar](reference/leave-calendar.md) | Developers, admins | Leave calendar schema, service functions, import pipeline, flex schedules |
| [Statement on Accessibility](reference/statement-on-a11y.md) | Everyone | Accessibility principles and WCAG compliance statement |
| [The Story](reference/the-story.md) | Everyone | How LSApp came to be — paving the cow paths |

## Assessments and Reports

Strategic evaluations, migration plans, and architectural analyses are now grouped under [docs/assessments/README.md](assessments/README.md).

### Overall Technical

| Document | Date | Description |
|----------|------|-------------|
| [Technical Addendum](assessments/overall-technical/technical-addendum.md) | Jan 2026 | Architecture deep-dive: SQLite, FTS5, security, testing |
| [Development Challenges](assessments/overall-technical/development-challenges.md) | Feb 2026 | Architectural tensions: Git vs CMS vs authoring tools |
| [API Architecture](assessments/overall-technical/api-architecture.md) | Mar 2026 | REST API design: 3 approaches evaluated, per-entity files selected |
| [Framework Assessment](assessments/overall-technical/framework-assessment.md) | Jan 2026 | Comparative framework assessment and implementation fit |
| [KeplerLMS Merge Evaluation](assessments/overall-technical/keplerlms-merge-evaluation.md) | Jan 2026 | Evaluation of merging with or diverging from KeplerLMS |
| [Systems Map](assessments/overall-technical/systems-map.md) | Mar 2026 | System integration diagram and data flow |
| [Overall Technical Assessment](assessments/overall-technical/overall-technical-assessment-2026-04-09.md) | Apr 2026 | Broad technical assessment of the application |
| [Independent Technical Assessment](assessments/overall-technical/independent-technical-assessment-2026-04-09.md) | Apr 2026 | External-style technical review of the codebase |
| [Current-State Technical Assessment](assessments/overall-technical/current-state-technical-assessment-2026-04-10.md) | Apr 2026 | Reassessment after follow-up improvements |
| [Current-State Technical Assessment (Apr 27)](assessments/overall-technical/current-state-technical-assessment-2026-04-27.md) | Apr 2026 | Updated reassessment of application technical state |
| [ELM Integration Standards](assessments/overall-technical/elm-integration-standards-assessment.md) | 2026 | ELM integration patterns and standards assessment |
| [Database Normalization Review](assessments/overall-technical/database-normalization-review-2026-05-10.md) | May 2026 | Schema normalization analysis of course_management.db |
| [Database Normalization Addendum](assessments/overall-technical/database-normalization-review-addendum-2026-05-19.md) | May 2026 | Follow-up addendum to the normalization review |
| [Database Normalization — Local DB Assessment](assessments/overall-technical/database-normalization-local-db-assessment-2026-05-23.md) | May 2026 | Normalization assessment against live local database |
| [Database Normalization — Executive Summary](assessments/overall-technical/database-normalization-summary-2026-05-23.md) | May 2026 | Executive summary of the normalization effort |
| [Phase E.1 Courses Rename Summary](assessments/overall-technical/phase-e1-courses-rename-summary-2026-05-21.md) | May 2026 | Summary of the courses table snake-case column rename |
| [GitHub Custom Properties Assessment](assessments/overall-technical/github-custom-properties-assessment-2026-05-23.md) | May 2026 | GitHub custom properties evaluation for repo metadata |
| [Codebase and Test Suite Assessment](assessments/overall-technical/test-suite-and-codebase-assessment-2026-05-23.md) | May 2026 | Assessment of test coverage and codebase health |

### Security

| Document | Date | Description |
|----------|------|-------------|
| [Security Audit](assessments/security/security-audit-2026-03-26.md) | Mar 2026 | Full security audit with OWASP findings and remediation |
| [Penetration Testing Plan](assessments/security/penetration-testing-plan.md) | Apr 2026 | Planned penetration testing scope and approach |
| [Penetration Test Results](assessments/security/penetration-test-results-2026-04-06.md) | Apr 2026 | Nuclei scan results, findings, and remediations |
| [Privacy Impact Assessment](assessments/security/privacy-impact-assessment-2026.md) | 2026 | Privacy considerations and impact review |
| [Security Threat Risk Assessment](assessments/security/security-threat-risk-assessment-2026.md) | 2026 | Threat and risk analysis for the application |

### Migration and Platform

| Document | Date | Description |
|----------|------|-------------|
| [MS365 Executive Report](assessments/migration-and-platform/ms365-executive-report.md) | Jan 2026 | Power Platform migration assessment (not recommended) |
| [MS365 Technical Addendum](assessments/migration-and-platform/ms365-technical-addendum.md) | Jan 2026 | SharePoint/Power Apps technical limitations detail |
| [OpenShift Migration](assessments/migration-and-platform/openshift-migration.md) | Mar 2026 | Windows Server to BC Gov Private Cloud migration plan |
| [PostgreSQL Migration](assessments/migration-and-platform/postgresql-migration.md) | Mar 2026 | SQLite to PostgreSQL migration assessment (optional) |
| [Post-Launch Decommission Assessment](assessments/migration-and-platform/post-launch-decommission-assessment-2026-04-08.md) | Apr 2026 | Post-launch review of migration-only code to archive or delete |

### Features and Workflows

| Document | Date | Description |
|----------|------|-------------|
| [Course Change Process Assessment](assessments/features-and-workflows/course-change-process-assessment.md) | Mar 2026 | Assessment of the course change workflow and pain points |
| [Course Change Process Follow-up](assessments/features-and-workflows/course-change-process-followup.md) | Mar 2026 | Follow-up recommendations after the course change assessment |
| [Daily Email Digest Assessment](assessments/features-and-workflows/daily-email-digest-assessment-2026-04-11.md) | Apr 2026 | Recommended approach for profile-level daily notification digests |
| [Daily Email Digest Build Spec](assessments/features-and-workflows/daily-email-digest-build-spec-2026-04-23.md) | Apr 2026 | Concrete implementation plan that was shipped — schema, migrations, routing rules, processor, and scheduler wiring |
| [ELM XML Import Plan](assessments/features-and-workflows/elm-xml-import-plan.md) | Mar 2026 | PeopleSoft XML export feature plan (future) |
| [ELM Class Components](assessments/features-and-workflows/elm-class-components-plan.md) | Mar 2026 | ELM class components architecture plan |
| [Content Inventory Content Indexing](assessments/features-and-workflows/learning-inventory-content-indexing-plan.md) | Mar 2026 | Content indexing, full-text search, and link analysis plan |
| [Learning Folder Report](assessments/features-and-workflows/learning_folder_report.md) | 2026 | Assessment and findings for learning folder content |
| [LSApp Page Feedback Build Checklist](assessments/features-and-workflows/page-feedback-build-checklist-2026-04-28.md) | Apr 2026 | File-by-file implementation checklist for an LSApp-native page review system with GitHub Issues sync |
| [Microsoft Graph API Integration](assessments/features-and-workflows/microsoft-graph-api-integration-2026-04-23.md) | Apr 2026 | Microsoft Graph API integration assessment |
| [Documentation Mini-CMS Plan](assessments/features-and-workflows/documentation-cms-plan-2026-04-22.md) | Apr 2026 | Documentation sub-app mini-CMS expansion plan |
| [Documentation Mini-CMS — Phase 1](assessments/features-and-workflows/documentation-cms-phase-1-spec-2026-04-24.md) | Apr 2026 | Phase 1 spec: in-app editing with EasyMDE |
| [Documentation Mini-CMS — Phase 2](assessments/features-and-workflows/documentation-cms-phase-2-spec-2026-04-25.md) | Apr 2026 | Phase 2 spec: image handling and page creation |
| [Documentation Mini-CMS — Phase 3](assessments/features-and-workflows/documentation-cms-phase-3-spec-2026-04-25.md) | Apr 2026 | Phase 3 spec: navigation tree and admin tools |
| [Feedback Pin Anchoring Assessment](assessments/features-and-workflows/feedback-pin-anchoring-assessment-2026-05-05.md) | May 2026 | Pin anchoring logic for page feedback notes |
| [Page Feedback @mention Autocomplete](assessments/features-and-workflows/page-feedback-mention-autocomplete-spec-2026-05-14.md) | May 2026 | @mention autocomplete spec for feedback comments |
| [Teams Meeting Automation Feasibility](assessments/features-and-workflows/teams-meeting-automation-bcgov-feasibility-2026-05-23.md) | May 2026 | BC Gov Teams meeting automation feasibility assessment |
| [Vacation Calendar Subapp Assessment](assessments/features-and-workflows/vacation-calendar-subapp-assessment-2026-04-10.md) | Apr 2026 | Assessment of the vacation calendar sub-application |

### Operations and Infrastructure

| Document | Date | Description |
|----------|------|-------------|
| [SQLite Backup Specification](assessments/operations-and-infrastructure/sqlite-backup-spec-2026-04-09.md) | Apr 2026 | Verified backup, retention, and alerting design |
| [VM Hosting vs. OpenShift](assessments/operations-and-infrastructure/vm-hosting-vs-openshift-2026-04-12.md) | Apr 2026 | Cost-benefit analysis: VM hosting vs. OpenShift migration |

### Strategy and Reporting

| Document | Date | Description |
|----------|------|-------------|
| [Executive Report](assessments/strategy-and-reporting/executive-report.md) | Jan 2026 | Modernization rationale: legacy LSApp vs lsapp5000 |
| [eLearning Hosting Strategy](assessments/strategy-and-reporting/elearning-hosting-strategy-2026-05-07.md) | May 2026 | KeplerLMS vs. SCORM-on-ELM hosting strategy |
| [KeplerLMS Pilot Pitch](assessments/strategy-and-reporting/keplerlms-pilot-pitch-2026-05-14.md) | May 2026 | Pilot KeplerLMS: an experiment, not a commitment |
| [OKRI Alignment](assessments/strategy-and-reporting/okri-alignment.md) | 2026 | Alignment with OKRs / strategic objectives |

## Other

- **[Changelog](../CHANGELOG.md)** — Notable user-facing and operational changes, grouped by date
- **[CL-course-change-process.docx](CL-course-change-process.docx)** — Legacy Word document artifact for the course change process
- **[screenshots/](screenshots/)** — 50 application screenshots (auto-generated)
- **[screenshots/README.md](screenshots/README.md)** — Screenshot set index
- **[screenshots/admin/README.md](screenshots/admin/README.md)** — Admin screenshots
- **[screenshots/change-requests/README.md](screenshots/change-requests/README.md)** — Change request screenshots
- **[screenshots/classes/README.md](screenshots/classes/README.md)** — Class screenshots
- **[screenshots/content-inventory/README.md](screenshots/content-inventory/README.md)** — Content inventory screenshots
- **[screenshots/course-team-roles/README.md](screenshots/course-team-roles/README.md)** — Course team role screenshots
- **[screenshots/courses/README.md](screenshots/courses/README.md)** — Course screenshots
- **[screenshots/dashboard/README.md](screenshots/dashboard/README.md)** — Dashboard screenshots
- **[screenshots/data-sync/README.md](screenshots/data-sync/README.md)** — Data sync screenshots
- **[screenshots/email/README.md](screenshots/email/README.md)** — Email screenshots
- **[screenshots/partners/README.md](screenshots/partners/README.md)** — Partner screenshots
- **[screenshots/people/README.md](screenshots/people/README.md)** — People screenshots
- **[screenshots/resource-reviews/README.md](screenshots/resource-reviews/README.md)** — Resource review screenshots
- **[screenshots/saved-queries/README.md](screenshots/saved-queries/README.md)** — Saved query screenshots
- **[screenshots/search/README.md](screenshots/search/README.md)** — Search screenshots
- **[screenshots/teams/README.md](screenshots/teams/README.md)** — Team screenshots
- **[screenshots/venues/README.md](screenshots/venues/README.md)** — Venue screenshots
- **[screencasts/](screencasts/)** — Recorded walkthrough videos and caption files
- **[archive/](archive/)** — Superseded or historical documents retained for reference
