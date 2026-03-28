# Documentation

LSApp Course Management System documentation.

## Guides

| Document | Audience | Description |
|----------|----------|-------------|
| [Administrator Guide](administrator-guide.md) | End users, admins | Using the app: courses, classes, people, onboarding, teams, audit, resource reviews, settings, sync |
| [Deployment](deployment.md) | DevOps, sysadmins | Container, IIS, Apache, and Nginx deployment instructions |
| [Development](development.md) | Developers | Container-based dev setup, code quality tools, project structure |
| [Development (Native)](development-native.md) | Developers | Local PHP dev setup without containers |
| [Testing](testing.md) | Developers | PHPUnit setup, running tests, test structure, CI/CD |
| [Email Notifications](email-notifications.md) | Developers, admins | CHES email integration, templates, admin UI, adding new events |
| [People Audit & Team Sync](people-audit.md) | Developers, admins | Demographic API audit, automatic team assignment, subscriber verification, cron setup |
| [Logging Architecture](logging-architecture.md) | Developers | Three logging layers (file logs, sync DB tables, audit triggers), overlap analysis, rationale |
| [Learning Inventory](learning-inventory.md) | Developers, admins | Production /Learning folder inventory, file browser, soft-delete pipeline, scanner setup |
| [Saved Queries](saved-queries.md) | Developers, admins | SQL query editor, parameterized execution, CSV export, newsletter attachment |
| [Database Schema](schema.md) | Developers | Complete schema reference: all tables, columns, relationships, and separate databases |
| [API Reference](api.md) | Developers | REST API: 22 endpoints, authentication, pagination, filtering, examples |

## Assessments and Reports

Strategic evaluations, migration plans, and architectural analyses. These documents capture decisions and trade-offs considered during the project.

| Document | Date | Description |
|----------|------|-------------|
| [Executive Report](assessments/executive-report.md) | Jan 2026 | Modernization rationale: legacy LSApp vs lsapp5000 |
| [Technical Addendum](assessments/technical-addendum.md) | Jan 2026 | Architecture deep-dive: SQLite, FTS5, security, testing |
| [MS365 Executive Report](assessments/ms365-executive-report.md) | Jan 2026 | Power Platform migration assessment (not recommended) |
| [MS365 Technical Addendum](assessments/ms365-technical-addendum.md) | Jan 2026 | SharePoint/Power Apps technical limitations detail |
| [OpenShift Migration](assessments/openshift-migration.md) | Mar 2026 | Windows Server to BC Gov Private Cloud migration plan |
| [PostgreSQL Migration](assessments/postgresql-migration.md) | Mar 2026 | SQLite to PostgreSQL migration assessment (optional) |
| [Development Challenges](assessments/development-challenges.md) | Feb 2026 | Architectural tensions: Git vs CMS vs authoring tools |
| [ELM XML Import Plan](assessments/elm-xml-import-plan.md) | Mar 2026 | PeopleSoft XML export feature plan (future) |
| [Learning Inventory Content Indexing](assessments/learning-inventory-content-indexing-plan.md) | Mar 2026 | Content indexing, full-text search, and link analysis plan |
| [API Architecture](assessments/api-architecture.md) | Mar 2026 | REST API design: 3 approaches evaluated, per-entity files selected |
| [Systems Map](assessments/systems-map.md) | Mar 2026 | System integration diagram and data flow |

## Other

- **[screenshots/](screenshots/)** — Application screenshots
- **[archive/](archive/)** — Superseded documentation
