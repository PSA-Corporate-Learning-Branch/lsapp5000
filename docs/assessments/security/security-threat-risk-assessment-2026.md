# Security Threat and Risk Assessment Update
## LSApp (Learning Support Application) — lsapp5000
### Reference: PSA20181019_LITE (original accepted 2019)

**Security Classification:** MEDIUM
**Version:** 2.0 (Draft for review)
**Date:** 2026-04-06
**System Proposer:** Allan Haggett, BC Public Service Agency

---

## Application Description

LSApp is an intranet web application for the Corporate Learning Branch (CLB) of the BC Public Service Agency. It serves as the authoritative source for course catalog management, class scheduling, staff administration, partner management, course change workflows, newsletter campaigns, resource reviews, content inventory, and documentation.

The system is being extended to include learning delivery capabilities (SCORM/H5P course hosting, learner enrollment tracking, completion recording) by integrating features from a companion application (KeplerLMS).

**This assessment updates PSA20181019_LITE** to reflect the complete rewrite from CSV/PHP 5.4 to SQLite/PHP 8.4, the move from Bellini to Kepler.dmz, the addition of external API integrations, and the planned learner enrollment features.

---

## Scope

This STRA covers:
- The LSApp web application (lsapp5000) and all sub-applications
- The SQLite databases (main, newsletters, content inventory)
- External API integrations (demographic API, CHES email, GitHub API, CData/ELM)
- The REST API with bearer token authentication
- The planned learner enrollment and course delivery features

Out of scope:
- PeopleSoft ELM (covered by RS2137 and RS3470)
- The Kepler.dmz IIS server infrastructure (managed by Corporate Services)
- GitHub.com platform security

---

## Technology

| Component | 2019 | 2026 |
|-----------|------|------|
| Language | PHP 5.4.6 | PHP 8.4 |
| Database | CSV flat files | SQLite 3.43 (3 databases) |
| Server | Bellini (SPANBC) | Kepler.dmz (IIS, IDIR-authenticated) |
| Authentication | IDIR via web server | IDIR via IIS Windows Auth + bearer token API |
| Encryption | None | libsodium (AES-256) for stored credentials |
| Email | None | CHES API (OAuth2 client credentials) |
| External APIs | None | PSA demographic API, GitHub API, CData/ELM |
| Testing | None | 502 automated tests, 7 CI pipelines, static analysis |
| Frontend | Custom HTML | Bootstrap 5.3, htmx, progressive enhancement |

---

## System Criticality Summary

Data classification: **Personal (Protected A)** — unchanged from 2019. The data consists of business contact information for government employees performing their duties.

**Note:** With the planned learner enrollment features, the system will additionally store BC Gov GUIDs, IDIRs, and completion records for BCPS employees. This remains Protected A but increases the volume of personal information and the number of individuals affected.

| Type of Impact | 2019 Rating | 2026 Rating | Change Rationale |
|---------------|-------------|-------------|------------------|
| Breach of confidentiality | No Significant (E) | Minor (D) | Now stores employee contact info, profile images, employment status, and will store learner data |
| Loss of integrity | No Significant (E) | Minor (D) | Broader operational impact — course change workflows, email notifications, partner management |
| Loss of availability (<1 hour) | No Significant (E) | No Significant (E) | No change |
| Loss of availability (half day) | No Significant (E) | No Significant (E) | No change |
| Loss of availability (1 day) | No Significant (E) | Minor (D) | System now supports daily email campaigns, scheduled audits, and will support learner course access |
| Loss of availability (2-3 days) | Minor (D) | Minor (D) | No change |
| Loss of availability (1 week) | Minor (D) | Serious (C) | Extended outage would block course change workflows, email campaigns, and learner course delivery |
| Loss of availability (1 month+) | Minor (D) | Serious (C) | Same |

---

## Privacy Assessment (Updated)

| # | Question | 2019 | 2026 | Notes |
|---|----------|------|------|-------|
| 1 | Store or send personal information? | No | **Yes** | Staff directory, demographic data, newsletter emails, learner enrollment data |
| 2 | Access others' personal information? | No | **Yes** | Demographic API returns employee contact and employment data |
| 3 | Share information with other apps? | No | **Yes** | CHES email, GitHub API, demographic API, JSON feeds to LearningHUB, planned ELM enrollment sync |

**Action required:** PIA Update to PCT (see companion document `privacy-impact-assessment-2026.md`).

---

## Security Assessment (Updated)

| # | Question | 2019 | 2026 | Notes |
|---|----------|------|------|-------|
| 4 | Access confidential government information? | No | **Yes** | Employee business contact details, employment status, organizational hierarchy, BC Gov GUIDs |
| 5 | Require unnecessary network access? | No | No | Network access required for CHES email, demographic API, GitHub API — all necessary for function |
| 6 | Concerns about application reputation? | No | No | In-house developed; source code in BC Gov GitHub org |
| 7 | Other concerns? | No | **See below** | External API integrations, REST API surface, file uploads |

---

## Threat Analysis

### New Attack Surfaces Since 2019

| Surface | Description | Mitigation |
|---------|-------------|------------|
| **REST API** | 23+ endpoints with bearer token auth | Hashed tokens, per-token rate limiting, role-based access, read-only query execution |
| **External API credentials** | Demographic API token, CHES OAuth2 credentials, GitHub PAT stored in database | Encrypted at rest with libsodium; key in environment variable, not config files |
| **Email sending** | CHES integration sends outbound email | Rate-limited queue (30/min), email redirect for testing, template-based (no arbitrary content) |
| **File uploads** | Course change request attachments, profile images, sync uploads | Stored outside web root, validated by type/size, not executable |
| **Newsletter subscriber data** | Email addresses of subscribers | Periodic audit against demographic API auto-unsubscribes departed employees |
| **SCORM/H5P content** (planned) | Course content served to learners | Enrollment gate checks authentication + enrollment status before serving |
| **Learner enrollment data** (planned) | BC Gov GUID, IDIR, name, email, completion records | Separate `learners` table from staff; enrollment sync from ELM (system of record) |

### Existing Mitigations (Retained from 2019)

| Control | Status |
|---------|--------|
| IDIR authentication via web server | Retained — IIS Windows Authentication |
| Internal government network | Retained — Kepler.dmz on SPANBC, except open access portal (code-gated, no personal info) |
| Role-based access control | **Enhanced** — 3-tier RBAC replacing 4-role ACL |

### New Security Controls (Since 2019)

| Control | Description |
|---------|-------------|
| **CSRF protection** | Session-based tokens on all forms |
| **Prepared statements** | All database queries use PDO prepared statements |
| **XSS prevention** | `htmlspecialchars()` on all output; CSP headers |
| **Text sanitization** | `sanitizeText()` normalizes input; prevents injection via smart quotes and zero-width characters |
| **Audit triggers** | Automatic SQLite triggers on all business tables (20+ tables) recording actor, IP, timestamp, JSON diff |
| **Encryption** | libsodium (AES-256-GCM) for API credentials; environment variable for encryption key |
| **Static analysis** | PHPStan (level max), PHPCS (PSR-12), Semgrep (security rules) in CI |
| **Automated testing** | 502 tests covering auth, RBAC, CSRF, FK constraints, audit triggers |
| **Accessibility** | axe-core WCAG 2.1 AA audit (88/88 pages pass in both light and dark mode) |
| **Dependency management** | Minimal dependencies; Parsedown is the only third-party PHP library |

---

## Augmentations Assessment

| # | Description | 2019 | 2026 |
|---|-------------|------|------|
| 8 | Sandboxed analysis of connections | N/A | Not applicable — intranet app, outbound connections only to government APIs |
| 9 | Virus scan | N/A | Not applicable — source code in BC Gov GitHub; no third-party binaries |
| 10 | Previous audit review | N/A | This document reviews PSA20181019_LITE |
| 11 | Internet search for issues | N/A | Not applicable — in-house application, not publicly distributed |
| 12 | Reputable download source | N/A | Source code managed in `PSA-Corporate-Learning-Branch/lsapp5000` GitHub repo |
| 13 | Qualys SSL scan | N/A | Should be performed against Kepler.dmz HTTPS endpoint |

### Recommended New Augmentations

| # | Description | Status |
|---|-------------|--------|
| 14 | **Static code analysis** (recommended in 2019 STRA) | Implemented — PHPStan, Semgrep run in CI on every push |
| 15 | **Dependency audit** | Minimal dependencies; `composer audit` reports no known vulnerabilities |
| 16 | **API endpoint security review** | Bearer token auth, rate limiting, role-based access implemented; penetration testing not yet performed |
| 17 | **Database encryption at rest** | SQLite database is not encrypted at the file level; protected by filesystem permissions and IIS application pool identity. Sensitive fields (API credentials) are encrypted individually. |

---

## Risk Summary

| Risk | Likelihood | Impact | Residual Risk | Notes |
|------|-----------|--------|---------------|-------|
| Unauthorized access to staff data | Low | Minor | Low | IDIR auth + RBAC + audit trail |
| API credential exposure | Low | Serious | Low | Encrypted at rest (libsodium), key in env var |
| SQL injection | Very Low | Serious | Very Low | All queries use prepared statements; static analysis enforced |
| XSS | Very Low | Minor | Very Low | Output escaping, CSP headers |
| CSRF | Very Low | Minor | Very Low | Session-based tokens on all forms |
| Email abuse | Low | Minor | Low | Rate-limited queue, template-based sending, redirect for testing |
| Learner data breach (planned) | Low | Minor | Low | Separate table, GUID-keyed, enrollment gate, audit trail |
| Loss of database | Low | Serious | Low | Regular backups recommended; SQLite file is easily copied |
| Insider threat (admin abuse) | Low | Minor | Low | Comprehensive audit log with actor attribution; role separation |

---

## Decision (Draft — Requires Assessor Review)

The original STRA (PSA20181019_LITE) was accepted with the notes:
- *"Further assessments may be warranted as significant changes made"*
- *"Recommended a static code analysis done to bolster security argument"*

Both conditions apply. Significant changes have been made, and static code analysis has been implemented (PHPStan, Semgrep in CI). The system's attack surface has expanded with external API integrations and a REST API, but security controls have expanded proportionally.

**Recommendation:** Accept with the following conditions:
1. Submit PIA Update to PCT before deploying learner enrollment features
2. Perform Qualys SSL scan of Kepler.dmz HTTPS endpoint
3. Consider penetration testing of the REST API endpoints
4. Establish regular database backup schedule
5. Review and update this STRA when learner enrollment sync goes live
