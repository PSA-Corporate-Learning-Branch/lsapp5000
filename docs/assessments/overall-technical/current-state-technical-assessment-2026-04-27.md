# Current-State Technical Assessment

**Date:** 2026-04-27  
**Scope:** Current overall application architecture, compared against:

- `docs/assessments/overall-technical/overall-technical-assessment-2026-04-09.md`
- `docs/assessments/overall-technical/independent-technical-assessment-2026-04-09.md`
- `docs/assessments/overall-technical/current-state-technical-assessment-2026-04-10.md`

## Executive Summary

LSApp remains a strong, pragmatic internal platform.

The core architectural judgment from the April assessments still holds: the stack choice is sound, the app is operationally mature, and the right next step is continued internal structure work rather than a framework rewrite.

The important change since the April 10 reassessment is scale. The codebase has expanded into a broader multi-domain monolith with additional subsystems, more shared operational tooling, and more explicit internal patterns. That growth has not broken the architecture, but it has made the remaining unevenness easier to see.

Current overall assessment:

- the application is **operationally mature**
- the security and verification posture are **strong**
- the architecture is now better described as a **disciplined modular monolith**
- shared infrastructure has improved materially
- the main remaining issue is **inconsistent application of the preferred thin-entrypoint/service-oriented pattern**

This is no longer a codebase held together mostly by implicit convention. It now has meaningful shared patterns, strong guardrails, and extensive tests. It is still not fully exemplary because several major user-facing entrypoints remain oversized and continue to mix request handling, orchestration, querying, and rendering in one file.

## Assessment Method

This reassessment reviewed:

- prior overall architecture assessments
- current repo structure and subsystem inventory
- core runtime bootstrap files
- current service/helper extraction patterns
- representative high-growth subsystems
- the largest remaining entrypoint hotspots
- test and deployment documentation
- current automated verification results

Validation performed during this assessment:

- `composer test` passed
- result: **878 tests, 2622 assertions**

## Current Codebase Snapshot

At the time of this review, the repo contains approximately:

- **405 PHP files**
- **23 API endpoint files** under `api/`
- **43 files** in `includes/`
- **11 service-oriented include files** such as `course_service.php`, `scheduling_service.php`, `documentation_service.php`, and `vacation_service.php`
- **63 PHPUnit test files**: 40 unit and 23 integration

Representative large files:

- `course.php` — **2523 lines**
- `index.php` — **1217 lines**
- `partners/index.php` — **1188 lines**
- `course-changes/create.php` — **1115 lines**
- `person.php` — **1054 lines**

This is the clearest current signal: the platform has grown significantly, but the remaining architecture risk is concentrated in a relatively small number of oversized request entrypoints rather than being evenly distributed across the whole app.

## Current Architecture Shape

LSApp is best understood as a **server-rendered PHP modular monolith** with:

- file-based routing
- shared bootstrap via `includes/config.php`, `includes/db_connection.php`, and `includes/auth.php`
- direct PDO/SQLite data access
- secondary SQLite databases for newsletters, surveys, and content inventory
- shared scheduler infrastructure with a trusted in-code task registry
- session-authenticated pages plus bearer-token API access
- progressive enhancement using Bootstrap, HTMX, and small amounts of JavaScript

That architecture is still coherent.

The app is not pretending to be a layered enterprise framework. It is intentionally optimized for:

- low runtime complexity
- transparent request flow
- easy deployment on constrained infrastructure
- minimal external runtime dependencies
- maintainability through documentation and tests instead of framework machinery

For this environment, that remains a valid strategy.

## What Has Improved Since April 10

The biggest architectural improvement is not one dramatic rewrite. It is that the codebase now shows more repeated evidence of the intended structure.

Visible improvements include:

- broader service extraction in `includes/`
- continued adoption of shared flash and validation helpers
- shared secondary database access through `includes/secondary_db.php`
- expansion of subsystem-specific docs and inventories
- stronger scheduler formalization through `includes/scheduler.php`
- more extensive unit and integration coverage
- growth of newer subsystems that generally follow clearer boundaries than the oldest pages

The newer and recently-refactored parts of the app are increasingly built around this pattern:

1. entrypoint performs auth, request dispatch, and rendering coordination
2. service/helper function owns domain logic
3. shared helpers own cross-cutting concerns like validation, flash, settings, and DB factories
4. tests exercise both pure/service behavior and real request flows

That is the right direction.

## Architectural Strengths

### 1. Runtime Simplicity Is Still A Major Advantage

The stack remains intentionally conservative and operationally friendly:

- PHP 8.4
- SQLite
- server-rendered pages
- minimal Composer runtime surface
- direct deployment paths for container and IIS

This keeps failure modes understandable and onboarding tractable.

### 2. Security And Access Control Remain Strong

The security posture continues to be one of the app's strongest qualities.

The runtime core in `includes/auth.php` and `api/bootstrap.php` centralizes:

- session hardening
- CSRF protection
- RBAC
- token auth
- token rate limiting
- defensive response headers

This is materially stronger than the average internal tool of similar style.

### 3. Shared Operational Infrastructure Is Good

The app now has several genuinely solid shared foundations:

- flash handling in `includes/flash.php`
- validation helpers in `includes/validation.php`
- trusted scheduler registry in `includes/scheduler.php`
- secondary DB factory in `includes/secondary_db.php`
- encrypted settings support in `includes/app_settings.php`
- audit logging through DB triggers plus shared helpers

These are the kinds of abstractions this codebase benefits from: small, concrete, and operationally grounded.

### 4. Documentation Quality Is Still Unusually High

The docs tree is now large, current, and useful. It includes:

- subsystem inventory
- deployment guides
- testing guidance
- architecture assessments
- feature plans
- operational runbooks

That materially reduces the maintenance cost of a non-framework codebase.

### 5. Verification Discipline Is Strong

The current test posture is a serious architectural asset, not a checkbox:

- 878 passing tests
- broad unit coverage on helpers and services
- meaningful integration coverage for auth, APIs, state changes, exports, uploads, and permissions

The architecture can tolerate a relatively simple runtime model because the verification discipline is stronger than average.

## Current Architectural Weaknesses

### 1. Thin Entrypoints Are Still Not Applied Consistently

This remains the most important structural issue.

The preferred pattern is visible in parts of the codebase, but several major files still combine too many responsibilities:

- `course.php`
- `index.php`
- `partners/index.php`
- `course-changes/create.php`
- `person.php`

These files still tend to mix:

- auth and permission assumptions
- POST dispatch
- ad hoc validation
- domain orchestration
- large SQL query blocks
- presentation-specific assembly
- redirect/message handling

This does not make them broken. It makes them expensive to evolve safely.

`course.php` is the clearest example. It now delegates several actions into `includes/course_service.php`, which is good, but the file still performs too much page-level data loading and tab-specific orchestration directly.

### 2. The App Is A Modular Monolith, But The Modules Are Still Soft

The domain boundaries are real:

- courses
- classes
- scheduling
- people/teams
- change requests
- newsletters/email
- documentation
- content inventory
- partner workflows
- timeoff

But those boundaries are still encoded mostly through file placement and naming rather than internal contracts.

The result is a monolith that is understandable, but still somewhat permissive. Cross-domain querying and helper reuse are easy, which helps delivery speed, but it also weakens boundary discipline.

### 3. `includes/` Is Functionally Useful But Structurally Flat

`includes/` has become the de facto application layer, infrastructure layer, and partials layer all at once.

It currently mixes:

- bootstrap/runtime core
- auth/session/security code
- services
- DB factories
- integration clients
- view partials
- vendor-style bundled code

This was acceptable at smaller scale. At current scale, it is the main structural signal that the app has outgrown its earlier flat layout.

This is not an argument for a framework rewrite. It is an argument for a light internal reorganization.

### 4. Request Handling Patterns Are Better, But Still Uneven

There has been real progress on standardization:

- shared flash helpers are in place
- validation helpers are in place
- API bootstrap is fairly consistent

But several older/high-complexity flows still use bespoke patterns for:

- session error handling
- multi-step draft persistence
- redirects
- inline validation
- HTMX partial response branching

`course-changes/create.php` is a good example of a feature-rich flow that still carries a large amount of custom wizard orchestration directly in the page file.

### 5. Composer Autoloading Does Not Reflect The Real Runtime Architecture

`composer.json` declares PSR-4 autoloading for `App\\` from `src/`, but there is no `src/` directory in the current repo and the application runtime does not use that structure.

In practice:

- the test suite uses namespaces
- the app runtime remains function-based and include-driven

This is not a bug, but it is a design signal worth cleaning up. Right now the declared module story and the actual runtime story diverge slightly.

## Subsystem-Level Observations

### API Surface

The API remains one of the cleaner parts of the app.

Strengths:

- shared bootstrap
- dual-mode auth
- JSON helpers
- token rate limiting
- fairly consistent resource pattern

Remaining limitation:

- resource logic still lives per-endpoint rather than behind a stronger shared application layer

That is acceptable for now, but continued API growth will benefit from extracting more shared mutation/query helpers.

### Scheduling And Timeoff

These areas are among the better examples of the current desired style.

Evidence:

- heavy business logic extracted into `includes/scheduling_service.php`
- config logic extracted into `includes/scheduling_config_service.php`
- leave logic extracted into `includes/vacation_service.php`
- strong accompanying unit coverage

These subsystems show what the rest of the app should gradually look more like.

### Documentation And GitHub-Backed CMS Behavior

The documentation subsystem is architecturally notable because it adds a real integration-heavy workflow without collapsing back into pure page spaghetti.

Good signs:

- `documentation_service.php` owns path validation, rate limiting, commit messaging, and local refresh logic
- write behavior is feature-flagged through settings
- read-side and write-side concerns are at least partially separated

This is a healthy example of growth.

### Content Inventory

Content inventory is operationally specialized and still somewhat controller-heavy, but its separation into a dedicated database and sub-application remains sensible.

Its architecture is stronger than the oldest root-level pages because:

- it has a distinct data store
- it has a clear workflow pipeline
- it is operationally isolated

The next improvement there would be the same as elsewhere: move more controller branches out of page/controller files and into testable action functions.

### Partner Workflow

`partners/index.php` is now one of the clearer architecture hotspots.

It has grown into a large mixed-purpose admin/request-management page that handles:

- partner approval
- partner CRUD
- contact CRUD
- file-backed request review
- email side effects
- course approval side effects

This area would benefit from the same treatment already applied to scheduling and documentation: extract domain actions into a dedicated partner service layer and keep the page focused on dispatch plus rendering.

## Operational Architecture Assessment

Operationally, the app is in good shape.

Notable positives:

- deployment paths are documented for container and IIS
- storage paths are configurable
- scheduler behavior is trusted-registry based rather than DB-command based
- SQLite backup and backup-health flows are formalized
- sessions support DB-backed storage for future multi-instance tolerance

The main operational constraint remains what it has always been:

- this architecture is excellent for a pragmatic internal monolith
- it is not designed for high write concurrency or independently deployable services

That is acceptable unless the operating model changes materially.

## Current Maturity Judgment

The application should currently be described as:

- **a mature internal modular monolith**
- **security-strong**
- **operationally disciplined**
- **well documented**
- **well tested**
- **architecturally improved but still uneven**

It is stronger than it was on April 10.

It is not in architectural distress.

It is also not yet “finished” in structural terms, because the most important root-level hotspots remain visibly large and still act as combined controller/query/view files.

## Recommended Next Steps

The right path remains incremental.

### Priority 1: Finish Service Extraction On The Largest Remaining Pages

Refactor in this order:

1. `course.php`
2. `partners/index.php`
3. `course-changes/create.php`
4. `index.php`
5. `person.php`

Goal:

- move domain mutations and multi-branch orchestration into dedicated service files
- leave entrypoints responsible for auth, dispatch, and rendering only

### Priority 2: Introduce Lightweight Internal Structure Under `includes/`

Without changing the runtime model, reorganize toward subdirectories such as:

- `includes/core/`
- `includes/services/`
- `includes/integrations/`
- `includes/views/`

This would reduce flat-directory sprawl without forcing a platform rewrite.

### Priority 3: Standardize Complex Request Flows

Target the flows still using bespoke page-level state machines and message handling.

Especially:

- multi-step wizards
- HTMX partial update handlers
- mixed sync/async form submissions
- redirect/session error patterns

The goal is not abstraction for its own sake. It is reducing one-off controller logic.

### Priority 4: Clarify The Namespace / Autoload Story

Choose one of two directions:

- remove or minimize unused `App\\` runtime expectations and keep the app explicitly function-based
- or begin a gradual migration of new service classes into a real `src/` tree

Either direction is fine. The current half-step is unnecessary ambiguity.

### Priority 5: Keep Expanding Cross-Workflow Tests

The current test base is strong enough to support more aggressive cleanup.

Highest-value next coverage:

- multi-step workflow submission paths
- side-effect combinations: DB change + audit + email
- HTMX branch behavior
- partner/admin workflows

## Bottom Line

The architecture is still fundamentally sound.

LSApp has grown from a well-built internal PHP app into a broad, disciplined operational platform. The stack remains appropriate. The operational model remains sensible. The security and testing posture are strong enough to justify confidence.

The main remaining work is not reinvention. It is finishing the consistency push:

- thinner entrypoints
- clearer internal module boundaries
- lighter organization inside `includes/`
- more reuse in complex request flows

If that work continues, the app can credibly move from “strong pragmatic internal platform” to “exemplary low-dependency internal platform” without changing its core philosophy.
