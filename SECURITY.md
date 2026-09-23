# Security Policy

This document outlines the security posture, practices, and known considerations for the LSApp Course Management System.

## Security Scanning

This project runs **all CI checks locally before push** via `composer ci` (lint + PHPStan + custom security scan + audit-trigger check + PHPUnit). The `.githooks/pre-push` hook runs this automatically. GitHub Actions runs the same checks on pushes to `main` as a backstop.

### Running Security Scans

```bash
# Local security scan (custom rules)
composer security

# Full Semgrep OWASP / PHP / security-audit ruleset
composer security:semgrep

# Dependency advisory audit
composer security:audit
```

Beyond automated scanning, the codebase undergoes periodic manual security audits. The most recent is a deep multi-agent review on **2026-06-05** — see [`docs/assessments/security/security-audit-2026-06-05.md`](docs/assessments/security/security-audit-2026-06-05.md). The tables and notes below reflect that audit.

## OWASP Top 10 Coverage

Reflects the 2026-06-05 audit: **0 critical, 0 high**; residual items are tracked in the audit report.

| OWASP Category | Status | Notes |
|----------------|--------|-------|
| A01:2021 Broken Access Control | Reviewed | 3-tier RBAC (`role_level` 0/1/2), CSRF on writes. Several internal mutations are **intentionally open** to any authenticated user (self-service stewardship); accountability comes from audit-log triggers (actor + IP) and reversibility, and destructive operations stay admin-gated. Residual: a few endpoints with cross-boundary side effects (stakeholder email / GitHub-issue closure) — Low. |
| A02:2021 Cryptographic Failures | Mitigated | Secrets encrypted at rest with libsodium `secretbox` (XSalsa20-Poly1305 AEAD, per-value nonce, fail-closed); CSPRNG tokens (`random_bytes`/`random_int`); `hash_equals` for CSRF and access codes. Residual: session `Secure`/HSTS derive from `$_SERVER['HTTPS']` — verify behind any TLS-terminating proxy. |
| A03:2021 Injection | Mitigated | No SQL injection found — uniform PDO prepared statements, whitelisted ORDER BY / table identifiers, parameterized IN()/LIKE/FTS5. Residual: one stored-XSS sink (raw FTS5 search snippet) — Medium, fix pending. |
| A04:2021 Insecure Design | Reviewed | Graduate-by-destructiveness authorization (reversible actions open, irreversible/destructive admin-gated); request/approval workflow for course creation. |
| A05:2021 Security Misconfiguration | Action needed | No web-server config is tracked in-repo; the documented IIS/Apache/Nginx configs do not all deny `.git/`, source, `database/schema.sql`, or `composer.lock`. Ship hardened configs that mirror `dev_router.php`'s block list (see below). |
| A06:2021 Vulnerable Components | Monitored | `composer audit` in CI; bundled libraries reviewed (Parsedown safe mode on; Mermaid `securityLevel:strict`; SRI on the one CDN asset). |
| A07:2021 Auth Failures | Mitigated | IIS Basic Authentication (`REMOTE_USER`); DB-backed sessions; `session_regenerate_id(true)` on first auth; session destroyed and restarted on identity change. |
| A08:2021 Data Integrity Failures | Mitigated | CSRF tokens (`hash_equals`) on all state-changing POSTs. Residual: LearningHUB contact/partner forms trust client-supplied identity and email and inject unescaped values into internal notifications — bind to session + validate (Medium/Low). |
| A09:2021 Security Logging | Mitigated | Comprehensive `audit_log` triggers capture actor + IP with old→new diffs on insert/update/delete across audited tables; file logging via `app_log`. Recommendation: also log demographic-API-backed person lookups. |
| A10:2021 SSRF | Reviewed | External HTTP clients exist (GitHub, PSA demographic, CHES) with fixed/derived hosts. The one user-influenced fetch — the newsletter API connection test (admin-gated) — has a DNS-rebinding gap in its private-range guard (Low); resolve-then-check recommended. |

## Security Controls

### Authentication
- **Production (IIS)**: Basic Authentication over HTTPS with an IDIR credential prompt, exposed to the app through `REMOTE_USER` (`IDIR\username`); Anonymous Authentication disabled.
- **Development**: simulated via `DEV_USER` environment variable (SAPI-gated to `cli-server`).
- Database-backed sessions; `session_regenerate_id(true)` on first authenticated request; session destroyed and restarted if `REMOTE_USER` changes.

### Authorization (3-tier RBAC)
- **User (`role_level` 0)**: browse, search, view, create resource reviews; self-service stewardship of selected reversible, audited data.
- **Admin (`role_level` 1)**: edit courses, classes, people, taxonomy, teams, partners, newsletters, links, audit logs.
- **Super (`role_level` 2)**: settings, saved queries, sync, content inventory, `role_level` management, destructive operations.
- Mass-assignment of `role_level` is doubly guarded (super-only field nulling **and** an `isSuperUser()` re-check on write).

### Input Validation
- User input validated/cast before use via shared helpers in `includes/validation.php`.
- Human-readable text normalized via `sanitizeText()` (Word/Outlook paste artifacts).
- File uploads restricted by `finfo` MIME allowlist + size caps, stored under random/safe filenames with `realpath()` containment; the course-repo zip extractor has a zip-slip guard.

### Output Encoding
- HTML output uses `htmlspecialchars()`; no PHP file echoes superglobals directly into HTML.
- JSON APIs use `json_encode()`.
- Markdown rendered via Parsedown with `setSafeMode(true)`; Mermaid pinned with `securityLevel:strict`.
- Known exception under remediation: the documentation FTS5 search snippet is echoed raw (stored-XSS sink) — see the 2026-06-05 audit (F-002).

### CSRF Protection
- 256-bit per-session token (`bin2hex(random_bytes(32))`), verified with `hash_equals`, empty token rejected.
- Enforced on state-changing POSTs; SameSite=Lax cookies; POST-only mutation convention.

### SQL Injection Prevention
- All queries use PDO prepared statements; dynamic identifiers (ORDER BY, table names) are whitelisted; IN()/LIKE/FTS5 inputs are parameterized.

### Audit Logging
- SQLite triggers write to `audit_log` on insert/update/delete of audited tables, recording the acting user (`audit_actor()`) and IP (`audit_ip()`) with old→new diffs. Every state change by an authenticated user is attributable, and soft-deletes are reversible.

## Known Considerations

### Accepted Risks / By-Design

The following have been reviewed and accepted as intended behavior:

1. **Self-service mutation of selected internal data by any authenticated user** — e.g. course team membership (`course.php`), the course-change workflow (`course-changes/`), and org function-map membership (`function-map.php`).
   - All such mutations are **reversible** and **fully audit-logged** (actor + IP); destructive/irreversible variants (e.g. hard-delete of team history) are admin-gated.
   - Threat model: an intranet of named, accountable BC Gov employees — not anonymous actors. Self-service stewardship is a product goal.
   - Risk: Low / by-design. See the 2026-06-05 audit §3.0 for the full design-intent re-triage.

2. **`exec()` / `proc_open()` in import & sync paths** (`settings/data-import.php`, `sync/index.php`, `includes/documentation_import_service.php`).
   - Hardcoded PHP scripts/flags; `escapeshellarg` / array-arg `proc_open` (no shell); super/admin-gated + CSRF-protected.
   - The Word importer additionally validates the DOCX package and expansion size, invokes only `PANDOC_BINARY_PATH` with fixed conversion flags and `--sandbox`, and enforces process time and memory limits.
   - Risk: Low.

3. **Dynamic SQL in CLI migration/admin scripts** (`tools/migrate_*.php`).
   - Table/column names come from hardcoded arrays; CLI-only (`runtime_guard.php`), not web-accessible.
   - Risk: Low.

4. **Development router file serving** (`dev_router.php`).
   - Runs only via the PHP built-in server; not used in production.
   - Risk: None in production.

### Open Items (from the 2026-06-05 audit)

No critical or high-severity application issues. Tracked medium/low items, in priority order:

1. **Web-server hardening (A05)** — ship configs denying `.git/`, source, `database/schema.sql`, and `composer.lock` (Medium; deployment-side).
2. **LearningHUB `lookup-person.php` PII enumeration** — authenticated lookup of arbitrary employee IDIRs with no authorization scoping or rate limit (Medium).
3. **Stored XSS via the raw FTS5 search snippet** (`search.php`, `documentation/index.php`) (Medium).
4. **Authenticated mail-relay / forged contact requests** on the LearningHUB forms (Medium/Low).

Full detail, source-to-sink traces, and remediation steps are in [`docs/assessments/security/security-audit-2026-06-05.md`](docs/assessments/security/security-audit-2026-06-05.md).

**Recently remediated:** LSA-01 (High) from the [independent audit](docs/assessments/security/independent-security-audit-2026-06-05.md) — the calendar subscription page instructed users to embed their IDIR/network password in the iCal URL. Replaced with per-user, revocable, sha256-hashed feed tokens (`calendar_tokens`) served from a public endpoint (`ical/feed.php`) that reads a pre-published file and never touches the database; the credential-bearing `classes-ical.php` was removed. See [Calendar and iCalendar Subscriptions](docs/guides/calendar.md#icalendar-subscriptions).

### False Positives in Scans

Semgrep reports **287 findings**: 47 already carry `nosemgrep` comments, and of
the **240 active**, the only real class was `github-actions-mutable-action-tag`
(now fixed — every action is pinned to a commit SHA). Everything else below has
been read and cleared. CI gates only on findings a PR *introduces*, so this
list is why the pre-existing set does not fail the build; see
[Why Semgrep is baselined](docs/development/ci-cd.md#why-semgrep-is-baselined).

**The recurring pattern:** the codebase interpolates only **allowlist-guarded
identifiers** into SQL — table names through `in_array($tab, [...], true)` with
a literal fallback, column names and sort directions through `match`
expressions — while binding every value as a parameter. Semgrep's taint engine
cannot see through an `in_array` or `match` guard, so it flags each one.

1. **`tainted-sql-string` in `controller.php`** — `header('Location:')` redirects with `urlencode()`, not SQL queries.
2. **`echoed-request` in JSON API endpoints** — `json_encode()` escapes for the JSON context (Content-Type `application/json`).
3. **`echoed-request` in Parsedown-rendered pages** — `setSafeMode(true)` sanitizes the HTML output.
4. **`tainted-sql-string` / `tainted-callable` in `admin.php`** — the `ORDER BY` column comes from `$options[$sort]['column']` after `array_key_exists($sort, $options)` with a fallback to a literal, so the interpolated string is always developer-authored.
5. **`tainted-sql-string` / `tainted-callable` in `taxonomy.php`** — `{$activeTab}` is `in_array`-checked against ten literal table names (fallback `'topics'`); `{$fkColumn}` comes from a `match` returning literal column names. Values are bound.
6. **`tainted-sql-string` in `surveys/index.php`** — `ORDER BY $orderBy $sqlDir`. `$orderBy` is a `match` with a literal `default`; `$sqlDir` is `strtoupper($sortDir)`, and while `strtoupper()` sanitizes nothing, `$sortDir` is `in_array`-restricted to `asc|desc` beforehand. The other hit is `IN ($ph)` where `$ph` is generated placeholders.
7. **`echoed-request` in `content-inventory/` and `documentation/` pagination** — `dupQueryString()` / `contentLinksQueryString()` / `contentSearchQueryString()` return `http_build_query($_GET)`, which URL-encodes everything before it reaches an `href`.
8. **`echoed-request` in `content-inventory/search.php`** — `contentSearchRenderSnippet()` runs `htmlspecialchars()` first, then reintroduces only `<mark>` tags.
9. **`tainted-filename` in `documentation/export.php`** — `$_GET['path']` only ever reaches a prepared statement against `github_docs.path`; it never touches the filesystem. The streamed file is server-generated, and the download filename is slugified.
10. **`tainted-filename` in `documentation/import-media.php`** — the requested path is `hash_equals`-matched against a server-side manifest scoped to the authenticated owner; the absolute path comes from the manifest, not the request.
11. **`tainted-filename` in `dev_router.php`** — resolves with `realpath()` and verifies the result is still under the publish root before serving. Dev-only besides.
12. **`tainted-filename` in `tools/import_course_objectives.php`** — CLI-only via `runtime_guard.php`; the path is the operator's own argv.

**Not yet individually read:** roughly 43 `echoed-request` beyond the sample
reviewed above, and `taxonomy.php:231` (`tainted-callable`). Same rule families
as the cleared entries, but recorded here rather than implied clean.

## Reporting Security Issues

If you discover a security vulnerability, please report it via:

1. **Internal**: Contact the development team directly.
2. **Do not** create public GitHub issues for security vulnerabilities.

## Security Updates

- Dependencies checked via `composer audit` in the local-first CI bundle and the `main` backstop.
- `scripts/security-scan.php` (`composer security`) gates at tier 2 (pre-push) and tier 3 (PR): secrets, dangerous functions, SQL injection, XSS. It **exits non-zero** on findings.
- Semgrep runs on every PR, gating on findings the branch **introduces**; the full set uploads as a `semgrep-results` artifact from the ungated `main` run.
- Nuclei scans a running instance nightly and opens a tracking issue on failure.
- GitHub Actions are pinned to commit SHAs, with Dependabot bumping them weekly behind a 7-day cooldown so a freshly published (or compromised) release is never proposed on day zero. Patches and minors arrive grouped; majors arrive individually so each can be reviewed and self-tested. See [How action updates arrive](docs/development/ci-cd.md#how-action-updates-arrive).
- The Codecov upload was **removed**, not upgraded: it had never succeeded (`Token required - not valid tokenless upload`) and `fail_ci_if_error: false` reported that failure as success. Removing it also drops the highest-risk third-party action in the pipeline — Codecov's uploader was the subject of a supply-chain compromise in 2021 — and coverage now uploads as a plain artifact instead.
- Critical vulnerabilities addressed promptly.

> **A note on scanners that pass.** Both the Nuclei and Semgrep jobs once
> reported green while gating on nothing — Nuclei crashed on startup and its
> silence was read as "no vulnerabilities", and Semgrep exits 0 on findings
> unless `--error` is passed (#395). A check that reports "clean" without
> proving it ran is worse than no check, because it also consumes the attention
> a real one would have got. Treat an empty result as evidence only once the
> scan is known to have completed.

## Production Deployment Security

### IIS Configuration
- Basic Authentication enabled; Anonymous Authentication disabled.
- HTTPS enforced.
- Storage directory (`D:\inetpub\data\lsapp\`) outside the web root.
- **To do (A05):** add `requestFiltering`/`hiddenSegments` (and the Apache/Nginx equivalents) to deny `.git/`, `includes/`, `tools/`, `database/`, `tests/`, `vendor/`, and `*.sql`/`*.lock`/`*.md`/`*.db`.

### File Permissions
- Web root: Read/Execute for the IIS app pool.
- Storage directory: Read/Write for the IIS app pool.
- No write access to PHP files.

### Environment
- PHP 8.4 with security patches.
- SQLite database in a non-web-accessible location.
- Error display disabled in production.

---

*Last updated: 2026-06-05*
*Current posture: deep multi-agent security audit (2026-06-05) — 0 critical, 0 high. Open (all medium/low): web-server config hardening (`.git`/source exposure), LearningHUB employee-PII enumeration, one stored-XSS sink (FTS search snippet), and authenticated mail-relay on the LearningHUB forms. Traces and fixes in `docs/assessments/security/security-audit-2026-06-05.md`.*
