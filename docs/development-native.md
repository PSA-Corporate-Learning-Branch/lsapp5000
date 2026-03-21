# Native Development Guide (without containers)

This guide covers setting up a local development environment directly on your machine, without using containers.

For the recommended container-based setup, see [development-guide.md](development-guide.md).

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
./scripts/setup.sh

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

Access the application at:
- `http://localhost:8383/lsapp/` — main application
- `http://localhost:8383/learninghub/` — partner portal
- `http://localhost:8383/resource-review/` — resource review tool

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

### Database Direct Access

```bash
# Local development
sqlite3 storage/course_management.db

# Common queries
sqlite3 storage/course_management.db "SELECT COUNT(*) FROM courses;"
sqlite3 storage/course_management.db ".tables"
sqlite3 storage/course_management.db ".schema courses"
```

## Troubleshooting

### Database not found

```bash
# Recreate database
./scripts/setup.sh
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
