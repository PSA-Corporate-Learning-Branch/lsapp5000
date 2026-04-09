# Security Policy

This document outlines the security posture, practices, and known considerations for the LSApp Course Management System.

## Security Scanning

This project uses automated security scanning via:

- **GitHub Actions** - Runs on every push/PR and weekly
- **Local scanning** - `composer security` command

### Running Security Scans

```bash
# Run all local security checks
composer security

# Include full Semgrep OWASP scan
composer security -- --semgrep

# Dependency audit only
composer security:audit
```

## OWASP Top 10 Coverage

| OWASP Category | Status | Notes |
|----------------|--------|-------|
| A01:2021 Broken Access Control | Mitigated | Role-based auth (super user vs regular), CSRF protection |
| A02:2021 Cryptographic Failures | Mitigated | No sensitive data storage, HTTPS in production |
| A03:2021 Injection | Mitigated | Prepared statements, input validation, output encoding |
| A04:2021 Insecure Design | Reviewed | Admin functions require super user authentication |
| A05:2021 Security Misconfiguration | Mitigated | Storage outside web root in production |
| A06:2021 Vulnerable Components | Monitored | Automated `composer audit` in CI/CD |
| A07:2021 Auth Failures | Mitigated | IIS Windows Authentication in production |
| A08:2021 Data Integrity Failures | Mitigated | CSRF tokens on all state-changing operations |
| A09:2021 Security Logging | Partial | Sync operations logged, auth via IIS logs |
| A10:2021 SSRF | Mitigated | No external URL fetching functionality |

## Security Controls

### Authentication
- **Production (IIS)**: Windows Authentication via `REMOTE_USER`
- **Development**: Simulated via `DEV_USER` environment variable
- **Super User**: Additional role check for admin operations

### Authorization
- Regular users: View courses, classes, partners
- Super users: Edit courses, run sync operations, manage change requests

### Input Validation
- All user input validated before use
- Course IDs cast to integers
- File uploads restricted by type and validated
- Path traversal prevented via `realpath()` checks

### Output Encoding
- All HTML output uses `htmlspecialchars()`
- JSON APIs use `json_encode()` for proper escaping
- Markdown rendered via Parsedown with `setSafeMode(true)`

### CSRF Protection
- All forms include CSRF tokens
- Token verified on all POST requests
- Tokens regenerated per session

### SQL Injection Prevention
- All database queries use PDO prepared statements
- No string concatenation in SQL with user input

## Known Considerations

### Accepted Risks

The following have been reviewed and accepted:

1. **exec() in sync scripts** (`sync/index.php`, `sync/elm-course-sync.php`)
   - Calls hardcoded PHP scripts, not user input
   - Requires super user authentication
   - Risk: Low

2. **Dynamic SQL in admin scripts** (`clean_and_import.php`, `wipe_database.php`)
   - Table names from hardcoded arrays
   - CLI/admin only, not web-accessible
   - Risk: Low

3. **Development router file serving** (`dev_router.php`)
   - Only runs via PHP built-in server
   - Not used in production
   - Risk: None in production

### False Positives in Scans

The following Semgrep findings are false positives:

1. **"tainted-sql-string" in controller.php**
   - These are `header('Location:')` redirects with `urlencode()`
   - Not SQL queries

2. **"echoed-request" in JSON API endpoints**
   - `json_encode()` properly escapes for JSON context
   - Content-Type is application/json

3. **"echoed-request" in preview-guidance.php**
   - Parsedown `setSafeMode(true)` sanitizes HTML output

## Reporting Security Issues

If you discover a security vulnerability, please report it via:

1. **Internal**: Contact the development team directly
2. **Do not** create public GitHub issues for security vulnerabilities

## Security Updates

- Dependencies checked weekly via automated CI/CD
- Security scan results reviewed on each PR
- Critical vulnerabilities addressed within 48 hours

## Production Deployment Security

### IIS Configuration
- Windows Authentication enabled
- Anonymous Authentication disabled
- HTTPS enforced
- Storage directory (`D:\inetpub\data\lsapp\`) outside web root

### File Permissions
- Web root: Read/Execute for IIS app pool
- Storage directory: Read/Write for IIS app pool
- No write access to PHP files

### Environment
- PHP 8.4 with security patches
- SQLite database in non-web-accessible location
- Error display disabled in production

---

*Last updated: 2026-04-08*
*Current posture: no known high-severity application issue from the latest follow-up review; 3 medium findings remain open (saved-query CSV formula injection, non-cryptographic open access code generation, and public iCal metadata exposure)*
