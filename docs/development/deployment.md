# Deployment Guide

This guide covers deploying the Course Management System in various environments.

## Deployment Options

| Environment | Use Case | Complexity |
|-------------|----------|------------|
| Container (Podman/Docker) | Development, staging, Linux servers | Low |
| Windows Server / IIS | Enterprise Windows environments | Medium |
| Apache/Nginx | Linux web servers | Medium |

## Container Deployment (Recommended)

The container deployment is the simplest option, handling all configuration automatically.

### Prerequisites

- Podman or Docker
- podman-compose or docker-compose

### Quick Start

```bash
# Start the application
podman-compose up -d --build

# Access at http://localhost:8765
```

The container self-initializes on first run:
- Creates the database
- Imports seed data from `legacy-data/`
- Configures storage paths

### Container Commands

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

# Access container shell
podman exec -it lsapp /bin/bash
```

### Reset and Redeploy

To completely reset the application:

```bash
# Stop the container
podman-compose down

# Remove the data volume (deletes database and uploads)
podman volume rm lsapp-data

# Rebuild and start fresh
podman-compose up -d --build
```

### Full Clean Slate

Remove everything including cached images:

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

**Backup data:**
```bash
# Find the volume mount point
podman volume inspect lsapp-data

# Copy files from container
podman cp lsapp:/var/www/data ./backup
```

**Restore data:**
```bash
podman cp ./backup/. lsapp:/var/www/data/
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

### Port Configuration

Default port is 8765. To change, edit `podman-compose.yml`:

```yaml
ports:
  - "8080:80"  # Change 8765 to desired port
```

## Windows Server / IIS Deployment

For enterprise Windows environments with existing IIS infrastructure.

### Prerequisites

- Windows Server 2016 or later
- IIS with PHP 8.4+ (via PHP Manager or manual CGI/FastCGI)
- SQLite3 PHP extension enabled
- Write permissions for the storage directory

### Installation Steps

#### 1. Copy Application Files

Copy application files to IIS web root:
```
C:\inetpub\wwwroot\lsapp\
```

#### 2. Create Storage Directory

Create storage directory **outside** the web root for security:
```
D:\inetpub\data\lsapp\
```

Create subdirectories:
```
D:\inetpub\data\lsapp\sync\
D:\inetpub\data\lsapp\sync\logs\
D:\inetpub\data\lsapp\uploads\
D:\inetpub\data\lsapp\uploads\course-changes\
```

#### 3. Configure Storage Path

Create `config.local.php` in the application root:

```php
<?php
// Windows production configuration
define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');
```

#### 4. Set Encryption Key

Set the `LSAPP_ENCRYPTION_KEY` environment variable on the Application Pool. This key encrypts API tokens stored in the database (demographic API, CHES email service).

Generate a key: `php -r "echo base64_encode(random_bytes(32));"`

In IIS Manager: Application Pools > your pool > Advanced Settings > Environment Variables > Add `LSAPP_ENCRYPTION_KEY`.

#### 5. Set Directory Permissions

Grant the IIS application pool identity full control over:
- Storage directory: `D:\inetpub\data\lsapp\`
- Application directory (for session files)

Example for `DefaultAppPool`:
```powershell
icacls "D:\inetpub\data\lsapp" /grant "IIS AppPool\DefaultAppPool:(OI)(CI)F"
```

#### 5. Initialize Database

```cmd
sqlite3 D:\inetpub\data\lsapp\course_management.db < database/schema.sql
php tools/clean_and_import.php
```

### IIS Configuration

Create or update `web.config`:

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

### Authentication Setup

The private site uses IIS Basic Authentication over HTTPS: the browser prompts
for IDIR credentials, IIS validates them, and the application reads the resulting
`REMOTE_USER` (`IDIR\username`). See Microsoft's [Basic Authentication setup](https://learn.microsoft.com/en-us/iis/configuration/system.webserver/security/authentication/basicauthentication)
and [remote username formats](https://learn.microsoft.com/en-us/iis/web-development-reference/native-code-api-reference/ihttpuser-getremoteusername-method).

**Enable Basic Authentication:**
1. Open IIS Manager
2. Select the site
3. Open "Authentication"
4. Enable "Basic Authentication"
5. Disable "Anonymous Authentication" for the private site
6. Require HTTPS and configure the IDIR logon domain as needed

Public endpoints (including the analytics script and collector) belong on the
public site with anonymous access; they must not inherit the private site's
Basic Authentication requirement.

### Storage Paths Reference

| Setting | Example Path |
|---------|--------------|
| Storage | `D:\inetpub\data\lsapp\` |
| Database | `D:\inetpub\data\lsapp\course_management.db` |
| Sync files | `D:\inetpub\data\lsapp\sync\` |
| Uploads | `D:\inetpub\data\lsapp\uploads\` |

### Troubleshooting Windows

**Database connection errors:**
- Verify path in `config.local.php` uses double backslashes (`\\`) or forward slashes (`/`)

**Permission denied:**
- Check IIS application pool identity has write access to storage

**PHP not executing:**
- Ensure PHP is configured in IIS via PHP Manager or Handler Mappings
- Verify `pdo_sqlite` extension is enabled

## Apache Deployment

For Linux servers with Apache.

### Prerequisites

- Apache 2.4+
- PHP 8.4+ with mod_php or PHP-FPM
- SQLite3 PHP extension

### Virtual Host Configuration

```apache
<VirtualHost *:80>
    ServerName lsapp.example.com
    DocumentRoot /var/www/lsapp

    <Directory /var/www/lsapp>
        AllowOverride All
        Require all granted
    </Directory>

    # PHP-FPM (if using)
    <FilesMatch \.php$>
        SetHandler "proxy:unix:/var/run/php/php8.4-fpm.sock|fcgi://localhost"
    </FilesMatch>
</VirtualHost>
```

### Storage Setup

```bash
# Create storage directory
sudo mkdir -p /var/www/data/lsapp/{sync/logs,uploads/course-changes}

# Set ownership
sudo chown -R www-data:www-data /var/www/data/lsapp

# Create config override
echo "<?php define('STORAGE_DIR', '/var/www/data/lsapp/');" > /var/www/lsapp/config.local.php
```

### Initialize Database

```bash
sqlite3 /var/www/data/lsapp/course_management.db < /var/www/lsapp/database/schema.sql
php /var/www/lsapp/tools/clean_and_import.php   # or just run ./scripts/setup.sh
```

## Nginx Deployment

For Linux servers with Nginx and PHP-FPM.

### Server Block Configuration

```nginx
server {
    listen 80;
    server_name lsapp.example.com;
    root /var/www/lsapp;
    index index.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # Deny access to sensitive files
    location ~ /\.(env|git) {
        deny all;
    }
}
```

## Sub-Applications

The application is organized into many sub-application directories (audit, content-inventory, course-changes, documentation, feedback, learninghub, links, newsletters, openaccess, partners, partners-development, queries, resource-review, scheduling, settings, surveys, sync, timeoff, and more). Two are partner/public-facing:

| Path | Directory | Description |
|------|-----------|-------------|
| `/learninghub/` | `learninghub/` | Partner portal for LearningHUB contacts |
| `/resource-review/` | `resource-review/` | Learning resource alignment review tool |

In development, `dev_router.php` handles routing for all three paths. In production (IIS/Apache/Nginx), configure each as a separate virtual directory or location block pointing to the corresponding subdirectory, with the same authentication and PHP handler as the main app. Both sub-apps share the main database and assets from `/lsapp/assets/`.

## Configuration Reference

### Default Paths by Environment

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

// Windows/IIS production
define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');
// or
define('STORAGE_DIR', 'D:/inetpub/data/lsapp/');
```

## Health Checks

### Verify Application

```bash
# Check HTTP response
curl -s -o /dev/null -w "%{http_code}" http://localhost:8765/

# Expected: 200 (or 403 if auth required)
```

### Verify Database

```bash
# Local
sqlite3 storage/course_management.db "SELECT COUNT(*) FROM courses;"

# Container
podman exec lsapp sqlite3 /var/www/data/course_management.db "SELECT COUNT(*) FROM courses;"
```

### Check Logs

```bash
# Container logs
podman-compose logs -f

# Apache logs
tail -f /var/log/apache2/error.log

# IIS logs
# Check C:\inetpub\logs\LogFiles\
```

## Backup and Recovery

### Database Backup

```bash
# Simple copy (while app is idle)
cp storage/course_management.db backup/course_management_$(date +%Y%m%d).db

# SQLite backup command (safe during operation)
sqlite3 storage/course_management.db ".backup backup/course_management.db"
```

### Full Backup

```bash
# Backup entire storage directory
tar -czf lsapp_backup_$(date +%Y%m%d).tar.gz storage/
```

### Recovery

```bash
# Restore database
cp backup/course_management.db storage/

# Restore full storage
tar -xzf lsapp_backup_20240115.tar.gz
```
