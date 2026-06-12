# Independent Application Security Audit

**Application:** LSApp 5000  
**Branch / revision:** `main` at `9159d61`  
**Assessment date:** 2026-06-05  
**Assessment type:** Source-assisted application security review

## Independence statement

This assessment was rebuilt from application source, schema, dependency manifests, and executable test results. Pre-existing security assessment documents and `SECURITY.md` were excluded from the evidence set and were not used to prioritize, corroborate, or compare findings.

The assessment is independent in method, but not a formal third-party certification. It was performed primarily in the application's development workspace, with only unauthenticated HTTP header checks against the production origin.

## Executive summary

The application has a generally sound baseline: centralized authentication, widespread CSRF enforcement, prepared SQL statements, session ID rotation, encrypted storage for configured API credentials, security headers, and a large passing automated test suite. No unauthenticated remote-code-execution or direct SQL-injection path was identified.

The highest-risk issue is operational rather than cryptographic: the calendar subscription page instructs employees to place their corporate network password in a URL and submit that URL to calendar clients. The production endpoint is protected by IIS Windows Authentication, so credentials are required by the current architecture; the risk is using a reusable enterprise password as a URL or third-party subscription credential. This can disclose it to browser history, synchronization services, calendar-client storage, and third-party providers.

The next tier of risk is authorization consistency. Role and status changes do not invalidate cached sessions; ordinary users can alter function-based email recipient groups; LearningHUB endpoints permit directory lookup and spoofable email workflows for any web-server-authenticated employee; and documentation search renders untrusted FTS snippets as HTML.

### Finding summary

| Severity | Count |
|---|---:|
| Critical | 0 |
| High | 1 |
| Medium | 5 |
| Low | 12 |
| **Total** | **18** |

### Priority findings

| ID | Severity | Finding |
|---|---|---|
| LSA-01 | High | Calendar instructions disclose corporate network credentials |
| LSA-02 | Medium | Role and account revocation is not enforced for active sessions |
| LSA-03 | Medium | Any core user can change function-based email recipients |
| LSA-04 | Medium | Stored XSS is possible through raw FTS search snippets |
| LSA-05 | Medium | LearningHUB permits arbitrary employee directory lookup |
| LSA-06 | Medium | LearningHUB email workflows trust spoofable identities and recipients |

## Scope and methodology

The review covered the tracked PHP application, SQLite schema, generated public pages, authentication/session code, authorization checks, CSRF controls, output encoding, file operations, outbound requests, email generation, secrets handling, dependency manifests, and deployment assumptions.

Methods included:

- Entry-point and trust-boundary inventory across 541 PHP files.
- Manual source-to-sink review for authentication, authorization, SQL, HTML, redirects, filesystem access, subprocesses, outbound HTTP, and email.
- Review of database constraints and security-relevant state transitions.
- Focused runtime reproduction of the FTS snippet behavior.
- PHPStan, Semgrep, Composer audit, npm audit, and the repository security scanner.
- Full automated test suite execution.
- Targeted review of tracked environment-file history without using prior assessment conclusions.
- Unauthenticated production `HEAD` requests to confirm the IIS authentication boundary.

Not performed:

- Authenticated or workflow-level dynamic testing against the deployed IIS environment.
- Detailed Windows Authentication configuration, reverse-proxy, firewall, or filesystem ACL validation.
- Testing with production data, production secrets, GitHub, CHEFS, SMTP, or demographic API access.
- Social engineering, load testing, or destructive workflow testing.

## Detailed findings

### LSA-01: Calendar instructions disclose corporate network credentials

**Severity:** High  
**CWE:** CWE-522, CWE-598

**Evidence**

- `documentation/ical-subscribe.php:34-64` constructs URLs containing `IDIR:YOUR_PASSWORD@host` and tells users to replace the placeholder with their network password.
- `documentation/ical-subscribe.php:72-76`, `103-106`, and `117-121` instruct users to place those credentials in Outlook, Apple Calendar, and Google Calendar.
- `documentation/ical-subscribe.php:131-141` reinforces use of the current network password and explains how to URL-encode password characters.
- `classes-ical.php:14-20` has no PHP-level authentication and describes itself as public, but this comment does not reflect the production boundary.
- `docs/development/production-deployment.md:9-13` requires IIS Windows Authentication for the main app.
- An unauthenticated request to `https://gww.bcpublicservice.gov.bc.ca/lsapp5000/classes-ical.php` returned HTTP 401 with `WWW-Authenticate: Negotiate` and `WWW-Authenticate: NTLM`, confirming that IIS authenticates the request before PHP runs.

**Risk**

Users following the documented workflow can disclose a reusable enterprise credential through URL storage, browser history, calendar-client configuration, cloud synchronization, support screenshots, or third-party calendar infrastructure. The Google Calendar instructions are especially concerning because they direct users to submit the credential-bearing URL to an external service. Compromise is not limited to LSApp because the password is an IDIR/network credential.

**Recommendation**

1. Stop recommending network passwords embedded in URLs, and remove the Google Calendar workflow unless its reachability and credential handling have been explicitly approved.
2. Identify users who may have submitted credential-bearing URLs to third parties or stored them in browser history and require password rotation where exposure cannot be ruled out.
3. Test whether supported internal calendar clients can use integrated Windows authentication or a credential prompt without placing credentials in the URL.
4. If unattended polling requires a bearer credential, issue random, feed-specific, revocable tokens instead of reusing an IDIR password.

**Verification**

- No user-facing page should place a network password in a URL or instruct users to submit it to a third party.
- Existing credential-bearing subscriptions should be identified and retired.
- Calendar access should work through integrated authentication or a scoped, revocable feed token.

**Status: Remediated (2026-06-06).** The credential-bearing workflow has been removed. `documentation/ical-subscribe.php` is now a per-user subscription-token manager (create/revoke, one-time link reveal), and the feed is served by a new public endpoint, `ical/feed.php`, on the unauthenticated NonSSO host — gated by random, revocable, feed-specific bearer tokens (`calendar_tokens`: 256-bit, sha256-hashed at rest, scoped, rolling 12-month expiry), so no IDIR/network password is ever involved. The public endpoint reads only a pre-published artifact (no database access or write capability on the unauthenticated side) and returns a uniform `404` for unknown/revoked/expired/inactive tokens. The old `classes-ical.php` endpoint was deleted, and the Google Calendar instructions now carry only the opaque token (recommendation 1). No production subscriptions existed at cutover, so no credential rotation was required (recommendation 2). Deployment and architecture: [Calendar and iCalendar Subscriptions](../../guides/calendar.md#icalendar-subscriptions).

### LSA-02: Role and account revocation is not enforced for active sessions

**Severity:** Medium  
**CWE:** CWE-613, CWE-269

**Evidence**

- `includes/auth.php:127-141` loads any matching `people` row without requiring `status = 'Active'`.
- `includes/auth.php:153-185` accepts cached session authentication and role data without re-reading the account.
- `includes/auth.php:209-214` derives authorization from the cached `role_level`.
- `person_edit.php:151-178` can change status and role, but does not invalidate the target user's sessions or refresh cached authorization fields.
- `includes/session_handler.php:41-54` extends expiry on each session write, allowing a busy session to retain stale privileges.

**Risk**

A demoted administrator or superuser retains the previous role until the session expires or the web-server identity changes. Marking an account inactive does not prevent a new application session and does not revoke existing sessions. External Windows account disablement may mitigate departed-user access, but application-local revocation is ineffective.

**Recommendation**

- Store a session/account version or authorization timestamp and revalidate it on each request or at a short bounded interval.
- Require active status in the core authorization lookup if `people.status` is intended as an access control.
- Invalidate all sessions for a user when status, role level, or identity changes.
- Add tests for demotion, deactivation, reactivation, and concurrent active sessions.

### LSA-03: Any core user can change function-based email recipients

**Severity:** Medium  
**CWE:** CWE-862

**Evidence**

- `function-map.php:5-91` requires only ordinary authentication for adding or removing arbitrary people and teams from a function.
- Administrative role checks are applied to function creation/update/deletion only at `function-map.php:93-116`.
- `includes/email_service.php:310-326` resolves function memberships directly into email recipients and does not filter inactive accounts.

**Risk**

Any core user can add themselves to a notification function, remove legitimate recipients, or add a broad team. This can disclose workflow content to unintended recipients or suppress operational notifications. CSRF protection prevents cross-site submission but does not address the missing authorization decision.

**Recommendation**

- Restrict membership changes to an explicit administrator or function-owner permission.
- Filter recipient accounts by active status.
- Record before/after membership and actor identity in a durable audit log and alert on sensitive recipient-group changes.
- Add server-side authorization tests for every membership mutation, not only UI visibility tests.

### LSA-04: Stored XSS is possible through raw FTS search snippets

**Severity:** Medium  
**CWE:** CWE-79

**Evidence**

- `search.php:166-178` and `documentation/index.php:84-96` ask SQLite FTS5 to insert `<mark>` tags into stored document content.
- `search.php:507` and `documentation/index.php:241` render the complete snippet without HTML encoding.
- `documentation/save.php:7-33` allows administrators to save raw Markdown content that is later indexed; synchronized GitHub content is another input path.
- `includes/auth.php:78` permits inline script execution through the current CSP.
- A focused SQLite FTS test returned `<img src=x onerror=alert(1)> <mark>alpha</mark>`, confirming that non-highlight HTML is preserved.

**Risk**

An attacker who can influence indexed documentation can execute JavaScript in another user's authenticated LSApp session when a matching search result is displayed. Likely prerequisites are a compromised documentation contributor, compromised GitHub content source, or malicious administrator.

**Recommendation**

- Use non-HTML sentinel markers in `snippet()`, HTML-encode the entire result, then replace only the encoded sentinels with fixed `<mark>` tags.
- Add regression cases for tags, event handlers, malformed HTML, entities, and marker collisions.
- Remove `'unsafe-inline'` from `script-src` through nonces or external scripts to reduce XSS impact.

### LSA-05: LearningHUB permits arbitrary employee directory lookup

**Severity:** Medium  
**CWE:** CWE-200, CWE-862

**Evidence**

- `learninghub/includes/auth.php:83-90` accepts any web-server-authenticated IDIR and explicitly does not require core application membership.
- `learninghub/partners/lookup-person.php:18-67` accepts an arbitrary IDIR and returns name, email, and job title from partner contacts, the people table, or the demographic API.
- The endpoint has no self-only restriction, partner-role check, durable rate limit, or lookup audit trail.

**Risk**

Any employee with Windows-authenticated access can enumerate employee contact and job information and use LSApp as an amplification layer over the demographic API. The endpoint also broadens access beyond the core application's `people` membership boundary.

**Recommendation**

- Limit lookup to the authenticated user's own IDIR unless the caller has a defined partner-management or administrator permission.
- Add per-user and per-source rate limits, structured lookup auditing, and anomaly alerts.
- Return only fields required by the workflow.

### LSA-06: LearningHUB email workflows trust spoofable identities and recipients

**Severity:** Medium  
**CWE:** CWE-20, CWE-79, CWE-862

**Evidence**

- `learninghub/partners/contact-request.php:20-38` trusts posted partner and requester identity fields rather than binding them to the authenticated IDIR.
- The same endpoint uses the posted email as `submitter_email` at `learninghub/partners/contact-request.php:57-66` and has no rate limit.
- Invalid email input falls back to the original unvalidated value at `learninghub/partners/contact-request.php:34`.
- `learninghub/partners/new-partner-form.php:23-30` similarly accepts arbitrary contact identity and email, with only a session-local limit at lines 13-20.
- `includes/email_service.php:287-291` performs context-free placeholder substitution and `includes/email_service.php:328-330` returns `submitter_email` without validation.

**Risk**

An authenticated employee can use branded application mail to contact an arbitrary valid external address, impersonate another employee, inject HTML into notification templates, or generate operational spam. Session-local throttling is bypassable with a new session and is absent from the contact-request endpoint.

**Recommendation**

- Derive requester IDIR, name, and email server-side from the authenticated identity.
- Validate partner IDs and names against the database.
- Validate every recipient with `FILTER_VALIDATE_EMAIL` and restrict recipient domains where business rules permit.
- Apply context-specific encoding for HTML body, text body, subject/header, and URL placeholders.
- Add durable per-IDIR and per-destination limits and audit all outbound events.

### LSA-07: Production web-root and proxy hardening is not versioned with the app

**Severity:** Low, deployment-dependent  
**CWE:** CWE-200, CWE-693

**Evidence**

- No tracked IIS `web.config`, Apache `.htaccess`, or Nginx configuration was found outside dependencies.
- The repository root contains `.git`, schema files, dependency locks, tests, tools, and administrative scripts.
- `includes/config.php:185-200` defaults storage to `PROJECT_ROOT/storage` when `STORAGE_DIR` is not configured.
- `includes/auth.php:55-80` determines `Secure` cookies and HSTS only from `$_SERVER['HTTPS']`; no trusted-proxy scheme handling is present.
- The deployed root and iCal endpoint returned IIS HTTP 401 with Negotiate/NTLM challenges and HSTS, confirming that the current production origin has an authentication and TLS boundary.

**Risk**

The observed IIS authentication and HSTS controls materially reduce current exposure. However, if an authenticated employee can directly request static repository content, or if manually maintained server rules regress, source, metadata, tests, tools, or stored data may become downloadable or executable. TLS termination at a future proxy could also cause cookies to lose `Secure` and suppress application-generated HSTS. The complete production configuration was not available for verification.

**Recommendation**

- Deploy from a dedicated public directory containing only intended web entry points and assets.
- Version server deny rules for `.git`, dotfiles, databases, storage, tests, tools, dependencies, schema, and configuration files.
- Require production `STORAGE_DIR` outside the web root and fail closed if it is not configured.
- Configure explicit HTTPS/proxy trust settings rather than accepting arbitrary forwarded headers.
- Add post-deployment probes that assert sensitive paths return 403/404.

### LSA-08: Resource Review bypasses the core membership gate

**Severity:** Low, access-model dependent  
**CWE:** CWE-862

`resource-review/includes/auth.php:91-99` treats any `REMOTE_USER` identity as authorized rather than calling core `requireAuth()`. `resource-review/index.php:17-69` then lists all reviews unless a user voluntarily selects the "mine" filter.

This allows authenticated employees who are absent from the core `people` table to view and create Resource Review data. Replace the wrapper with the intended core membership/active-account check, or explicitly document and test the broader enterprise-wide access model.

### LSA-09: Admin-controlled blind SSRF through newsletter connection testing

**Severity:** Low  
**CWE:** CWE-918

`newsletters/newsletter_edit.php:44-65` rejects private IP literals but does not resolve hostnames or defend against DNS rebinding. Lines 136-146 issue a server-side HTTPS request with Basic credentials. The route is administrator-only and exposes only success/failure, reducing severity.

Use an allowlist of expected CHEFS/API hosts. If arbitrary hosts are required, resolve all A/AAAA records, reject private/reserved/mixed answers, pin the validated address for the request, and revalidate redirects.

### LSA-10: Open-access pages use a shared code with a weak manual-code floor

**Severity:** Low  
**CWE:** CWE-307, CWE-521

`open-access-code-manager.php:55-82` normally generates a random 10-character code but permits manually selected codes as short as five lowercase alphanumeric characters. `includes/open_access_publish_service.php:206-213` uses one shared query-string code for generated pages and has no attempt throttling.

Disallow manual weak codes, use at least 128 bits of generated entropy, issue per-course or per-audience revocable tokens, and throttle failed attempts. Avoid placing long-lived access credentials in URLs where practical.

### LSA-11: Unvalidated redirect targets permit phishing redirects

**Severity:** Low  
**CWE:** CWE-601

- `learninghub/partners/lookup-person.php:26-34` redirects to an arbitrary `redirect` query parameter.
- `learninghub/partners/contact-request.php:68-70` redirects to the unvalidated `Referer` header.

Use fixed internal destinations or validate a relative-path allowlist. Never redirect to a scheme-relative URL or external origin.

### LSA-12: Content inventory access and mass queueing are broadly authorized

**Severity:** Low  
**CWE:** CWE-862

Content Inventory browsing endpoints call `requireAuth(false)`, and `content-inventory/controller.php` permits any authenticated core user to flag individual files or queue up to 50,000 matching files for deletion. Final approval is superuser-only, but file-path enumeration and operational queue manipulation are not.

Confirm this is intended. Otherwise, require a dedicated inventory permission for browsing and mutation, cap bulk jobs, and alert on unusually large queue operations.

### LSA-13: Course-change state transitions lack object-level authorization

**Severity:** Low  
**CWE:** CWE-862

- `course-changes/update-progress.php:7-49` lets any core user change any course request's progress. Closing a request can close a linked GitHub issue and send stakeholder email at lines 72-127.
- `course-changes/update-status.php:6-50` lets any core user set arbitrary class-change status text. Completion handling references column names that do not match the schema, causing the completion path to fail rather than record the intended actor and time.

Define allowed state transitions and authorize them by creator, assignee, workflow owner, or administrator. Validate all state values server-side and test external GitHub/email side effects.

### LSA-14: Generated open-access pages accept unsafe pre-work URL schemes

**Severity:** Low  
**CWE:** CWE-79

`includes/open_access_publish_service.php:178-194` HTML-encodes `pre_work` but does not restrict its URI scheme before placing it in `href`. A `javascript:` URL can execute when a recipient clicks the link. Exploitation requires privileged content modification and user interaction.

Parse and allow only approved `https` URLs, optionally with an organization-domain allowlist. Reject credentials, control characters, and scheme-relative URLs.

### LSA-15: GitHub token is exposed in subprocess arguments and temporary Git configuration

**Severity:** Low  
**CWE:** CWE-522

`includes/course_repo_convert_service.php:354-367` embeds the token into a remote URL. `includes/course_repo_convert_service.php:401-406` passes that URL to `git remote add`, exposing it briefly in process arguments and storing it in the temporary Git config until cleanup.

Use `GIT_ASKPASS`, a short-lived credential helper, or an authenticated HTTP header so the token is never present in argv or repository configuration. Continue redacting diagnostics and add stale temporary-directory cleanup for abnormal termination.

### LSA-16: Development dependency tree contains known vulnerabilities

**Severity:** Low  
**CWE:** CWE-1104

`npm audit` reported four vulnerable transitive packages under Lighthouse/Puppeteer tooling: `basic-ftp` (high), `lodash-es` (high/moderate), `brace-expansion` (moderate), and `ip-address` (moderate). These are development dependencies and are not part of the PHP production runtime.

Upgrade the Lighthouse/Puppeteer chain, regenerate the lockfile, and enforce dependency audits in CI. Ensure development dependencies are not installed in production images.

### LSA-17: Raw exception details can reach authenticated users

**Severity:** Low  
**CWE:** CWE-209

Examples include `course_request.php:274-277` and generic exception branches in `course-changes/controller.php:401-405` and `487-490`, which place database or exception messages into user-visible session state.

Return a generic error with a correlation ID, log the full exception server-side, and classify logs containing SQL, paths, or personal data as sensitive.

### LSA-18: Contact-request JSON storage has a race condition

**Severity:** Low  
**CWE:** CWE-362

`learninghub/partners/contact-request.php:40-50` performs an unlocked read-modify-write of `partner_contact_requests.json`. Concurrent requests can overwrite each other or leave partial/corrupt JSON.

Store requests in SQLite with a transaction. If file storage must remain, use an exclusive lock, write to a mode-restricted temporary file, `fsync`, and atomically rename it.

## Positive controls observed

- Core authentication trusts web-server `REMOTE_USER` and restricts PHP basic-auth fallback to explicit development/test contexts.
- Session IDs are regenerated when an application session is established.
- Cookies are `HttpOnly` and `SameSite=Lax`; HSTS and other baseline headers are emitted on detected HTTPS requests.
- CSRF verification is widespread across state-changing form and JSON endpoints.
- SQL access overwhelmingly uses prepared statements and bound parameters.
- API credentials stored in application settings use libsodium encryption and refuse insecure storage when the encryption key is absent.
- Documentation Markdown is rendered with Parsedown safe mode in the normal viewer.
- Newsletter confirmation tokens use cryptographically random 32-byte values and one-time state transitions.
- Generated open-access pages use `hash_equals` for code comparison and restrictive response headers.
- File-upload and path handling generally use extension/type allowlists, canonicalization, and generated filenames.

## Tool and test results

| Check | Result |
|---|---|
| `composer test` | Passed: 1,318 tests, 3,858 assertions |
| `composer phpstan` | Passed: 0 errors |
| `composer security:semgrep` | Completed with 2 findings; both manually reviewed as false positives |
| `composer audit --format=plain` | Passed: no PHP dependency advisories |
| `npm audit --json` | Failed: 4 vulnerable transitive development dependencies |
| `php scripts/security-scan.php` | Passed all 5 built-in checks; scanner did not detect several findings in this report |
| `composer validate --strict` | Valid, with non-security metadata warning for missing license |
| Focused FTS reproduction | Confirmed raw HTML survives SQLite `snippet()` output |
| `.env` history variable review | Only `DEV_MODE` and `DEV_REMOTE_USER` names found; no credential-bearing `.env` variable names observed |
| Production authentication boundary | Confirmed: unauthenticated root and iCal requests returned IIS HTTP 401 with Negotiate/NTLM challenges |

## Remediation roadmap

### First 7 days

1. Stop the credential-in-URL calendar guidance, remove the third-party workflow, and assess user notification/password rotation.
2. Restrict function-recipient membership changes.
3. Fix FTS snippet encoding.
4. Bind LearningHUB email identities to authenticated users, validate recipients, and add durable throttling.

### First 30 days

1. Implement account/role session invalidation and active-status enforcement.
2. Restrict employee lookup and add lookup auditing/rate limits.
3. Validate and version production web-server deny rules, external storage, and proxy/TLS behavior.
4. Replace the iCal network-password pattern and document the supported authentication model; also confirm the Resource Review access model.
5. Add authorization tests for function membership, course-change transitions, content inventory, and LearningHUB workflows.

### 60-90 days

1. Replace shared open-access codes with scoped revocable tokens.
2. Remove token-bearing Git remote URLs.
3. Restrict newsletter API destinations and unsafe URL schemes.
4. Move JSON request storage into SQLite.
5. Remove inline-script CSP allowances and establish CSP reporting.
6. Upgrade vulnerable development dependencies and make audits release gates.

## Residual risk and retest criteria

A production retest should include IIS/Windows Authentication behavior, reverse-proxy TLS detection, path-denial probes, session revocation across multiple clients, outbound email capture, SSRF egress controls, generated open-access pages, and representative authorization tests using ordinary, admin, superuser, non-member IDIR, partner, and inactive accounts.

Closure should require executable regression tests for each confirmed finding and evidence that deployment-dependent controls are enforced in the actual production environment.
