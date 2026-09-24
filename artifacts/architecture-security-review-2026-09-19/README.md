**LSApp architecture and security review — 19 September 2026**

Reviewed working tree at commit `e6cd38f`. Application source was not changed. This is a source review with isolated local probes and automated checks, not a penetration test of the deployed IIS environment.

**Overall assessment**

The PHP/SQLite monolith is a reasonable foundation for this internal workflow application. Its strengths include shared authentication, prepared database statements, extensive audit triggers, an emerging service layer, substantive tests, and a public calendar endpoint deliberately isolated from the database. A framework rewrite or division into network services would not be my first investment.

The highest priorities are account revocation, filesystem containment in public publishing, and consistent outbound email controls. There are also unresolved search XSS and partner-intake trust issues. Several controls are implemented correctly in one subsystem but differently in another; that inconsistency is the main architectural security risk.

I found no proven critical vulnerability. High findings below have specific prerequisites; the container finding is conditional on exposing that development deployment. Production server configuration, actual account privileges, repository permissions, and filesystem ACLs were not available for verification.

**Architecture and trust boundaries**

The tracked tree contains 852 PHP files, including 321 application PHP files totaling approximately 104,000 lines. That application count includes shared libraries and templates, excludes tests, tools, scripts, assets, legacy data, and review artifacts, and includes the bundled Parsedown implementation. The main schema defines 95 tables. These figures describe the inventory, not a claim that every line was audited.

```mermaid
flowchart TD
    Staff[Staff browser] --> SSO[Web server / IDIR authentication]
    Partner[Partner browser] --> SSO
    SSO --> Internal[Internal PHP pages and controllers]
    SSO --> Hub[LearningHUB partner portal]
    SSO --> Reviews[Resource review application]
    Internal --> Services[Shared procedural services]
    Hub --> Services
    Reviews --> Services
    Services --> Main[(Main SQLite database)]
    Services --> Secondary[(Newsletter / survey / content databases)]
    Scheduler[CLI scheduler and workers] --> Services
    Services --> External[GitHub / CHES / CHEFS / demographic API]
    Services --> Published[Published files and course sites]
    Public[Public browser / calendar client] --> Published
```

Most web entry points include `auth.php`, which includes the database bootstrap and configuration. Authentication trusts server-provided `REMOTE_USER`; authorization combines `role_level` with account type. The internal gate excludes partner accounts. LearningHUB instead grants access through active `partner_contacts` relationships. Resource Review permits server-authenticated IDIR users without requiring a staff account. Those are distinct policies and should remain explicit.

Business rules are partly extracted into `includes/*_service.php`, but pages still own SQL, authorization, workflow transitions, and rendering. For example, `course.php` is 3,309 lines; `partners/index.php` is 1,298. Services generally accept PDO, which is helpful, but settings and identity helpers still depend on global state and include-time side effects.

The main SQLite database also stores sessions, audit events, notification queues, and indexed repository content. Three secondary databases separate newsletter delivery, surveys, and filesystem content inventory. Scheduled jobs use a code-owned command registry and file locks. Public course pages are generated PHP, course repositories can contain executable PHP, and public calendar feeds read a prebuilt artifact without database access.

**Prioritized findings**

| ID | Priority | Finding | Evidence level |
|---|---|---|---|
| S1 | High | Inactive accounts retain application access and privileges | Reproduced with synthetic account |
| S2 | High | Open Access course names can escape the publish directory | Reproduced with temporary files |
| S3 | High | Browser newsletter sending bypasses the test-recipient redirect | Confirmed source path; no email sent |
| S4 | High, deployment-dependent | Container defaults expose a simulated identity and the source tree | Confirmed configuration; exposure not live-tested |
| S5 | Medium | Documentation search renders stored HTML as executable markup | FTS output reproduced; sinks traced |
| S6 | Medium | Missing Open Access code makes generated pages accept no code | Reproduced end to end locally |
| S7 | Medium | Newsletter workers ignore pauses and can select the same messages | Actual worker SELECT reproduced; send paths traced |
| S8 | Medium | Partner requests trust claimed identity and unescaped email content | Confirmed source paths |
| S9 | Medium | Any authenticated IDIR can enumerate employee lookup data | Confirmed authorization and response paths |
| S10 | Medium | Concurrent session requests can overwrite drafts and other state | Interleaved handler operations reproduced |

**S1 — Inactive accounts retain application access and privileges**

Evidence: [includes/auth.php](../../includes/auth.php), lines 128–142 and 183–207; role checks at 219–244. `getUserData()` selects a person by IDIR without checking `status`; `isAuthenticated()` accepts any returned person and reloads their role. Refreshing roles each request correctly handles role demotion, but does not enforce deactivation.

A synthetic staff account with `status = 'Inactive'` and `role_level = 2` returned both `isAuthenticated() = true` and `isSuperUser() = true`. This matters when someone leaves the branch but retains an organization-wide IDIR, or when an administrator expects changing the Account state to disable access. Disabling IDIR centrally would still stop normal production authentication.

Remediation: define an explicit account-access policy and enforce it before role checks in every authentication surface. If employment status must remain independent of login eligibility, introduce a separate access-enabled field instead of overloading status. Test fresh and existing sessions after disablement, staff/admin/super roles, and partner relationships. Keep onboarding and public intake exceptions separate.

**S2 — Open Access publishing permits writes outside its directory**

Evidence: [includes/open_access_publish_service.php](../../includes/open_access_publish_service.php), lines 22–24, 99–125; [course_edit.php](../../course_edit.php), lines 12 and 44–72; [includes/course_edit_service.php](../../includes/course_edit_service.php), lines 14–43.

`openAccessSlug()` only lowercases and substitutes spaces. A short name such as `../outside-publish` is concatenated into the destination path. Course editing requires admin access but does not reject path separators in the short name. Publishing runs manually and through the scheduler.

The probe overwrote a synthetic sentinel file one directory above a temporary publish directory. The same primitive can overwrite writable sibling PHP files or other course pages. Actual reach depends on the publisher's filesystem permissions. The generated contents are constrained by the template: this review did not establish arbitrary PHP-code injection from this finding. Reserved names such as `index` and collisions between course short names are also not rejected before writing.

Remediation: use a validated, single-segment publication identifier; reject slash, backslash, dot segments, reserved filenames, and duplicates. Verify the canonical destination parent is exactly the intended publish directory. Validate in the publisher even if the editor also validates. Use unique temporary filenames and serialize concurrent publication. Tests should cover Unix and Windows separators, reserved names, collisions, and attempted overwrite outside the target directory.

**S3 — The browser newsletter sender bypasses test-recipient redirection**

Evidence: [newsletters/api/campaign_controller.php](../../newsletters/api/campaign_controller.php), lines 140–148, compared with [newsletters/process_email_queue.php](../../newsletters/process_email_queue.php), lines 86–104, and [includes/email_service.php](../../includes/email_service.php), lines 663–688.

The scheduled sender and main notification sender call `getEmailRedirectList()` and substitute test recipients. `handleSendBatch()` sends directly to the queued recipient. Configuring the documented redirect control therefore does not make browser-driven newsletter delivery safe for testing.

Prerequisite: a development/test environment has usable CHES credentials and real recipient data, with the redirect configured and a campaign sent through the browser. Under those conditions, test or confidential content can go to real subscribers. No messages were sent during this review.

Remediation: put recipient redirection, sender policy, attachment MIME handling, rate limits, and delivery logging behind one transport/service boundary. Every sender must call it. Verify with a fake transport that all sending entry points use only the configured test addresses when redirection is enabled.

**S4 — The supplied container is unsafe to expose as a deployment**

Evidence: [podman-compose.yml](../../podman-compose.yml), lines 9–21; [container/entrypoint.sh](../../container/entrypoint.sh), lines 17–29; [includes/db_connection.php](../../includes/db_connection.php), lines 15–19; [Containerfile](../../Containerfile), lines 29–46.

Compose publishes `8765:80` without a loopback bind and defaults `DEV_REMOTE_USER` to a named IDIR. The entrypoint writes a PHP file that supplies this identity to requests without `REMOTE_USER`; the bootstrap loads that file whenever present, without a production-mode guard. Any reachable client receives the configured identity, with whatever privileges its database record has. The source bind mount also leaves this generated file in the working tree, so copying a development tree can carry it into another deployment.

The container serves the repository root, explicitly mounts `.git`, and makes the application tree writable by the web user. No application-root web-server deny configuration is shipped; only the calendar directory has a tracked `web.config`. The generic deployment examples also do not consistently deny development artifacts, source data, or database files. PHP authentication cannot protect files served directly by Apache/IIS/Nginx.

This is a confirmed unsafe default, not evidence that production IIS is exposed. The tracked `sync/course_management.db` is a zero-byte placeholder; I found no data leak in that particular file.

Remediation: make the development profile loopback-only; require an explicit development flag for simulated identity; refuse startup if a production instance contains development auth. Package a narrow public document root with explicit static assets and approved PHP entry points. Keep configuration, databases, backups, tools, test artifacts, and VCS metadata outside it. Make application source read-only to the web process and ship server-specific deny rules plus HTTP regression checks.

**S5 — Documentation search bypasses safe Markdown rendering**

Evidence: [search.php](../../search.php), lines 230 and 681; [documentation/index.php](../../documentation/index.php), lines 102 and 260; [includes/documentation_service.php](../../includes/documentation_service.php), lines 372–388; [includes/auth.php](../../includes/auth.php), line 79.

Search indexes raw document content and echoes SQLite `snippet()` output directly into HTML. A synthetic document containing `reviewneedle <img src=x onerror="window.reviewProbe=1">` produced a snippet preserving the image and event handler. Both pages render that string without escaping. The `script-src 'unsafe-inline'` policy does not contain this case.

The attacker needs to influence indexed documentation, such as through an authorized editor or repository write access. A higher-privilege viewer searching for the term can then execute the stored content in the application origin. Parsedown safe mode on the document page does not protect the separate search rendering path. This issue was already recorded in `SECURITY.md` and is still present.

Remediation: use non-HTML highlight markers, escape the complete snippet, then replace only those markers with fixed `<mark>` elements. Test malicious HTML, entities, quotes, and code examples through both search pages. Move toward a nonce-based CSP as a separate defense. This follows [OWASP's context-specific output encoding guidance](https://cheatsheetseries.owasp.org/cheatsheets/Cross_Site_Scripting_Prevention_Cheat_Sheet.html).

**S6 — Missing Open Access configuration fails open**

Evidence: [includes/open_access_publish_service.php](../../includes/open_access_publish_service.php), lines 72–73, 108–109, and 211–215.

The publisher records `code_present = false` but still emits course pages with an empty expected code. The generated endpoint defaults a missing `accesscode` parameter to the empty string, and `hash_equals('', '')` succeeds. The probe removed the setting in an in-memory database, published a page, and retrieved its course content with an empty query string.

Prerequisites are at least one opted-in course and a publication while the setting is absent or empty, for example after installation or an incomplete restore. This can expose course content and same-day webinar join links. It does not show that the current production setting is empty.

Remediation: refuse publication without a valid configured code and make generated endpoints independently reject empty codes. Define how existing publications behave when configuration becomes invalid. Test absent, empty, malformed, and rotated codes.

**S7 — Newsletter delivery has no consistent pause or message-claim boundary**

Evidence: [newsletters/process_email_queue.php](../../newsletters/process_email_queue.php), lines 35–45 and 98–123; [newsletters/api/campaign_controller.php](../../newsletters/api/campaign_controller.php), lines 98–111, 143–153, and 231–234; [includes/email_service.php](../../includes/email_service.php), lines 608–616 and 679–689.

The scheduled newsletter worker filters only `email_queue.status = 'pending'`, ignoring `email_campaigns.processing_status`. A paused campaign's pending message was selected by the actual worker query in a synthetic database. The worker subsequently sets the campaign to `processing` again. Thus the UI pause is not a delivery stop.

Both newsletter senders select pending rows, perform the external send, and only then mark them sent. There is no atomic claim shared by the browser and CLI paths. The scheduler's file lock prevents overlapping scheduled invocations but does not coordinate browser requests. Overlap can duplicate deliveries; a crash after CHES accepts a message creates a similar acknowledgment ambiguity. The main notification queue follows the same select/send/update pattern.

Remediation: implement a shared queue worker with atomic claims, worker IDs, lease expiry, attempt records, and explicit campaign-state checks. Keep database transactions short and outside network calls. Define pause/cancel behavior for already claimed messages. Use provider idempotency if available, or document and reconcile ambiguous sends rather than promising exactly-once delivery. Test two workers, pause before claim, cancellation during a batch, and recovery after an interrupted acknowledgment.

**S8 — Partner intake trusts claimed identity and allows email-content injection**

Evidence: [learninghub/partners/contact-request.php](../../learninghub/partners/contact-request.php), lines 5–9, 29–49, and 71–79; [learninghub/partners/new-partner-form.php](../../learninghub/partners/new-partner-form.php), lines 11–29 and 76–103; [includes/partner_service.php](../../includes/partner_service.php), lines 652–698; [includes/email_service.php](../../includes/email_service.php), lines 309–314 and 345–347.

The contact-request endpoint verifies the submitter has an IDIR, then takes the applicant's IDIR, email, name, and partner display name from POST without binding them to that submitter. Invalid emails are retained by `validateEmail(...) ?? originalInput`. The notification recipient is also the supplied address. An approval is still required to join an existing partner: this is request impersonation and notification abuse, not an automatic grant of existing-partner access.

Public new-partner intake additionally creates a `people` record for a supplied, previously unseen IDIR immediately. The submitted profile has not been verified as belonging to that employee. Existing people are correctly linked without being rewritten. New unverified claims should not become canonical directory identity data before verification.

`renderTemplate()` performs raw replacement for both text and HTML. Attacker-supplied names or descriptions can therefore insert links and markup into official notification emails. This is email HTML injection/phishing content; this review does not claim arbitrary JavaScript executes in email clients. The public form's per-session submission limit is easy to reset with a new session.

Remediation: separately record authenticated submitter and proposed contact; derive display names for existing partners from the database; verify employee identities before creating canonical records; reject invalid addresses; encode untrusted values for HTML while explicitly distinguishing trusted HTML fragments. Apply persistent abuse limits and preserve support for legitimate third-party nominations through an explicit workflow.

**S9 — Employee lookup is broader than the partner authorization boundary**

Evidence: [learninghub/partners/lookup-person.php](../../learninghub/partners/lookup-person.php), lines 18–26 and 40–65.

The only gate is a nonempty authenticated IDIR. Any such caller, including someone without an approved LSApp or partner relationship, can request arbitrary IDIRs and receive name, email, and job title from partner records, the people table, or the demographic API. There is no endpoint rate limit or relationship scope. Impact depends on the intended visibility of this directory data, but the current scope exceeds partner management.

Remediation: default lookup to the current identity; require an explicit capability for other people, return only the needed fields, and add per-actor throttling and lookup auditing. The endpoint also accepts an unchecked `redirect` destination at lines 27, 33, and 79; use a fixed internal destination or a validated internal path.

**S10 — Database sessions lose concurrent updates**

Evidence: [includes/session_handler.php](../../includes/session_handler.php), lines 39–61; session-based wizard state in [course_request.php](../../course_request.php), lines 3–6.

The custom handler reads the serialized session and later upserts the entire replacement blob. It implements no per-session lock or version comparison. Two requests can read the same state, make independent changes, and have the later write erase the earlier one. An interleaved two-handler probe reproduced loss of a draft update. This is realistic with multiple tabs, asynchronous form lookups, and session-refresh requests.

This is a data-integrity finding. The request-time identity and role refresh prevents treating this probe as proof of a privilege-escalation exploit.

Remediation: choose a session backend with locking or add bounded per-session synchronization appropriate to the single-host deployment. Release sessions promptly when no further state changes are needed. Persist substantial drafts as independently versioned records instead of one shared session blob. Test overlapping requests, token regeneration, and draft saves.

**Additional security hardening**

- The newsletter API URL validator at [newsletters/newsletter_edit.php](../../newsletters/newsletter_edit.php), lines 46–66, rejects literal private IPs but does not resolve and validate hostnames. A hostname resolving to a private service passes; DNS rebinding is not required. This is admin-only and was not exercised against any network target. Prefer an allowlist for the actual CHEFS host, or validate and pin resolved addresses with controlled egress.
- Session Secure cookies and HSTS depend on `$_SERVER['HTTPS']`. Verify the deployed TLS/proxy arrangement sets that value correctly. The session-based development identity fallback in `auth.php` should also be explicitly development-only, even though no production-reachable writer to it was established here.
- Keep executable course repositories in a separate runtime identity with no access to LSApp credentials or databases. `courseRepoOwnerAllowed()` is a useful organization allowlist, but anyone able to change a deployed repository can influence executable PHP. Organization membership alone does not provide process isolation. Archive extraction should enforce total expansion and file-count limits, and treat partial write failure as a failed deployment.
- The Composer audit workflow treats unexpected nonzero exit codes as warnings ([security.yml](../../.github/workflows/security.yml), lines 59–69). Audit transport failures should fail visibly or report an explicit incomplete check. Bundled JavaScript and Parsedown need a version/advisory inventory separate from Composer; the successful Composer audit does not cover them.

**Architecture improvements with the highest return**

1. **Centralize access policy while keeping the current application shape.** Introduce an explicit actor/context and capabilities for internal staff, partners, reviewers, administrators, and public endpoints. Use common HTML and JSON guards with different response formats. Put object ownership and cross-boundary side-effect authorization in service operations. Preserve intentionally reversible, audited staff self-service; audit logging is useful accountability but cannot undo an email or a public disclosure.
2. **Make publishing a first-class job with a manifest.** Validate and stage content outside served directories, record the immutable input revision, atomically activate a complete build, then record success. Use unique staging names and per-target serialization. Model filesystem/GitHub failures explicitly because a database transaction cannot roll them back. Several current publishers use a shared `.tmp` filename, which is not safe for overlapping runs even though rename itself is atomic.
3. **Unify email delivery and introduce a transactional outbox where needed.** Record business state and the event to be delivered in one local transaction. Separate template rendering, recipient policy, and transport. One claimed-message protocol should serve scheduled work and UI controls. The newsletter discrepancies show why this boundary matters more than merely moving code into another file.
4. **Treat SQLite as a single-host architecture.** WAL plus a busy timeout and separate workload databases is sensible at this scale. The comments describing SQLite-backed sessions as enabling arbitrary horizontal scaling are misleading: SQLite WAL requires processes sharing the database to run on the same host and does not support that pattern across a network filesystem. See the [SQLite WAL documentation](https://www.sqlite.org/wal.html). Measure write contention, transaction duration, WAL growth, session writes, and queue latency. Consider a server database only when availability or concurrency requirements justify it.
5. **Bound scheduler work and observe it independently.** `tools/run_scheduler.php` holds a global lock while running tasks sequentially, with no general task deadline. It drains stdout and then stderr using blocking reads; a sufficiently full stderr pipe can stall a child while the parent waits for stdout. A hung early task can block later mail, publication, and backup work. Use bounded processes, concurrent pipe draining or file-backed logs, explicit timeouts, and an external heartbeat. The document importer already demonstrates a more bounded process-runner pattern.
6. **Make bootstrap, schema evolution, and deployment reproducible.** Separate configuration loading from opening a global database and starting a session. Declare the PHP version and runtime extensions in Composer; currently only development packages are required. Introduce a versioned migration ledger and a tested fresh-install/upgrade path around the many CLI migrations and runtime schema helpers. The container installs only PDO/PDO SQLite explicitly despite broader extension requirements documented elsewhere. Keep its developer tooling out of a production image.
7. **Test boundaries, not only successful workflows.** The existing suite is substantial. Extend it with inactive-account denial, malicious publication names, missing access codes, FTS output encoding, forged partner identity, and concurrent queue/session operations. Continue route-level role tests. Run deployment HTTP tests against the real supported server configuration; the CLI page harness does not exercise HTTP headers, web-server file rules, or production SSO.

**Controls worth preserving**

Prepared statements and allowlisted dynamic identifiers are widespread; no confirmed SQL injection was found in the reviewed paths. CSRF uses random tokens and constant-time comparison, with enforcement on the major mutation handlers reviewed. Role-level updates are guarded both while resolving profile fields and when writing them. Roles are refreshed from the database each request. Upload flows generally use size/MIME checks; course-change downloads force opaque attachment delivery and canonical path containment. Documentation uses Parsedown safe mode, and its DOCX importer applies expansion limits and shell-free Pandoc invocation. Settings use libsodium authenticated encryption. Saved SQL queries have database-engine read-only protection in addition to text validation. Calendar tokens are high-entropy and hashed, and the public endpoint reads an artifact instead of opening the application database. Backup tooling uses SQLite's backup API, integrity checks, retention, and restore probes. All 216 audited trigger definitions matched the schema in the automated check.

Backups still need a documented recovery exercise covering uploads, published artifacts, configuration, and the separately held encryption key; database integrity checks alone do not establish complete application recovery. Cross-database references and snapshots also do not provide a single atomic application-wide recovery point.

**Verification and limits**

| Check | Result |
|---|---|
| Full PHPUnit suite, PHP 8.4.6 | 3,004 tests; 9,881 assertions; one failure and one warning in the original environment; 3m23s |
| Failure diagnosis | HTML conversion could not create its temporary staging file in the subprocess environment; response was `storage_failed` |
| Focused rerun with writable temp environment | Conversion plus Navigation tests passed: 13 tests, 243 assertions; the full-suite warning did not recur in this subset |
| PHPStan, configured repository scope | 52 errors, all in pre-existing ignored `artifacts/analytics-review-2026-09-12/evidence/` PHP files |
| PHPStan, application scope with review artifacts excluded via temporary configuration | Passed; repository configuration was not edited |
| PHPStan, service layer | Passed with the existing level-6 baseline |
| Composer locked dependency advisory audit | Passed; empty `advisories` and `abandoned` results |
| Audit-trigger consistency | Passed; 216 triggers matched |
| Limited tracked-file credential signature scan | No recognizable GitHub PAT, AWS access-key ID, or private-key header signatures found; not a general secrets audit |
| Local security probes | Confirmed inactive-super access, publication traversal, missing-code access, unsafe FTS output, session lost update, and paused-message selection |

PHPStan's default parallel runner could not open its localhost worker socket inside the sandbox; analysis was completed using `--debug` to run without that worker mechanism. The Composer advisory request succeeded after allowing the read-only network audit. No production HTTP scan, real outbound message, live GitHub mutation, or production data change was performed. No complete audit of vendored/browser dependency advisories or repository history for secrets is claimed. Nested worktrees were excluded from the application review.

The included probes use synthetic in-memory databases and temporary files. Their `.php.txt` extension keeps them out of normal PHP source scans and prevents ordinary web-server PHP execution. Run them from a checkout with PHP available:

```sh
php artifacts/architecture-security-review-2026-09-19/publishing-session-probes.php.txt
php artifacts/architecture-security-review-2026-09-19/auth-probe.php.txt
php artifacts/architecture-security-review-2026-09-19/newsletter-probe.php.txt
```

These demonstrate the reported behavior, not fixes. A `true` result indicates the vulnerable behavior is still present. The FTS probe checks generated markup; it does not launch a browser. The queue probe selects messages but never sends them.

**Remediation order**

First enforce account disablement, constrain publisher paths, reject empty access codes, and fix test-recipient handling. Verify that no exposed instance uses the supplied simulated-auth container defaults. Next fix both search sinks, unify queue claiming and pause behavior, and address partner identity/notification trust. Then address session concurrency, package a hardened deployment, and consolidate the shared policy, delivery, and publishing boundaries. Keep the monolith while these responsibilities become explicit and consistently tested.
