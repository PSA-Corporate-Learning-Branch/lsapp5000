# Technical Overview

<div id="executive" class="section">

01 / Executive view

## Production-capable, with concentrated delivery risk

LSApp is a broad, operationally serious application built on a deliberately simple PHP and SQLite stack. The codebase has unusually strong automated server-side coverage, extensive database audit controls, mature backup and scheduler facilities, and good progressive-enhancement instincts. Its main risks do not come from an exotic stack. They come from the scale now carried by a page-script architecture, manually sequenced schema changes, server-side CI gates that are currently disabled, and several known trust-boundary defects that automated scanning does not catch.

<div class="verdict">

<div class="grade" aria-label="Overall assessment B minus">

B-

</div>

<div>

### Overall assessment

Sound for a controlled, single-node deployment after the immediate findings are addressed. The next phase should strengthen enforcement and release discipline, not replace the application wholesale or force a framework migration without evidence.

</div>

</div>

<div class="metric-grid" aria-label="Repository facts">

<div class="metric">

<span class="value">132.6k</span><span class="name">First-party PHP lines, excluding tests and vendor</span>

</div>

<div class="metric">

<span class="value">553</span><span class="name">First-party PHP files outside the test suite</span>

</div>

<div class="metric">

<span class="value">2,398</span><span class="name">PHPUnit tests discovered in the interrupted run</span>

</div>

<div class="metric">

<span class="value">84</span><span class="name">Application table declarations in the main schema</span>

</div>

<div class="metric">

<span class="value">215</span><span class="name">Database triggers represented in the schema</span>

</div>

<div class="metric">

<span class="value">190</span><span class="name">Migration-style scripts, without a migration ledger</span>

</div>

<div class="metric">

<span class="value">3,890</span><span class="name">PDO query, prepare, or exec call sites</span>

</div>

<div class="metric">

<span class="value">3,587</span><span class="name">Foreign-key violations in the local runtime snapshot</span>

</div>

</div>

<div class="callout">

**Decision summary:** first restore mandatory server-side delivery gates, then close the session-revocation and stored-XSS gaps, verify production web-root hardening, reconcile runtime referential integrity, and introduce an ordered migration ledger. Those changes reduce substantially more risk than a large-scale rewrite.

</div>

### Capability scorecard

<table class="score-table">
<colgroup>
<col style="width: 33%" />
<col style="width: 33%" />
<col style="width: 33%" />
</colgroup>
<thead>
<tr class="header">
<th>Area</th>
<th>Maturity</th>
<th>Assessment</th>
</tr>
</thead>
<tbody>
<tr class="odd">
<td>Functional breadth</td>
<td><div class="bar">
<span style="width:90%" aria-hidden="true"> </span>
</div></td>
<td>Deep operational coverage across courses, scheduling, reviews, LearningHUB, content, surveys, newsletters, and administration.</td>
</tr>
<tr class="even">
<td>Test design</td>
<td><div class="bar">
<span style="width:84%" aria-hidden="true"> </span>
</div></td>
<td>Broad PHPUnit suite and meaningful page subprocess tests; real-browser workflow assertions remain limited.</td>
</tr>
<tr class="odd">
<td>Security controls</td>
<td><div class="bar warn">
<span style="width:72%" aria-hidden="true"> </span>
</div></td>
<td>Strong central controls and audit coverage, offset by known revocation, output-encoding, and LearningHUB boundary issues.</td>
</tr>
<tr class="even">
<td>Architecture</td>
<td><div class="bar warn">
<span style="width:68%" aria-hidden="true"> </span>
</div></td>
<td>Pragmatic and understandable, but page scripts, globals, query volume, and hotspots increase change cost.</td>
</tr>
<tr class="odd">
<td>Data integrity</td>
<td><div class="bar warn">
<span style="width:61%" aria-hidden="true"> </span>
</div></td>
<td>Rich schema constraints and backups; legacy FK debt and manual migrations weaken assurance.</td>
</tr>
<tr class="even">
<td>Operations</td>
<td><div class="bar">
<span style="width:78%" aria-hidden="true"> </span>
</div></td>
<td>Strong backup and scheduler implementation; deployment controls and observability can be hardened.</td>
</tr>
<tr class="odd">
<td>Accessibility</td>
<td><div class="bar">
<span style="width:82%" aria-hidden="true"> </span>
</div></td>
<td>Excellent audit breadth and progressive enhancement; current evidence is stale and not a required gate.</td>
</tr>
<tr class="even">
<td>Delivery governance</td>
<td><div class="bar risk">
<span style="width:45%" aria-hidden="true"> </span>
</div></td>
<td>Quality commands are strong, but push and pull-request workflow triggers are disabled.</td>
</tr>
<tr class="odd">
<td>Documentation</td>
<td><div class="bar warn">
<span style="width:52%" aria-hidden="true"> </span>
</div></td>
<td>Extensive but materially drifted: retired API claims, broken links, and inaccurate CI guidance.</td>
</tr>
</tbody>
</table>

Scores are comparative engineering judgments, not compliance certifications. Priority levels below express remediation urgency; they are not CVSS ratings.

</div>

<div id="priorities" class="section">

02 / Priority findings

## Immediate actions

Six issues should be treated as release-governance or production-assurance priorities. None requires a broad rewrite, and several can be closed quickly.

<div class="finding-list">

<div>

<span class="priority">P1</span>

</div>

<div>

### Server-side CI is not enforcing main or pull requests

Every primary workflow has its `push` trigger commented out and no `pull_request` trigger. Most workflows run only through `workflow_dispatch`; the security workflow retains a weekly schedule. A local pre-push hook runs `composer ci`, but hooks are per-clone and bypassable. README and security guidance currently claim automatic push or PR execution, creating false assurance.

**Action:** restore PR and protected-main triggers, require the combined quality workflow through branch protection, and include Semgrep or equivalent security rules in that required path.

`.github/workflows/ci.yml`, `tests.yml`, `lint.yml`, `static-analysis.yml`, `axe.yml`, `lighthouse.yml`, `.githooks/pre-push`

</div>

<div>

<span class="priority">P1</span>

</div>

<div>

### Disabled or demoted users can retain their cached session authority

Authentication caches `user_data` and role in the PHP session. `getUserData()` does not filter on active status, and subsequent `isAuthenticated()` checks can trust the cached session without re-reading the user record. A user disabled or demoted after login may retain access and the previous role until the session ends.

**Action:** add an authorization-version or periodic revalidation mechanism, require the intended active status in the lookup, and invalidate all user sessions on status, IDIR, or role changes.

`includes/auth.php:127-145`, `includes/auth.php:165-185`, acknowledged in `SECURITY.md`

</div>

<div>

<span class="priority">P1</span>

</div>

<div>

### Documentation search renders stored FTS snippet content without complete escaping

SQLite FTS `snippet()` results are configured with literal `<mark>` delimiters and then echoed as HTML. Highlight tags are expected, but other markup originating in stored documentation can survive and become a stored-XSS sink. The heuristic security scanner reports no XSS issue, so this is also evidence of a scanner blind spot.

**Action:** use non-HTML sentinel tokens, escape the entire snippet with `htmlspecialchars()`, replace only the escaped sentinels with fixed mark tags, and add adversarial regression tests in both search views.

`search.php:258`, `search.php:709`, `documentation/index.php:92`, `documentation/index.php:262`

</div>

<div>

<span class="priority">P1</span>

</div>

<div>

### Production web-root hardening is not versioned with the application

Deployment guidance places the repository in the document root, while no root Apache or IIS deny configuration is tracked. The included Apache example permits the tree broadly, and only `ical/web.config` exists. That can expose internal PHP, SQL, migration, test, or configuration artifacts if server defaults differ. HTTPS detection for secure cookies and HSTS also depends directly on `$_SERVER['HTTPS']`, which needs explicit proxy handling where TLS terminates upstream.

**Action:** deploy a dedicated public web root/front controller or commit versioned deny rules; add post-deploy negative probes for internal paths and document trusted proxy/TLS behavior.

`Containerfile`, production deployment documentation, missing root `web.config`/`.htaccess`, `includes/auth.php`

</div>

<div>

<span class="priority">P1</span>

</div>

<div>

### The local runtime snapshot has 3,587 foreign-key violations

SQLite `quick_check` returned `ok`, but `foreign_key_check` found 3,587 orphaned references. Most are historical class-change and class-note rows. Cleanup tooling already acknowledges roughly this legacy population, which makes the condition known rather than hypothetical; the observed database is a local runtime asset and must not be assumed to represent production.

**Action:** measure production and backup snapshots, classify intentional history versus true corruption, clean or model the accepted cases, and make imports and scheduled health checks report unexpected post-transaction FK violations.

`storage/course_management.db` read-only inspection, `tools/cleanup_fk_orphans.php`, `tools/import_csv_data.php:304-1434`

</div>

<div>

<span class="priority">P1</span>

</div>

<div>

### Schema evolution depends on manual, untracked migration sequencing

The repository has approximately 190 migration-style tools but no `schema_migrations` ledger, checksum, ordered runner, or reliable status command. Fresh schema creation, tests, setup scripts, and production runbooks each encode overlapping subsets. The production documentation is already stale, including references to retired API work.

**Action:** establish an immutable ordered migration format, record applied versions and checksums, provide `status` and `up` commands, and make deployment fail closed when code and schema versions disagree.

`tools/migrate*.php`, `database/schema.sql`, `tests/setup.sql`, `setup.sh`, production deployment documentation

</div>

</div>

### Next-priority findings

<div class="finding-list">

<div>

<span class="priority">P2</span>

</div>

<div>

### LearningHUB identity and redirect boundaries are too permissive

Authenticated LearningHUB users can look up arbitrary IDIR records, while contact-request fields allow client-supplied partner and requester identity. Rate limiting is session-only, audit is incomplete, and several redirects trust a query parameter or `HTTP_REFERER`. Bind requester identity to the server-authenticated user, resolve partners server-side, use durable rate limits and audit, limit lookup scope, and use fixed local redirect targets.

`learninghub/partners/lookup-person.php:18-80`, `contact-request.php:20-70`, `new-partner-form.php`

</div>

<div>

<span class="priority">P2</span>

</div>

<div>

### Product and engineering documentation has materially drifted

The `api/` implementation was intentionally retired, but current documentation still advertises a REST API and 22 endpoints. A simple local Markdown target check identified 167 unresolved references; the result includes some archive and code-example noise, but many broken links are confirmed after deletion of `docs/assessments/`. Add an automated link checker and reconcile capability claims with the current product.

`README.md`, `docs/README.md`, `docs/reference/api.md`, commit `72586bc`, commit `8d857fd`

</div>

<div>

<span class="priority">P2</span>

</div>

<div>

### Browser automation audits pages but does not protect critical journeys

PHPUnit page subprocess tests are valuable, but they do not exercise a real browser, JavaScript, HTMX request behavior, focus transitions, modal flows, or the deployed web-server boundary. Add a small Playwright journey suite for login, course/class updates, scheduler administration, feedback, LearningHUB, and representative role-denial cases.

`tests/TestCase.php`, `scripts/a11y-pages.js`, current Playwright scripts

</div>

<div>

<span class="priority">P2</span>

</div>

<div>

### Node-based quality tooling is not reproducibly resolved

Workflows and scripts use `npm install`, but the repository has no `package-lock.json`. Accessibility and browser audit versions can therefore move between executions. Commit a lockfile, use `npm ci`, and maintain an explicit provenance/version inventory for vendored browser assets.

`package.json`, missing `package-lock.json`, `assets/vendor/`

</div>

<div>

<span class="priority">P2</span>

</div>

<div>

### Complexity is concentrated in a few high-change surfaces

`course.php` exceeds 3,200 lines, the page feedback script exceeds 1,400, and targeted PHPCS complexity checks found functions reaching 50 in the GitHub feedback service and above 20 in scheduler and content-index services. Extract request handling and cohesive services incrementally, starting where defects or change frequency justify it.

`course.php`, `assets/js/page-feedback.js`, `includes/page_feedback_github_service.php`, `includes/scheduling_service.php`

</div>

<div>

<span class="priority">P2</span>

</div>

<div>

### The VS Code dev-container definition references a missing compose filename

`.devcontainer/devcontainer.json` names `docker-compose.yml`, while the tracked file is `.devcontainer/compose.yaml`. Correct the reference and add a lightweight validation check so onboarding paths remain executable.

`.devcontainer/devcontainer.json`, `.devcontainer/compose.yaml`

</div>

</div>

</div>

<div id="strengths" class="section">

03 / What is working

## Strong foundations worth preserving

The review found substantial engineering discipline. Remediation should build on these strengths instead of obscuring them with a platform rewrite.

<div class="strength-grid">

### Security baseline

Central authentication, role checks, session ID regeneration, SameSite and HttpOnly cookies, 256-bit CSRF tokens, prepared SQL, security headers, MIME checks, path checks, and libsodium-backed secret storage provide a credible baseline.

### Database auditability

The schema is rich in foreign keys, checks, indexes, and audit triggers. The automated audit-trigger verification matched all 209 trigger expectations during this review.

### Automated test breadth

There are 189 Unit and Integration test files. The harness creates temporary databases and exercises PHP entry points in subprocesses with controlled request context, giving it more behavioral value than shallow unit-only coverage.

### Operational resilience

Backup creation, integrity verification, manifests, optional mirroring, scheduler locking, task registries, retries, failure status, and administrative visibility are thoughtfully implemented.

### Progressive enhancement

Server-rendered PHP, Bootstrap, vanilla JavaScript, and targeted HTMX keep core flows inspectable and avoid a second full application stack. This is a reasonable fit for the domain.

### Accessibility intent

The repository includes broad axe routing, Lighthouse collection, keyboard checks, and screenshot tooling. The configured route inventory is far beyond token accessibility testing, even though evidence needs to be made current and mandatory.

</div>

</div>

<div id="architecture" class="section">

04 / Architecture

## A simple stack carrying monolith-scale responsibilities

LSApp is a traditional server-rendered PHP monolith with several related SQLite stores. That design remains viable for a controlled single-node workload. Its maintainability ceiling is now being tested by the number of direct entry points, SQL call sites, globals, and cross-cutting controls that every page must remember.

<div class="architecture" role="img" aria-label="Current application architecture from clients through PHP entry points and services to four SQLite stores and external systems">

<div class="arch-row">

<div class="arch-label">

Clients

</div>

<div class="arch-cells">

<div class="arch-cell">

**Browser**Server-rendered HTML, Bootstrap, vanilla JS

</div>

<div class="arch-cell">

**HTMX regions**Partial page requests and incremental updates

</div>

<div class="arch-cell">

**CLI / scheduler**Tools, migrations, sync, backup, maintenance

</div>

</div>

</div>

<div class="arch-row">

<div class="arch-label">

Request layer

</div>

<div class="arch-cells">

<div class="arch-cell">

**Root entry scripts**Course, class, people, search, administration

</div>

<div class="arch-cell">

**Subsystem entry scripts**LearningHUB, reviews, feedback, documentation

</div>

<div class="arch-cell">

**Shared controls**Auth, role, CSRF, headers, validation, logging

</div>

</div>

</div>

<div class="arch-row">

<div class="arch-label">

Domain layer

</div>

<div class="arch-cells">

<div class="arch-cell">

**Procedural services**Functions and include-based modules dominate

</div>

<div class="arch-cell">

**Emerging service objects**Scheduler, GitHub feedback, content index

</div>

<div class="arch-cell">

**Data access**Direct PDO throughout pages and services

</div>

</div>

</div>

<div class="arch-row">

<div class="arch-label">

Persistence

</div>

<div class="arch-cells">

<div class="arch-cell">

**Main SQLite**Courses, classes, people, admin, audits

</div>

<div class="arch-cell">

**Specialized SQLite**Newsletter, surveys, content inventory

</div>

<div class="arch-cell">

**Filesystem**Uploads, reports, exports, backups, logs

</div>

</div>

</div>

<div class="arch-row">

<div class="arch-label">

Integrations

</div>

<div class="arch-cells">

<div class="arch-cell">

**Identity and directory**REMOTE_USER / IDIR and demographic lookups

</div>

<div class="arch-cell">

**GitHub**Page feedback issue synchronization

</div>

<div class="arch-cell">

**Messaging and learning**CHES email and LearningHUB sync surfaces

</div>

</div>

</div>

</div>

<div class="two-col">

### Why the current model still works

- One primary language and request model keeps debugging direct.
- Server-rendered flows naturally support progressive enhancement.
- SQLite WAL mode, busy timeouts, retries, and separated stores reduce common single-node contention.
- The operational team already understands the deployment and data model.
- Comprehensive tests make incremental extraction safer than replacement.

### Where the model is straining

- Thirty-six root PHP entry files and many subsystem pages repeat request responsibilities.
- There are approximately 1,631 include/require statements, 1,031 global functions, and 23 explicit `global $db` declarations.
- Only 13 first-party PHP files declare strict types, while direct PDO calls number roughly 3,890.
- Only a handful of classes exist, so contracts and dependency boundaries rely mostly on convention.
- Large page and service hotspots concentrate review and regression risk.

</div>

### Recommended evolution

1.  **Add a thin request pipeline.** Centralize request ID, trusted proxy resolution, security headers, authentication refresh, authorization, CSRF enforcement, and error mapping. Existing entry points can migrate gradually.
2.  **Extract by change pressure.** Move business rules and data access out of the largest or most security-sensitive pages into narrow services with explicit inputs and transaction ownership.
3.  **Standardize boundaries.** Provide shared output encoders, local-URL validators, email/address validation, file response helpers, and authenticated-person resolution.
4.  **Keep SQLite until workload evidence says otherwise.** A database migration is justified by multi-instance availability or sustained writer contention, not source-file count. If active-active deployment becomes a requirement, plan for a server database and shared object storage deliberately.

</div>

<div id="security" class="section">

05 / Security

## Good controls, incomplete trust-boundary enforcement

The application has more security infrastructure than many comparable internal tools. The gap is consistency at boundaries: cached authority, stored rich text, user-supplied redirects and identities, and the production web root. Those issues deserve targeted fixes and regression tests.

<div class="three-col">

### Identity and session

IIS Basic-authenticated IDIR identity is normalized through shared auth code. Session fixation defenses and conservative cookie defaults are present.

### Request protection

CSRF uses strong random tokens with constant-time comparison. Prepared statements are broadly used, and a sitemap-oriented test detects unguarded routes.

### Data and filesystem

Security headers, audit triggers, MIME validation, canonical-path checks, and secret encryption demonstrate defense-in-depth intent.

</div>

### Security observations

<div class="data-table-wrap">

| Observation                        | Impact                                                                        | Recommended control                                                                      |
|------------------------------------|-------------------------------------------------------------------------------|------------------------------------------------------------------------------------------|
| Cached role and status             | Revocation or demotion is delayed for existing sessions.                      | Authorization versioning, periodic DB refresh, session invalidation on identity changes. |
| Raw FTS snippet output             | Stored content may cross into an HTML sink.                                   | Escape-all then restore fixed highlighting markers; adversarial tests.                   |
| LearningHUB lookup and mail fields | Directory disclosure, mail relay abuse, spoofed identity, weak rate limiting. | Server-bound identity and partner, least-privilege lookup, durable throttling and audit. |
| Unvalidated redirect inputs        | Open redirect and phishing support.                                           | Fixed route names or strict same-origin local path validation.                           |
| Inline CSP allowances              | `'unsafe-inline'` reduces containment if an XSS reaches the browser.          | Move inline code to modules and introduce CSP nonces incrementally.                      |
| Web-root ambiguity                 | Internal application artifacts may be served under permissive configuration.  | Dedicated public root, tracked deny rules, and deployed negative probes.                 |
| Heuristic scanner coverage         | The current scan passed while a known output sink remains.                    | Required Semgrep/static rules plus explicit security regression tests.                   |

</div>

<div class="callout">

**Context:** commit `105e298` recently fixed three significant issues involving repository allowlisting, stored popover output, and `javascript:` URL sinks. The response was prompt and technically substantive. The recurrence pattern supports investing in shared output/URL boundary helpers and mandatory security checks rather than relying on individual page review.

</div>

</div>

<div id="data" class="section">

06 / Data and migrations

## Strong schema engineering, weak evolution control

LSApp uses SQLite seriously: constraints, indexes, triggers, WAL behavior, backup validation, and integrity tools are all present. The weak point is the transition between schema versions and imported historical data.

<div class="metric-grid">

<div class="metric">

<span class="value">4</span><span class="name">SQLite stores: main, newsletter, surveys, content inventory</span>

</div>

<div class="metric">

<span class="value">125</span><span class="name">Explicit index declarations in the main schema source</span>

</div>

<div class="metric">

<span class="value">67</span><span class="name">Foreign-key declarations in the main schema source</span>

</div>

<div class="metric">

<span class="value">95</span><span class="name">CHECK constraints in the main schema source</span>

</div>

</div>

### Observed local foreign-key debt

The runtime database inspected during the review passed SQLite `quick_check`. Its referential-integrity scan produced the following results. This is environment-specific evidence from an ignored local database, not a claim about production.

<div class="data-table-wrap">

| Child table                   | Referenced table | Violations |
|-------------------------------|------------------|------------|
| `classes_changes`             | `classes`        | 2,305      |
| `classes_notes`               | `classes`        | 1,153      |
| `courses_people`              | `courses`        | 84         |
| `classes`                     | `courses`        | 25         |
| `classes_people`              | `classes`        | 13         |
| `courses_hosting_platforms`   | `courses`        | 3          |
| `course_changes`              | `courses`        | 2          |
| `courses_course_technologies` | `courses`        | 2          |
| **Total**                     |                  | **3,587**  |

</div>

<div class="two-col">

### Migration target state

- Immutable, ordered migration identifiers.
- `schema_migrations` ledger with checksum and applied timestamp.
- Single `status`, `up`, and preflight interface.
- Transaction semantics and backup requirements declared per migration.
- Deployment gate comparing required and applied versions.
- Baseline/archive policy for the existing script collection.

### Integrity target state

- Imports restore FK enforcement even on exceptions.
- Post-import `foreign_key_check` reports deltas before success.
- Accepted historical orphans are modeled or documented explicitly.
- Backup verification includes FK health, not only file integrity.
- Production health reports trends without exposing sensitive data.
- Test schema is generated from production schema plus fixtures, or structurally compared in CI.

</div>

Structural comparison found the fresh production and test schemas broadly aligned: both materialized 96 SQLite tables including virtual/internal structures and 215 triggers in the inspection environment. The test schema had 177 indexes versus 179 in production, missing `idx_course_changes_created_at` and `idx_saved_queries_name`. This small present gap is manageable, but the duplicated schema source makes future drift likely without an automated parity gate.

</div>

<div id="quality" class="section">

07 / Quality and testing

## Substantial automated coverage needs a reliable gate

The local quality stack is one of the application’s strongest assets. During this review, linting, static analysis, dependency audit, custom security checks, and audit-trigger verification completed successfully. The PHPUnit run was intentionally interrupted at roughly 50% when the strict read-only/concurrent-work constraint was clarified, so this report does not claim a full green suite.

<div class="data-table-wrap">

| Check                      | Status                                       | Evidence                                                     | Interpretation                                                         |
|----------------------------|----------------------------------------------|--------------------------------------------------------------|------------------------------------------------------------------------|
| PHP_CodeSniffer            | <span class="status pass">Pass</span>        | 745 files checked                                            | Configured PSR-12 rules passed; warnings are not gate failures.        |
| PHPStan main               | <span class="status pass">Pass</span>        | 552 files, level 5 configuration                             | Good broad static baseline, with material ignored-error patterns.      |
| PHPStan includes           | <span class="status pass">Pass</span>        | 109 files, stricter include configuration                    | Useful focused assurance for shared modules.                           |
| Composer audit             | <span class="status pass">Pass</span>        | No known vulnerable packages reported                        | Composer lockfile provides reproducible PHP dependency resolution.     |
| Custom security scan       | <span class="status pass">Pass</span>        | Secrets, dangerous functions, SQL, XSS heuristics            | Useful defense, but it missed the reviewed FTS output sink.            |
| Audit trigger verification | <span class="status pass">Pass</span>        | 209 expected triggers matched                                | Strong schema-governance check.                                        |
| PHPUnit                    | <span class="status partial">Partial</span>  | 2,398 tests discovered; interrupted after about half         | No failures were observed before interruption; full result is unknown. |
| Coverage                   | <span class="status info">Unavailable</span> | No Xdebug or PCOV in the review environment                  | Test count is not a substitute for measured branch coverage.           |
| Browser journeys           | <span class="status gap">Gap</span>          | Audit scripts exist; critical-flow assertion suite not found | Client behavior and deployed routing remain under-tested.              |

</div>

### Test strategy assessment

<div class="two-col">

### Keep and strengthen

- Temporary-database tests and page subprocess execution.
- Authorization sitemap checks and security regression tests.
- Schema audit-trigger verification.
- Targeted migration and data-reconciliation tests.
- Static analysis split between the whole application and shared includes.

### Add

- Ten to twenty browser journeys spanning roles and major workflows.
- Structural production/test schema parity checks.
- Adversarial output-encoding and local-redirect test tables.
- Runtime database health tests against sanitized backup snapshots.
- Selective mutation testing for auth, CSRF, validation, and migration logic.

</div>

PHPStan configuration contains broad regex ignores, including always-true and always-false categories. The pass remains meaningful, but reducing those suppressions over time will improve its ability to detect type-contract regressions.

</div>

<div id="delivery" class="section">

08 / Delivery and operations

## Operational code is stronger than release enforcement

Backup and scheduler mechanics show mature operational thinking. The release path is more fragile: workflows are manual, migrations rely on runbooks, the container layout is permissive for production reuse, and runtime diagnostics are mostly administrative rather than platform-native.

<div class="three-col">

### Backup

Integrity checks, manifests, status reporting, retention behavior, and optional mirroring create a credible recovery foundation.

### Scheduler

Global and per-task locks, a trusted task registry, retries, failure handling, and an admin status surface reduce duplicate or silent work.

### Observability

Application logging exists, but formatted text around JSON is not machine-native structured logging. Correlation, health, readiness, and metrics are limited.

</div>

### Release control target

1.  **Required PR workflow:** lint, PHPStan, PHPUnit, schema parity, security rules, and a small browser smoke set.
2.  **Protected main:** no direct bypass, review requirements for auth, schema, deployment, and integration code.
3.  **Build once:** package a known commit with locked dependencies and an asset manifest; do not resolve dependencies during promotion.
4.  **Preflight:** backup state, disk capacity, schema migration status, encryption key access, writable paths, and FK health.
5.  **Deploy and probe:** run ordered migrations, deploy the exact artifact, test positive routes and negative access to internal paths, then record version and schema.
6.  **Recover:** document and rehearse rollback for both code and database, including forward-fix cases where migration rollback is unsafe.

<div class="callout">

**Scale boundary:** database-backed sessions do not make an SQLite deployment horizontally scalable by themselves. Keep the current single-node operating assumption explicit. If multi-instance availability becomes mandatory, shared database, session, file, scheduler, and locking semantics must be redesigned as one change.

</div>

</div>

<div id="frontend" class="section">

09 / Frontend and accessibility

## Broad audit tooling, limited end-to-end proof

The frontend is appropriately utilitarian for an operational application. Bootstrap and server rendering provide predictable controls, while HTMX and JavaScript enhance selected workflows. The main risk is that large client modules and inline code can change without a browser journey suite that asserts behavior.

<div class="metric-grid">

<div class="metric">

<span class="value">137</span><span class="name">Approximately configured axe routes in the broad route list</span>

</div>

<div class="metric">

<span class="value">120/120</span><span class="name">Pages passing in the 26 May Lighthouse summary</span>

</div>

<div class="metric">

<span class="value">15/15</span><span class="name">Page/mode runs in the 24 June filtered axe result</span>

</div>

<div class="metric">

<span class="value">10/10</span><span class="name">Keyboard checks passing in the 22 June report</span>

</div>

</div>

These are strong historical signals, but not current release evidence. The latest artifacts predate this 23 July snapshot, the axe artifact covers only five pages across three modes rather than the broad configured inventory, and the workflows are not mandatory on current changes.

<div class="two-col">

### Near-term frontend work

- Lock Playwright and audit dependencies with `package-lock.json`.
- Run a fast representative axe/keyboard set on every PR and the full inventory nightly.
- Add browser assertions for HTMX errors, focus restoration, modals, forms, and role-denied states.
- Split `page-feedback.js` by cohesive responsibility and test its output boundaries.

### CSP migration path

- Inventory inline scripts, styles, and event handlers.
- Move reusable behavior into versioned modules.
- Introduce per-response nonces through the shared request layer.
- Remove `'unsafe-inline'` from scripts first, then styles where practical.

</div>

</div>

<div id="documentation" class="section">

10 / Documentation and developer experience

## Extensive documentation is no longer consistently authoritative

Documentation volume is high, but capability and process claims have not stayed synchronized with code removals and workflow changes. Inaccurate documentation is an operational defect when it controls deployments, security expectations, or onboarding.

<div class="data-table-wrap">

| Drift                | Observed state                                                                                                                                                   | Remediation                                                                                              |
|----------------------|------------------------------------------------------------------------------------------------------------------------------------------------------------------|----------------------------------------------------------------------------------------------------------|
| REST API             | Docs advertise a live API and 22 endpoints; root `api/` was retired in commit `72586bc`.                                                                         | Remove or clearly archive the reference, decide the fate of API-token tables, and test capability links. |
| Assessment links     | `docs/assessments/` was deleted in commit `8d857fd`, while README, docs index, and security material still point to it.                                          | Link to the intended archive or remove obsolete navigation.                                              |
| CI behavior          | Docs state checks run automatically on push/PR, but server workflow triggers are disabled.                                                                       | Restore the behavior and keep a workflow contract test, or correct the docs immediately.                 |
| Local links          | A simple filesystem target scan reported 167 unresolved Markdown targets, including confirmed defects and some archive/example noise.                            | Add a Markdown link checker, exclude intentional samples explicitly, and make confirmed links a PR gate. |
| Environment contract | `.env.example` describes only development identity/mode while runtime code consumes database, storage, encryption, URL, backup, email, and integration settings. | Generate or maintain a typed configuration reference with required/default/secret classification.        |
| Dev container        | The dev-container configuration references a compose filename that is not tracked under that name.                                                               | Correct the path and validate configuration in CI.                                                       |

</div>

Composer metadata validates successfully but omits a license. For an internal application, declaring `"license": "proprietary"` removes ambiguity without implying public distribution rights.

</div>

<div id="roadmap" class="section">

11 / 90-day roadmap

## Sequence enforcement before structural change

The first month should reduce exposure and restore trustworthy delivery signals. Architecture work follows once those controls protect each incremental change.

<div class="roadmap">

<span class="days">Days 0-14</span>

### Close immediate gaps

1.  Restore required PR/main CI and branch protection.
2.  Fix FTS snippet escaping and add regression tests.
3.  Invalidate sessions on role/status changes.
4.  Verify and version web-root deny controls.
5.  Measure production FK health and classify debt.
6.  Correct LearningHUB redirects and identity binding.

<span class="days">Days 15-45</span>

### Make releases repeatable

1.  Introduce migration ledger, status, and runner.
2.  Lock Node dependencies and use `npm ci`.
3.  Add schema parity and Markdown link checks.
4.  Build the first critical browser journeys.
5.  Reconcile API and assessment documentation.
6.  Add deploy preflight and negative-path probes.

<span class="days">Days 46-90</span>

### Reduce change cost

1.  Add the thin shared request pipeline.
2.  Extract the highest-risk page/service hotspots.
3.  Adopt correlation IDs and machine-native logs.
4.  Begin CSP nonce migration.
5.  Generate test schema from canonical source.
6.  Define explicit single-node and future-scale SLOs.

</div>

### Success measures

<div class="two-col">

### By day 30

- Every merged change has a server-recorded green required check.
- Known stored-XSS and session-revocation findings are covered by tests.
- Production internal paths are demonstrably not web-accessible.
- Production FK debt has an owner, count, classification, and plan.

### By day 90

- Every deployed schema change is ledgered and reproducible.
- Critical workflows are exercised in a real browser on PRs.
- Documentation link and configuration-contract drift fail CI.
- Top complexity hotspots have smaller request handlers and explicit service boundaries.

</div>

</div>

<div id="method" class="section">

12 / Method and evidence

## Scope, checks, and limitations

This was a point-in-time source, configuration, history, schema, and local-artifact review. It was not a penetration test, production access review, load test, accessibility certification, privacy assessment, or disaster-recovery exercise.

<div class="method-list">

<div class="method-row">

**Snapshot**`feat/307-content-index`, HEAD `b51fcb6`, same commit as local main at inspection time.

</div>

<div class="method-row">

**Concurrency**Other agents were modifying the working tree. Existing dirty and untracked changes were observed but not edited or reverted.

</div>

<div class="method-row">

**Inventory**File/language counts, line counts, subsystem mapping, entry points, dependencies, and large-file analysis.

</div>

<div class="method-row">

**Architecture**Request/auth flow, includes, globals, direct PDO usage, service boundaries, storage split, integrations, and operational facilities.

</div>

<div class="method-row">

**Security**Authentication, sessions, CSRF, output sinks, redirects, uploads, headers, CSP, directory/mail boundaries, deployment configuration, and recent security history.

</div>

<div class="method-row">

**Database**Schema structure, trigger parity, test-schema comparison, migration inventory, quick check, and local runtime foreign-key check.

</div>

<div class="method-row">

**Quality**PHPCS, two PHPStan configurations, Composer audit, custom security scan, trigger verification, test inventory, and browser audit evidence.

</div>

<div class="method-row">

**Documentation**Capability claims, deployment instructions, CI claims, environment contract, and a simple local Markdown target scan.

</div>

</div>

<div class="callout">

**Read-only note:** an aggregate `composer ci` run began before the strict read-only constraint was clarified. Its analysis stages completed, and PHPUnit reached roughly half of 2,398 discovered tests with no observed failure before it was stopped. No source files were changed by this review. The repository already contained modified and untracked content-index work, and this report does not attribute or alter it.

</div>

### Representative evidence locations

<div class="data-table-wrap">

| Domain                    | Representative files                                                                          |
|---------------------------|-----------------------------------------------------------------------------------------------|
| Authentication and policy | `includes/auth.php`, `includes/auth_sitemap_service.php`, `tests/Unit/SitemapServiceTest.php` |
| Schema and setup          | `database/schema.sql`, `tests/setup.sql`, `setup.sh`, `tools/migrate*.php`                    |
| Operations                | `includes/scheduler.php`, backup services and tools, scheduler administration pages           |
| Search output             | `search.php`, `documentation/index.php`                                                       |
| LearningHUB boundaries    | `learninghub/partners/lookup-person.php`, `contact-request.php`, `new-partner-form.php`       |
| Client behavior           | `assets/js/page-feedback.js`, `scripts/a11y-pages.js`, `scripts/keyboard-pages.js`            |
| Delivery                  | `.github/workflows/`, `.githooks/pre-push`, `Containerfile`, `.devcontainer/`                 |
| Documentation             | `README.md`, `SECURITY.md`, `docs/README.md`, `docs/reference/api.md`                         |

</div>

Counts are derived from the inspected working tree and can change as concurrent work lands. SQLite table totals can include virtual and internal objects, so source declaration counts and runtime introspection counts are intentionally reported separately.

</div>
