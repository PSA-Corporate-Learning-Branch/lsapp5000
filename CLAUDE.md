# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

This is a PHP-based course management system that uses SQLite as its database. The application manages courses, classes, venues, and people associated with educational programs.

## Tech Stack

- **Backend**: PHP 8.4
- **Database**: SQLite 3.43
- **Frontend**: HTML, CSS, vanilla JavaScript
- **Server**: PHP built-in server or Apache/Nginx with PHP support

## Commands

### Database Setup
```bash
# Initial setup - creates database and imports CSV data
./setup.sh

# Manual database access
sqlite3 course_management.db

# Import CSV data manually
php import_csv_data.php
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

1. **Database Layer** (`db_connection.php`): PDO connection to SQLite database
2. **Data Import** (`import_csv_data.php`): Imports CSV files from `og-data/` directory
3. **UI Pages**: Individual PHP files for different views:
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

### Data Sources

Original data is stored in `og-data/` directory:
- CSV files: `people.csv`, `venues.csv`, `courses.csv`, `classes.csv`, etc.
- JSON files: `partners.json`, `platforms.json`

The setup script imports this data into the SQLite database for querying.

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