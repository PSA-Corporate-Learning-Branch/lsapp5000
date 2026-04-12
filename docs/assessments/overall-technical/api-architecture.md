# API Architecture Assessment

**Date:** 2026-03-26
**Decision:** Per-Entity API Files (Option C)

## Context

The app has 19 entities and ~6 scattered JSON endpoints but no cohesive API layer. Adding a comprehensive API enables programmatic access for integrations, automation, and future front-end decoupling. The app is file-based PHP 8.4 / SQLite with zero runtime Composer dependencies, runs on IIS (production) and Apache/PHP built-in server (dev), and uses REMOTE_USER authentication.

## Options Evaluated

### Option A: Single `api.php` Front Controller

A single router file parses `PATH_INFO` and dispatches to handler functions in an `api/` directory. URL pattern: `/lsapp/api.php/courses/123`.

**Pros:**
- All routes defined in one place
- Clean URL structure via PATH_INFO
- Single entry point for all API traffic

**Cons:**
- PATH_INFO requires IIS-specific configuration (`allowPathInfoForScriptMappings`) — fragile on government infrastructure
- URL rewriting needed for clean URLs — requires `.htaccess` + `web.config` + dev_router changes (3 routing configs to synchronize)
- Central routing file becomes a bottleneck with 19+ entities and sub-resources
- Architecturally alien to the codebase — nothing else uses a front controller pattern
- Custom routing code (~200 lines) that becomes our maintenance burden

**Verdict:** Rejected. Deployment complexity on IIS is the decisive factor.

### Option B: FastRoute Library (nikic/FastRoute)

Add nikic/FastRoute (~300 lines, no sub-dependencies) as a Composer dependency. Create `api/index.php` as the entry point with route definitions. Handler classes in `api/handlers/`. Middleware chain for auth, rate limiting, validation.

**Pros:**
- Professional router with compiled regex matching
- Clean URL structure (`/api/courses/123`)
- Middleware pattern enables clean separation of concerns
- Well-tested, widely used in production

**Cons:**
- Adds the first runtime Composer dependency (the app currently has zero) — violates the project's zero-dependency philosophy
- Introduces a middleware/handler-class paradigm completely foreign to the codebase
- Same URL rewriting deployment challenges as Option A (need to funnel `/api/*` to `api/index.php`)
- Creates two parallel architectures (file-based routing for UI, FastRoute for API) — significant cognitive load for a small team
- Production deployment must now include `composer install --no-dev`

**Verdict:** Rejected. Architectural divergence from the codebase and deployment complexity outweigh the ergonomic benefits.

### Option C: Per-Entity API Files (Selected)

Create `api/courses.php`, `api/classes.php`, etc. Each file handles all HTTP methods for its entity. A shared `api/bootstrap.php` provides auth, JSON formatting, pagination, and error handling. URL pattern: `/lsapp/api/courses.php?id=123`.

**Pros:**
- **Already the proven pattern.** `newsletters/api/campaign_controller.php` is a fully functional JSON API endpoint using this exact approach. The 5 other JSON endpoints (`course-changes/update-*.php`, `resource-review/course-lookup.php`) also follow per-file routing. This isn't a new architecture — it's codifying what already exists.
- **Zero deployment changes.** No URL rewriting. `dev_router.php` already serves files from subdirectories. IIS and Apache serve `api/courses.php` exactly as they serve every other PHP file. No `.htaccess`, no `web.config`, no server module requirements.
- **Zero new dependencies.** No changes to `composer.json`.
- **Low cognitive load.** Every pattern used in the API (`requireAuth()`, `$db->prepare()`, `switch` dispatch, `json_encode` responses) is identical to the UI side. A developer who understands `course-changes/controller.php` immediately understands `api/courses.php`.
- **Incremental delivery.** Each entity file is independently deployable and testable.
- **Findability.** `api/courses.php` is self-evident. No need to search route definitions.

**Cons:**
- URLs include `.php` extension (`/api/courses.php?id=123` not `/api/courses/123`) — cosmetic, acceptable for an internal API consumed programmatically
- No middleware chain — cross-cutting concerns handled via shared bootstrap functions
- Sub-resources use query params (`?sub=comments`) instead of path segments (`/comments`)

**Verdict:** Selected. Consistency with existing patterns, zero deployment risk, and zero new dependencies make this the clear winner for this project.

## Implementation Summary

- `api/bootstrap.php` — shared foundation (dual auth, JSON envelope, pagination, rate limiting)
- 19 entity files + search + tokens + index = 22 API endpoint files
- `tools/migrate_api_tokens.php` — token auth tables
- Dual authentication: browser sessions (REMOTE_USER + CSRF) and Bearer tokens (programmatic)
- Rate limiting: 60 req/min per token, sliding window, browser sessions exempt
- Consistent JSON response envelope: `{data: ...}` for success, `{error: {message, status}}` for errors
