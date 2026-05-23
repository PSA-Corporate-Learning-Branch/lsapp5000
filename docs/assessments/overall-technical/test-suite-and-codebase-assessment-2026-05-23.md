# LSApp Codebase and Test Suite Assessment

Date: 2026-05-23

## Scope

This document consolidates:

- a deep-dive review of the LSApp codebase
- an evaluation of security, overall quality, and accessibility
- a second-pass review of the automated test suite, with emphasis on whether tests validate meaningful behavior
- a ranked rewrite list for the weakest test files
- a concrete rewrite plan

The assessment is based on source inspection, repository structure review, existing local audit artifacts, and selective execution of local quality tooling.

## Executive Summary

The codebase is stronger than average for a large internal PHP application, but it is uneven.

- Security posture: good core controls, weaker edges
- Overall quality: respectable guardrails, but still highly monolithic
- Accessibility: stronger than the typical internal app, with unusually broad automated coverage
- Test suite credibility: real and useful overall, but uneven in depth; some files provide much less confidence than their size suggests

High-level ratings:

- Security: 7/10
- Overall quality: 7.5/10
- Accessibility: 8/10
- Test suite quality: 7/10

## Codebase Review

### What is strong

- Broad security baseline in the authenticated app:
  - secure session cookie settings
  - session regeneration
  - CSP, frame, referrer, permissions, and HSTS headers
- Prepared statements are used consistently across most application code.
- Saved queries are constrained through validation plus a read-only SQLite connection.
- Static analysis and linting are real and active:
  - `phpstan` passed cleanly
  - `phpcs` passed cleanly
- Accessibility tooling is unusually mature for an internal PHP codebase:
  - Lighthouse report artifacts cover a large page set
  - axe-core report artifacts cover both light and dark modes
- Documentation is substantial and operationally useful.

### What is weak

- The application is still structurally monolithic:
  - `course.php` is 2551 lines
  - `index.php` is 1234 lines
  - `partners/index.php` is 1198 lines
  - `settings/email-notifications.php` is 699 lines
- Large page/controller files raise regression risk, review cost, and make test coverage less targeted.
- Several critical behaviors live at the edges of the architecture:
  - public Open Access publishing
  - file uploads and downloads
  - background task execution
  - cross-system integrations

## Security Evaluation

### Strong areas

- Session hardening and response headers are implemented in `includes/auth.php`.
- Database writes are generally parameterized.
- Saved queries are constrained by `validateSelectOnly()` and read-only connection logic in `queries/includes/query_helpers.php`.
- Upload and download paths often include path normalization and traversal defenses.
- Sensitive settings use encryption through `includes/app_settings.php`.

### Notable findings

#### 1. Open Access pages bypass the normal app security-header stack

The authenticated app emits security headers through `includes/auth.php`, but generated Open Access pages are standalone output from `includes/open_access_publish_service.php`.

Impact:

- weaker browser-side hardening on the public surface
- easier drift between public and authenticated surface protections

#### 2. Open Access relies on one shared global access code

The Open Access manager documents and exposes a single global code shared by all Open Access links.

Impact:

- one leaked partner link weakens the entire Open Access surface until rotation

#### 3. Page feedback attachment validation trusts browser-reported MIME

`includes/page_feedback_attachment_service.php` validates uploaded file type using `$file['type']` instead of server-side content detection such as `finfo`.

Impact:

- weaker upload validation than other parts of the repo
- tests currently encode this weaker contract instead of challenging it

#### 4. The custom security scan is informative but not a strong gate

The local security scanner reports many dangerous-function hits while still ending with “All checks passed”.

Impact:

- the scanner is useful for hints
- it should not be treated as a strong pass/fail control without tightening semantics

## Overall Quality Evaluation

### Strong areas

- Good use of local CI-quality tooling.
- A broad test suite exists and is not trivial.
- The codebase contains meaningful service-level logic, helper separation, and migration discipline.
- There is evidence of deliberate compatibility handling and post-migration validation.

### Weak areas

- Too much behavior is still concentrated in page files.
- Several tests and implementation paths mirror current behavior too literally rather than asserting stronger contracts.
- Some infrastructure files and runtime artifacts are present under `tests/`:
  - `.DS_Store`
  - many `tests/tmp/*` database and session artifacts

These are not application defects by themselves, but they indicate test-environment cleanup and repository hygiene could be improved.

## Accessibility Evaluation

### Strong areas

- Shared layout includes a skip link and `main` landmark.
- Lighthouse artifacts show broad page coverage and perfect accessibility scores in the checked-in report set.
- axe-core artifacts show zero violations across both tested color modes in the checked-in report set.
- A local harness exists to seed test data, boot a dedicated local app instance, and run a11y checks consistently.

### Weak areas

#### 1. Some invalid HTML states still exist

Example: nested forms in `partners/index.php`.

Impact:

- invalid DOM structure
- screen reader and keyboard behavior can become inconsistent
- automated tooling may miss it if the exact state is not covered

#### 2. Some icon-only controls rely on `title`

Example: actions in `queries/index.php`.

Impact:

- weaker accessible naming
- inconsistent support for assistive technologies

### Overall a11y conclusion

Accessibility is one of the stronger parts of the repo, but current automation success should not be interpreted as proof that all interactive states are equally strong.

## Test Suite Evaluation

## Main conclusion

The suite is not fake coverage.

It contains a solid, valuable core, especially around:

- database constraints
- migration behavior
- permission boundaries
- end-to-end request handling for selected flows
- some background workflow logic

However, not all tests are equally strong.

There is a meaningful split between:

- high-value tests that verify state transitions, persistence, constraints, and access control
- lower-value smoke tests that mostly verify “the page rendered and some expected text is visible”

### Strong test patterns

- Fresh SQLite database per test in `tests/TestCase.php`
- Subprocess rendering for integration page requests through `tests/support/render_page.php`
- Real DB assertions after request handling
- Good use of negative-path tests for many constraint and permission cases
- Good coverage of migration and normalization work

### Weak test patterns

#### 1. Integration render tests often assert text, not contract

Files like `tests/Integration/PageRenderingTest.php` and `tests/Integration/PageFeedbackRenderingTest.php` rely heavily on substring checks against HTML.

Problem:

- brittle to harmless copy changes
- weak against real regressions if the same text still appears
- limited confidence in form behavior, hidden controls, ordering, and edge cases

#### 2. Runtime warnings can slip through

The render harness includes `error_get_last()` in the emitted payload, but `tests/TestCase.php` does not fail on it automatically.

Problem:

- a page may pass while still emitting notices or warnings

#### 3. Some tests validate current implementation instead of the stronger contract

Example:

- `tests/Unit/PageFeedbackAttachmentTest.php` accepts arbitrary bytes plus a caller-provided MIME and asserts success

Problem:

- the test encodes the current weak behavior instead of pushing toward stronger server-side file validation

#### 4. At least one saved-query test appears mislabeled

In `tests/Unit/SavedQueriesTest.php`, a test named as though braces inside strings should be ignored actually asserts extraction of such a value.

Problem:

- test naming and asserted contract are not aligned

#### 5. Default integration context is authenticated

`tests/TestCase.php` defaults `REMOTE_USER` to `IDIR\\TEST001` unless a test overrides it.

Problem:

- unauthenticated behavior is not the default case under test

## Ranked List of Weakest Test Files to Rewrite First

### 1. `tests/Integration/PageRenderingTest.php`

Why it ranks first:

- broad surface area
- low assertion depth
- gives more confidence than it has earned

Main problems:

- mostly substring smoke checks
- no enforced failure on runtime warnings
- little structural validation

### 2. `tests/Integration/PageFeedbackRenderingTest.php`

Why it ranks second:

- complex feature
- very shallow rendering assertions
- weak coverage of role- and state-dependent UI

Main problems:

- mostly title/body presence checks
- limited validation of comments, controls, attachments, and permissions

### 3. `tests/Integration/TimeoffAccessTest.php`

Why it ranks third:

- only two tests
- access-sensitive area
- current file creates false confidence

Main problems:

- one allow path
- one deny path
- no meaningful coverage of matrix behavior

### 4. `tests/Integration/AdminPageAccessTest.php`

Why it ranks fourth:

- valid but shallow
- admin authorization deserves stronger validation

Main problems:

- status-code and text checks dominate
- export behavior not deeply validated

### 5. `tests/Unit/SavedQueriesTest.php`

Why it ranks fifth:

- security-sensitive feature
- mixed quality
- some tests are weaker than they look

Main problems:

- writable DB used as a stand-in for read-only execution in some tests
- mislabeled or under-specified parameter extraction contract

### 6. `tests/Unit/DatabaseConnectionTest.php`

Why it ranks sixth:

- low-value setup verification
- weak ROI compared with feature-level tests

Main problems:

- generic DB writability check
- long table existence inventory with limited behavioral value

### 7. `tests/Unit/ConfigTest.php`

Why it ranks seventh:

- not harmful, but modest signal
- more implementation-shaped than contract-shaped

Main problems:

- several assertions verify constant presence rather than important runtime behavior

## Concrete Rewrite Plan

## Phase 1: Harden the Test Harness

Start with shared infrastructure before rewriting feature files.

Targets:

- `tests/TestCase.php`
- optionally `tests/support/render_page.php`

Changes:

- Add a shared helper such as `assertSuccessfulPageResponse(array $response, int $expectedStatus = 200): void`
- Fail when `$response['error']` is non-null
- Add helpers such as:
  - `assertRedirectsTo()`
  - `assertFlashMessage()`
  - `assertHtmlContainsOnce()`
- Prefer `requestPage()` over `renderPage()` when response metadata matters

Definition of done:

- new page tests fail on warnings/notices, not just fatal crashes

## Phase 2: Rewrite `tests/Integration/PageRenderingTest.php`

Replace broad smoke checks with contract-oriented tests.

Proposed new groups:

- `testCoursesPageRendersExpectedPrimaryRegions`
- `testCoursesSearchFiltersFixtureData`
- `testCoursePageRendersCoreSectionsForExistingCourse`
- `testCoursePageHandlesMissingCourseAccordingToContract`
- `testClassPageRendersVenueAndRequestSections`
- retain and strengthen the multi-day class coverage

What to assert:

- status
- no runtime error
- key forms and controls
- expected seeded rows
- expected absence of excluded rows
- tab and filter state where relevant

## Phase 3: Rewrite `tests/Integration/PageFeedbackRenderingTest.php`

Turn this into a state- and permission-driven UI test file.

Proposed new groups:

- launcher visibility by role
- paused-vs-active intake state
- dashboard row rendering with status/counts
- thread view rendering with ordered comments
- attachment rendering
- moderator controls visibility

What to assert:

- no runtime error
- correct controls shown/hidden per role
- comment and attachment counts
- stable rendering for empty and populated states

## Phase 4: Expand `tests/Integration/TimeoffAccessTest.php`

Turn the current two-test file into an access matrix.

Add:

- branch member allowed
- user with no branch/team denied
- inactive user denied if applicable
- self leave page still accessible when team page is denied
- admin override behavior if supported
- empty state rendering
- seeded leave entry visibility in expected ranges

## Phase 5: Strengthen `tests/Integration/AdminPageAccessTest.php`

Keep authorization checks, but add behavior depth.

Add:

- stronger CSV export assertions
- expected headers if available from response payload
- exact presence/absence of seeded audit rows
- filtering behavior
- malformed export parameter handling

## Phase 6: Rewrite `tests/Unit/SavedQueriesTest.php`

Break the file into explicit contract areas.

Sections:

- SQL validation contract
- parameter extraction contract
- read-only execution contract
- CSV safety contract

Important changes:

- use `getReadOnlyDb()` for real read-only tests
- define clearly whether placeholders inside string literals should count
- rename tests to match the chosen contract
- add negative-path tests for write attempts

## Phase 7: Trim or Repurpose `tests/Unit/DatabaseConnectionTest.php`

Reduce low-value assertions.

Prefer:

- foreign key pragma validation
- WAL mode validation
- custom SQLite function availability if testing real bootstrap

Drop or reduce:

- generic insert/write test
- large table inventory unless it catches specific migration regressions still seen in practice

## Phase 8: Narrow `tests/Unit/ConfigTest.php`

Keep only meaningful runtime contracts.

Prefer:

- path normalization guarantees that matter operationally
- override precedence
- directory creation success/failure behavior

Reduce:

- constant existence checks with low signal

## Suggested Execution Order

1. Harden `tests/TestCase.php`
2. Rewrite `tests/Integration/PageRenderingTest.php`
3. Rewrite `tests/Integration/PageFeedbackRenderingTest.php`
4. Rewrite `tests/Integration/TimeoffAccessTest.php`
5. Rewrite `tests/Integration/AdminPageAccessTest.php`
6. Rewrite `tests/Unit/SavedQueriesTest.php`
7. Trim `tests/Unit/DatabaseConnectionTest.php`
8. Trim `tests/Unit/ConfigTest.php`

## Definition of Done

A rewritten test area is complete when:

- tests fail on runtime warnings and notices, not only fatal crashes
- tests validate behavior contracts rather than incidental text
- negative paths are covered, not just happy paths
- test names match asserted behavior exactly
- fixtures are clear, minimal, and directly tied to what the test proves
