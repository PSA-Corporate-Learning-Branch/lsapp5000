# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a PHP-based course management system that uses SQLite as its database. The application manages courses, classes, venues, and people associated with educational programs.

## Tech Stack

- **Backend**: PHP 8.4
- **Database**: SQLite 3.43
- **Frontend**: HTML, CSS, **progressively enhanced** vanilla JavaScript that **gracefully degregates**.
- **Server**: PHP built-in server or Apache/Nginx with PHP support

## Commands

### Database Setup
```bash
# Initial setup - creates storage directory, database, and imports CSV data
./scripts/setup.sh

# Manual database access (database is in storage/ directory)
sqlite3 storage/course_management.db

# Import CSV data manually
php tools/import_csv_data.php

# For production, set storage path via environment variable:
STORAGE_DIR=/var/www/data/lsapp/ ./scripts/setup.sh
```

### Development Server
```bash
# Start PHP development server (via dev router)
php -S localhost:8383 dev_router.php

# Override the authenticated user (defaults to IDIR\ahaggett)
DEV_USER="IDIR\otheruser" php -S localhost:8383 dev_router.php

# Or use your local web server (Apache/Nginx)
# Place files in your web server's document root
```

## Architecture

The application follows a traditional PHP architecture with direct database queries:

### Core Components

1. **Configuration** (`includes/config.php`): Defines storage paths; override with `config.local.php` in root
2. **Database Layer** (`includes/db_connection.php`): PDO connection to SQLite database
3. **Authentication** (`includes/auth.php`): User authentication, CSRF protection, and onboarding redirect
4. **App Settings** (`includes/app_settings.php`): Encrypted key-value settings stored in `app_settings` table (libsodium)
5. **Demographic API Client** (`includes/demographic_client.php`): Queries PSA Analytics API for employee data during onboarding, auditing, and team assignment
6. **Data Import** (`tools/import_csv_data.php`): Imports CSV files from `data/` directory
7. **UI Pages**: Individual PHP files in root for different views:
   - `courses.php`: Browse and search courses
   - `course.php`: View individual course details
   - `course_edit.php`: Edit course information
   - `class.php`: View class details
   - `upcoming_classes.php`: List upcoming classes
   - `onboarding.php`: New user onboarding and access request flow
   - `settings.php`: Superadmin settings for API credentials
8. **Resource Review** (`resource-review/`): Standalone sub-app (like `learninghub/`) for learning resource alignment reviews against BCPS learning principles

### Database Schema

The SQLite database contains the following main tables:
- `people`: Staff and instructors
- `venues`: Training locations
- `courses`: Course definitions
- `classes`: Scheduled course instances
- `classes_changes`: Change request tracking
- `classes_notes`: Notes on classes
- `courses_people`: Junction table linking courses to people
- `partners`: Learning hub partners (from JSON)
- `platforms`: Learning platforms (from JSON)
- `teams`: Team definitions with `level3_branch` API mapping and `parent_team_id` hierarchy
- `access_requests`: User onboarding requests (Pending/Approved/Denied)
- `app_settings`: Key-value store for application settings (API credentials stored encrypted)
- `resource_reviews`: Learning resource alignment reviews against BCPS principles

Foreign key relationships are enforced between:
- `classes` → `courses` and `venues`
- `classes_changes` and `classes_notes` → `classes`
- `courses_people` → `courses` and `people`
- `resource_reviews` → `courses` (optional link)

### Directory Structure

**Source Data** (`data/` directory - gitignored):
- CSV files: `people.csv`, `venues.csv`, `courses.csv`, `classes.csv`, etc.
- JSON files: `partners.json`, `platforms.json`
- Used for initial database seeding

**Storage** (`storage/` directory - gitignored):
- `course_management.db`: SQLite database
- `sync/`: Uploaded sync files and intermediate data
- `sync/logs/`: Sync log files
- `uploads/`: User file uploads

In production, the storage directory should be placed below the web root for security. Override the path by creating `config.local.php`:
```php
<?php
define('STORAGE_DIR', '/var/www/data/lsapp/');
```

The encryption key for API tokens is loaded from the `LSAPP_ENCRYPTION_KEY` environment variable (not stored in config files). Generate one with: `php -r "echo base64_encode(random_bytes(32));"`. In development, `dev_router.php` sets a default automatically.

The setup script imports source data into the SQLite database for querying.

## Key Features

- Course catalog with search and filtering
- Class scheduling with venue management
- People management (instructors, staff)
- User onboarding with demographic API lookup and access request workflow
- Change request tracking
- Notes system for classes
- Featured courses
- Learning Hub integration tracking
- Resource review tool for BCPS learning principle alignment

### Onboarding and Access Requests

Users who authenticate via IDIR but are not in the `people` table are redirected to `onboarding.php`. The page queries the PSA demographic API (configured in Settings) to pre-fill their profile:

- **Corporate Learning** division staff are auto-approved and immediately granted access
- All other users submit an access request that appears on `people.php` for any authenticated user to approve or deny
- API credentials (URL and token) are managed via `settings.php` (superadmin only) and stored encrypted using libsodium
- Migration: `php tools/migrate_access_requests.php` (creates `access_requests` table and generates an encryption key)

### People Audit

The system periodically reconciles people records against the PSA demographic API (`Datamart_ELM_peoplesoft_employee_demographic`). The API uses the `x-cdata-authtoken` header for authentication.

**Entry points** (all share the same logic):
- **CLI tool** (`tools/people-audit.php`): Designed for cron. Processes 10 people per run with 1.5s delays between requests. Configurable via `--batch`, `--delay`, `--stale-days`, `--dry-run` flags.
- **Batch audit button** on `people.php`: Superadmin only. Runs the same rate-limited batch from the browser.
- **Refresh from Directory** on `person_view.php`: Audits a single person on demand. Available to all authenticated users.

**What gets synced**: Name, Email, Title, Phone, `level3_branch`, and team assignment (Role).

**Flagging**: People not found in the API are flagged with `audit_flag = 'not_found'`. The flag is cleared automatically if the API returns data on a subsequent audit.

### Teams and Branch Mapping

People are assigned to teams via the `people.Role` column, which references `teams.id`. The `teams.level3_branch` column maps each team to the corresponding value from the demographic API's `level3_branch` field:

| Team ID | Display Name | API `level3_branch` value |
|---------|-------------|--------------------------|
| `Operations` | Operations & Technology | Corp Learning - Ops & Tech |
| `Employees` | Corp Learning All Employees | Corp Learning - All EEs |
| `Leaders` | Corp Learning People Leaders | Corp Learning - People Leaders |
| `Governance` | Planning, Evaluation & Governance | Corp Learning - Gov, Eval & Pl |
| `Coaching` | Coaching Services | *(none — sub-team of Leaders)* |
| `LeadershipDev` | Leadership Development | *(none — sub-team of Leaders)* |

**Sub-team preservation**: Coaching and LeadershipDev are children of Leaders (`parent_team_id = 'Leaders'`). When the API reports `level3_branch = "Corp Learning - People Leaders"` for someone already assigned to Coaching or LeadershipDev, their sub-team assignment is preserved. New people or those in unrelated teams get assigned to Leaders. This logic is implemented in `resolveTeamFromBranch()` in `includes/demographic_client.php`.

**Migrations**:
- `php tools/migrate_people_audit_columns.php` — adds `last_audited_at` and `audit_flag` to people
- `php tools/migrate_team_branches.php` — adds `level3_branch` and `parent_team_id` to teams, `level3_branch` to people, and populates the team mappings

### Resource Reviews

The resource review tool lets staff evaluate learning resources against the 7 BCPS Corporate Learning Framework principles. It lives in the `resource-review/` directory and is served at `/resource-review/` (outside the main `/lsapp/` path, same pattern as `/learninghub/`).

**Architecture**: Standalone sub-app with its own `includes/auth.php`, `includes/header.php`, and `includes/footer.php`. Uses the main app's database, config, and Bootstrap assets. Routed via `dev_router.php` in development and a separate virtual directory in production.

**Review structure** (4 parts, stored in `resource_reviews` table):
1. **Overview** — resource type, name, partner, delivery method, audience, topic, learning outcomes
2. **Priorities and Impact** — learning metrics, organizational outcomes, changing skills
3. **BCPS Principle Alignment** — 7 principles each with Yes/No/Yes & No rating and supporting text, plus overall alignment percentage (25/50/75/100%)
4. **Continuous Improvement** — accessibility, missing content, risk reduction, audience reach, recommended updates, alternative resources

**Key files**:
- `resource-review/index.php` — dashboard with standard sidebar+filters layout
- `resource-review/create.php` — new review form (supports `?courseid=` pre-fill from course catalog)
- `resource-review/edit.php` — edit existing review (owner or admin)
- `resource-review/view.php` — read-only view with Parsedown rendering
- `resource-review/controller.php` — handles create/update POST actions
- `resource-review/includes/form.php` — shared form partial used by create and edit

**Access control**: Any authenticated user can create reviews and view/edit their own. Super users can view and edit all reviews.

**Migration**: `php tools/migrate_resource_reviews.php` — creates `resource_reviews` table and imports legacy JSON files from `legacy-data/reviews/`. The import process handles versioned backup files (`-modified-` suffix) by importing the latest version of each review.

**Config constant**: `RESOURCE_REVIEW_BASE_PATH` (default `/resource-review`) in `includes/config.php`.

### Guidance for writing code

- Do **NOT** use Javascript for anything. Anything at all. If you **MUST** use Javascript to accomplish the task, clearly explain why.
- Use Bootstrtap 5.3+ paying special attention to use -subtle class variations and avoid bg-light classes that do not support color modes.
- **Audit triggers must be updated with schema changes.** When adding, renaming, or removing columns on any table that has audit triggers, update the corresponding triggers in `database/schema.sql`, `tests/setup.sql`, and create a migration script to drop/recreate them on existing databases. The triggers use explicit `json_object()` column lists — new columns are silently missed otherwise.