# Application Dependencies

This reference describes the software, PHP extensions, services, filesystems,
and development tools that LSApp depends on. It distinguishes dependencies
required to serve the core application from dependencies used by individual
features.

Last reviewed: 2026-08-24.

## Dependency Summary

LSApp is primarily a server-rendered PHP and SQLite application. It has no
Composer or npm packages required at runtime: Composer packages are used for
testing and code quality, npm packages are used for accessibility and browser
testing, and browser libraries are committed under `assets/vendor/`.

The production host must provide PHP, SQLite support, authentication through
the web server, writable application storage, and the PHP extensions used by
the enabled features. Integrations such as CHES, GitHub, CHEFS, and the
demographic API are feature dependencies rather than application startup
dependencies.

## Core Production Requirements

| Dependency | Requirement | Purpose |
|---|---|---|
| PHP | The deployment documentation targets PHP 8.4 or newer. The current production CLI has been observed running PHP 8.3.30. | Executes web requests, CLI migrations, and scheduled tasks. |
| Web server | IIS/FastCGI in production; Apache, Nginx, and the PHP development server are also supported. | Serves the application and PHP entry points. |
| Authentication | IIS Windows Authentication must supply `REMOTE_USER` in production. | Establishes the authenticated IDIR identity. |
| SQLite | The SQLite build must support foreign keys, WAL, FTS5, and JSON functions. | Stores operational data, sessions, surveys, newsletters, and content inventory data. |
| Writable storage | The application-pool identity needs write access to `STORAGE_DIR` and the configured database, upload, cache, feed, iCalendar, course-publish, log, and backup paths. | Persists all runtime state outside the web root. |
| Scheduler | Windows Task Scheduler or cron must run `php tools/run_scheduler.php` every minute. | Dispatches email, synchronization, auditing, publishing, indexing, and backup jobs. |

The repository does not currently declare a PHP version or PHP extension
requirements in `composer.json`. Composer therefore cannot verify that a host
meets these runtime requirements.

## PHP Extensions

### Application baseline

| Extension | Used for |
|---|---|
| `pdo` and `pdo_sqlite` | Primary access to the main and secondary SQLite databases. |
| `mbstring` | Case conversion, searching, truncation, and other UTF-8 text handling across normal application pages. |
| `session` | Authentication and request session state; sessions are persisted through the application's SQLite session handler. |
| `json` | API payloads, settings, audit data, feeds, and structured database fields. JSON support is built into supported PHP versions. |

### Production features

| Extension | Features that require it |
|---|---|
| `sqlite3` | Verified SQLite backups, integrity checks, and backup health reporting. |
| `sodium` | Encryption and decryption of API tokens and client secrets stored in `app_settings`. |
| `curl` | GitHub, CHES, CHEFS, and demographic API requests. Installing the `curl` command-line program does not by itself enable PHP's `curl` extension. |
| `zip` | XLSX exports, GitHub repository archives, course publishing, DOCX import/export, and vacation spreadsheet imports. |
| `dom` and `libxml` | Structured document import and HTML/XML processing. |
| `gd` | Profile-image validation, cropping, rotation, resizing, and conversion. |
| `fileinfo` | Uploaded attachment MIME-type validation and download response types. |
| `exif` | Optional JPEG orientation correction for profile images. |
| `openssl` | Legacy CHEFS survey-secret decryption during migration. |
| `iconv` | Character-encoding conversion and import normalization. |

The production deployment guide lists `pdo_sqlite`, `sodium`, `mbstring`, and
`zip` as its explicit baseline. The application code uses the additional
extensions above when their corresponding features run.

## Configuration and Secrets

The following settings connect the runtime to its host environment:

- `STORAGE_DIR` and, when overridden, `DATABASE_PATH`, `NEWSLETTER_DB_PATH`,
  `CONTENT_INVENTORY_DB_PATH`, and `SURVEYS_DB_PATH` locate persistent data.
- `BACKUPS_DIR` and `SQLITE_BACKUP_MIRROR_DIR` control verified SQLite backups.
- `APP_BASE_PATH` and `APP_PUBLIC_URL` establish internal and absolute URLs.
- `COURSES_PRIVATE_URL`, `COURSES_PUBLIC_URL`, `ICAL_PUBLIC_URL`, and related
  publish directories connect generated content to its serving hosts.
- `LSAPP_ENCRYPTION_KEY` is a base64-encoded 32-byte key used by libsodium.
  It is required to save or read encrypted integration credentials.
- CHES credentials can be supplied through application settings, constants,
  or environment variables.
- `PANDOC_BINARY_PATH` enables the optional Microsoft Word document import
  feature in the documentation hub. It is not needed to browse or edit
  Markdown documentation.

Production secrets should be supplied through IIS or machine-level environment
variables rather than committed configuration files.

## External Systems

External systems are isolated by feature. A failure or missing account should
disable or degrade the related feature rather than prevent the core application
from serving unrelated pages.

| System | LSApp capability | Configuration or data needed |
|---|---|---|
| GitHub API | Documentation synchronization and editing, course repository management, repository statistics, and page-feedback issue synchronization. | Organization or owner, repository settings, and an encrypted personal access token with the required repository permissions. |
| CHES | Event notifications, newsletters, daily digests, scheduled campaigns, and operational alerts. | OAuth2 token endpoint, API base URL, client ID, and encrypted client secret. |
| PSA demographic OData API | Onboarding lookup and people, partner-contact, and newsletter-subscriber audits. | Endpoint URL and encrypted `x-cdata-authtoken`. A person who is absent from this API may still be a valid external or partner account. |
| CHEFS API | Survey metadata and response synchronization. | A CHEFS form identifier and encrypted form secret for each configured survey. |
| ELM/PeopleSoft | Course catalog and enrolment synchronization. | Manually exported CSV files; LSApp does not currently depend on a live ELM API. |
| LearningHUB | Consumption of LSApp's generated course and partner JSON feeds. | Writable publish directory and a separate host or deployment process that serves and consumes the feeds. |
| Private and public course hosts | Serving course repositories published by LSApp. | Publish directories, base URLs, and the required IIS junctions or equivalent mounts. |
| Content source filesystems | Content inventory, search, link checking, and controlled deletion. | Read or write access, as appropriate, to each configured source and trash root. |
| Pandoc | Optional conversion of uploaded DOCX files to Markdown. | A supported Pandoc executable and `PANDOC_BINARY_PATH`. |

Generated open-access course pages currently reference Bootstrap 5.3.3 from
`cdn.jsdelivr.net`; those generated pages therefore have an external CDN
dependency even though the main LSApp interface serves its assets locally.

## Bundled Runtime Libraries

These libraries are committed to the repository and are served locally. They do
not require `composer install` or `npm install` in production.

| Library | Version | Use |
|---|---:|---|
| Bootstrap | 5.3.3 | Layout, components, and responsive styling. |
| Bootstrap Icons | 1.10.5 | Interface icon font. |
| htmx | 2.0.4 | Progressive partial-page interactions. |
| Chart.js | 4.4.7 | Course and survey charts. |
| EasyMDE | 2.18.0 | Markdown editing. |
| CodeMirror | 5.65.21 | Saved-query SQL editing. |
| Mermaid | Vendored build | Documentation diagrams. |
| Parsedown | 1.8.0 | Server-side Markdown rendering. |

Because these libraries are vendored rather than declared as Composer or npm
runtime dependencies, Composer's dependency audit and npm's dependency audit do
not provide complete coverage of the production browser and PHP library set.

## Development and CI Dependencies

### Composer

The top-level Composer dependencies are development-only:

| Package | Declared constraint | Current lock |
|---|---:|---:|
| PHPUnit | `^10.5.62` | 10.5.63 |
| PHPStan | `^2.0` | 2.1.38 |
| PHP CodeSniffer | `^3.10` | 3.13.6 |

Composer is also used as the command runner for tests, static analysis,
formatting, security scans, and audit-trigger checks.

### npm and browser tooling

The top-level npm dependencies are also development-only:

- `@axe-core/playwright` for accessibility assertions
- `chrome-launcher` for launching local Chrome
- `lighthouse` for performance and accessibility audits
- `pa11y` for automated accessibility checks
- `playwright` for browser automation, screenshots, and screencasts

Chromium must be installed through Playwright for browser-based checks. Node.js
and npm are not required to serve the production application.

### Other development tools

- Git is required for normal source-control work. Runtime repository operations
  use the GitHub API rather than a local Git checkout.
- Podman or Docker and a compose implementation are optional for containerized
  development and staging.
- Semgrep is optional locally and is used for deeper security analysis.
- The GitHub Actions workflows provide PHPUnit, PHPStan, CodeSniffer,
  dependency-audit, accessibility, and dynamic security checks.

## Dependency Management Gaps

Two gaps should be considered when changing the runtime or deployment process:

1. `composer.json` does not declare `php` or any `ext-*` requirements. A
   successful Composer install is therefore not proof that production has the
   PHP version and extensions LSApp needs.
2. The container image explicitly builds `pdo` and `pdo_sqlite`, but it does not
   explicitly provision the complete feature-extension set documented above.
   Container deployments should verify `php -m` against the enabled LSApp
   features.

Vendored browser libraries and Parsedown should also be reviewed and updated
deliberately because package-manager automation does not own their lifecycle.

## Verification Commands

On the production host, use the same PHP executable as IIS when checking the
runtime:

```powershell
E:\php-8.3.30\php.exe -v
E:\php-8.3.30\php.exe -m
E:\php-8.3.30\php.exe -r "print_r(PDO::getAvailableDrivers());"
E:\php-8.3.30\php.exe -r '$db=new PDO("sqlite::memory:"); echo $db->query("select sqlite_version()")->fetchColumn();'
```

Confirm that `pdo_sqlite` is available and that the extension list covers every
feature enabled in production. Run the scheduler dry-run separately to verify
the CLI working directory and configured task registry:

```powershell
E:\php-8.3.30\php.exe tools\run_scheduler.php --dry-run
```

## Related Documentation

- [Production Deployment](../development/production-deployment.md)
- [Windows Environment Configuration](../development/windows-environment-config.md)
- [Application Settings](../guides/admin/settings.md)
- [Scheduled Tasks](scheduled-tasks.md)
- [Systems Map](systems-map.md)
