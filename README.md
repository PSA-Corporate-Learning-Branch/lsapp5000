# LSApp - Course Management System

A PHP-based course management system for administering courses, classes, venues, and instructors. Built with SQLite for simple deployment and Bootstrap 5.3 for the UI.

## Tech Stack

| Component | Technology |
|-----------|------------|
| Backend | PHP 8.4 |
| Database | SQLite 3.43 |
| Frontend | Bootstrap 5.3, vanilla HTML/CSS |
| Container | Podman / Docker |
| Server | Apache (container) or PHP built-in server (dev) |

## Quick Start

### Option 1: Container Deployment (Recommended)

```bash
# Start the application
podman-compose up -d --build

# Access at http://localhost:8765
```

The container self-initializes on first run, creating the database and importing seed data automatically.

### Option 2: Local Development

```bash
# Install dependencies
composer install

# Set up database and import data
./setup.sh

# Start development server
php -S localhost:8383 dev_router.php
```

## Container Management

### Basic Commands

```bash
# Start the application
podman-compose up -d

# Start with rebuild (after code changes)
podman-compose up -d --build

# Stop the application
podman-compose down

# View logs
podman-compose logs -f

# Check container status
podman-compose ps
```

### Reset and Redeploy

To completely reset the application data and start fresh:

```bash
# Stop the container
podman-compose down

# Remove the data volume (deletes database and uploads)
podman volume rm lsapp-data

# Rebuild and start fresh
podman-compose up -d --build
```

### Full Clean Slate

To remove everything including cached images:

```bash
podman-compose down
podman volume rm lsapp-data
podman rmi lsapp5000_lsapp
podman-compose up -d --build
```

### Data Persistence

The container stores all persistent data in the `lsapp-data` volume:
- SQLite database (`course_management.db`)
- Sync files and logs
- File uploads

To back up your data:

```bash
# Find the volume mount point
podman volume inspect lsapp-data

# Or copy files directly from container
podman cp lsapp:/var/www/data ./backup
```

### Environment Variables

| Variable | Default | Description |
|----------|---------|-------------|
| `DEV_REMOTE_USER` | `IDIR\ahaggett` | Simulated authenticated user |
| `TZ` | `America/Vancouver` | Container timezone |

Override when starting:

```bash
DEV_REMOTE_USER="IDIR\\username" podman-compose up -d
```

## Local Development

### Development Server

```bash
php -S localhost:8383 dev_router.php
```

The router handles authentication simulation and serves files from the project root.

### Simulating Different Users

```bash
DEV_USER="IDIR\\username" php -S localhost:8383 dev_router.php
```

### Database Setup

For local development, the database lives in `storage/`:

```bash
# Initial setup (interactive)
./setup.sh

# Manual database access
sqlite3 storage/course_management.db

# Re-import data without full reset
php clean_and_import.php
```

### Running Tests

```bash
composer test
# or
./vendor/bin/phpunit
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
│   └── nav.php               # Navigation menu
│
├── config.php                # Application configuration
├── db_connection.php         # Database connection
├── auth.php                  # Authentication handling
├── schema.sql                # Database schema
│
├── legacy-data/              # Seed data (CSV/JSON files)
├── storage/                  # Runtime data (gitignored)
│   ├── course_management.db  # SQLite database
│   ├── sync/                 # Sync uploads and logs
│   └── uploads/              # User uploads
│
├── container/                # Container configuration
│   └── entrypoint.sh         # Container startup script
├── Containerfile             # Container build definition
├── podman-compose.yml        # Container orchestration
│
└── tests/                    # PHPUnit test suites
```

## Configuration

### Default Paths

| Setting | Development | Container |
|---------|-------------|-----------|
| Storage | `./storage/` | `/var/www/data/` |
| Database | `./storage/course_management.db` | `/var/www/data/course_management.db` |
| Sync files | `./storage/sync/` | `/var/www/data/sync/` |
| Uploads | `./storage/uploads/` | `/var/www/data/uploads/` |

### Custom Configuration

Create `config.local.php` to override defaults:

```php
<?php
// Production example - store data outside web root
define('STORAGE_DIR', '/var/www/data/lsapp/');
```

For the container, this is handled automatically via the entrypoint script.

## Database

### Schema Overview

| Table | Description |
|-------|-------------|
| `courses` | Course definitions and metadata |
| `classes` | Scheduled course instances |
| `venues` | Training locations |
| `people` | Instructors and staff |
| `courses_people` | Course-instructor relationships |
| `classes_changes` | Change request tracking |
| `classes_notes` | Notes attached to classes |
| `partners` | Learning hub partners |
| `platforms` | Learning platforms |

### Direct Database Access

```bash
# Local development
sqlite3 storage/course_management.db

# Inside container
podman exec -it lsapp sqlite3 /var/www/data/course_management.db

# Common queries
sqlite3 storage/course_management.db "SELECT COUNT(*) FROM courses;"
sqlite3 storage/course_management.db ".tables"
sqlite3 storage/course_management.db ".schema courses"
```

## Troubleshooting

### Container won't start

Check logs for errors:
```bash
podman-compose logs
```

### Database not initializing

The container auto-initializes only when:
1. The database doesn't exist (or is empty)
2. The `legacy-data/` directory contains seed files

To force re-initialization:
```bash
podman-compose down
podman volume rm lsapp-data
podman-compose up -d
```

### Permission issues in container

```bash
podman exec -it lsapp chown -R www-data:www-data /var/www/data
```

### Port already in use

Change the port mapping in `podman-compose.yml`:
```yaml
ports:
  - "8080:80"  # Change 8765 to any available port
```

### Viewing container shell

```bash
podman exec -it lsapp /bin/bash
```

## Contributing

1. Create a feature branch
2. Make changes
3. Run tests: `composer test`
4. Submit a pull request

## License

Internal use only.
