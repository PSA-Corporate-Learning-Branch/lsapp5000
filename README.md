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
| [Development](docs/development.md) | Container-based dev setup, code quality tools, project structure |
| [Development (Native)](docs/development-native.md) | Local PHP dev setup without containers |
| [Deployment](docs/deployment.md) | Container, Windows/IIS, Apache/Nginx deployment |
| [Administrator Guide](docs/administrator-guide.md) | Using the application, managing courses and change requests |
| [Email Notifications](docs/email-notifications.md) | CHES email integration, templates, admin UI |
| [Testing](docs/testing.md) | PHPUnit setup, test structure, CI/CD |

Strategic assessments and migration plans are in [docs/assessments/](docs/assessments/).

## Key Features

- **Course Catalog**: Browse, search, and filter courses with full-text search
- **Class Scheduling**: Manage scheduled course instances with venue and enrollment tracking
- **People Management**: Track instructors, developers, and staff
- **Change Request System**: Structured workflow for course modifications
- **Email Notifications**: Templated emails via CHES with admin UI and audit log
- **Resource Reviews**: Evaluate learning resources against BCPS learning principles
- **Data Sync**: Import and synchronize with external learning systems
- **Learning Hub Integration**: Partner and platform tracking

## Project Structure

```
lsapp5000/
├── *.php                   # App views (index, courses, people, etc.)
├── course-changes/         # Change request workflow
├── resource-review/        # Resource review tool (BCPS principle alignment)
├── sync/                   # Data synchronization
├── learninghub/            # Partner portal (LearningHUB)
├── includes/               # Shared components (auth, config, db)
├── database/               # Database schema
├── tools/                  # Utility/maintenance scripts
├── scripts/                # Development/CI scripts
├── storage/                # Runtime data (gitignored)
├── emails/                 # Email template admin UI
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
