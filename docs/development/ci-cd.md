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
composer ci                  # The whole bundle (~6–8 min cold)
```

## GitHub Workflows

| Workflow | Trigger | What It Does |
|----------|---------|-------------|
| **Tests** (`tests.yml`) | Push to `main`, manual | Runs PHPUnit + PHP syntax check |
| **Static Analysis** (`static-analysis.yml`) | Push to `main`, manual | PHPStan level 5 type checking |
| **Lint** (`lint.yml`) | Push to `main`, manual | PHP CodeSniffer PSR-12 validation |
| **Security** (`security.yml`) | Push to `main`, weekly cron, manual | Composer audit, secret scanning, OWASP Top 10 checks, Nuclei + Semgrep |
| **Lighthouse** (`lighthouse.yml`) | Push to `main` (UI file changes), manual | Lighthouse accessibility audit on seeded UI routes (100% threshold) |
| **axe-core** (`axe.yml`) | Push to `main` (UI file changes), manual | WCAG 2.1 AA compliance in both light and dark color modes |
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
composer test                # PHPUnit (305 tests)
composer test:coverage       # With HTML coverage report in reports/coverage/
```

Tests use an in-memory SQLite database with fixtures defined in `tests/setup.sql`. The `tests/TestCase.php` base class handles database setup and audit function registration.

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

```bash
npm run axe                  # axe-core WCAG 2.1 AA audit (light + dark mode)
npm run lighthouse           # Lighthouse accessibility audit
```

Both require the dev server running at `localhost:8383`. They test 84 seeded UI routes using test data seeded by `scripts/seed-lighthouse-data.php`.

**axe-core** (`scripts/axe-audit.js`):
- Tests every seeded page in both light and dark color modes (168 total checks)
- Reports WCAG 2.1 AA violations with element selectors and contrast ratios
- CI threshold: zero violations

**Lighthouse** (`scripts/lighthouse-audit.js`):
- Audits accessibility score on each page
- CI threshold: 100% accessibility score
- Reports are saved to `reports/` directory

### Screenshots

```bash
npm run screenshots          # Capture 50 page screenshots
```

Requires the dev server running. Captures PNGs of all major pages using Playwright and saves to `docs/screenshots/`. A `README.md` index is auto-generated.

Pages with long content use `maxHeight: 2000` to cap screenshot size. The script supports viewport-only or full-page capture, dark mode variants, and pre-capture actions (clicks, form fills).

## Test Data

The accessibility and screenshot tools use seeded test data created by `scripts/seed-lighthouse-data.php`. This script creates a temporary test database with:
- Sample courses, classes, venues, people, and teams
- Change requests with comments and timeline entries
- Content inventory records
- Newsletter and survey secondary databases
- Resource reviews, page feedback threads, and saved queries

The seeded data uses predictable IDs (`FCON`, `CLS-001`, `jmoreau`, `CHG-TEST-001`, `RR-001`) that the audit scripts reference.

## Adding New Pages to Audits

When adding a new page to the application:

1. Add it to `scripts/a11y-pages.js`
2. Add it to `scripts/capture-screenshots.js` for documentation screenshots
3. If the page needs test data, add fixtures to `scripts/seed-lighthouse-data.php`
4. Choose an appropriate `waitFor` selector (`.card`, `.container-fluid`, `form`, etc.)
5. For long pages, add `maxHeight: 2000` to prevent oversized screenshots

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
