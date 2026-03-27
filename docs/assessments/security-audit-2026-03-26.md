# Security Audit Report

**Date:** 2026-03-26
**Scope:** Full application including new API layer, profile images, and dashboard features
**Overall Risk:** MEDIUM (before fixes) -> LOW (after critical fixes)

## Executive Summary

The application demonstrates strong foundational security: prepared statements everywhere, timing-safe CSRF validation, libsodium encryption, session hardening, and comprehensive audit logging. However, the addition of 22 API endpoints and file upload features introduces several issues that need attention. Five critical findings, three high, and several medium/low.

---

## Critical Findings

### C1. SQL Injection via Dynamic Field Names in API Update Endpoints

**Severity:** CRITICAL
**Files:** `api/courses.php`, `api/development-partners.php`, `api/classes.php`, `api/resource-reviews.php`

Some API update endpoints iterate over the JSON request body and use field names directly in SQL:

```php
foreach ($body as $field => $val) {
    $sets[] = "$field = :$field";  // field name is user-controlled
}
```

An attacker could submit `{"Status'; DROP TABLE courses; --": "value"}` to inject SQL via the column name.

**Fix:** All update endpoints must use an explicit allowlist of permitted field names. Several endpoints already do this correctly (people.php, venues.php, teams.php). The pattern to follow:

```php
$allowed = ['CourseName', 'Status', 'Method', ...];
foreach ($body as $field => $val) {
    if (!in_array($field, $allowed, true)) continue;
    ...
}
```

**Status:** Must fix before production.

### C2. Missing Security Headers on API Responses

**Severity:** CRITICAL
**File:** `api/bootstrap.php`

API responses only set `Content-Type: application/json`. The security headers set in `includes/auth.php` (CSP, X-Frame-Options, X-Content-Type-Options, Referrer-Policy, Permissions-Policy) are not applied to API endpoints.

**Fix:** Add to `api/bootstrap.php` after the Content-Type header:

```php
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
```

### C3. Database Foreign Keys Not Enabled on Main Connection

**Severity:** CRITICAL
**File:** `includes/db_connection.php`

The main database connection does not call `PRAGMA foreign_keys = ON`. The newsletter and learning inventory databases do. Without this, referential integrity is not enforced and orphaned records can be created.

**Fix:** Add immediately after PDO construction:

```php
$db->exec('PRAGMA foreign_keys = ON');
```

### C4. Hardcoded Encryption Key in dev_router.php

**Severity:** CRITICAL
**File:** `dev_router.php` line 22-25

A default encryption key is hardcoded: `viU7KbDH08d6cuvtN9ZW7xcxk8ETjE53BzwbZOgY0Cw=`. This key is in version control. All encrypted settings (CHES credentials, demographic API token) encrypted with this key are compromised if the repo is ever shared.

**Fix:** Remove the hardcoded key. Require it via environment variable or `.env` file. Fail loudly if missing instead of silently using a known key.

### C5. Database Files Potentially Web-Accessible

**Severity:** CRITICAL
**File:** `includes/config.php`

Storage directory defaults to `./storage/` within the web root. SQLite database files could be downloaded directly via HTTP (`GET /storage/course_management.db`). The docs say storage should be outside the web root in production, but this is not enforced.

**Fix:** In production, storage must be outside the web root. Add a fallback `.htaccess` or IIS `web.config` in the storage directory to deny direct access to `.db` files.

---

## High Findings

### H1. Rate Limiting Race Condition

**Severity:** HIGH
**File:** `api/bootstrap.php` lines 148-180

The rate limiting check and increment are not atomic. Concurrent requests can all read the same count, pass the check, and then all increment — bypassing the limit.

**Fix:** Use `BEGIN IMMEDIATE` transaction to serialize the read-check-increment:

```php
$db->exec('BEGIN IMMEDIATE');
// check + increment inside transaction
$db->exec('COMMIT');
```

### H2. CSP Allows unsafe-inline for Scripts

**Severity:** HIGH
**File:** `includes/auth.php` line 33

The Content-Security-Policy includes `script-src 'self' 'unsafe-inline'` which significantly weakens XSS protection. This exists because the app has inline scripts for theme detection, CSRF token setup, and Bootstrap tooltip init.

**Fix (phased):** Phase 1 — use nonces for inline scripts. Phase 2 — move inline scripts to external files.

### H3. No HSTS Header

**Severity:** HIGH
**File:** `includes/auth.php`

Strict-Transport-Security is not set. If the application is accessed over HTTPS (which it should be for government intranet), HSTS should be enabled to prevent protocol downgrade attacks.

**Fix:** Add when HTTPS is confirmed:

```php
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
```

---

## Medium Findings

### M1. No Session Idle Timeout

**Severity:** MEDIUM
**File:** `includes/auth.php`

Session lifetime is `0` (expires on browser close) but there is no idle timeout. A session on a shared computer remains valid indefinitely as long as the browser is open.

**Fix:** Track last activity and expire after 30 minutes of inactivity.

### M2. WAL Journal Mode Not Set on Main Database

**Severity:** MEDIUM
**File:** `includes/db_connection.php`

The newsletter and learning inventory databases use WAL mode for better concurrency. The main database uses the default DELETE journal mode, which can cause lock contention under API load.

**Fix:** Add `$db->exec('PRAGMA journal_mode = WAL');` to the main connection.

### M3. Audit Log May Expose Sensitive Field Changes

**Severity:** MEDIUM
**File:** `api/audit-log.php`

The audit log API returns raw `changes_json` and `context_json` which could contain sensitive data (encrypted setting names, API token hashes). No field-level masking is applied before returning.

**Fix:** Mask sensitive entity types or fields in audit log API responses.

### M4. FTS5 MATCH Syntax Abuse

**Severity:** MEDIUM
**File:** `api/courses.php`, `api/search.php`

FTS5 MATCH accepts special syntax (wildcards, boolean operators, column filters) that could be used to craft expensive queries or probe the index structure. The search input is parameterized (no SQL injection) but FTS5 syntax is passed through.

**Fix:** Wrap FTS5 queries in try/catch (already done in search.php) and add input sanitization to strip FTS5 operators if not desired.

---

## Low Findings

### L1. Profile Image GD Memory Exhaustion

**Severity:** LOW
**File:** `person_edit.php`

A crafted image with extreme dimensions but small file size could cause GD to allocate excessive memory during `imagecreatefromjpeg()`. The 5MB file size limit helps but doesn't prevent this entirely.

**Fix:** Check image dimensions before processing: reject images wider or taller than 10,000px.

### L2. No CORS Headers on API

**Severity:** LOW
**File:** `api/bootstrap.php`

No CORS headers are set. This is correct for an internal API (prevents cross-origin abuse) but should be documented as intentional. If external consumption is ever needed, CORS must be explicitly configured.

### L3. Encrypted Setting Length Leaked

**Severity:** LOW
**File:** `api/settings.php`

The settings API masks encrypted values as `********` but some implementations return `decrypted_length`, leaking the length of the encrypted value.

---

## Positive Findings

The following security controls are properly implemented:

| Control | Implementation | Assessment |
|---------|---------------|------------|
| **SQL Injection** | Prepared statements with bound parameters everywhere | Excellent |
| **CSRF Protection** | Per-session token, `hash_equals()` timing-safe comparison, exempt for Bearer tokens | Excellent |
| **Authentication** | Dual-mode (REMOTE_USER + Bearer token), session hardening | Good |
| **Encryption** | libsodium XSalsa20-Poly1305 with proper nonce handling | Excellent |
| **File Upload** | finfo MIME validation, GD reprocessing, path traversal prevention via realpath | Excellent |
| **Session Cookies** | httponly, secure (when HTTPS), samesite=Lax | Good |
| **Token Storage** | SHA-256 hashed, plaintext shown once only | Good |
| **Audit Trail** | Automatic SQLite triggers on all business tables | Excellent |
| **Output Encoding** | htmlspecialchars() used consistently (1244 instances found) | Excellent |
| **Path Traversal** | Regex whitelist + realpath + directory containment check | Excellent |
| **Rate Limiting** | Sliding window per token with Retry-After header | Good (race condition aside) |

---

## Remediation Priority

| Priority | Finding | Effort |
|----------|---------|--------|
| **Immediate** | C1: SQL injection in API update endpoints | Low — add allowlists |
| **Immediate** | C2: Security headers on API | Low — add 4 header lines |
| **Immediate** | C3: Foreign keys on main DB | Low — add 1 PRAGMA line |
| **Immediate** | C4: Remove hardcoded encryption key | Low — env var requirement |
| **Immediate** | C5: Protect database files | Medium — server config |
| **This sprint** | H1: Rate limit atomicity | Low — wrap in transaction |
| **This sprint** | H3: Add HSTS header | Low — 1 line |
| **This sprint** | M2: WAL journal mode | Low — 1 PRAGMA line |
| **Next sprint** | H2: CSP nonces for inline scripts | Medium — refactor |
| **Next sprint** | M1: Session idle timeout | Low — add tracking |
| **Next sprint** | M3: Audit log field masking | Medium |
| **Backlog** | L1: Image dimension check | Low |
