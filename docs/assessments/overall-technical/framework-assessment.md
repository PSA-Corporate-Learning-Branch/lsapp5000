# Framework Assessment: Should LSApp Adopt a PHP Framework?

**Date:** 2026-04-01
**Context:** LSApp5000 is a rapidly expanding PHP/SQLite application with ~60 root-level PHP files, 15+ sub-applications, and a two-person team (one senior, one junior developer). The application follows a file-per-page architecture with no framework, minimal dependencies, and progressive enhancement principles. This assessment evaluates whether adopting a framework is warranted.

## Current Architecture

LSApp uses a traditional PHP architecture:

- **Routing:** File-based. Each URL maps directly to a PHP file (`course.php`, `class.php`, etc.). Sub-applications (`resource-review/`, `learninghub/`, `course-changes/`, etc.) have their own auth, header, and footer includes.
- **Database:** Raw PDO with prepared statements against SQLite. No ORM.
- **Templating:** Inline PHP in HTML files. No template engine.
- **Auth:** Custom session-based RBAC with three tiers (User/Admin/Super).
- **Frontend:** Bootstrap 5.3, progressively enhanced with htmx 2.0 for partial page updates. No build tools, no bundler, no Node.js.
- **Dependencies:** Composer for PHPUnit only. All vendor assets (Bootstrap, htmx, EasyMDE, Parsedown) are committed locally.

## What a Framework Would Provide

### Routing (strongest case for change)

This is the application's weakest structural point. With 40+ root PHP files and sub-apps with independent auth stacks, navigation and URL management are increasingly scattered. The htmx integration adds fragment detection logic (`$isHtmxRequest`, `$isHtmxPost`, `$htmxSwapTarget`) that is manually implemented in each file.

A framework router would centralize URL-to-handler mapping, middleware chains (auth, CSRF, htmx detection), and reduce duplication.

However, the current approach has a significant advantage: **any developer can look at a URL and immediately know which file handles it.** There is zero indirection.

### Request/Response Abstraction (moderate case)

POST handling follows a repeated pattern across pages: check `$_SERVER['REQUEST_METHOD']`, read `$_POST['action']`, dispatch through if/elseif chains, set flash messages, redirect. The POST handler at the top of `course.php` alone is 130+ lines of action dispatch.

A framework provides controllers, form request validation, and middleware. But the current pattern, while verbose, is completely transparent and readable top-to-bottom.

### Dependency Injection (weak case)

The application uses `$db` as a global PDO connection, `require_once` chains for includes, and function-based helpers. A framework would provide a service container.

With roughly 10 services total (database, auth, email, audit, demographic API, GitHub client, CHES, content inventory DB, newsletter DB, text sanitizer), the application has not reached the complexity threshold where manual wiring becomes painful.

### ORM (not recommended)

SQLite with PDO and prepared statements is working well. The schema is stable, queries are straightforward, and the team understands raw SQL. An ORM would add abstraction without meaningful benefit at this scale and would complicate the SQLite-specific features (FTS5, json_object triggers, date functions).

## What a Framework Would Cost

1. **Migration effort.** Every sub-application (resource-review, learninghub, course-changes, emails, newsletters, settings, sync, audit, content-inventory, queries, links, documentation, api, openaccess, partners, partners-development) would need to be migrated or awkwardly bridged into the framework's routing and middleware stack.

2. **Learning curve.** Both team members would need to learn the framework's conventions, directory structure, CLI tools, configuration system, and debugging patterns. For the junior developer, this means learning two things at once instead of one.

3. **Deployment complexity.** Current deployment is "copy files, run migration scripts." Frameworks typically require cache warmers, config compilation, environment files, and sometimes build steps.

4. **Loss of transparency.** The current codebase can be understood by opening any file and reading it top to bottom. Framework indirection (service providers, middleware stacks, event dispatchers, facade patterns) trades that transparency for convention.

5. **Dependency growth.** A framework like Laravel brings thousands of transitive dependencies. The current application has near-zero supply chain risk.

## Recommended Path: Targeted Improvements Without a Framework

The pain points are specific and solvable without a full framework adoption:

### 1. Extract a Thin Router (~100 lines)

A single `router.php` that maps URL patterns to handler files, replacing the implicit file-based routing. This would:

- Centralize URL-to-handler mapping
- Allow cleaner URLs without matching file names
- Provide a single place to attach middleware (auth level, htmx detection)
- Reduce root directory clutter

This is the single highest-value change and can be done incrementally.

### 2. Extract a Request Handler Pattern

Create a shared pattern (function or lightweight class) that handles the common POST-action dispatch, htmx fragment detection, and response rendering currently copy-pasted across `course.php`, `class.php`, `person.php`, and others. Not a framework controller — just a reusable pattern that reduces the 130-line if/elseif chains.

### 3. Keep Everything Else

- PDO/SQLite layer: working well, no change needed
- Auth system: clean, well-tested, no change needed
- Inline PHP templates: appropriate for this scale and team size
- Vendor asset approach: correct for the deployment constraints
- htmx integration: solving real UX problems with progressive enhancement

These two improvements would address the primary structural weaknesses while preserving the transparency and simplicity that make the codebase accessible.

## Junior Developer Considerations

### Benefits of the Current Approach

The junior developer is learning how HTTP fundamentally works: POST/redirect/GET cycles, session management, CSRF token mechanics, raw SQL with prepared statements, output buffering for htmx fragments, and progressive enhancement. They see every moving part with no abstraction hiding the mechanics.

This foundational knowledge is genuinely valuable and increasingly rare. When they eventually work with a framework, they will understand *what the framework does for them* rather than treating it as opaque magic.

### Risks of the Current Approach

If the junior developer moves to another role or project, they will be expected to know framework conventions. The patterns used here (file-per-page routing, global database connections, inline templates, manual middleware) are not how most PHP teams operate. They won't have hands-on experience with migration runners, service containers, middleware pipelines, or MVC architecture.

### Recommendation

Continue with the current approach but ensure the junior developer understands the context: what they're learning is the *foundation* that frameworks build on, not the industry standard. Pair this with exposure to framework documentation or side projects so they can map the concepts they're learning to framework equivalents.

## Decision Threshold

Revisit this assessment when any of the following occur:

- **Team grows to 3+ developers** touching the codebase simultaneously, where lack of conventions creates merge conflicts and inconsistency
- **URL management becomes unworkable** with 80+ root files or complex routing requirements
- **The POST dispatch pattern** is duplicated across more than 10 files without the recommended extraction
- **A sub-application needs to be externally maintained** by a team unfamiliar with the codebase

Until then, the thin router and shared request handler pattern should provide at least another year of comfortable growth.

## Summary

| Concern | Framework value | Recommended action |
|---------|----------------|-------------------|
| Routing | High | Extract thin router (~100 lines) |
| Request handling | Moderate | Extract shared dispatch pattern |
| DI / services | Low | Not needed at current scale |
| ORM | None | Keep PDO/SQLite |
| Templates | None | Keep inline PHP |
| Junior learning | Mixed | Supplement with framework awareness |

**Verdict:** Do not adopt a framework at this time. Extract a thin router and a shared request handler to address the specific pain points. Revisit when the team or codebase outgrows these measures.
