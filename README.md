# LSAPP Project

This repository hosts the LSApp admin application (course management system) directly at the project root. Assets, data helpers, sync utilities, and tests all live alongside the PHP entry points, so paths can be referenced from the root without any additional prefixes.

## Development Server

From the project root run the PHP built-in server with the bundled router:

```bash
php -S localhost:8383 dev_router.php
```

The router simply bootstraps authentication (by setting `REMOTE_USER`) and then loads the requested script from the root directory, so routes such as `/index.php`, `/courses.php`, `/course-changes/`, etc. are all served in-place.

### Simulating Users

You can override the default development user when starting the server:

```bash
DEV_USER="IDIR\\username" php -S localhost:8383 dev_router.php
```

If `DEV_USER` is not provided the router falls back to `IDIR\ahaggett`.

## Project Layout (abbreviated)

```
lsapp-5000/
├── auth.php, index.php, ...      # Application entry points
├── includes/                     # Shared layout + helpers
├── course-changes/               # Course change workflow UI
├── sync/                         # Sync scripts + logs
├── tests/                        # PHPUnit test suites
└── data/, olddata/, uploads/     # Local data stores
```

Run `composer test` (or `./vendor/bin/phpunit`) to execute the PHPUnit suites.
