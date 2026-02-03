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

## Windows Server / IIS Deployment

The application supports deployment on Windows Server 2016+ with IIS.

### Prerequisites

- Windows Server 2016 or later
- IIS with PHP 8.4+ (via PHP Manager or manual CGI/FastCGI setup)
- SQLite3 PHP extension enabled
- Write permissions for the storage directory

### Installation

1. **Copy application files** to your IIS web root (e.g., `C:\inetpub\wwwroot\lsapp\`)

2. **Create storage directory** outside the web root for security:
   ```
   D:\inetpub\data\lsapp\
   ```

3. **Create `config.local.php`** in the application root:
   ```php
   <?php
   // Windows production configuration
   define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');
   ```

4. **Set directory permissions** - Grant the IIS application pool identity (e.g., `IIS AppPool\DefaultAppPool`) full control over:
   - The storage directory (`D:\inetpub\data\lsapp\`)
   - The application directory (for session files if needed)

5. **Initialize the database**:
   ```cmd
   sqlite3 D:\inetpub\data\lsapp\course_management.db < schema.sql
   php clean_and_import.php
   ```

### IIS Configuration

Create or update `web.config` in the application root:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<configuration>
  <system.webServer>
    <defaultDocument>
      <files>
        <add value="index.php" />
      </files>
    </defaultDocument>
    <directoryBrowse enabled="false" />
  </system.webServer>
</configuration>
```

### Authentication

The application reads `REMOTE_USER` from IIS Windows Authentication. Ensure:
- Windows Authentication is enabled on the IIS site
- Anonymous Authentication is disabled (or configured appropriately)

### Storage Paths on Windows

| Setting | Example Path |
|---------|--------------|
| Storage | `D:\inetpub\data\lsapp\` |
| Database | `D:\inetpub\data\lsapp\course_management.db` |
| Sync files | `D:\inetpub\data\lsapp\sync\` |
| Uploads | `D:\inetpub\data\lsapp\uploads\` |

### Troubleshooting Windows

**Database connection errors**: Verify the storage path in `config.local.php` uses double backslashes (`\\`) or forward slashes (`/`).

**Permission denied**: Check that the IIS application pool identity has write access to the storage directory.

**PHP not executing**: Ensure PHP is properly configured in IIS via PHP Manager or Handler Mappings.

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

### Security Scanning

Run OWASP Top 10 security checks locally:

```bash
# Run all security checks (works on Windows, macOS, Linux)
composer security

# Include full Semgrep scan (requires Semgrep installation)
composer security -- --semgrep

# Individual checks
composer security:audit     # Dependency vulnerabilities
composer security:semgrep   # Full Semgrep OWASP scan
```

**What the scanner checks:**

| Check | OWASP Category | Description |
|-------|----------------|-------------|
| Dependency Audit | A06 Vulnerable Components | Known CVEs in composer packages |
| Hardcoded Secrets | A02 Cryptographic Failures | Passwords, API keys in source code |
| Dangerous Functions | A03 Injection | `exec()`, `eval()`, `system()`, etc. |
| SQL Injection | A03 Injection | String interpolation in queries |
| XSS Vulnerabilities | A03 Injection | Unescaped user input in output |

**Install Semgrep for comprehensive scanning:**

```bash
# macOS
brew install semgrep

# Windows/Linux/macOS (via pip)
pip install semgrep
```

**Semgrep rulesets used:**
- `p/owasp-top-ten` - Full OWASP Top 10 coverage
- `p/php` - PHP-specific security rules
- `p/security-audit` - General security patterns
- `p/sql-injection` - SQL injection detection
- `p/xss` - Cross-site scripting detection

Security checks run automatically via GitHub Actions on every push and PR, plus weekly scheduled scans.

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

| Setting | Development | Container | Windows/IIS |
|---------|-------------|-----------|-------------|
| Storage | `./storage/` | `/var/www/data/` | `D:\inetpub\data\lsapp\` |
| Database | `./storage/course_management.db` | `/var/www/data/course_management.db` | `D:\inetpub\data\lsapp\course_management.db` |
| Sync files | `./storage/sync/` | `/var/www/data/sync/` | `D:\inetpub\data\lsapp\sync\` |
| Uploads | `./storage/uploads/` | `/var/www/data/uploads/` | `D:\inetpub\data\lsapp\uploads\` |

### Custom Configuration

Create `config.local.php` to override defaults:

```php
<?php
// Linux/Container production
define('STORAGE_DIR', '/var/www/data/lsapp/');

// Windows/IIS production (use double backslashes or forward slashes)
define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');
// or
define('STORAGE_DIR', 'D:/inetpub/data/lsapp/');
```

For containers, this is handled automatically via the entrypoint script.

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
