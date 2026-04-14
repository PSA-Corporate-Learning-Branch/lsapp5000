# LSApp - Course Management System

LSApp is the central operating application for the Corporate Learning Branch (CLB), bringing course administration, class scheduling, people and team management, change workflows, communications, and reporting into one system. It connects to major branch dependencies and shared services including ELM/PeopleSoft, CHES, the demographic API, GitHub, and LearningHUB while reusing common platform components such as audit logging, scheduling, token-based API access, and shared admin tooling.

## Documentation

Full documentation index: **[docs/README.md](docs/README.md)**

| Guide | Description |
|-------|-------------|
| [Codebase Guide](docs/development/codebase-guide.md) | Junior-friendly walkthrough of LSApp’s page structure, auth flow, includes, services, and testing patterns |
| [Administrator Guide](docs/guides/administrator-guide.md) | Overview, getting started, best practices, troubleshooting |
| [Courses and Classes](docs/guides/courses-and-classes.md) | Course catalog, filtering, editing, class scheduling, bulk insert, venues |
| [People and Teams](docs/guides/people-and-teams.md) | People directory, profiles, photos, teams, branch mapping, functions |
| [Change Requests](docs/guides/change-requests.md) | Course modification workflow, comments, files, timeline |
| [Data Sync](docs/guides/data-sync.md) | ELM course sync, enrolment sync, feed publishing |
| [Auto Email System](docs/guides/auto-email-system.md) | Automatic email notifications, templates, function-based routing |
| [Newsletter Emailer](docs/guides/newsletter-emailer.md) | Newsletter campaigns, subscriber management, subscriber audit |
| [Resource Reviews](docs/guides/resource-reviews.md) | BCPS learning principle alignment reviews |
| [Admin and Settings Overview](docs/guides/admin-and-settings.md) | High-level map of admin-only tools and settings areas |
| [Admin Dashboard](docs/guides/admin/dashboard.md) | Admin dashboard, requested classes, pending changes |
| [Application Settings](docs/guides/admin/settings.md) | Demographic API, CHES email, and scheduled task configuration |
| [Taxonomy Management](docs/guides/admin/taxonomy.md) | Topics, audiences, delivery methods, platforms |
| [Audit Log](docs/guides/admin/audit-log.md) | Automatic change tracking and audit trail |
| [Saved Queries](docs/guides/admin/saved-queries.md) | SQL query editor, CSV export, newsletter attachments |
| [Global Search](docs/guides/admin/search.md) | Full-text search across courses, people, and classes |
| [Onboarding](docs/guides/admin/onboarding.md) | New user onboarding and access requests |
| [Permission Levels](docs/guides/permission-levels.md) | User, Admin, and Super access tiers |
| [Analytics and Reports](docs/guides/analytics-and-reports.md) | Dashboard, presentation analytics, Kepler, Snowplow |
| [Kepler / LMS Notes](docs/guides/kepler.md) | Legacy/Kepler-specific operational notes and context |
| [Snowplow Guide](docs/guides/snowplow.md) | Snowplow event tracking and analytics notes |
| [Survey Migration Guide](docs/guides/survey-migration-guide.md) | Survey migration process and considerations |
| [Video Embedding Guide](docs/guides/video-embedding.md) | Video embed patterns and implementation notes |

Strategic assessments and migration plans are in [docs/assessments/](docs/assessments/).

## Key Features

- **Course Catalog and Editor**: Browse, search, filter, and edit courses with FTS5 search, course team assignments, LearningHUB fields, GitHub links, open access flags, and ELM-aware locking
- **Class Scheduling and Operations**: Manage scheduled offerings with venues, enrolment limits, bulk insert, exports, and class lifecycle tracking
- **People, Teams, and Functions**: Maintain staff profiles, photos, branch/team mapping, function assignments, and demographic API audit workflows
- **Course Change Workflow**: Structured request intake, comments, attachments, assignment, progress tracking, and guidance for governed course changes
- **Newsletter and Email Platform**: CHES-backed notification templates, queued email delivery, scheduled newsletter campaigns, subscriber reconfirmation, and send/audit logs
- **LearningHUB and Open Access Publishing**: Partner-linked course publishing, feed generation, open access course lookup, and related integration fields
- **Saved Queries and Reporting**: Parameterized read-only SQL queries, CSV export, newsletter attachments, dashboard metrics, and presentation-style analytics
- **Content Inventory and Cleanup**: Production content-folder scanning, browser/search, deletion queue, trash staging, and purge pipeline
- **Taxonomy, Venues, Partners, and Admin CRUD**: Manage controlled vocabularies, venues, corporate partners, development partners, and supporting admin records
- **Documentation and Resource Review Tools**: GitHub-backed documentation hub plus BCPS learning principle resource reviews
- **Audit, Security, and Access Control**: Trigger-based audit logging, CSRF protection, RBAC, onboarding/access requests, bearer-token API auth, and rate limiting
- **Unified Scheduler and Background Tasks**: Admin-managed scheduled tasks for audits, sync, email queue processing, content inventory jobs, and reminder automation
- **REST API**: Session and bearer-token access for courses, classes, teams, partners, venues, settings, tokens, resource reviews, access requests, and more

## Project Structure

```
lsapp5000/
├── *.php                   # App views (index, courses, people, teams, etc.)
├── course-changes/         # Course change request workflow
├── resource-review/        # Resource review tool (BCPS principle alignment)
├── sync/                   # Data sync dashboard, ELM import, feed publishing
├── learninghub/            # Partner portal (LearningHUB)
├── emails/                 # Email template management and send log
├── newsletters/            # Newsletter/campaign management
├── settings/               # App settings hub (API credentials, CHES config)
├── partners-development/   # Development partners management
├── audit/                  # Audit log viewer
├── content-inventory/      # Production folder inventory and cleanup
├── queries/                # Saved SQL query editor and runner
├── api/                    # REST API (22 endpoints, token auth)
├── includes/               # Shared components (auth, config, db, services)
├── database/               # Database schema
├── tools/                  # Utility and migration scripts
├── scripts/                # Development/CI scripts
├── storage/                # Runtime data (gitignored)
├── docs/                   # Documentation
├── reports/                # Audit output (gitignored)
└── tests/                  # PHPUnit tests
```

## Tech Stack

| Component | Technology |
|-----------|------------|
| Backend | PHP 8.4 |
| Database | SQLite 3.43 |
| Frontend | Bootstrap 5.3, vanilla HTML/CSS |
| Container | Podman / Docker |
| Server | IIS (production), Apache (container), PHP built-in server (dev) |

## Quick Start

### Container (Recommended)

```bash
podman-compose up -d --build
# Access at http://localhost:8765
```

### Local Development

```bash
composer install
./scripts/setup.sh
php -S localhost:8383 dev_router.php
```

See [Development Guide](docs/development/development.md) for detailed setup instructions.

## Development Commands

```bash
# Testing
composer test               # Run tests
composer test:coverage      # With coverage report

# Code Quality
composer lint               # Check code style (PSR-12)
composer fix                # Auto-fix code style
composer phpstan            # Static analysis

# Security
composer security           # Run security checks

# Accessibility
npm run lighthouse          # Run accessibility audit
```

## CI/CD

All checks run automatically on push and pull request:

| Workflow | Purpose |
|----------|---------|
| Tests | PHPUnit test suite |
| Static Analysis | PHPStan level 5 |
| Lint | PHP CodeSniffer PSR-12 |
| Security | Dependency audit, code scanning |
| Lighthouse | Accessibility audit (100% threshold) |
| axe-core | WCAG 2.1 AA accessibility checks |

## Configuration

Create `config.local.php` to override default paths:

```php
<?php
// Production storage path
define('STORAGE_DIR', '/var/www/data/lsapp/');
```

See [Deployment Guide](docs/development/deployment.md) for environment-specific configuration.

## License

Internal use only.

## Statement on the use of Large Language Models (LLMs a.k.a AI)

The code in this repository is almost 100% generated by a combination of Claude Code, OpenAI Codex, and MS Co-Pilot. That said, this is not a "vibe-coded" app in that 1) output has been carefully reviewed, and 2) we've created siginficant guardrails through significant and thorough unit testing, numerous CI scanning processes, as well as regular, targetted penetration tests using non-AI tooling (e.g. Zap). We take security and a11y seriously and agentic LLMs have enabled us to add broad support for these technologies that would have been previously impossible wihtin our resource contraints.
