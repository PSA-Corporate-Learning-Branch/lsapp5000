# CI/CD and Developer Tooling

**This project is local-first.** The checks that used to run on every PR now
run **only on `main` pushes** as a backstop. Developers run the same checks
locally via `composer ci` before pushing — and `.githooks/pre-push` enforces
that automatically once installed.

The rationale is in [Local-First CI](#why-local-first-ci) below. The short
version: PR checks, post-merge checks, and local checks were all running the
same scans on the same code, three times. Compute waste, no extra signal.

## Required Setup (One-Time Per Clone)

Install the pre-push hook so `composer ci` runs before every `git push`:

```bash
git config core.hooksPath .githooks
```

This is also handled automatically by `./scripts/setup.sh` for new clones.

After this, every `git push` runs lint, PHPStan, security scan, and PHPUnit
on your laptop first. If any fail, the push is aborted before it leaves the
machine. Bypass with `git push --no-verify` if you absolutely have to — that
should be vanishingly rare and ideally always followed by a fix-forward push.

## Running Checks Locally

The umbrella command is `composer ci` — that's what the pre-push hook runs
and what main's CI is mirroring. Individual commands are below.

```bash
composer ci                  # The whole bundle (~3.5 min cold on a fast SSD)
```

### Test database performance

`tests/TestCase` runs each test against an **in-memory** SQLite database by
default. Tests that need a real file on disk — because they render a page in a
subprocess (`requestPage()`), shell out to a CLI tool, or open a second PDO
connection on `$dbPath` — opt in with:

```php
protected bool $usesFileDatabase = true;
```

This matters more than it looks. Each test replays the full ~4,100-line
`tests/setup.sql`, and a file-backed fixture costs ~205ms against ~17ms
in-memory. Across 2,656 tests that was the single largest component of CI
runtime, and on WSL2 — where ext4 sits inside a VHDX and every `fsync` flushes
through to the Windows host — it dominated everything else (86 min wall clock
against 9 min of CPU; ~89% of the run was blocked on I/O). See #387.

If you add a test that opens the database by path without opting in, you'll get
a `LogicException` naming the class and the property to set, or an
`unable to open database` error from the subprocess. Add the property.

## GitHub Workflows

| Workflow | Trigger | What It Does |
|----------|---------|-------------|
| **Tests** (`tests.yml`) | Push to `main`, manual | Runs PHPUnit + PHP syntax check |
| **Static Analysis** (`static-analysis.yml`) | Push to `main`, manual | PHPStan level 5 type checking |
| **Lint** (`lint.yml`) | Push to `main`, manual | PHP CodeSniffer PSR-12 validation |
| **Security** (`security.yml`) | Push to `main`, weekly cron, manual | Composer audit, secret scanning, OWASP Top 10 checks, Nuclei + Semgrep |
| **axe-core** (`axe.yml`) | Push to `main` (UI file changes), manual | WCAG 2.2 AA compliance in light, dark, and forced-colors modes (`target-size` reported as advisory). Reusable via `workflow_call`. |
| **Lighthouse** (`lighthouse.yml`) | Manual | Lighthouse accessibility audit (standalone). Superseded by axe-core as the a11y gate — Lighthouse's accessibility category is a subset of axe-core's ruleset — and intentionally **not** bundled into CI (full). |
| **CI (full)** (`ci.yml`) | Manual (`workflow_dispatch`) | One-click full sweep: runs the entire `composer ci` gate (lint + PHPStan + security + audit-trigger check + tests) **and** the axe-core audit in parallel, without needing a push to trigger it. |
| **Screenshots** (`screenshots.yml`) | Manual trigger only | Captures page screenshots for documentation |

Each workflow has `concurrency.cancel-in-progress: true` keyed on workflow +
ref, so back-to-back pushes auto-cancel older in-flight runs rather than
holding runners until they get killed mid-job.

**No CI runs on pull requests.** Reviewers see the diff and trust that the
author's `composer ci` passed (the pre-push hook enforces it). When main
breaks despite that, the main-push CI is the alert.

## Running Locally

### Tests

```bash
composer test                # PHPUnit (2,656 tests)
composer test:coverage       # With HTML coverage report in reports/coverage/
```

Tests use an in-memory SQLite database with fixtures defined in `tests/setup.sql` (see [Test database performance](#test-database-performance) for the file-backed opt-in). The `tests/TestCase.php` base class handles database setup and audit function registration.

### Static Analysis

```bash
composer phpstan             # PHPStan level 5 with 512MB memory limit
```

Configuration is in `phpstan.neon`. Analyses all PHP files except vendor, tests, data, and legacy directories.

### Code Style

```bash
composer lint                # Check PSR-12 compliance
composer fix                 # Auto-fix what's fixable
```

Configuration is in `phpcs.xml`. Uses PSR-12 as the base with exceptions for side effects (common in PHP apps), non-namespaced code, and alternative control structures in templates. The API directory has a switch fall-through rule exemption (all cases exit via `never` functions).

### Security Scanning

```bash
composer security            # Full OWASP scan
composer security:audit      # Composer dependency audit only
```

The security scan (`scripts/security-scan.php`) checks for:
- **Dependency vulnerabilities** — `composer audit`
- **Hardcoded secrets** — scans for API keys, passwords, tokens in source
- **SQL injection patterns** — detects string concatenation in SQL
- **XSS vulnerabilities** — detects unescaped output
- **CSRF protection** — verifies POST handlers call `requireCSRFToken()`
- **Insecure deserialization** — checks for `unserialize()` calls
- **XXE vulnerabilities** — checks XML parsing settings
- **Broken authentication** — verifies `requireAuth()` on protected pages
- **Weak cryptography** — checks for `md5()`, `sha1()` for passwords

### Accessibility Testing

axe-core (`scripts/axe-audit.js`) is the accessibility gate. For the manual checks automation cannot cover, see the [Manual Accessibility Test Plan](manual-accessibility-test-plan.md).

```bash
npm run axe                            # full audit (all routes, all 3 modes)
npm run axe -- --pages "Dashboard"     # filter by page name/path substring
```

Requires the dev server running at `localhost:8383` (or set `AXE_BASE_URL`/`AXE_BASE_PATH`). The audit uses test data seeded by `scripts/seed-lighthouse-data.php`.

**What's scanned**
- **Routes:** the page list is defined in `scripts/a11y-pages.js` (currently 137 routes — every browse/detail/edit page, tab variant, and sub-app). Each entry is `{ path, name, basePath? }`; an optional `skipReason` marks a route as a deliberate skip.
- **Modes:** every route is audited in **three** browser contexts — `light`, `dark`, and `forced-colors` (Windows High Contrast, via Playwright `forcedColors: 'active'`). That's 137 × 3 ≈ 411 page checks. The mode list and their context options live in `COLOR_MODES` / `contextOptionsForMode()` in `scripts/axe-audit.js`.
- **Ruleset / standard:** WCAG 2.2 AA + best-practice, via the axe tags `['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22a','wcag22aa','best-practice']` (see the `.withTags(...)` call in `axe-audit.js`).
- **Excluded regions:** on LearningHUB pages (`basePath '/learninghub'`) the shared production-matching brand chrome — `.navbar` and `#bcgovfoot` (`LEARNINGHUB_CHROME` in `axe-audit.js`) — is excluded. Its gov-yellow-on-gov-blue branding is accessible (~4.83:1) but axe misattributes the background as white and false-positives on contrast in dark mode. The exclusion is scoped to hub pages, so the main app's navbar is still audited.

**Gating vs. advisory**
- **Gating:** any non-advisory violation fails the build (CI threshold: zero gating violations). The run reports each with element selectors, impact, and (for contrast) ratios.
- **Coverage-integrity gate:** a page that returns HTTP 403/500 at runtime (an **unexpected skip** — broken fixture or regressed auth) or throws (nav timeout/crash) is **gating**. Without this, a silently-dropped page would shrink coverage while the run still reported "all passed". **Deliberate** skips are exempt: mark them with a `skipReason` on the entry in `scripts/a11y-pages.js` (the run prints `SKIP (declared)` and `axe-results.json` records `expectedSkip: true`). Anything skipped at runtime without a declared reason fails — fix the fixture/route or declare the skip.
- **Advisory (reported, not gating):** rules in the `ADVISORY_RULES` set in `axe-audit.js` are counted and printed but do **not** fail the build. **The set is currently empty — every axe violation gates.** `target-size` (WCAG 2.2 SC 2.5.8) was advisory while we assessed it, but the audit reports **zero** target-size violations across all routes/modes (the small Bootstrap controls either clear 24px or meet the SC's spacing exception, which axe-core 4.11 applies correctly), so it was **promoted to gating** (2026-05-31), completing automatable WCAG 2.2 AA coverage. Caveat: the audit only exercises the 1280×720 desktop viewport, so target size is enforced at desktop widths, not narrow/mobile. To park a future rule as advisory, add its id back to `ADVISORY_RULES`.

**Output:** results are written to `reports/axe-results.json`, including per-result `violationCount` / `advisoryCount` and top-level `totalViolations` / `totalAdvisory` / `advisoryRules`.

#### Keyboard & focus-management audit

axe observes the **static DOM** and is blind to the *operational* half of accessibility. `scripts/keyboard-audit.js` (`npm run keyboard`) is the companion that drives a real Chromium with the keyboard and asserts on `document.activeElement` and the accessibility tree:

```bash
npm run keyboard                       # representative page set (no --pages filter)
```

It runs in the **same** `axe.yml` job (reusing the seeded server + `AXE_BASE_URL`/`AXE_BASE_PATH`), so it flows into **CI (full)** alongside axe and `composer ci`. Locally it's part of `./scripts/run-a11y-local.sh` (`both`/`keyboard` modes).

- **Pages:** a representative slice (not all 137) in `scripts/keyboard-pages.js` — table+filter pages, detail pages, forms, the htmx tab/partial-swap flows, a Bootstrap modal, and the navbar dropdown. Keyboard tests are ~10× slower than axe's static scan, so coverage is by interaction *shape*, not exhaustive routes.
- **Checks (gating):** per page — every tab-stop shows a **rendered** focus ring (outline/box-shadow, not merely a `:focus-visible` match); no positive `tabindex`; no keyboard trap; the skip link moves focus into `<main>`; key landmarks/controls have roles + non-empty accessible names. Targeted — focus survives htmx `hx-swap`; the swap is **announced** to AT (WCAG 4.1.3, see below); modals trap + restore focus; the navbar dropdown is keyboard-operable.
- **Status-message announcements (WCAG 4.1.3):** htmx swaps content without a page load, so a screen-reader user isn't told what changed. A single persistent polite live region — `<div id="a11y-live" role="status" aria-live="polite" class="visually-hidden">` in `includes/footer.php` — is updated **out-of-band** by `htmxAnnounce()` (`includes/helpers.php`): each tab/partial swap response carries an `hx-swap-oob="innerHTML:#a11y-live"` element with a context message (e.g. "Showing past classes."). htmx-native, zero JS. The `htmx-status-announced` harness check drives a swap and asserts the region carries non-empty text in a live role.
- **Native-control caveats handled in the harness:** native multi-part inputs (date/time/number) are exempt from the trap heuristic (legitimate internal Tab stops); rich-text widgets (EasyMDE/CodeMirror) are credited via their focused container ring (`.CodeMirror-focused`), since they route focus to a ring-less proxy input.
- **Output:** `reports/keyboard-results.json` (per-page checks + gating-failure count).

#### Pa11y — second engine (advisory)

Automated a11y engines have famously poor inter-rater agreement — each catches issues the others miss. `scripts/pa11y-audit.js` (`npm run pa11y`) runs **Pa11y's HTML CodeSniffer** runner (`WCAG2AA`), a genuinely different ruleset from axe, over the same routes.

```bash
npm run pa11y                          # advisory; PA11Y_GATING=1 to make it gate
```

- **Advisory, non-gating by default.** HTML CodeSniffer reports `error`/`warning`/`notice`; it overlaps axe and carries real false-positives, so the run **reports** to `reports/pa11y-results.json` and never fails the build (set `PA11Y_GATING=1` to flip it once the error set is triaged to zero). It runs in `axe.yml` with `continue-on-error: true`, and in `run-a11y-local.sh` (`both`/`pa11y`).
- **Browser:** reuses Playwright's already-installed Chromium via `executablePath` (no second browser download), falling back to puppeteer's bundled Chrome.
- **What it surfaced & triage (baseline 366 errors → 82):** the inter-rater thesis held — the baseline run flagged a genuine mix axe passed.
  - **Fixed (271, real):** form controls relying on `placeholder` with no `<label>`/`aria-label` (`F68`, `H91.*.Name`). axe skipped them because they sit in collapsed `<details>`/modals (hidden); HTML CodeSniffer flags them regardless. Given proper `aria-label`s across `course.php`, the change-request link forms, and a handful of other inline controls — a real WCAG 1.3.1/4.1.2 win.
  - **Suppressed (13, false-positive):** `H32.2` "no submit button" — verified every flagged form has a `<button type="submit">` or is a single-input form (valid implicit Enter-submission). In `IGNORE_CODES` with justification.
  - **`G18` contrast (82 → 0):** the high-value find. **Pa11y runs in dark mode** (puppeteer's default `prefers-color-scheme`), so it caught real **dark-mode** contrast failures axe passed in every mode: `text-danger` required asterisks (#dc3545 = 3.41:1 on the dark body), `text-success` "$" markers, a `bg-info` badge (1.96:1), `text-primary` calendar day numbers, and the dashboard's `opacity-50` "muted" closed-classes (opacity defeats both engines' colour math). Fixed at the source — `.text-danger` darkened per-mode in `basic.css` (and mirrored in `learninghub/style.css`, which doesn't load it), `-emphasis`/`-subtle` variants for the badges/markers, and the dashboard opacity removed (line-through + status badge already convey "closed"). The ~54 EasyMDE toolbar `<i class="separator">` findings were verified false-positives (decorative `color: transparent` dividers) and the toolbar is hidden via `EASYMDE_TOOLBAR`.
  This is exactly why it's advisory: the report is a triage queue, not a gate. Verified false-positives go in `IGNORE_CODES` / `hideElements` with justification; real findings get fixed. **Lesson:** because Pa11y renders dark, it's a useful complement to axe's explicit light/dark/forced passes — keep it dark.

This is the automated layer of the broader strategy; the human half is the [manual accessibility test plan](manual-accessibility-test-plan.md).

> **Lighthouse** (`scripts/lighthouse-audit.js`, `npm run lighthouse`) still exists as a standalone tool but is no longer part of the gate: its accessibility-only configuration is a subset of what axe-core already checks. Don't add it back to CI (full).

### Screenshots

```bash
npm run screenshots          # Capture 50 page screenshots
```

Requires the dev server running. Captures PNGs of all major pages using Playwright and saves to `docs/screenshots/`. A `README.md` index is auto-generated.

Pages with long content use `maxHeight: 2000` to cap screenshot size. The script supports viewport-only or full-page capture, dark mode variants, and pre-capture actions (clicks, form fills).

## Test Data

The accessibility and screenshot tools use seeded test data created by `scripts/seed-lighthouse-data.php`. It builds the main DB from `database/schema.sql` (registering the audit SQL functions) and three secondary DBs from inline `CREATE TABLE`s, then seeds:
- Sample courses, classes, venues, people, and teams
- Change requests with comments and timeline entries
- Scheduling: term `id=4`, a standalone class (`id=1`) and a 3-session series (`SER-TEST-001`)
- A documentation doc (`docs/test-guide.md`) and `documentation_write_mode=direct-to-main`
- Content inventory records
- Newsletter and survey secondary DBs (including an `email_queue` table and a valid `reconfirm_token` for the confirm page)
- Resource reviews, page feedback threads, and saved queries

The seeded data uses predictable IDs the audit references: `FCON`, `CLS-001`, `jmoreau`, `CHG-TEST-001`, `RR-001`, scheduling term `4` / class `1` / series `SER-TEST-001`, newsletter / survey / campaign `1`.

**Auth in CI:** `scripts/ci_router.php` injects `REMOTE_USER`. It authenticates as `IDIR\lighthouse-user` (a seeded **super** user, which is why admin/super pages render) — except for the `/onboarding.php` route, where it presents an unknown IDIR so the onboarding access-request form renders instead of redirecting an already-onboarded user.

> **Secondary-DB schema drift:** the three secondary DBs are built from **inline** `CREATE TABLE`s in the seed, not from a schema file, so they can fall behind production. When a newsletter/survey/content-inventory page reads a column or table the seed doesn't create, the page fatals. Keep these inline definitions in sync with the production migrations under `tools/`.

## Adding New Pages to Audits

When adding a new page to the application:

1. Add it to `scripts/a11y-pages.js` (`{ path, name, basePath? }`).
2. Add it to `scripts/capture-screenshots.js` for documentation screenshots.
3. If the page needs test data, add fixtures to `scripts/seed-lighthouse-data.php`.
4. Choose an appropriate `waitFor` selector (`.card`, `.container-fluid`, `form`, etc.).
5. For long pages, add `maxHeight: 2000` to prevent oversized screenshots.

**Verify rendering, not just status.** The PHP built-in server returns HTTP **200 even on a PHP fatal** (the error is in the body), so a 200 does not prove a page rendered. Confirm a new route by checking the server's stderr log for `Fatal error` / `Uncaught`, or by running the actual axe audit (`npm run axe -- --pages "<name>"`) and confirming it isn't silently failing. Pages that return 403/500 are recorded as a skip — watch the run's skip count so missing fixtures don't quietly drop coverage.

## Why Local-First CI

The traditional pattern — "CI gates every PR, runs again post-merge" — runs
the same scans 2–3 times on the same code with the same outcome. For this
project we pay for Actions minutes and the duplication has near-zero signal
value, so we've opted out:

1. **Local first** — developers run `composer ci` before every push. The
   `.githooks/pre-push` hook makes this automatic.
2. **CI as backstop** — main-branch pushes re-run the same checks. If they
   fail, the alert is that someone bypassed the hook or hit an
   environment-specific issue. Fix-forward with a follow-up commit.
3. **Heavy scans on `workflow_dispatch`** — accessibility (axe-core,
   Lighthouse) and security (Semgrep, Nuclei) can be triggered manually
   when needed. Security also runs on a weekly schedule.

This is a deliberate departure from the "every PR is gated by CI" norm.
Trade-offs we accept:

- **Discipline** — bypassing the hook with `--no-verify` pushes unchecked
  code. Don't do it casually; if you have to, push a follow-up fix
  immediately after.
- **Environment drift** — if main passes locally but the CI runner has a
  different PHP version, package version, or seed data, the main-push CI
  will catch it after-the-fact. Treat the failure as the regression and
  fix-forward.
- **Reviewer trust** — there's no green checkmark on PRs to confirm "tests
  pass." Reviewers read the diff; authors confirm in the PR description
  that `composer ci` passed locally.

If the discipline ever breaks down, the simplest reversal is to add
`pull_request: branches: [ main ]` back to the workflows — the YAML blocks
were intentionally kept self-contained for this reason.
