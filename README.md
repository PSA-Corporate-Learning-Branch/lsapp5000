# LSApp - Course Management System

A PHP-based course management system for administering courses, classes, venues, and instructors. Built with SQLite for simple deployment and Bootstrap 5.3 for the UI.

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

See [Development Guide](docs/development.md) for detailed setup instructions.

## Documentation

Full documentation index: **[docs/README.md](docs/README.md)**

| Guide | Description |
|-------|-------------|
| [Administrator Guide](docs/administrator-guide.md) | Using the app: courses, classes, people, teams, sync, analytics, newsletters |
| [Development](docs/development.md) | Container-based dev setup, code quality tools, project structure |
| [Development (Native)](docs/development-native.md) | Local PHP dev setup without containers |
| [Deployment](docs/deployment.md) | Container, Windows/IIS, Apache/Nginx deployment |
| [CI/CD & Tooling](docs/ci-cd.md) | GitHub workflows, accessibility testing, security scanning, screenshots |
| [API Reference](docs/api.md) | REST API: 22 endpoints, token auth, rate limiting |
| [Database Schema](docs/schema.md) | All tables, columns, relationships, and separate databases |
| [People Audit](docs/people-audit.md) | Demographic API sync, automatic team assignment, cron setup |
| [Migration Runbook](docs/migrations.md) | All 30+ migration scripts with purpose, order, and dependencies |
| [Email Notifications](docs/email-notifications.md) | CHES email integration, templates, admin UI |
| [Learning Inventory](docs/learning-inventory.md) | Production /Learning folder inventory and cleanup tools |
| [Saved Queries](docs/saved-queries.md) | SQL query editor, CSV export, newsletter attachments |
| [Testing](docs/testing.md) | PHPUnit setup, test structure |

Strategic assessments and migration plans are in [docs/assessments/](docs/assessments/).

## Key Features

- **Course Catalog**: Browse, search, and filter courses with full-text search (FTS5)
- **Class Scheduling**: Manage scheduled course instances with venue and enrolment tracking
- **People Management**: Track instructors, developers, and staff with demographic API audit
- **Change Request System**: Structured workflow for course modifications with comments, files, and timeline
- **Email Notifications**: Templated emails via CHES with admin UI and audit log
- **Resource Reviews**: Evaluate learning resources against BCPS learning principles
- **Data Sync**: Import and synchronize with ELM/PeopleSoft, JSON feed publishing
- **Learning Hub Integration**: Partner portal, course publishing, development partners
- **Taxonomy Management**: Topics, audiences, and delivery methods with descriptions
- **Analytics Dashboard**: Presentation-style stats view (`bythenumbers.php`)
- **Audit Log**: Automatic change tracking via SQLite triggers on all business tables
- **Newsletter System**: Campaign management with separate database
- **Learning Inventory**: Production folder analysis, file browser, and soft-delete cleanup pipeline
- **Saved Queries**: SQL query editor with parameters, CSV export, and newsletter attachment
- **REST API**: 22 endpoints with dual auth (browser session + Bearer token), rate limiting, pagination
- **Profile Images**: Photo upload with crop UI, initials-based avatar placeholders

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
├── learning-inventory/     # Production folder inventory and cleanup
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

See [Deployment Guide](docs/deployment.md) for environment-specific configuration.

## License

Internal use only.
