# Development Guide

This guide covers setting up a local development environment using Podman containers, code quality tools, and contributing to the Course Management System.

For a native (non-container) setup, see [development-native.md](development-native.md).

## Prerequisites

- [Podman](https://podman.io/getting-started/installation) and [podman-compose](https://github.com/containers/podman-compose)
- Git
- Source data files in `legacy-data/` directory (CSV and JSON files for database seeding)

## Container Development Setup

### 1. Clone the Repository

```bash
git clone <repository-url>
cd lsapp5000
```

### 2. Add Source Data Files

Copy the required CSV and JSON seed files into the `legacy-data/` directory at the project root:

```bash
cp /path/to/your/data-files/*.csv legacy-data/
cp /path/to/your/data-files/*.json legacy-data/
```

Expected files include `people.csv`, `venues.csv`, `courses.csv`, `classes.csv`, `partners.json`, `platforms.json`, and others. These are not included in the repository and must be obtained separately. Without them, the database will be created but will contain no data.

### 3. Build and Start the Container

```bash
podman compose -f .devcontainer/compose.yaml build lsapp-dev
podman compose -f .devcontainer/compose.yaml up -d lsapp-dev
```

On first startup, the entrypoint script will automatically:
- Generate `config.local.php` with container storage paths
- Set up development authentication (`DEV_REMOTE_USER`)
- Create the SQLite database from `database/schema.sql`
- Import seed data from `legacy-data/` (CSV and JSON files)

Access the application at **http://localhost:8765**.

### 4. Verify the Container is Running

```bash
podman ps
```

You should see a container based on `lsapp5000_lsapp-dev` with port `8765->80`.

### Rebuilding the Container

After changes to the Containerfile or entrypoint script:

```bash
podman compose -f .devcontainer/compose.yaml build --no-cache lsapp-dev
podman compose -f .devcontainer/compose.yaml up -d lsapp-dev
```

To clean up unused images:

```bash
podman system prune -a
```

### Resetting the Database

The database lives in a named volume (`lsapp-dev-data`). To reset it:

```bash
podman compose -f .devcontainer/compose.yaml down -v
podman compose -f .devcontainer/compose.yaml up -d lsapp-dev
```

This removes the data volume and re-runs the entrypoint, which will re-create and seed the database.

### Container Shell Access

```bash
podman exec -it <container_name> bash
```

### Using Claude Code in the Container

The container includes Claude Code CLI and a dedicated non-root `claude` user. To run it:

```bash
podman exec -it <container_name> su - claude -c "claude --dangerously-skip-permissions"
```

You will need to authenticate with your Anthropic API key on first run.

## Container Architecture

### Key Files

| File | Purpose |
|------|---------|
| `.devcontainer/Containerfile` | Container image definition (PHP 8.4, Apache, Node.js, Claude Code) |
| `.devcontainer/compose.yaml` | Service definition, volumes, ports, environment |
| `container/entrypoint.sh` | Startup script: config generation, database init, Apache launch |

### Volumes

| Volume | Mount Point | Purpose |
|--------|-------------|---------|
| Project directory | `/var/www/html` | Source code (bind mount, live editing) |
| `lsapp-dev-data` | `/var/www/data` | Database, sync files, uploads (named volume, persists across rebuilds) |

### Environment Variables

| Variable | Default | Purpose |
|----------|---------|---------|
| `DEV_REMOTE_USER` | `IDIR\ahaggett` (set in `.devcontainer/compose.yaml`) | Simulated authenticated user for development |
| `TZ` | `America/Vancouver` | Container timezone |

### Ports

| Host | Container | Service |
|------|-----------|---------|
| 8765 | 80 | Apache (application) |

## Code Quality Tools

> **Use `composer ci` for the whole bundle.** It runs lint + PHPStan +
> security + tests in one command — the same bundle `.githooks/pre-push`
> enforces before every push and main's CI mirrors. The individual commands
> below are useful when iterating on a single tool.
>
> If you haven't already, install the pre-push hook:
> ```bash
> git config core.hooksPath .githooks
> ```
> See [CI/CD and Developer Tooling](ci-cd.md) for the full model.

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
echo "DEV_REMOTE_USER=IDIR\ahaggett" > .env

# Start server
php -S localhost:8383 dev_router.php &

# Run accessibility audit
npm run lighthouse
```

The audit targets `http://localhost:8383` under base path `/lsapp`; the default accessibility threshold is 100.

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
├── course.php           # Individual course details
├── course_edit.php           # Edit course information
├── class.php                 # Class instance details
├── upcoming_classes.php      # Scheduled classes list
├── partners/                 # Learning hub partners sub-app
├── people.php                # Instructors and staff
│
├── course-changes/           # Change request workflow
│   ├── index.php             # List all change requests
│   ├── create.php            # Submit new request
│   ├── view.php              # View request details
│   └── edit.php              # Edit existing request
│
├── resource-review/          # Resource review tool (served at /resource-review/)
│   ├── index.php             # Review dashboard (standard layout)
│   ├── create.php            # New review form
│   ├── view.php              # Read-only review display
│   ├── edit.php              # Edit existing review
│   ├── controller.php        # Create/update POST handler
│   └── includes/             # Sub-app auth, header, footer, form partial
│
├── learninghub/              # Partner portal (served at /learninghub/)
│   ├── index.php             # Partner landing page
│   └── partners/             # Partner dashboards
│
├── sync/                     # Data synchronization
│   ├── index.php             # Sync dashboard
│   ├── process.php           # Process uploaded files
│   └── elm-course-sync.php   # ELM course sync
│
├── includes/                 # Shared components
│   ├── header.php            # HTML head and navigation
│   ├── footer.php            # Footer and scripts
│   ├── navigation.php        # Single source for the nav menu
│   ├── auth.php              # Authentication handling
│   ├── config.php            # Application configuration
│   ├── db_connection.php     # Database connection
│   ├── dev_auth.php          # Development auth bypass
│   └── Parsedown.php         # Markdown parser (third-party)
│
├── database/                 # Database schema
│   └── schema.sql            # Main database schema
│
├── container/                # Container support
│   └── entrypoint.sh         # Container startup script
│
├── .devcontainer/            # Container definitions
│   ├── Containerfile         # Image definition
│   └── compose.yaml          # Service composition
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

### Schema Overview

| Table | Description |
|-------|-------------|
| `courses` | Course definitions and metadata |
| `classes` | Scheduled course instances |
| `venues` | Training locations |
| `people` | Instructors and staff |
| `courses_people` | Course-instructor relationships |
| `courses_changes` | Change request system |
| `resource_reviews` | Learning resource alignment reviews |
| `partners` | Learning hub partners |
| `platforms` | Learning platforms |

### Full-Text Search

The `courses_fts` virtual table provides full-text search across course content:
- Course name, description, abstract
- Topics, audience, keywords
- Prerequisites

Triggers automatically keep the FTS index in sync with the courses table.

### Direct Access (in container)

```bash
podman exec -it <container_name> sqlite3 /var/www/data/course_management.db

# Common queries
podman exec -it <container_name> sqlite3 /var/www/data/course_management.db "SELECT COUNT(*) FROM courses;"
podman exec -it <container_name> sqlite3 /var/www/data/course_management.db ".tables"
```

## Coding Standards

### PHP Guidelines

- **No JavaScript** unless absolutely necessary (progressive enhancement only)
- Use Bootstrap 5.3+ with `-subtle` class variations
- Avoid `bg-light` classes (don't support color modes)
- Use PDO with prepared statements for all database queries
- Escape all output with `htmlspecialchars()`
- Use `sanitizeText()` on all user-supplied text before storing (normalizes Word/Outlook paste artifacts — smart quotes, em dashes, non-breaking spaces, zero-width chars). Use `trim()` for URLs, emails, and structured values

### File Organization

- One page per PHP file (traditional PHP structure)
- Shared components in `includes/`
- All runtime data in `storage/` (local) or `/var/www/data/` (container) — both gitignored

### Git Workflow

1. Create a feature branch from `main`
2. Make changes following coding standards
3. Run all checks with `composer ci` (lint + PHPStan + security + tests)
4. Commit with descriptive message
5. Push — the pre-push hook runs `composer ci` again as a gate

## CI/CD

CI is **local-first**: `composer ci` (lint + PHPStan + security + PHPUnit) runs via the `.githooks/pre-push` hook before every push. The GitHub Actions workflows are a backstop that runs only on pushes to `main`, and their push triggers are currently commented out to conserve Actions minutes. Nothing runs on pull requests. See [CI/CD and Developer Tooling](ci-cd.md) for the full model and rationale.
