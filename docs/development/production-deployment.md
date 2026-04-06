# Production Deployment Guide

Step-by-step guide for deploying lsapp5000 to the KEPLER Windows/IIS production server.

---

## 1. Prerequisites

- Windows Server with IIS and PHP 8.4+
- PHP extensions: `pdo_sqlite`, `sodium`, `mbstring`
- Write access to a data directory outside the web root (e.g., `D:\inetpub\data\lsapp\`)
- Windows Authentication enabled in IIS for the main app
- The legacy CSV/JSON seed data files in `legacy-data/`

---

## 2. Environment Variable

Set the encryption key on the IIS Application Pool (**not** in config files):

```
LSAPP_ENCRYPTION_KEY=<base64-encoded 32-byte key>
```

Generate one:
```bash
php -r "echo base64_encode(random_bytes(32));"
```

**IIS steps:** Application Pools → your pool → Advanced Settings → Environment Variables → Add `LSAPP_ENCRYPTION_KEY`.

---

## 3. Create config.local.php

Place in the application root alongside `index.php`:

```php
<?php
// Storage — MUST be outside web root
define('STORAGE_DIR', 'D:\\inetpub\\data\\lsapp\\');

// Public URL for generating absolute links (emails, feeds)
define('APP_PUBLIC_URL', 'https://your-internal-domain.gov.bc.ca');

// Published JSON feeds (symlinked across app pools)
define('PUBLISH_DIR', 'E:/WebSites/lsapp-data/');

// Open access public URL (external-facing domain)
define('OPEN_ACCESS_PUBLIC_URL', 'https://learn.bcpublicservice.gov.bc.ca/openaccess');

// Content inventory — both content folders
define('CONTENT_INVENTORY_SOURCES', [
    'learning' => [
        'label'      => 'Learning (Intranet)',
        'scan_root'  => 'E:/WebSites/Prod/BCPSA/Intranet/wwwroot/Learning',
        'base_url'   => 'https://gww.bcpublicservice.gov.bc.ca/learning/',
        'trash_root' => 'E:\\Learning\\_trash',
    ],
    'public' => [
        'label'      => 'Public (NonSSO)',
        'scan_root'  => 'E:/WebSites/NonSSOLearning',
        'base_url'   => 'https://learn.bcpublicservice.gov.bc.ca/',
        'trash_root' => 'E:\\NonSSOLearning\\_trash',
    ],
]);
```

---

## 4. Create Storage Directories

Run the setup script, or create manually:

```powershell
$root = "D:\inetpub\data\lsapp"
New-Item -ItemType Directory -Force -Path `
    "$root", `
    "$root\sync", `
    "$root\sync\logs", `
    "$root\uploads", `
    "$root\uploads\course-changes", `
    "$root\uploads\profile-images", `
    "$root\cache\github", `
    "$root\publish"

# Grant IIS app pool identity full control
icacls $root /grant "IIS AppPool\YourAppPoolName:(OI)(CI)F"
```

---

## 5. Initial Database Setup

```bash
# From the application root:
php scripts/setup.sh
```

Or manually:

```bash
# Create database from schema
sqlite3 D:\inetpub\data\lsapp\course_management.db < database\schema.sql

# Import seed data (includes CSV/JSON people, courses, classes, venues,
# partners, functions, course change requests, and resource reviews)
php tools/import_csv_data.php

# Set up full-text search
php tools/setup_fts.php
```

---

## 6. Run Migrations

Run all migration scripts. They are idempotent — safe to run multiple times. Order matters for the first group; the rest are independent.

```bash
# Core (run in order)
php tools/migrate_audit_log.php
php tools/migrate_people_audit_columns.php
php tools/migrate_people_org_columns.php
php tools/migrate_people_jobcode.php
php tools/migrate_people_names.php
php tools/migrate_people_guid.php
php tools/migrate_people_preferred_name.php
php tools/migrate_profile_image.php
php tools/migrate_team_branches.php
php tools/migrate_team_description.php
php tools/migrate_taxonomy_descriptions.php
php tools/migrate_taxonomy_triggers.php
php tools/migrate_normalize_lookups.php
php tools/migrate_update_audit_triggers.php

# Features (independent)
php tools/migrate_access_requests.php
php tools/migrate_email_tables.php
php tools/migrate_onboarding_email_templates.php
php tools/migrate_onboarding_emails_v2.php
php tools/migrate_change_request_github.php
php tools/migrate_course_change_summary.php
php tools/migrate_course_change_emails.php
php tools/migrate_legacy_content_folder.php
php tools/migrate_legacy_content_source.php
php tools/migrate_audit_triggers_categories_timeline.php
php tools/migrate_resource_reviews.php
php tools/migrate_saved_queries.php
php tools/migrate_api_tokens.php
php tools/migrate_courses_links.php
php tools/migrate_courses_notes.php
php tools/migrate_existing_links.php
php tools/migrate_functions_teams.php
php tools/migrate_github_fields.php
php tools/migrate_platforms_taxonomy.php
php tools/migrate_contractor_org.php
php tools/migrate_course_team_roles.php
php tools/migrate_links.php
php tools/migrate_role_level.php

# Separate databases
php tools/migrate_newsletter_db.php
php tools/migrate_newsletter_templates.php
php tools/migrate_newsletter_type.php
php tools/migrate_newsletter_subscriber_audit.php
php tools/migrate_scheduled_campaigns.php
php tools/migrate_learning_inventory.php
php tools/migrate_learning_inventory_deletion_queue.php
php tools/migrate_content_inventory_source.php

# Open access code
php tools/migrate_open_access_code.php
```

---

## 7. IIS Virtual Directories

Create four virtual applications or directories in IIS:

| URL Path | Points To | Authentication |
|----------|-----------|----------------|
| `/lsapp/` | Application root | Windows Auth (IDIR) |
| `/learninghub/` | `learninghub/` subdirectory | Windows Auth |
| `/resource-review/` | `resource-review/` subdirectory | Windows Auth |
| `/openaccess/` | `openaccess/` subdirectory | **Anonymous** (code-gated) |

The `/openaccess/` virtual directory must allow anonymous access — it serves public course pages protected by a shared access code, not IDIR authentication.

---

## 8. Content Inventory Initial Import

Import the file inventories from PowerShell-generated CSVs:

```bash
# Learning folder (intranet)
php tools/import_content_inventory_csv.php --csv=path\to\learning_inventory.csv --source=learning --scan-root="E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning"

# Public folder (NonSSO)
php tools/import_content_inventory_csv.php --csv=path\to\nik_inventory.csv --source=public --scan-root="E:\WebSites\NonSSOLearning"
```

Generate the CSVs on the server first:
```powershell
# Learning folder
Get-ChildItem -Path "E:\WebSites\Prod\BCPSA\Intranet\wwwroot\Learning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "D:\learning_inventory.csv" -NoTypeInformation

# Public folder
Get-ChildItem -Path "E:\WebSites\NonSSOLearning" -Recurse -File |
  Select-Object FullName, DirectoryName, Name, Extension, Length,
    CreationTime, LastWriteTime, LastAccessTime |
  Export-Csv -Path "D:\nik_inventory.csv" -NoTypeInformation
```

---

## 9. Standalone Scanner Deployment (NonSSO Server)

For the public/NonSSO folder, deploy the standalone scanner alongside the content:

1. Copy `tools/content-inventory-scanner-standalone.php` to the NonSSO server (e.g., `E:\WebSites\NonSSOLearning\`)
2. Copy `tools/scanner-config.example.php` alongside it, rename to `scanner-config.php`
3. Edit `scanner-config.php`:

```php
<?php
return [
    'db_path'   => 'D:\\inetpub\\data\\lsapp\\content_inventory.db',
    'source'    => 'public',
    'scan_root' => 'E:\\WebSites\\NonSSOLearning',
];
```

4. Set up a Task Scheduler entry (see below)

The standalone scanner has no dependency on the app's includes — it connects directly to the shared SQLite database.

---

## 10. Scheduled Tasks (Windows Task Scheduler)

Create these scheduled tasks. All output to log files in `D:\inetpub\data\lsapp\sync\logs\`.

### People Audit (daily)
Reconciles people records against the PSA demographic API.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 6:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\people-audit.php >> D:\inetpub\data\lsapp\sync\logs\people-audit.log 2>&1` |
| **Run as** | App pool identity (needs network access for API calls) |

### Newsletter Subscriber Audit (hourly)
Verifies subscriber emails against the demographic API; auto-unsubscribes inactive employees.

| Setting | Value |
|---------|-------|
| **Schedule** | Hourly |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\newsletter-subscriber-audit.php >> D:\inetpub\data\lsapp\sync\logs\subscriber-audit.log 2>&1` |

### Content Folder Scan — Learning (nightly)
Scans the intranet `/Learning` folder and updates the content inventory database.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 11:00 PM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-folder-scan.php --source=learning >> D:\inetpub\data\lsapp\sync\logs\content-scan.log 2>&1` |

### Content Folder Scan — Public (nightly)
Scans the public NonSSO folder using the standalone scanner.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 11:30 PM |
| **Program** | `php` |
| **Arguments** | `E:\WebSites\NonSSOLearning\content-inventory-scanner-standalone.php >> D:\inetpub\data\lsapp\sync\logs\content-scan-public.log 2>&1` |

### Content Inventory Trash (daily)
Moves approved deletion queue items to trash staging folders.

| Setting | Value |
|---------|-------|
| **Schedule** | Daily, 2:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-inventory-trash.php >> D:\inetpub\data\lsapp\sync\logs\content-trash.log 2>&1` |

### Content Inventory Purge (weekly)
Permanently deletes files that have been in trash for 30+ days.

| Setting | Value |
|---------|-------|
| **Schedule** | Weekly, Sunday 3:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\content-inventory-purge.php --days=30 >> D:\inetpub\data\lsapp\sync\logs\content-purge.log 2>&1` |

### Unassigned Change Request Reminder (weekly)
Emails superusers about open change requests with no assignee.

| Setting | Value |
|---------|-------|
| **Schedule** | Weekly, Monday 9:00 AM |
| **Program** | `php` |
| **Arguments** | `C:\path\to\lsapp5000\tools\unassigned-changes-reminder.php >> D:\inetpub\data\lsapp\sync\logs\unassigned-reminder.log 2>&1` |

---

## 11. Post-Deployment Verification

1. **Access the app** at `/lsapp/` — should show the dashboard after IDIR login
2. **Check sub-apps**: `/learninghub/`, `/resource-review/`
3. **Test open access**: `/openaccess/?course=<slug>&accesscode=<code>` — should show course without IDIR prompt
4. **Configure APIs** via Settings (`/lsapp/settings/`):
   - Demographic API URL and token
   - CHES email service credentials
5. **Verify logs** are being created in `D:\inetpub\data\lsapp\sync\logs\`
6. **Run a dry-run scan** to verify content inventory:
   ```bash
   php tools/content-folder-scan.php --source=learning --dry-run
   ```

---

## 12. Ongoing Operations

- **Database backups**: Schedule regular copies of `course_management.db`, `newsletters.db`, and `content_inventory.db`
- **Log rotation**: Logs in `sync/logs/` grow indefinitely — set up periodic archival
- **Sync**: Course/enrolment sync from ELM is triggered manually via `/lsapp/sync/` or automated via the 3x daily schedule (see sync dashboard)
- **Code updates**: `git pull` on the server, then run any new `migrate_*.php` scripts
