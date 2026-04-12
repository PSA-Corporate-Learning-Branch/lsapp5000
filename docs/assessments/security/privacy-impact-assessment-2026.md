# Privacy Impact Assessment Update
## LSApp (Learning Support Application) — lsapp5000
### Reference: PIA#PSA19010 (original signed 2019-03-20)

**Version:** 2.0 (Draft for review)
**Date:** 2026-04-06
**Drafter:** Allan Haggett, A/Team Lead, Learning Administration, Corporate Learning Branch
**Ministry:** BC Public Service Agency

---

## Purpose of This Update

The original PIA (PSA19010, Version 1.0) was signed in March 2019 and covered a course scheduling tool that stored no personal information. The application has since been completely rewritten (lsapp5000) and its scope has expanded significantly. Per Part 6 of the original PIA: *"If, in future any substantive changes are made to the scope of this PIA, the ministry will have to complete a PIA Update and submit it to PCT."*

This document identifies the substantive changes that warrant a PIA update.

---

## 1. What Changed Since 2019

### 1.1 Original Scope (2019)

The 2019 PIA covered a PHP/CSV application on the Bellini server used by ~15 staff to:

- Submit service requests for class scheduling
- Track class dates, venues, and materials shipping
- Maintain a course catalog with metadata
- Manage change requests

The PIA explicitly stated: **"No personal information relating to course participants is recorded in the scheduling application."** All privacy questions were answered "No."

### 1.2 Current Scope (2026)

The application has been rewritten from scratch with a SQLite database and now includes:

| Capability | Personal Information Involved |
|-----------|------------------------------|
| **Staff directory** (`people` table) | Name, email, phone, title, IDIR, GUID, pronouns, profile image, organizational data, job code, employment status |
| **Demographic API integration** | Queries PSA employee demographic API to reconcile staff records (name, email, title, phone, branch, EMPL_STATUS) |
| **User onboarding** | New users submit access requests; demographic API is queried to pre-fill profiles |
| **Newsletter system** | Subscriber email addresses, subscription status, subscriber audit against demographic API |
| **Email notifications** | Sends templated emails via CHES to staff and partners using business email addresses |
| **Audit log** | Records actor IDIR, IP address, and timestamp for every database change |
| **Resource reviews** | Stores reviewer identity (IDIR) alongside review content |
| **Course team assignments** | Links staff (by IDIR) to courses with role assignments |
| **REST API** | Bearer token authentication with IDIR-linked tokens |
| **Open access portal** | Public-facing course pages (no personal info, code-gated) |
| **Content inventory** | File metadata only, no personal info |
| **Learner enrollments** (planned) | BC Gov GUID, IDIR, email, first/last name for course enrollees; enrollment status and completion records synced from ELM |

### 1.3 Key Differences

| Aspect | 2019 | 2026 |
|--------|------|------|
| Personal information stored | None | Yes — employee business contact info, employment data, profile images |
| External API integrations | None | PSA demographic API, CHES email, GitHub API, CData/ELM |
| Email sending | None | Outbound email via CHES (notifications, newsletters) |
| User population | ~15 CLB staff | ~60 staff + planned expansion to thousands of learners |
| Authentication | IDIR (web server) | IDIR (web server) + bearer token API + open access codes |
| Data storage | CSV flat files | SQLite with encryption (libsodium) for sensitive settings |
| Server | Bellini (SPANBC) | Kepler.dmz (IIS/PHP 8.4) |

---

## 2. Elements of Information or Data (Updated)

### Staff / Administrators (`people` table)
- IDIR *(internal system identifier)*
- BC Gov GUID
- Name, preferred name, last name
- Business email, business phone
- Job title, job code description
- Organizational data: program, division, branch
- Team assignment (Role)
- Profile image *(optional, uploaded by user or admin)*
- Pronouns *(optional, self-declared)*
- Access role level (0/1/2)
- Contractor organization *(for non-government staff)*
- Employment status flags from demographic API audit
- Last audited timestamp

### Learners (planned — `learners` table)
- BC Gov GUID *(primary key)*
- IDIR
- Email address
- First name, last name
- Enrollment records (course, status, dates)
- Completion records (dates, ELM posting status)
- SCORM learning data (progress, scores)
- Session attendance records

### Newsletter Subscribers
- Email address
- Subscription status
- Audit flag (employment status from demographic API)

### Audit Trail (`audit_log`)
- Actor IDIR
- IP address
- Timestamp
- Action performed and data changed (JSON)

### API Tokens (`api_tokens`)
- Token hash (not reversible)
- IDIR of token owner
- Token name, creation/expiry dates

### Venue Contacts
- Contact name, email, phone for training venues

### Partner Contacts (`partner_contacts`)
- Contact name, email, phone for learning partners

---

## 3. Privacy Questions Re-Assessment

| # | Question | 2019 | 2026 | Notes |
|---|----------|------|------|-------|
| 1 | Will the app store or send personal information? | No | **Yes** | Staff directory, demographic data, newsletter emails, learner enrollment data |
| 2 | Will the app access anyone else's personal information? | No | **Yes** | Demographic API queries return employee name, email, title, branch, employment status |
| 3 | Does the app share information with other applications? | No | **Yes** | Sends email via CHES, queries demographic API, syncs with GitHub, publishes JSON feeds for LearningHUB, planned ELM enrollment sync |

---

## 4. What Personal Information Is Collected and Why

| Data Element | Source | Purpose | Authority |
|-------------|--------|---------|-----------|
| Staff name, email, phone, title | Demographic API / manual entry | Identify course team members, facilitators, administrators | BCPSA operational requirement |
| Staff IDIR | Web server authentication | Access control, audit trail | FOIPPA s.26(c) — managing personnel |
| Staff GUID | Demographic API | Stable identifier for cross-system reconciliation | Same |
| Employment status | Demographic API | Detect departures, flag inactive staff | Same |
| Profile image | User upload | Staff directory display | Voluntary — user-initiated |
| Pronouns | User self-declaration | Respectful communication | Voluntary |
| Newsletter subscriber email | User subscription | Deliver organizational newsletters | Voluntary — user-initiated |
| Learner GUID, IDIR, name, email | ELM enrollment sync (planned) | Track course enrollments and completions | BCPSA learning mandate |
| Learner completion data | Course delivery system (planned) | Record learning completion, post to ELM | Same |
| IP address | Web server logs / audit triggers | Security audit trail | FOIPPA s.26(e) — law enforcement, security |

---

## 5. Safeguards

| Safeguard | Implementation |
|-----------|---------------|
| Authentication | IDIR via web server (IIS Windows Authentication); no anonymous access except open access portal |
| Authorization | 3-tier RBAC: User (level 0), Admin (level 1), Super (level 2) with page-level gating |
| Encryption at rest | API credentials and sensitive settings encrypted with libsodium (AES-256) |
| Encryption in transit | HTTPS enforced by IIS on government intranet |
| Audit trail | Automatic SQLite triggers on all business tables recording actor, IP, timestamp, and JSON diff of changes |
| Input validation | Prepared statements (PDO), CSRF tokens, XSS escaping, text sanitization |
| Database isolation | SQLite file stored outside web root; separate databases for newsletters and content inventory |
| API security | Bearer token authentication with hashed tokens, per-token rate limiting, read-only query execution |
| Email | CHES (Common Hosted Email Service) — government-operated, no third-party email services |
| Demographic API | Token-based authentication, TLS, queried only for active government employees |
| Data minimization | Newsletter subscriber audit auto-unsubscribes departed employees; staff audit flags inactive records |
| Static analysis | PHPStan, PHPCS, Semgrep run in CI; axe-core WCAG 2.1 AA accessibility audit |
| Automated testing | 502 unit/integration tests with CI enforcement |

---

## 6. Data Residency

All data remains on BC Government infrastructure:

- **Application and database**: Kepler.dmz server (BC Government data centre)
- **Source code**: GitHub (BC Government organization — `PSA-Corporate-Learning-Branch`)
- **Email delivery**: CHES (BC Government Common Hosted Email Service)
- **Demographic API**: PSA Analytics API (BC Government internal)
- **No data leaves Canada or government infrastructure**

---

## 7. Retention and Disposal

| Data | Retention | Disposal |
|------|-----------|----------|
| Staff records | Active while employed; flagged when departed | Flagged via audit, not deleted — required for historical course team records |
| Audit log | Indefinite | Required for accountability under FOIPPA |
| Newsletter subscriptions | Until unsubscribed or auto-unsubscribed by audit | Subscription record removed; email address not retained after unsubscription |
| Learner enrollments (planned) | Per ELM retention schedule | Follows system of record (ELM) retention |
| Email queue | Transient — sent emails purged after delivery | Failed emails retained for retry then purged |
| Course/class data | Operational records — retained for reporting | Per BCPSA records retention schedule |

---

## 8. Recommendation

The scope of LSApp has expanded substantially since the 2019 PIA. The application now stores and processes employee personal information (business contact details, employment data, profile images) and will soon track learner enrollment and completion data for thousands of BCPS employees.

**A PIA Update should be submitted to PCT** covering:
1. The staff directory and demographic API integration (already in production)
2. The newsletter subscriber management and audit (already in production)
3. The planned learner enrollment and completion tracking (before deployment)

The data remains Protected A (business contact information for government employees performing their duties). The risk profile is low — all data stays on government infrastructure, authentication is via IDIR, and comprehensive audit trails are in place.
