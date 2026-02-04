# Development Guide

This guide covers setting up your local development environment, testing, and contributing to the Course Management System.

## Prerequisites

- PHP 8.4+
- Composer
- SQLite3
- Node.js 20+ (for accessibility testing)
- Git

## Local Development Setup

### 1. Clone and Install Dependencies

```bash
git clone <repository-url>
cd lsapp5000

# Install PHP dependencies
composer install

# Install Node dependencies (for Lighthouse accessibility testing)
npm install
```

### 2. Database Setup

```bash
# Interactive setup (creates storage/, database, imports seed data)
./setup.sh

# Or manually:
mkdir -p storage/sync/logs storage/uploads/course-changes
sqlite3 storage/course_management.db < database/schema.sql
php tools/clean_and_import.php
```

### 3. Start Development Server

```bash
# Using the dev router (handles auth simulation)
php -S localhost:8383 dev_router.php

# Or simple server (requires .env file for auth)
echo "DEV_REMOTE_USER=IDIR\\yourusername" > .env
php -S localhost:8000
```

Access the application at `http://localhost:8383` (or `:8000`).

### Simulating Different Users

The development server simulates authentication via `REMOTE_USER`. Configure via:

**Option 1: Environment variable**
```bash
DEV_USER="IDIR\\username" php -S localhost:8383 dev_router.php
```

**Option 2: `.env` file**
```bash
echo "DEV_REMOTE_USER=IDIR\\username" > .env
php -S localhost:8000
```

The user must exist in the `people` table to access the application.

## Code Quality Tools

### Testing

```bash
# Run all tests
composer test

# Run with coverage report
composer test:coverage

# Run specific test file
./vendor/bin/phpunit tests/Unit/DatabaseConnectionTest.php
```

### Static Analysis (PHPStan)

PHPStan catches type errors and potential bugs at level 5.

```bash
# Run static analysis
composer phpstan
```

Configuration: `phpstan.neon`

### Linting (PHP CodeSniffer)

Code style enforcement using PSR-12 standard.

```bash
# Check code style
composer lint

# Auto-fix code style issues
composer fix
```

Configuration: `phpcs.xml`

**PSR-12 exclusions for this project:**
- Side effects allowed (PHP files with output)
- Non-namespaced code allowed (traditional PHP structure)
- Alternative control structures allowed (`if/endif` in templates)
- Line length warning at 200 characters

### Accessibility Testing (Lighthouse)

Automated accessibility audits on all views.

```bash
# Seed test database
php scripts/seed-lighthouse-data.php

# Create auth file
echo "DEV_REMOTE_USER=lighthouse-user" > .env

# Start server
php -S localhost:8000 &

# Run accessibility audit
npm run lighthouse
```

All pages must score 90%+ on accessibility.

### Security Scanning

```bash
# Run all security checks
composer security

# Include Semgrep (if installed)
composer security -- --semgrep

# Individual checks
composer security:audit     # Dependency vulnerabilities
composer security:semgrep   # Full OWASP scan
```

**What gets checked:**

| Check | OWASP Category | Description |
|-------|----------------|-------------|
| Dependency Audit | A06 Vulnerable Components | Known CVEs in composer packages |
| Hardcoded Secrets | A02 Cryptographic Failures | Passwords, API keys in source |
| Dangerous Functions | A03 Injection | `exec()`, `eval()`, `system()` |
| SQL Injection | A03 Injection | String interpolation in queries |
| XSS Vulnerabilities | A03 Injection | Unescaped user input |

**Install Semgrep for comprehensive scanning:**
```bash
# macOS
brew install semgrep

# Windows/Linux/macOS (via pip)
pip install semgrep
```

## Project Structure

```
lsapp5000/
├── index.php                 # Dashboard
├── courses.php               # Course catalog with search
├── course_view.php           # Individual course details
├── course_edit.php           # Edit course information
├── class_detail.php          # Class instance details
├── upcoming_classes.php      # Scheduled classes list
├── partners.php              # Learning hub partners
├── people.php                # Instructors and staff
│
├── course-changes/           # Change request workflow
│   ├── index.php             # List all change requests
│   ├── create.php            # Submit new request
│   ├── view.php              # View request details
│   └── edit.php              # Edit existing request
│
├── sync/                     # Data synchronization
│   ├── index.php             # Sync dashboard
│   ├── process.php           # Process uploaded files
│   └── elm-course-sync.php   # ELM course sync
│
├── includes/                 # Shared components
│   ├── header.php            # HTML head and navigation
│   ├── footer.php            # Footer and scripts
│   ├── nav.php               # Navigation menu
│   ├── auth.php              # Authentication handling
│   ├── config.php            # Application configuration
│   ├── db_connection.php     # Database connection
│   ├── dev_auth.php          # Development auth bypass
│   └── Parsedown.php         # Markdown parser (third-party)
│
├── database/                 # Database schema
│   └── schema.sql            # Main database schema
│
├── tools/                    # Utility scripts
│   ├── clean_and_import.php  # Data import
│   ├── setup_fts.php         # Full-text search setup
│   └── ...                   # Other maintenance tools
│
├── tests/                    # PHPUnit test suites
│   ├── Unit/                 # Unit tests
│   └── Integration/          # Integration tests
│
├── scripts/                  # Development/CI scripts
│   ├── setup.sh              # Database setup
│   ├── lighthouse-audit.js   # Accessibility testing
│   ├── capture-screenshots.js
│   └── seed-lighthouse-data.php
│
└── docs/                     # Documentation
```

## Database

### Direct Access

```bash
# Local development
sqlite3 storage/course_management.db

# Common queries
sqlite3 storage/course_management.db "SELECT COUNT(*) FROM courses;"
sqlite3 storage/course_management.db ".tables"
sqlite3 storage/course_management.db ".schema courses"
```

### Schema Overview

| Table | Description |
|-------|-------------|
| `courses` | Course definitions and metadata |
| `classes` | Scheduled course instances |
| `venues` | Training locations |
| `people` | Instructors and staff |
| `courses_people` | Course-instructor relationships |
| `courses_changes` | Change request system |
| `partners` | Learning hub partners |
| `platforms` | Learning platforms |

### Full-Text Search

The `courses_fts` virtual table provides full-text search across course content:
- Course name, description, abstract
- Topics, audience, keywords
- Prerequisites

Triggers automatically keep the FTS index in sync with the courses table.

## Coding Standards

### PHP Guidelines

- **No JavaScript** unless absolutely necessary (progressive enhancement only)
- Use Bootstrap 5.3+ with `-subtle` class variations
- Avoid `bg-light` classes (don't support color modes)
- Use PDO with prepared statements for all database queries
- Escape all output with `htmlspecialchars()`

### File Organization

- One page per PHP file (traditional PHP structure)
- Shared components in `includes/`
- All runtime data in `storage/` (gitignored)

### Git Workflow

1. Create a feature branch from `main`
2. Make changes following coding standards
3. Run all checks:
   ```bash
   composer lint
   composer phpstan
   composer test
   ```
4. Commit with descriptive message
5. Push and create pull request

## CI/CD Workflows

All checks run automatically on push and pull request:

| Workflow | File | Triggers |
|----------|------|----------|
| Tests | `.github/workflows/tests.yml` | All pushes |
| Static Analysis | `.github/workflows/static-analysis.yml` | All pushes |
| Lint | `.github/workflows/lint.yml` | All pushes |
| Security | `.github/workflows/security.yml` | All pushes, weekly |
| Lighthouse | `.github/workflows/lighthouse.yml` | PHP/CSS changes |

## Troubleshooting

### Database not found

```bash
# Recreate database
./setup.sh
```

### Permission denied on storage/

```bash
chmod -R 755 storage/
```

### PHP extensions missing

Ensure these extensions are enabled in `php.ini`:
- `pdo_sqlite`
- `sqlite3`

### Tests failing

```bash
# Create test database
mkdir -p tests
touch tests/test_database.db

# Run tests
composer test
```
