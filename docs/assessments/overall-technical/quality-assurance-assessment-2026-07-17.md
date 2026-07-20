# Quality Assurance — Current State and Recommendations

**Date**: 17 July 2026
**Author**: Corporate Learning Branch
**Status**: Assessment + recommended plan (not yet started; create a tracking issue before beginning implementation)
**Related**:
- [Accessibility Testing Assessment (2026-05-30)](accessibility-testing-assessment-2026-05-30.md) — covers the a11y-specific tooling in depth
- [Manual A11y Baseline (2026-05-31)](../manual-a11y-baseline-2026-05-31.md)
- [Penetration Testing Plan](../security/penetration-testing-plan.md) — security-specific testing is out of scope here

## Executive Summary

QA has two halves: **automated regression testing** (machines re-checking that what worked yesterday still works today) and **exploratory testing** (a skeptical human actively trying to break the app in ways nobody scripted). LSApp already has most of the first half — the unit/integration/static-analysis layers are stronger than many teams with a dedicated QA function. The genuine gaps are:

1. **No real-browser end-to-end (E2E) layer.** Integration tests render pages in-process; nothing exercises the app over real HTTP in a real browser — so htmx swaps, redirect chains, multi-page session flows, and the JS-off fallback paths are all untested.
2. **No exploratory testing practice.** Nobody's job is to feed the app hostile input, abuse its state machines, or click things in the wrong order.
3. **No release checklist.** Pre-release verification is ad hoc.

**Recommended sequence**: (1) a Playwright smoke crawl — every page × three roles × JS-on/JS-off — which is nearly free because `includes/sitemap_service.php` already knows every page and its required access level; (2) 10–20 hand-written critical-journey E2E tests; (3) recurring exploratory bug-hunt sessions (chartered, one sub-app at a time, findings filed as GitHub issues — can start immediately with zero setup); (4) a one-page release checklist. Load testing, visual regression, and formal test-case management are deliberately **not** recommended at this scale.

## Current State: what already exists, in QA vocabulary

The standard mental model is the *test pyramid* — many fast, cheap tests at the bottom; few slow, expensive ones at the top. LSApp's bottom and middle layers are solid:

| QA term | What LSApp has |
|---|---|
| Unit tests | `tests/Unit/` — 132 test files covering service-layer logic |
| Integration tests | `tests/Integration/` — 50 test files rendering real pages in-process (`tests/support/render_page.php`) against fixture databases, asserting on HTML output and HTTP status |
| Access-control testing | `PermissionBoundaryTest`, `AdminPageAccessTest` — the role × page matrix that QA teams often maintain as spreadsheets |
| Static analysis | PHPStan (two configs: app + includes) and PHPCS lint |
| Security scanning | `scripts/security-scan.php`, `composer audit`, semgrep with OWASP rulesets |
| Accessibility audits | Lighthouse, axe, pa11y, and keyboard-audit scripts under `scripts/`, run via `composer a11y` |
| Domain invariant checks | `tools/check_audit_triggers.php` — verifies audit triggers match schema |
| CI gate | `composer ci` (lint + PHPStan + security + audit-trigger check + PHPUnit) enforced by the `.githooks/pre-push` hook, with GitHub Actions on `main` as backstop |
| Bug tracking | GitHub Issues (already the team convention) |
| Test data | `tests/setup.sql` + `tests/fixtures/*.sql` seeded fixtures |

For vocabulary's sake: the formal standards world here is **ISTQB** (tester certification syllabus) and **ISO 25010** (software quality characteristics). Useful to know the names exist; not worth adopting at this team's size.

## Gap 1: End-to-end tests in a real browser

### Why the in-process integration tests can't cover this

`renderPage()`/`requestPage()` include the page inside the PHPUnit process. That is fast and has served well, but it structurally cannot see:

- **Real redirect chains** — the PRG pattern, flash messages surviving a redirect, multi-step wizards (`course_request.php`).
- **Session state across pages** — anything that spans more than one request.
- **htmx behavior** — whether `hx-post` actually swaps the fragment, whether the fragment path returns the right partial.
- **The JS-off fallback** — the CLAUDE.md progressive-enhancement rule ("always keep the `href`/`action` fallback working without JS") is currently enforced only by convention and review.
- **Anything a browser does** — layout, dialogs, native popovers, form validation behavior.

### Recommended tool: Playwright

Playwright (Microsoft, open source) is the current industry standard for browser E2E, having largely displaced Selenium and Cypress. It slots into this codebase unusually well:

- **The dev router is already a test harness.** Playwright's `webServer` config boots `php -S localhost:<port> dev_router.php` against a seeded test database. `DEV_USER` impersonates any role without touching real auth — the same mechanism the a11y scripts already rely on.
- **The progressive-enhancement rule becomes mechanically testable.** Playwright browser contexts accept `javaScriptEnabled: false`. Run the same journey twice — JS on (htmx path) and JS off (fallback path) — and the "graceful degradation" rule is enforced by CI instead of by memory.
- **Node tooling is acceptable here.** The no-JS rule in CLAUDE.md governs the app, not the toolchain; `scripts/` already contains Node (axe-audit.js, capture-screenshots.js, etc.).

### Layer 1: the smoke crawl (biggest coverage per hour of setup)

`includes/sitemap_service.php` already derives every page and its enforced access level (built for `settings/sitemap.php`, PR #226). No existing test consumes it. A crawl test that:

1. enumerates every page from the sitemap service,
2. visits each as role 0, 1, and 2,
3. asserts the expected status (200 vs 403 per the sitemap's access map),
4. asserts no PHP warnings/notices/fatals in the response body,
5. optionally asserts basic layout invariants (navbar present, footer present),

catches a huge class of regressions — broken includes, undefined variables, permission drift — with almost no per-page test-writing. Run it in both JS modes and it also catches pages whose no-JS fallback has rotted.

### Layer 2: critical-journey tests (hand-written, 10–20 flows)

The flows where a regression actually hurts, each run JS-on and JS-off:

- Create course → edit → request change → approve
- Course request wizard end-to-end (all steps, including the PSALS registration-link branch)
- Partner submits a course; partner contact request → approval
- Bulk class insert → review → confirm → requestor email queued
- Scheduling term lifecycle: draft → open → finalized → submitted (feature-flag on)
- Super-delete flows (blockers, warnings, cascade)
- Dashboard widget editor: reorder, remove-all (`'none'`), reset
- Page feedback: pin → thread → comment → status transition
- iCal token: generate → feed fetch → revoke → feed 403s

E2E tests are slow (seconds each), so they should **not** join `composer ci`'s pre-push path. Run them on demand (`npm run e2e`) and as a pre-release gate; optionally as a scheduled GitHub Actions job on `main`.

### Test data for E2E

Reuse `tests/setup.sql` + fixtures to seed a dedicated throwaway SQLite file per run (`STORAGE_DIR` override). Do not point E2E at the live dev database — dev data is currently known to diverge from prod anyway (see `project_dev_db_damaged`: dev `classes_people` is doubled with ~4.6k orphans; prod is clean). A prod-copy refresh of dev would also make *exploratory* sessions much more trustworthy.

## Gap 2: Exploratory testing — the "break it" person

This is the half no tooling covers. A QA person works in **chartered sessions** ("this session: attack the partner contact workflow"), applying break-it heuristics, and files everything found as bugs. The standard heuristic families:

- **Boundaries**: zero items, one item, thousands of items; empty strings, 10,000-character strings; dates like Feb 29, year 1900, year 9999; min/max enrollment inversions.
- **Hostile input**: `<script>` tags, quotes, emoji, right-to-left text, SQL metacharacters — in every free-text field. (Also exercises the `sanitizeText()` contract.)
- **Interruption**: back button mid-wizard, double-clicking submit, two tabs editing the same record, session expiry mid-form.
- **Sequence violations**: URLs visited out of order, editing a record another tab just deleted, re-submitting a stale form (CSRF token reuse).
- **Role confusion**: a level-0 user POSTing directly to admin endpoints. The existing tests cover GETs thoroughly; POST-handler coverage should be audited — this is a known blind spot pattern. Also: user A crafting URLs that reference user B's records (IDOR probing).
- **State-machine abuse**: can a finalized scheduling term be reopened by direct POST? Can a retired partner contact be edited? Can a revoked calendar token be resurrected? Can a submitted course request be re-submitted?
- **File handling**: oversized uploads, wrong extensions, images with hostile EXIF, zero-byte files (profile images, feedback attachments, change-request files).

The nested-form data-loss bug (#271 — Edit-Partner "Save Changes" silently ran `action=delete`) is exactly the class of bug exploratory testing exists to catch before users do.

**Practical model for this team**: Claude runs the exploratory sessions against a local dev server — one sub-app per session, working through the heuristics above, filing GitHub issues for findings. Requires nothing but a running `php -S localhost:8383 dev_router.php` and a session charter. Big shops manage test cases in TestRail/Xray; at this scale, a charter list in this document plus GitHub issues is the right amount of process.

Suggested first charters (highest write-complexity and/or user-facing risk):

1. Partner portal (`learninghub/`) — external-facing, async lookups, JSON file storage
2. Course request wizard + scaffolding — multi-step state, GitHub side effects
3. Scheduling (`scheduling/`) — richest state machine, feature-flagged
4. Super-delete registry — destructive, recently merged
5. Email/digest routing — instant vs. daily-digest branching, queue retries

## Gaps deliberately left open (for now)

- **Load/performance testing** (k6, JMeter): low priority for an intranet app with a small user base. The single item worth a look someday is SQLite write contention under concurrent admin activity.
- **Visual regression testing** (screenshot diffing, e.g. Playwright snapshots or Percy): high noise-to-signal at this stage; the screenshot capture scripts in `scripts/` cover the documentation need.
- **Formal test-case management** (TestRail, Xray, ISO/ISTQB process): wrong scale. GitHub Issues + a release checklist suffice.
- **Mutation testing** (Infection PHP): interesting signal on test-suite quality, but a luxury until the E2E layer exists.

## Recommended plan, in order

| # | Work | Effort | Prerequisite |
|---|---|---|---|
| 1 | Playwright scaffold + sitemap smoke crawl (3 roles × 2 JS modes, status + PHP-error assertions) | ~1–2 days | Tracking issue |
| 2 | Critical-journey E2E suite (10–20 flows, both JS modes), `npm run e2e`, pre-release gate | ~1–2 weeks, incremental | #1 |
| 3 | Exploratory bug-hunt sessions (chartered, per sub-app, findings → GitHub issues) | ~½ day per session, recurring | None — can start immediately |
| 4 | Release checklist page in `docs/development/` (composer ci ✓, e2e ✓, a11y ✓, migrations noted, PROD TODOs reviewed) | ~1 hour | None |
| 5 | POST-handler permission audit (extend `PermissionBoundaryTest` to cover write endpoints) | ~1–2 days | None |

Items 1–2 are a real piece of work and should get a GitHub tracking issue before implementation begins. Item 3 needs only a running dev server.
