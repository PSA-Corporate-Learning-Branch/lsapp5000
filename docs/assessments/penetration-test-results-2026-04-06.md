# Penetration Test Results
## LSApp (lsapp5000) — 2026-04-06

**Tool:** Nuclei 3.7.1 (projectdiscovery.io)
**Target:** `http://localhost:8383/lsapp/` (PHP 8.4 dev server via dev_router.php)
**Scope:** 33 URLs covering all pages, sub-applications, and REST API endpoints

---

## Scan Summary

| Phase | Templates | Requests | Findings | Duration |
|-------|-----------|----------|----------|----------|
| 1. Misconfigurations & exposures | 2,439 | 5,271 | 26 (info/low/medium) | 43s |
| 2. Medium+ severity (all templates) | 5,864 | 443,553 | **0** | ~3 min |
| 3. OWASP injection (XSS, SQLi, SSTI, SSRF, LFI, RCE, traversal) | 3,552 | 235,191 | **0** | ~3 min |
| **Manual checks** | — | — | 3 | — |

**Total: ~684,000 requests. Zero injection or vulnerability findings.**

---

## Findings

### RESOLVED: Sensitive File Exposure via Dev Router

**Severity:** Critical (dev environment) / Not applicable (production)
**Status:** Fixed in commit `63480fc`

The dev router (`dev_router.php`) served any file from the project directory without filtering. This exposed:

| Path | Content | Severity |
|------|---------|----------|
| `/lsapp/storage/course_management.db` | Full SQLite database (downloadable) | Critical |
| `/lsapp/.git/config` | Git repository configuration | Medium |
| `/lsapp/.git/logs/HEAD` | Full commit history with author emails | Medium |
| `/lsapp/.github/workflows/tests.yml` | CI workflow definitions | Medium |
| `/lsapp/composer.json`, `composer.lock` | PHP dependencies | Low |
| `/lsapp/vendor/composer/installed.json` | Installed package details | Low |
| `/lsapp/phpunit.xml`, `.phpunit.result.cache` | Test configuration | Low |
| `/lsapp/phpstan.neon` | Static analysis config | Low |
| `/lsapp/.gitignore`, `.DS_Store` | Project metadata | Info |
| `/lsapp/package.json`, `package-lock.json` | Node dependencies | Info |

**Root cause:** The dev router's catch-all file handler (line 178) served any non-PHP file with `readfile()` without checking against a blocklist.

**Fix:** Added blocklist for sensitive prefixes (`.git/`, `.github/`, `storage/`, `tests/`, `vendor/composer/`), extensions (`.db`, `.sqlite`, `.sql`), and specific files (`composer.json`, `phpunit.xml`, etc.). Applied to both `dev_router.php` and `scripts/ci_router.php`.

**Production impact:** None. In production, IIS serves only the application directory and the storage directory is below the web root at `D:\inetpub\data\lsapp\`.

---

### INFO: PHP Version Disclosure

**Severity:** Info
**Status:** Fixed in commit `63480fc`

`X-Powered-By: PHP/8.4.6` header was present on all responses.

**Fix:** Added `header_remove('X-Powered-By')` to both routers. In production, this should be disabled in `php.ini` with `expose_php = Off`.

---

### INFO: CSP Uses unsafe-inline

**Severity:** Info (acceptable)
**Status:** No action needed

The Content-Security-Policy includes `script-src 'self' 'unsafe-inline'` and `style-src 'self' 'unsafe-inline'`. This is required for htmx attributes and inline Bootstrap styles. The application does not load scripts from external sources.

---

### INFO: Missing Security Headers

**Severity:** Info
**Status:** Production config (IIS handles these)

Nuclei flagged missing `Strict-Transport-Security`, `Cross-Origin-Embedder-Policy`, `Cross-Origin-Opener-Policy`, and `Cross-Origin-Resource-Policy` headers. These are configured at the IIS level in production, not in the PHP application.

---

### INFO: Session Cookie SameSite=Lax

**Severity:** Info (acceptable)
**Status:** No action needed

Cookie uses `SameSite=Lax` instead of `Strict`. Lax is the appropriate setting — `Strict` would break navigation from external links (e.g., email links to course pages).

---

## Clean Results

The following were tested and passed with zero findings:

- **SQL injection** — 33 URLs tested with SQLi templates. Prepared statements (PDO) prevent injection across all search, filter, and API parameters.
- **Cross-site scripting (XSS)** — Zero reflected or stored XSS found. Output escaping with `htmlspecialchars()` and CSP headers provide defense in depth.
- **Server-side template injection (SSTI)** — Not applicable (no template engine) and zero findings.
- **Server-side request forgery (SSRF)** — Zero findings.
- **Local file inclusion (LFI) / Path traversal** — Zero findings. Dev router has explicit path traversal prevention via `realpath()` checks.
- **Remote code execution (RCE)** — Zero findings.
- **CSRF** — Not testable by nuclei (requires session state). Manually verified: session-based CSRF tokens present on all forms.
- **Authentication bypass** — Not testable by nuclei against IDIR auth. Manually verified: RBAC enforcement functions (`requireAuth()`, `isAdmin()`, `isSuperUser()`) gate all protected pages.

---

## Recommendations

1. **Production IIS hardening** — Suppress `X-Powered-By`, add HSTS header, verify `.git/` and `storage/` are not accessible
2. **Consider nonce-based CSP** — Replace `'unsafe-inline'` with nonces for script-src if htmx and EasyMDE support it (low priority)
3. **API penetration testing** — Nuclei tests API endpoints but doesn't test authenticated flows with bearer tokens. Consider manual testing with curl/Burp for token-specific attacks.
4. **Periodic re-scanning** — Run nuclei as part of CI or on a schedule to catch regressions
