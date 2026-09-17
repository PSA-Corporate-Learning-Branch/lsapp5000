# Codebase Guide

This guide explains how LSApp is put together from a code standpoint. It is written for a junior developer who needs to get productive quickly without reverse-engineering the whole application.

This is not a framework app. LSApp is a traditional PHP application with:

- file-based routing
- shared bootstrap files in `includes/`
- direct server-rendered HTML
- SQLite as the main database
- a small number of helper/service files for reusable logic

If you keep that model in your head, most of the codebase will make sense.

## Start Here

The fastest way to understand the app is:

1. Read [`includes/config.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/config.php#L1)
2. Read [`includes/db_connection.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/db_connection.php#L1)
3. Read [`includes/auth.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/auth.php#L1)
4. Read a simple page such as [`index.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/index.php#L1) or [`people.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/people.php#L1)
5. Read one edit page such as [`person_edit.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/person_edit.php#L1) or [`course_edit.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/course_edit.php#L1)
6. Read [`tests/TestCase.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/tests/TestCase.php#L1) and one integration test

That sequence shows the real runtime path of most requests.

## Mental Model

LSApp is organized around pages, not controllers or models in the Laravel/Symfony sense.

In most cases:

1. A request hits a `.php` file directly.
2. That file includes shared bootstrapping from `includes/`.
3. The page checks auth and permissions.
4. The page loads data with PDO queries and helper/service functions.
5. For POST requests, the page validates input, checks CSRF, writes to the database, and usually redirects.
6. The page renders HTML and includes the shared header/footer partials.

The app is therefore easiest to understand “vertically” by following a single page from top to bottom.

## Directory Map

At a high level:

- Root `*.php` files are major app pages such as dashboard, people, courses, classes, settings, and search.
- `includes/` contains shared bootstrapping, auth, helpers, services, and reusable partials.
- `api/` contains REST endpoints, each usually one file per resource.
- Feature folders such as `course-changes/`, `newsletters/`, `scheduling/`, `settings/`, `partners/`, and `timeoff/` hold related pages for a subsystem.
- `tests/` holds PHPUnit unit and integration tests.
- `database/schema.sql` is the schema source of truth for the main database.
- `tools/` contains one-off scripts, migrations, schedulers, maintenance tools, and import utilities.
- `docs/` contains user docs, dev docs, references, and assessments.

Useful companion reference: [`docs/reference/subsystem-inventory.md`](../reference/subsystem-inventory.md)

## Request Lifecycle

For a normal authenticated page request, the flow is roughly:

1. Web server routes to a PHP file.
2. The page includes `includes/auth.php`.
3. `auth.php` includes `db_connection.php`.
4. `db_connection.php` includes `config.php`.
5. `config.php` loads shared helpers and constants.
6. `db_connection.php` creates the PDO connection.
7. `auth.php` starts the session, sets security headers, and exposes auth/CSRF helpers.
8. The page calls `requireAuth()` if the page is protected.
9. The page loads data, handles POST if needed, then renders HTML.

That means `includes/auth.php` is the most important runtime include in the app.

## Core Includes

### `includes/config.php`

This is the base configuration layer.

It defines:

- app base paths such as `APP_BASE_PATH`
- storage paths such as `STORAGE_DIR`, `DATABASE_PATH`, `UPLOADS_DIR`
- secondary database paths
- shared helpers loaded globally
- timezone defaults

It also loads:

- `includes/helpers.php`
- `includes/validation.php`
- `includes/flash.php`
- `includes/logger.php`
- `includes/text_sanitizer.php`

Important consequence: many “global” helper functions exist because `config.php` is loaded early and almost everywhere.

### `includes/db_connection.php`

This creates the main SQLite PDO connection in `$db`.

Key points:

- the codebase expects `$db` to exist after this include
- foreign keys are enabled
- WAL mode is enabled
- custom SQLite functions are registered for audit triggers
- in dev/container contexts it can also load auth helpers for local simulation

This is why many files simply use `$db` directly instead of injecting dependencies.

### `includes/auth.php`

This handles:

- session startup
- security headers
- reading the authenticated IDIR user from `REMOTE_USER`
- looking up the user in the `people` table
- role checks
- auth redirects and access denied responses
- CSRF token generation and validation

The role model is:

- `0` = authenticated user
- `1` = admin
- `2` = super user

Common functions:

- `getAuthenticatedUser()`
- `getCurrentUser()`
- `isAuthenticated()`
- `getUserRoleLevel()`
- `isAdmin()`
- `isSuperUser()`
- `requireAuth()`
- `generateCSRFToken()`
- `requireCSRFToken()`
- `csrfField()`

If you are adding a new protected page, this is usually the first include and `requireAuth()` is usually the first important call.

### `includes/header.php` and `includes/footer.php`

These are the shared layout partials.

`header.php` is responsible for:

- page shell start
- `<head>` tags
- Bootstrap/HTMX assets
- top navigation
- theme initialization
- exposing `window.csrfToken`
- helper JS for CSRF-aware fetch requests

`footer.php` closes the page shell and renders:

- footer navigation
- managed external links
- tooltip initialization

The standard page pattern is:

```php
$page_title = 'Page Title';
include 'includes/header.php';
?>
<!-- page HTML -->
<?php include 'includes/footer.php'; ?>
```

## Authentication and Authorization

### How login works

In production, LSApp expects the web server to set `REMOTE_USER` in the form `IDIR\username`.

The app then:

1. strips the `IDIR\` prefix
2. looks up that user in the `people` table
3. refreshes the session's account data from the database once per request
4. uses `role_level` from the person record for authorization

Important distinction:

- having an IDIR login is not enough
- the user must also exist in `people`

If a user authenticates successfully but is not in `people`, `requireAuth()` sends them to [`onboarding.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/onboarding.php#L1).

### Session model

Sessions are normally database-backed when the `sessions` table exists. That logic lives in [`includes/session_handler.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/session_handler.php#L1).

This matters because:

- sessions are not assumed to live only on local disk
- the design supports future multi-instance deployment

`LSAPP_SESSION_TTL` sets the idle lifetime in seconds, defaulting to `28800`
(eight hours). Set it through the environment or a `config.local.php` constant.
The application sets PHP's `session.gc_maxlifetime` before starting the session;
database sessions extend their expiry when a request saves the session. Reading
or typing on an open page does not extend it. The cookie remains a browser-session
cookie, and the web server continues to control IDIR authentication.

Account data is reloaded on the first authorization check in each request and
reused only within that request. Role and account-kind changes therefore apply
on the user's next request, including submissions from already-open forms,
without invalidating their CSRF token or forcing them to sign in again.

### CSRF model

All regular HTML forms that change state should include:

```php
<?= csrfField() ?>
```

And POST handlers should call:

```php
requireCSRFToken();
```

For JS requests, `includes/header.php` exposes `window.csrfToken` and `window.fetchWithCSRF()`.

`assets/js/session.js` handles a rejected HTMX form or `fetchWithCSRF()` request
when the server returns HTTP 403 with `X-LSApp-CSRF-Error: 1`. It requests a token
from `session-refresh.php`, updates the page's form tokens, and asks the user to
submit again. It does not reload the page or automatically replay the rejected
write, so notes and feedback drafts remain in their editors. Fetch callers must
display the rejected promise's error message and retain their form contents.

Renewal requires authentication and the same IDIR that rendered the page, sent
in the `X-LSApp-User` header. The endpoint does not enable CORS or cache its
response. Changed accounts and lost access do not receive a replacement token.
Normal form navigation still uses the existing CSRF error page; the recovery
handler applies to HTMX and `fetchWithCSRF()` submissions.

### Permission checks

Use `requireAuth()` with the lowest level that makes sense:

- `requireAuth()` for any authenticated user
- `requireAuth(1)` for admin
- `requireAuth(2)` or `requireAuth(true)` for super user

Do not rely only on hiding links in the UI. The target page or endpoint must enforce access itself.

## Anatomy of a Typical Page

Most pages follow a predictable shape. `person_edit.php` and `course_edit.php` are good examples.

Typical structure:

```php
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
require_once __DIR__ . '/includes/some_service.php';

requireAuth(1);

$id = $_GET['id'] ?? '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();

    $data = [
        // collect + sanitize input
    ];

    // validate
    // save
    // redirect
}

// load data for display

$page_title = 'Edit Thing';
include 'includes/header.php';
?>
<!-- HTML -->
<?php include 'includes/footer.php'; ?>
```

### What usually happens at the top

The top of the file is usually reserved for:

- `require_once` includes
- permission checks
- reading `$_GET`
- initializing error/message state
- POST handling
- data loading for the GET render

Try to keep the top of the file procedural and easy to read in order.

### What usually happens in POST handling

POST branches typically do four things:

1. check CSRF
2. sanitize/normalize incoming fields
3. validate
4. save and redirect

The app generally prefers POST-Redirect-GET, often via `redirectWithFlash()`.

### What usually happens in rendering

Rendering is plain PHP templates mixed with HTML. Common patterns:

- `htmlspecialchars()` around output
- Bootstrap classes for layout
- `<?= ... ?>` for short echo blocks
- `if/endif`, `foreach/endforeach` template control structures

This is intentional. The app does not use Twig, Blade, React, or a templating engine.

## Where Business Logic Lives

Not every page should contain all of its own logic. The app uses a pragmatic split.

### Keep logic in the page when

- the logic is small
- it is specific to that page
- moving it elsewhere would not make it clearer

### Move logic into `includes/*service.php` or helper files when

- the logic is reused
- validation or save logic is large
- the logic would otherwise drown the page in details
- the code needs isolated unit tests

Examples:

- [`includes/course_edit_service.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/course_edit_service.php#L1)
- [`includes/person_edit_helpers.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/person_edit_helpers.php#L1)
- [`includes/vacation_service.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/vacation_service.php#L1)
- [`includes/scheduling_service.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/scheduling_service.php#L1)

The pattern is not strict MVC. Think “extract helpers when complexity justifies it.”

## Controllers vs Direct Pages

Most of the app uses direct page files.

Some subsystems also use a thin `controller.php` for POST actions. Example:

- [`links/controller.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/links/controller.php#L1)

This pattern is useful when:

- one feature has many small write actions
- all actions redirect back to a UI page
- centralizing POST handling keeps the view pages simpler

You will also see larger legacy-style controllers such as:

- [`course-changes/controller.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/course-changes/controller.php#L1)

For new code, prefer the simpler style:

- page file for rendering
- controller file only if several related POST actions need one shared endpoint

## Includes and Shared Patterns

There are several categories of shared code in `includes/`.

### Bootstrap and infrastructure

- `config.php`
- `db_connection.php`
- `auth.php`
- `session_handler.php`
- `logger.php`

### Generic helpers

- `helpers.php`
- `validation.php`
- `flash.php`
- `text_sanitizer.php`

### Feature services

- `course_service.php`
- `class_service.php`
- `person_service.php`
- `audit_service.php`
- `email_service.php`
- `vacation_service.php`
- `scheduling_service.php`

### View partials

- `header.php`
- `footer.php`
- `nav.php`

As a rule:

- put app-wide helpers in generic helper files
- put domain logic in service/helper files named for the feature
- do not add random unrelated functions to an existing file just because it is convenient

## Data Access Standards

### Use PDO prepared statements

The normal pattern is:

```php
$stmt = $db->prepare('SELECT * FROM people WHERE idir = ?');
$stmt->execute([$idir]);
$person = $stmt->fetch();
```

Or named parameters:

```php
$stmt = $db->prepare('SELECT * FROM courses WHERE course_id = :id');
$stmt->execute([':id' => $courseId]);
```

Avoid string-building SQL with user input.

### It is normal to query directly in the page

This codebase does not force all queries through repository classes. Direct queries in pages are common and acceptable when they are readable.

Move them out only when:

- the query is repeated
- the logic is too complex for the page
- the query belongs to a reusable business operation

### Main vs secondary databases

The main app uses `course_management.db`.

Some features intentionally use separate databases:

- newsletters
- surveys
- content inventory

That separation exists to reduce lock contention and isolate specialized data.

Reference: [`docs/reference/subsystem-inventory.md`](../reference/subsystem-inventory.md)

## Input Handling and Output Safety

### Sanitizing input

You will commonly see:

- `sanitizeText()`
- `trim()`
- explicit casts like `(int)`
- validation helpers from `includes/validation.php`

Not every field is handled the same way. Think about the type:

- plain text
- enum-like select value
- integer
- date/time
- URL
- uploaded file

### Escaping output

HTML output should usually be wrapped with `htmlspecialchars()`.

Common pattern:

```php
<?= htmlspecialchars($person['Name']) ?>
```

If you are printing user-controlled or database-controlled text into HTML, escaping should be your default assumption.

### File uploads

When handling uploads, the app generally validates:

- size
- extension
- MIME type
- generated safe filename

See [`course-changes/controller.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/course-changes/controller.php#L1) and [`includes/profile_image_service.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/profile_image_service.php#L1).

## Flash Messages and Redirects

For POST success/failure flows, use the shared flash helper instead of inventing a page-specific session key.

Helpers live in [`includes/flash.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/flash.php#L1):

- `setFlash()`
- `getFlash()`
- `redirectWithFlash()`

Preferred pattern:

1. POST saves data
2. call `redirectWithFlash(...)`
3. GET page reads `getFlash()` and renders the alert

This avoids form resubmission issues and keeps state handling consistent.

## Frontend Conventions

The frontend is intentionally simple.

### Stack

- server-rendered PHP templates
- Bootstrap 5.3
- small amounts of vanilla JS
- HTMX in a few places

### What this means in practice

- most UI work is HTML + Bootstrap classes
- interactivity is usually small and local
- there is no build step for the main UI
- there is no component framework to learn first

### Shared JS assumptions

The header loads:

- Bootstrap JS bundle
- HTMX
- CSRF helper script

If you add JS:

- keep it page-local unless reused
- prefer small inline scripts or simple asset files
- do not introduce frontend complexity unless there is a real payoff

## Sub-Applications

A few parts of the system look like separate apps but still share the same core infrastructure.

Examples:

- `learninghub/`
- `resource-review/`
- `openaccess/`

These often have their own local header/auth wrappers, but many of them still delegate back to the main auth/config logic. Example:

- [`resource-review/includes/auth.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/resource-review/includes/auth.php#L1)

So when you work in a sub-app, check whether it is truly separate or just a thin wrapper around the main app patterns.

## Testing Strategy

The project has both unit and integration tests.

### Unit tests

Unit tests target helper/service logic in isolation.

Examples:

- validation helpers
- service save/update logic
- API client helpers
- domain-specific functions

### Integration tests

Integration tests often render actual page files and assert on the resulting HTML.

The key test base is [`tests/TestCase.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/tests/TestCase.php#L1).

It:

- creates a temporary SQLite database
- loads `tests/setup.sql`
- can load fixture SQL files
- renders page files in a subprocess
- simulates `REMOTE_USER`

This is important because the tests exercise the app in a way that is very close to real runtime behavior.

Good first files to read:

- [`tests/Integration/PageRenderingTest.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/tests/Integration/PageRenderingTest.php#L1)
- [`tests/Integration/PermissionBoundaryTest.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/tests/Integration/PermissionBoundaryTest.php#L1)
- [`tests/Unit/AuthTest.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/tests/Unit/AuthTest.php#L1)

### What to test when changing code

If you add or change:

- page rendering: add or update an integration test
- auth or permission rules: add permission tests
- helper/service behavior: add a unit test
- API behavior: add request/response tests

## Code Quality Standards

The project already has guardrails. Use them.

### PHP CodeSniffer

Configured in [`phpcs.xml`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/phpcs.xml#L1)

Highlights:

- PSR-12 base
- side-effect-heavy PHP files are allowed
- non-namespaced code is allowed
- template-style control structures are allowed

### PHPStan

Configured in [`phpstan.neon`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/phpstan.neon#L1)

Highlights:

- level 5
- tuned for this codebase’s global-include style
- ignores some known false positives caused by the app structure

### PHPUnit

Run the suite before and after meaningful changes.

Useful commands:

```bash
composer test
composer phpstan
composer lint
```

Testing details: [`docs/development/testing.md`](./testing.md)

## How to Add a New Page Safely

Use this checklist.

### 1. Decide the route shape

Ask:

- is this a root page like `thing.php`?
- does it belong in a feature folder like `feature/index.php` or `feature/edit.php`?
- does it need a separate POST controller?

Match existing patterns before inventing a new one.

### 2. Add the includes

For a normal app page, start with:

```php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db_connection.php';
```

Then add only the feature-specific includes you need.

### 3. Enforce auth early

Put `requireAuth(...)` near the top.

Do not let the page continue and “sort of” hide restricted content later.

### 4. Handle POST before rendering

If the page writes data:

- check `$_SERVER['REQUEST_METHOD']`
- call `requireCSRFToken()`
- sanitize and validate
- save with prepared statements
- redirect

### 5. Render with shared layout

Set `$page_title`, include the header, render the page, then include the footer.

### 6. Add tests

At minimum, test:

- page renders
- permission boundary works
- main success path works

### 7. Update docs if the feature is meaningful

The app already has a lot of documentation. Keep it current.

## Common Mistakes to Avoid

- Forgetting `requireAuth()` on a new page.
- Forgetting `requireCSRFToken()` on a POST handler.
- Writing SQL with interpolated user input instead of prepared statements.
- Echoing raw values without `htmlspecialchars()`.
- Duplicating logic that already exists in `includes/`.
- Putting too much business logic into a page when it should be extracted.
- Creating a new helper file with a vague name like `misc.php`.
- Adding a new pattern when an existing feature already solves the same problem cleanly.

## Practical Reading Order for a New Developer

If you are onboarding to this codebase, read in this order:

1. [`README.md`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/README.md#L1)
2. [`docs/README.md`](../README.md)
3. This guide
4. [`docs/reference/subsystem-inventory.md`](../reference/subsystem-inventory.md)
5. [`includes/config.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/config.php#L1)
6. [`includes/db_connection.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/db_connection.php#L1)
7. [`includes/auth.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/includes/auth.php#L1)
8. [`index.php`](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/blob/main/index.php#L1)
9. one CRUD page and one API endpoint
10. `tests/`

After that, pick one subsystem and follow it end to end.

## Related Docs

- [`docs/development/development.md`](./development.md) for setup and tooling
- [`docs/development/testing.md`](./testing.md) for test workflow
- [`docs/reference/schema.md`](../reference/schema.md) for data model details
- [`docs/reference/subsystem-inventory.md`](../reference/subsystem-inventory.md) for the system map

## Final Advice

Do not try to understand LSApp by searching for abstract architecture first. Understand one real page at a time.

Because the app is file-based and procedural, the shortest path to understanding is usually:

- start at the route file
- read top to bottom
- follow any included helper/service only when the page stops being self-explanatory

That is how the application was built, and it is still the easiest way to work on it safely.
