# LSApp Penetration Testing Plan

**Date:** 2026-04-06
**Target:** lsapp5000 (local development instance at `localhost:8383`)
**Classification:** Internal security assessment — authorized testing by application developer

---

## Objectives

1. Validate OWASP Top 10 coverage across all user-facing surfaces
2. Test the REST API endpoints for authentication bypass, injection, and rate limiting
3. Verify RBAC enforcement — can a level-0 user reach admin/super pages?
4. Test file upload handling for path traversal and executable uploads
5. Verify CSRF protection on all state-changing forms
6. Check for information leakage in error responses and headers
7. Test the open access portal (unauthenticated surface)

---

## Tooling

### Primary: OWASP ZAP with MCP Server

Install the ZAP MCP server so Claude Code can drive scans directly:

```bash
# Option A: pierre3's Docker-based ZAP MCP (recommended — self-contained)
# Add to ~/.claude/settings.json under mcpServers:
# {
#   "zap": {
#     "command": "docker",
#     "args": ["run", "--rm", "-i", "--network=host", "pierre3/owasp-zap-mcp"]
#   }
# }

# Option B: dtkmn's Spring Boot ZAP MCP
git clone https://github.com/dtkmn/mcp-zap-server.git
cd mcp-zap-server
./mvnw spring-boot:run

# Option C: LisBerndt's Python ZAP MCP (lightest)
pip install zap-mcp-server
# Add to settings.json:
# {
#   "zap": {
#     "command": "python",
#     "args": ["-m", "zap_mcp_server"]
#   }
# }
```

### Secondary: Nuclei (template-based vulnerability scanner)

```bash
# Install nuclei
brew install nuclei

# Run against local dev server
nuclei -u http://localhost:8383/lsapp/ -t http/ -severity medium,high,critical
```

### Manual: Browser Developer Tools
For CSRF token inspection, cookie flags, header review, and response analysis.

---

## Test Phases

### Phase 1: Passive Reconnaissance

**Goal:** Map the application surface without sending attack payloads.

| Test | Tool | What to Look For |
|------|------|-----------------|
| Spider/crawl all pages | ZAP Spider | Complete page inventory, form actions, API endpoints |
| Review HTTP headers | ZAP Passive Scan | Missing security headers (CSP, X-Frame-Options, X-Content-Type-Options) |
| Check cookie flags | ZAP Passive Scan | Missing HttpOnly, Secure, SameSite flags on session cookies |
| Review error pages | Manual | Stack traces, file paths, database errors exposed to users |
| Check robots.txt / sitemap | Manual | Sensitive paths disclosed |
| Identify technology fingerprints | ZAP / nuclei | PHP version disclosure, server header leakage |

**ZAP commands** (via MCP or API):
```
1. Start ZAP spider against http://localhost:8383/lsapp/
2. Wait for spider to complete
3. Review passive scan alerts
4. Export discovered URLs
```

### Phase 2: Authentication and Authorization

**Goal:** Verify that access controls work as designed.

| Test | Method | Expected Result |
|------|--------|-----------------|
| Access admin pages as level-0 user | Set `DEV_USER` to a level-0 user, browse to admin URLs | 403 or redirect |
| Access super pages as level-1 user | Same approach with admin user | 403 or redirect |
| API endpoints without bearer token | `curl` API endpoints with no auth header | 401 response |
| API endpoints with expired token | Create then expire a token, use it | 401 response |
| API endpoints with wrong role level | Use level-0 token on admin-only endpoint | 403 response |
| Open access portal without code | Browse `/openaccess/` pages without access code | Code prompt, no content |
| Direct object reference | Change `?id=` parameters to other users' records | Appropriate scoping |

**Test script:**
```bash
# Test API auth
curl -s -o /dev/null -w "%{http_code}" http://localhost:8383/lsapp/api/courses
# Should return 401

# Test admin page as user
DEV_USER="IDIR\\regularuser" php -S localhost:8399 dev_router.php &
curl -s -o /dev/null -w "%{http_code}" http://localhost:8399/lsapp/settings/
# Should return 403 or redirect
```

### Phase 3: Injection Testing

**Goal:** Test for SQL injection, XSS, and command injection.

| Test | Target | Tool |
|------|--------|------|
| SQL injection on search | `search.php?q=`, course/people/class search params | ZAP Active Scan / sqlmap |
| SQL injection on API filters | API query parameters (`?status=`, `?search=`) | ZAP Active Scan |
| XSS on form inputs | Course notes, change request descriptions, review text fields | ZAP Active Scan |
| XSS on URL parameters | `?q=`, `?id=`, `?tab=` parameters | ZAP Active Scan |
| Stored XSS | Submit markdown with script tags via EasyMDE fields | Manual |
| FTS5 injection | `search.php?q=` with FTS5 syntax characters | Manual — already mitigated, verify |
| CSRF bypass | Submit forms without/with wrong CSRF token | Manual |
| Path traversal on file downloads | `download-file.php` with `../` in filenames | Manual |

**ZAP active scan targets** (prioritized):
```
http://localhost:8383/lsapp/search.php?q=test
http://localhost:8383/lsapp/courses.php?search=test
http://localhost:8383/lsapp/people.php?search=test
http://localhost:8383/lsapp/api/courses?search=test
http://localhost:8383/lsapp/course.php?id=COURSE001
http://localhost:8383/lsapp/person.php?id=TEST001
http://localhost:8383/lsapp/course-changes/view.php?id=1
```

### Phase 4: API Security

**Goal:** Thoroughly test the REST API surface.

| Test | Method | Expected |
|------|--------|----------|
| Rate limiting enforcement | Send 50+ rapid requests with a token | 429 after limit exceeded |
| Token brute force | Send requests with random bearer tokens | No timing differences (constant-time comparison) |
| Mass assignment | POST/PATCH with extra fields (role_level, Super) | Extra fields ignored |
| SQL injection in API params | `GET /api/courses?search=' OR 1=1--` | Prepared statements prevent |
| Response data filtering | Level-0 user fetches person detail | Sensitive fields (role_level, iStore, kepler) omitted |
| PUT/DELETE on read-only endpoints | Send wrong HTTP methods | 405 Method Not Allowed |
| Large payload | POST very large JSON body | Handled gracefully |

### Phase 5: File Upload Testing

**Goal:** Verify file upload handling in course changes and profile images.

| Test | Target | Expected |
|------|--------|----------|
| Upload PHP file as attachment | course-changes file upload | Rejected or stored non-executable |
| Upload with path traversal filename | `../../etc/passwd` as filename | Sanitized filename |
| Upload oversized file | Exceed size limit | Rejected with error |
| Upload to profile image | Non-image file with .jpg extension | Rejected by validation |
| Access uploaded file directly | Guess upload path in browser | Not accessible (stored outside web root) |

### Phase 6: Information Disclosure

**Goal:** Check for data leakage.

| Test | Method | Expected |
|------|--------|----------|
| Error page content | Trigger 404, 500 errors | No stack traces, file paths, or query details |
| PHP info disclosure | Browse to `phpinfo.php` or similar | Not present |
| Database file accessibility | Try to download `storage/course_management.db` | Not accessible from web |
| Git directory exposure | Browse to `/.git/` | Not accessible |
| Config file exposure | Browse to `/config.local.php`, `/includes/config.php` | PHP executed, not downloaded |
| API error responses | Send malformed API requests | Generic error messages, no internal details |
| Server headers | Check `Server:` and `X-Powered-By:` headers | Ideally suppressed |

---

## MCP-Driven Workflow

If the ZAP MCP server is configured, the testing workflow becomes:

1. **I start ZAP** and configure it to proxy through the dev server
2. **Spider phase** — I instruct ZAP to crawl the authenticated app
3. **Passive analysis** — I review ZAP's passive findings (headers, cookies, disclosure)
4. **Active scan** — I target specific URLs from the spider results with injection payloads
5. **Report** — I pull ZAP alerts, triage them, and produce a findings document
6. **Fix** — For any real vulnerabilities, I fix the code directly and re-scan

This is significantly faster than manual testing because I can read ZAP results, understand the context from the codebase, and fix issues in the same session.

---

## Post-Testing

After testing, produce:
- `docs/assessments/security/penetration-test-results-YYYY-MM-DD.md` with findings, severity, and resolution status
- Update the STRA with any new risks identified
- Commit fixes for any vulnerabilities found

---

## Schedule

| Phase | Estimated Time | Prerequisites |
|-------|---------------|---------------|
| Phase 1: Passive recon | 30 minutes | Dev server running, ZAP configured |
| Phase 2: Auth/authz | 1 hour | Test users at each RBAC level |
| Phase 3: Injection | 1-2 hours | ZAP active scan + manual verification |
| Phase 4: API security | 1 hour | API token created |
| Phase 5: File uploads | 30 minutes | Manual testing |
| Phase 6: Info disclosure | 30 minutes | Manual + ZAP |

**Total: ~4-5 hours for a full pass.**

---

## Quick Start

```bash
# 1. Start the dev server
php -S localhost:8383 dev_router.php

# 2. Start ZAP in daemon mode
/Applications/OWASP\ ZAP.app/Contents/Java/zap.sh -daemon -port 8080

# 3. Configure ZAP MCP server (add to ~/.claude/settings.json)
# Then start a new Claude Code session — ZAP tools will be available

# 4. Or run nuclei for a quick automated scan
nuclei -u http://localhost:8383/lsapp/ -severity medium,high,critical -o reports/nuclei-results.txt
```
