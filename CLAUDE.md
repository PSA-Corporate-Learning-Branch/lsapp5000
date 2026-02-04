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
# Start PHP development server
php -S localhost:8000

# Or use your local web server (Apache/Nginx) 
# Place files in your web server's document root
```

## Architecture

The application follows a traditional PHP architecture with direct database queries:

### Core Components

1. **Configuration** (`includes/config.php`): Defines storage paths; override with `config.local.php` in root
2. **Database Layer** (`includes/db_connection.php`): PDO connection to SQLite database
3. **Authentication** (`includes/auth.php`): User authentication and CSRF protection
4. **Data Import** (`tools/import_csv_data.php`): Imports CSV files from `data/` directory
5. **UI Pages**: Individual PHP files in root for different views:
   - `courses.php`: Browse and search courses
   - `course_view.php`: View individual course details
   - `course_edit.php`: Edit course information
   - `class_detail.php`: View class details
   - `upcoming_classes.php`: List upcoming classes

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

Foreign key relationships are enforced between:
- `classes` → `courses` and `venues`
- `classes_changes` and `classes_notes` → `classes`
- `courses_people` → `courses` and `people`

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

The setup script imports source data into the SQLite database for querying.

## Key Features

- Course catalog with search and filtering
- Class scheduling with venue management
- People management (instructors, staff)
- Change request tracking
- Notes system for classes
- Featured courses
- Learning Hub integration tracking

### Guidance for writing code

- Do **NOT** use Javascript for anything. Anything at all. If you **MUST** use Javascript to accomplish the task, clearly explain why.
- Use Bootstrtap 5.3+ paying special attention to use -subtle class variations and avoid bg-light classes that do not support color modes.