# CI/CD and Developer Tooling

All automated checks run via GitHub Actions on push to `main`/`develop` and on pull requests to `main`.

## GitHub Workflows

| Workflow | Trigger | What It Does |
|----------|---------|-------------|
| **Tests** (`tests.yml`) | Push, PR | Runs PHPUnit across PHP 8.2, 8.3, 8.4 |
| **Static Analysis** (`static-analysis.yml`) | Push, PR | PHPStan level 5 type checking |
| **Lint** (`lint.yml`) | Push, PR | PHP CodeSniffer PSR-12 validation |
| **Security** (`security.yml`) | Push, PR, weekly schedule, manual | Composer audit, secret scanning, OWASP Top 10 checks |
| **Lighthouse** (`lighthouse.yml`) | Push, PR (PHP file changes) | Lighthouse accessibility audit on 84 seeded UI routes (100% threshold) |
| **axe-core** (`axe.yml`) | Push, PR (PHP file changes) | WCAG 2.1 AA compliance in both light and dark color modes on 84 seeded UI routes |
| **Screenshots** (`screenshots.yml`) | Manual trigger only | Captures 50 page screenshots for documentation |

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
