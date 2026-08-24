# LSApp - Course Management System

LSApp is the Corporate Learning Branch's operating system for courses, classes, people, communications, content, and reporting. It integrates with ELM/PeopleSoft, CHES, the demographic API, GitHub, CHEFS, and LearningHUB.

## Documentation

Start with the [full documentation index](docs/README.md) or [recent changes](CHANGELOG.md).

| Guide | Description |
|-------|-------------|
| [Administrator Guide](docs/guides/administrator-guide.md) | Feature map, access levels, and common tasks |
| [Courses](docs/guides/courses.md) | Catalog, course editing, requests, repositories, and publishing |
| [Classes](docs/guides/classes.md) | Class lists, details, enrolment, and date requests |
| [Venues](docs/guides/venues.md) | Training locations and class assignment |
| [Calendar](docs/guides/calendar.md) | Calendar views and live iCalendar subscriptions |
| [Curriculum Manager](docs/guides/curriculum-manager.md) | Catalog gaps, requests, reviews, change activity, and partner changes |
| [People and Teams](docs/guides/people-and-teams.md) | Directory, profiles, teams, functions, and access |
| [Admin and Settings](docs/guides/admin-and-settings.md) | Admin tools, integrations, scheduler, and backups |
| [Codebase Guide](docs/development/codebase-guide.md) | Application structure, request flow, services, and tests |
| [Development](docs/development/development.md) | Local setup and development workflow |
| [Deployment](docs/development/deployment.md) | Container and web-server deployment |

Strategic assessments and migration plans are in [docs/assessments/](docs/assessments/).

## Key Features

- **Courses and publishing**: Catalog search and editing, delivery models, course-team roles, GitHub repo scaffolding or legacy-folder conversion, private/public course sites, and code-gated open access
- **Curriculum governance**: Curriculum health dashboard, new-course requests, change requests, resource reviews, taxonomy coverage, and steward tracking
- **Classes and calendars**: Class records, venues, bulk date creation, term scheduling, facilitator responses, exports, and revocable iCalendar feeds
- **People and organizations**: Staff profiles, teams, functions, leave, corporate and development partners, onboarding, and demographic audits
- **ELM and LearningHUB**: Course and enrolment sync, feed publishing, ELM-managed field protection, and partner-managed catalog content
- **Email and newsletters**: CHES notifications, templates, queues, daily digests, scheduled campaigns, subscriber management, and delivery logs
- **Surveys**: CHEFS configuration, response sync, reporting, and CSV export
- **Content inventory**: Multi-source scanning, recursive folder browsing, duplicate detection, course-folder assignment, deletion review, trash staging, and purge
- **Documentation and feedback**: GitHub-synced documentation authoring plus pinned page feedback with attachments and two-way GitHub Issues sync
- **Search and reporting**: Global search, dashboards, analytics, and read-only saved queries across the main, surveys, and content-inventory databases with CSV/XLSX export
- **Administration and platform services**: Taxonomy, links, settings, audit logs, RBAC, CSRF protection, scheduled tasks, verified backups, and health monitoring
- **REST API**: Session or bearer-token access with rate limiting for core operational data and admin services

## Project Structure

```
lsapp5000/
├── *.php                   # App views (index, courses, people, teams, etc.)
├── course-changes/         # Course change request workflow
├── scheduling/             # Term and facilitator scheduling
├── resource-review/        # Resource review tool (BCPS principle alignment)
├── sync/                   # Data sync dashboard, ELM import, feed publishing
├── learninghub/            # Partner portal (LearningHUB)
├── newsletters/            # Newsletter/campaign management
├── surveys/                # CHEFS survey sync and reporting
├── timeoff/                # Leave calendar and personal leave
├── documentation/          # GitHub-synced documentation UI
├── feedback/               # Page feedback and GitHub issue sync
├── settings/               # App settings hub (API credentials, CHES config)
├── partners-development/   # Development partners management
├── audit/                  # Audit log viewer
├── content-inventory/      # Production folder inventory and cleanup
├── queries/                # Saved SQL query editor and runner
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
| Frontend | Bootstrap 5.3, vanilla HTML/CSS, HTMx and vanilla javascript |
| Container | Podman / Docker |
| Server | IIS (production), Apache (container), PHP built-in server (dev) |
| Philosophy | A11y-first, progressive enhancement, graceful degradation, HTML platform native |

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

Checks are tiered by speed — see [CI/CD](docs/development/ci-cd.md) for the
full model. Not everything runs on every push:

| Workflow | Runs on | Purpose |
|----------|---------|---------|
| Tests | push, PR | PHPUnit test suite |
| Static Analysis | push, PR | PHPStan level 5 |
| Lint | push, PR | PHP CodeSniffer PSR-12 |
| Security | push, PR, weekly | Composer dependency audit + Semgrep, gating on findings a PR **introduces** |
| Nuclei | nightly 17:20 UTC | Dynamic vulnerability scan against a running instance; opens an issue on failure |
| axe-core | nightly 16:05 UTC, push to `main` | WCAG 2.2 AA checks in light, dark, and forced-colors modes; opens an issue on failure |
| Lighthouse | manual only | Standalone accessibility audit, superseded by axe-core as the gate |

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

## Use of AI

Most code was produced with Claude Code, OpenAI Codex, or Microsoft Copilot. Changes are reviewed and checked through automated tests, static analysis, accessibility and security scans, and periodic penetration testing with non-AI tools such as OWASP ZAP.
