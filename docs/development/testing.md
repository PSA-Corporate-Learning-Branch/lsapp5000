# Testing Documentation

## Overview
This project uses PHPUnit 10.5 for testing with both unit and integration test suites.

> **Tests are part of the local-first CI bundle.** Use `composer ci` to run
> lint + PHPStan + security + tests in one command — that's the same bundle
> the pre-push hook enforces and main's CI mirrors. See
> [CI/CD and Developer Tooling](ci-cd.md) for the full model.

## Setup
1. Install dependencies: `composer install`
2. Test databases are created automatically for each test case

## Running Tests

### Run all tests
```bash
./run-tests.sh
```

### Run with coverage
```bash
./run-tests.sh --coverage
```

### Run unit tests only
```bash
./run-tests.sh --unit
```

### Run integration tests only
```bash
./run-tests.sh --integration
```

### Using PHPUnit directly
```bash
vendor/bin/phpunit
```

### Run a single test file
```bash
vendor/bin/phpunit tests/Integration/PeopleApiRequestTest.php --testdox
```

## Test Structure

```
tests/
├── bootstrap.php           # Test bootstrap file
├── TestCase.php            # Base test class
├── setup.sql               # Database schema for tests
├── fixtures/               # Test data fixtures
│   └── basic_data.sql
├── support/
│   └── render_page.php     # Subprocess request/render harness
├── tmp/                    # Per-test SQLite files created at runtime
├── Unit/                  # Unit tests
│   ├── DatabaseConnectionTest.php
│   ├── PeopleApiHelperTest.php
│   ├── OnboardingHelperTest.php
│   └── PersonEditHelperTest.php
└── Integration/           # Integration tests
    ├── PageRenderingTest.php
    ├── OnboardingRequestTest.php
    ├── PersonEditRequestTest.php
    ├── PeopleApiRequestTest.php
    ├── AdminPageAccessTest.php
    ├── ExportsAndAuditTest.php
    ├── ApiTokenAuthTest.php
    ├── ApiWriteEndpointsTest.php
    ├── ApiCourseChangesRequestTest.php
    ├── ApiTeamsRequestTest.php
    ├── ApiCoursesRequestTest.php
    ├── ApiClassesRequestTest.php
    ├── ApiAdminSpecializedRequestTest.php
    └── FileFlowsRequestTest.php
```

## Test Harness

- `tests/TestCase.php` creates a fresh SQLite database per test case using `tests/setup.sql`.
- Each test gets its own database file under `tests/tmp/` to avoid cross-test locking and state leakage.
- `renderPage()` is for GET-style entrypoints when only the rendered body matters.
- `requestPage()` runs a real PHP entrypoint in a subprocess and returns structured response data:
  - `body`
  - `status`
  - `headers`
  - `session`
- `requestPage()` supports optional environment overrides for entrypoints that depend on alternate test storage or database paths.
- `requestPage()` also supports explicit request methods and raw JSON request bodies so API handlers can be exercised through the real `apiJsonBody()` path.
- `requestPage()` supports `$_FILES` payloads for upload-style request tests.
- The subprocess harness lives in `tests/support/render_page.php`.
- Use `requestPage()` for request/response assertions on real controllers, especially auth, CSRF, redirects, and state changes.

## Coverage Philosophy

The suite is most useful when it tests real application behavior rather than recreating business logic in the test itself.

Prefer:
- real entrypoint tests for auth, CSRF, redirects, API response shape, and permission boundaries
- shared helper extraction when controller logic is otherwise hard to test directly
- assertions on meaningful outcomes such as database writes, response payloads, flash/session state, and rendered content

Avoid:
- tests that manually replay controller logic instead of calling the real code
- placeholder assertions like `assertTrue(true)`
- tests that only reconfirm fixture setup rather than application behavior
- pseudo-integration tests that only run raw SQL and never execute the page or endpoint

## Current High-Value Integration Coverage

- page rendering for core catalog/search/course/class pages
- onboarding request flow:
  - invalid CSRF is rejected
  - pending request state renders from stored data
- profile edit flow:
  - non-admins cannot tamper with directory-managed fields
  - invalid CSRF blocks updates
  - admins can edit permitted fields on another user
- People API:
  - authentication required
  - ordinary-user list/detail exposure is limited
  - admin vs superuser response shaping differs as intended
- admin-only pages:
  - ordinary users are rejected from guidance management and audit log
  - admins can render audit log and export CSV
- sensitive read/export endpoints:
  - saved-query API execution writes access audit events
  - saved-query CSV export writes access audit events
  - course-change file downloads write access audit events
  - content-inventory CSV export writes access audit events
- bearer-token API auth:
  - valid bearer tokens authenticate without a browser session
  - expired tokens are rejected
  - low-privilege tokens are rejected from super-only APIs
  - token rate limiting is enforced
- mutable JSON API endpoints:
  - token creation works through the real JSON POST path
  - users cannot revoke other users' tokens
  - admin topic creation works through the real JSON POST path
  - delete protections on linked taxonomy rows are enforced
- course-change API behavior:
  - change creation works through the real JSON POST path
  - comment creation works through the real sub-resource POST path
  - PATCH updates persist mutable fields
  - sub-resource reads return the requested collection
- teams API behavior:
  - team detail returns members and child-team hierarchy
  - admin team creation works through the real JSON POST path
  - PATCH updates persist team metadata
  - delete protection for teams with active members is enforced
- courses API behavior:
  - course detail returns related people and development partners
  - admin course creation works through the real JSON POST path
  - PATCH updates persist course metadata
  - delete performs the intended soft-delete by setting inactive status
- classes API behavior:
  - class detail returns expanded course and venue fields
  - admin class creation works through the real JSON POST path
  - PATCH updates persist class metadata
  - delete performs the intended cancellation behavior
- specialized admin APIs:
  - access-request approval works through the real JSON PATCH path
  - venue create/update works through the real JSON API
  - inactive partners stay hidden from ordinary users
  - development partners can be created and deleted through the real API
- file flows:
  - stored profile images are served through the real image endpoint
  - newsletter CSV imports process uploaded files through the real form handler

## Current High-Value Unit Coverage

- People API response shaping helpers
- onboarding trust and auto-approval rules
- profile edit field-resolution rules
- audit trigger behavior
- feed publication helpers and registration URL logic
- content inventory, saved queries, resource reviews, and XLSX writer behavior

## Test-Driven Development

We follow a test-driven development (TDD) approach for new features. The core cycle is:

1. **Red** — Write a failing test that describes the expected behavior
2. **Green** — Write the minimal code to make the test pass
3. **Refactor** — Clean up while the tests still pass

### When to write tests first

TDD is most valuable — and expected — for code with clear inputs and outputs:

- **Database logic** — status transitions, CRUD operations, foreign key behavior
- **Email triggers** — which events fire, recipient resolution, template coverage
- **Business rules** — access control checks, approval workflows, field locking
- **API endpoints** — request/response shape, auth boundaries, error handling

For example, before building a course approval workflow, write:

```php
public function testApprovingPartnerCourseSetsStatusToActive(): void
{
    // Insert a requested course
    $this->db->exec("INSERT INTO courses (CourseID, Status, LearningHubPartner) VALUES ('C1', 'Request', 1)");

    // Simulate approval
    $this->db->exec("UPDATE courses SET Status = 'Active' WHERE CourseID = 'C1' AND Status IN ('Request', 'Requested')");

    $status = $this->db->query("SELECT Status FROM courses WHERE CourseID = 'C1'")->fetchColumn();
    $this->assertSame('Active', $status);
}
```

Then build the handler that makes it pass.

### When tests alongside is fine

Pure UI changes — adding a tab, changing a button class, adjusting column widths — don't need test-first. Write integration tests alongside or immediately after for:

- Page rendering (does the page load without errors)
- Form submissions (does the POST handler redirect correctly)
- Conditional UI (does the ELM banner appear for PSALS courses)

### Keeping test infrastructure in sync

When making changes that affect the test environment:

- **New email templates** — add to `tests/setup.sql` seed data and assert the count in `EmailServiceTest`
- **Schema changes** — update `tests/setup.sql` to match `database/schema.sql` (columns, triggers, constraints)
- **New events** — add a test that the event trigger has matching templates with correct recipient types

### Why this matters

Without test-first, bugs surface late:

- A nested `<form>` inside another form caused updates to silently delete courses — a test asserting "update preserves the course" would have caught this immediately
- A migration rewrite dropped the Developer Pool email template — a test asserting template count and slugs would have failed on the commit that lost it
- An email service `require_once` was overwriting the test database connection — only caught when new tests were added

TDD catches these at the moment they're introduced, not after users report data loss.

## Gaps Worth Expanding Next

- request-level coverage for more state-changing APIs beyond `api/people.php`
- multipart upload flows beyond the profile-photo path
- remaining admin CRUD APIs not yet under request-level coverage
- any remaining file-management flows not yet covered by request-level tests

## CI/CD Integration

See `.github/workflows/tests.yml` for configuration.

## Notes

- Tests use SQLite file databases, not in-memory databases
- Each test case starts with a fresh isolated database
- Foreign key constraints are enabled in tests
- Test database files are automatically cleaned up
