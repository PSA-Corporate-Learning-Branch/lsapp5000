# Survey Sub-App Migration Guide

This guide walks through migrating the survey sub-app from the legacy LSApp to lsapp5000 (Kepler). It explains every decision and security fix so you understand the *why*, not just the *what*.

## What the Survey App Does

The survey sub-app manages course evaluation surveys connected to BC Government's CHEFS form system. It:
- Discovers surveys from courses that have CHEFS form IDs
- Syncs form metadata and questions from the CHEFS API
- Fetches survey responses from CHEFS
- Displays reports with pie charts and text response listings
- Exports filtered results to CSV

## Key Decision: Separate Database

**We're using a separate SQLite database (`surveys.db`), not the main `course_management.db`.**

Why:
- The main database has audit triggers on every table that fire on every INSERT, UPDATE, and DELETE. When you sync 200+ responses from CHEFS, each insert would fire a trigger and write an audit log row. That's noise nobody reads and slows down the sync.
- SQLite allows only one writer at a time per database file. A sync operation holding a write lock on the main DB would block anyone editing courses or classes.
- This is the same pattern used by `content_inventory.db` (external filesystem scan data) and `newsletters.db` (email queue) -- external bulk data gets its own file.

The connection to courses is maintained at the application level (query the `course_id` against the main DB when you need the course name), not via foreign keys.

## New File Structure

```
surveys/
    index.php              -- Survey listing dashboard
    edit.php               -- View/edit survey configuration (admin)
    update.php             -- POST handler for saving edits (admin)
    report.php             -- Response reports with charts and filters
    export-csv.php         -- CSV export (extracted from report.php)
    sync.php               -- Sync form metadata + fetch responses (admin)
includes/
    surveys_db.php         -- DB connection helper
tools/
    migrate_surveys.php    -- Creates surveys.db schema
    import_surveys_legacy.php  -- One-time import from JSON files
assets/vendor/chartjs/
    chart.umd.min.js       -- Chart.js vendored locally
```

## File Mapping: Old to New

| Legacy File | New File | What Changed |
|---|---|---|
| `survey/functions.php` | `includes/surveys_db.php` | Helper functions become database queries. `AlertManager` becomes session flash messages. `verifyFormID()` stays. |
| `survey/index.php` | `surveys/index.php` | Queries `surveys` table instead of JSON. Uses lsapp5000 header/footer. |
| `survey/edit.php` | `surveys/edit.php` | Same layout. Adds CSRF. Escapes all output. Admin-only. |
| `survey/update.php` | `surveys/update.php` | Adds CSRF validation. Uses libsodium encryption instead of OpenSSL. |
| `survey/report.php` | `surveys/report.php` + `surveys/export-csv.php` | CSV export split out. Chart.js vendored. All output escaped. |
| `survey/evaluation-sync.php` + `survey/get-responses.php` | `surveys/sync.php` | Combined into one file. Writes to DB instead of JSON files. |
| `survey/course-form-sync.php` | `tools/sync_surveys_cron.php` | Becomes a CLI tool, not a web page. |

## Database Schema

```sql
CREATE TABLE surveys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    form_id TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    slug TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'pending'
        CHECK(status IN ('pending', 'active', 'inactive')),
    course_id TEXT,
    form_secret_encrypted TEXT,
    published_version INTEGER,
    published_version_id TEXT,
    questions_json TEXT,
    last_chefs_updated_at TEXT,
    last_responses_synced_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);

CREATE TABLE responses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    survey_id INTEGER NOT NULL REFERENCES surveys(id) ON DELETE CASCADE,
    submission_id TEXT NOT NULL,
    confirmation_id TEXT,
    class_code TEXT,
    course_code TEXT,
    submitted_at TEXT NOT NULL,
    response_json TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE(survey_id, submission_id)
);

CREATE INDEX idx_responses_survey ON responses(survey_id);
CREATE INDEX idx_responses_class ON responses(class_code);
CREATE INDEX idx_responses_submitted ON responses(submitted_at);

CREATE TABLE sync_runs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    survey_id INTEGER REFERENCES surveys(id),
    sync_type TEXT NOT NULL DEFAULT 'manual',
    started_at TEXT NOT NULL DEFAULT (datetime('now')),
    completed_at TEXT,
    responses_added INTEGER DEFAULT 0,
    responses_total INTEGER DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'running',
    error_message TEXT,
    triggered_by TEXT
);
```

### Why these design choices

**`questions_json` as a TEXT column:** The question structure is complex and nested (labels, types, option values). You always read/write the whole thing at once. Normalizing into separate tables would triple the code for no practical benefit. Use `json_encode()`/`json_decode()`.

**`response_json` stores the full response:** Every survey has different questions, so you can't create typed columns. The class_code, course_code, and submitted_at are extracted into their own columns because you need to filter and sort on them in SQL.

**`UNIQUE(survey_id, submission_id)`:** When you re-sync, CHEFS returns ALL submissions, not just new ones. With `INSERT OR IGNORE`, duplicates are silently skipped. This makes re-syncing safe and idempotent.

**No audit triggers:** This is a separate database. The `sync_runs` table provides an audit trail of who synced what and when, which is more useful than row-level change logging for external data.

## Security Fixes

### 1. Path Traversal -- CRITICAL

**The problem in the legacy code:**
```php
// report.php line 415
if (file_exists("../data/surveys/{$form_id}.json")) {
```
The `$form_id` comes from `$_GET['formId']` with no sanitization. Someone could send `formId=../../../../etc/passwd` and the code would try to read files outside the surveys directory.

**Why this is fixed automatically:** Moving to a database eliminates this entirely. Form IDs become database lookup keys, not filenames. No file path is ever built from user input. The database query simply returns no rows for an invalid ID.

### 2. No CSRF Protection -- CRITICAL

**The problem:** `update.php` and `get-responses.php` accept POST requests without any token that proves the request came from your page. A malicious website could submit a hidden form that hits your endpoint while you're logged in.

**The fix:** Every form includes `<?= csrfField() ?>`. Every POST handler calls `requireCSRFToken()` at the top. Look at any form in `course-changes/` for examples of the pattern.

### 3. XSS in Report Output -- HIGH

**The problem:**
```php
// report.php line 370
$html .= '<li class="list-group-item">' . $response . '</li>';
```
Survey responses come from external users. If someone submits `<script>alert('hacked')</script>` as a response, that JavaScript runs in the browser of anyone viewing the report.

**The fix:** Every piece of dynamic content in HTML goes through `htmlspecialchars()`:
```php
$html .= '<li class="list-group-item">' . htmlspecialchars($response) . '</li>';
```
This applies to: response text, question labels, option names, survey names, class codes, and any filter values shown back on the page.

### 4. CSV Injection -- MEDIUM

**The problem:**
```php
// report.php line 499
fputcsv($output_file, [$index + 1, $response]);
```
If a response starts with `=`, `+`, `-`, or `@`, Excel treats it as a formula. A malicious respondent could submit `=CMD|'/C calc'!A0` and when someone exports and opens the CSV, it executes.

**The fix:** Prefix user-supplied values with a tab character if they start with a dangerous character:
```php
function csvSafe(string $value): string {
    if (preg_match('/^[=+\-@\t\r]/', $value)) {
        return "\t" . $value;
    }
    return $value;
}
```

### 5. CDN JavaScript Loading

**The problem:** Loading Chart.js from `cdn.jsdelivr.net` means trusting that CDN. If it's compromised, every user viewing a report gets the attacker's JavaScript. Also, lsapp5000's Content Security Policy blocks external script sources.

**The fix:** Download Chart.js to `assets/vendor/chartjs/chart.umd.min.js`. Reference it locally. This matches how Bootstrap, htmx, EasyMDE, and Mermaid are already vendored.

### 6. Auth Check Timing

**The problem:** Legacy code loads data and makes API calls before checking if the user is authorized. The page just hides the HTML output for unauthorized users, but the server work still happens.

**The fix:** `requireAuth()` or `requireAuth(1)` goes at the very top of every file, before any data loading. It exits immediately if unauthorized.

Recommended access levels:
- `requireAuth()` (any user) for `index.php` and `report.php`
- `requireAuth(1)` (admin) for `edit.php`, `update.php`, `sync.php`, `export-csv.php`

### 7. Encryption Upgrade

**The problem:** The legacy app uses OpenSSL AES-256-GCM via a custom `EncryptionHelper` class. lsapp5000 uses libsodium via `encryptValue()`/`decryptValue()` in `app_settings.php`.

**The fix:** During the one-time import, decrypt each secret with the legacy method and re-encrypt with libsodium. After migration, all new secrets use `encryptValue()`. One encryption system, one key.

## What Stays the Same

These parts of your code should remain recognizable:

- **CHEFS API integration** -- The `syncForm()`, `getVersion()`, `processVersionQuestions()` functions work correctly. The recursive question parser is good. The API endpoints, Basic auth, and response format don't change. Only the storage destination changes (DB instead of JSON).
- **Report filtering** -- `filterResponsesByClass()` and `filterResponsesByDate()` become SQL WHERE clauses, but the concept is identical.
- **Chart.js pie charts** -- The `createChartForRadio()` output stays the same visually. Just add `htmlspecialchars()` to labels.
- **Text response display** -- The `<details>` toggle pattern stays.
- **Report sidebar filter** -- Class code radios and date inputs stay the same.
- **Progress bars** -- The percent-bar display stays the same.
- **Survey card layout** -- The card-per-survey on the index page stays.
- **Edit page sections** -- Same grouped form layout.
- **Status badges** -- Active = green, pending/inactive = gray.
- **Rate limiting** -- The 60-second sync cooldown stays, just checks the DB timestamp.
- **`verifyFormID()`** -- Your UUID regex validator is correct and stays as-is.

## Migration Steps

### 1. Add config constant
In `includes/config.php`, add `SURVEYS_DB_PATH` following the existing pattern.

### 2. Create DB connection helper
Copy `includes/content_inventory_db.php` as `includes/surveys_db.php`. Function: `getSurveysDb()`.

### 3. Run schema migration
Create `tools/migrate_surveys.php` following `tools/migrate_learning_inventory.php` pattern. Run it.

### 4. Import legacy data
Create `tools/import_surveys_legacy.php`:
- Read `legacy-data/surveys/config.json`
- For each survey: decrypt secret with legacy OpenSSL, re-encrypt with libsodium, insert into `surveys` table
- For each `{formId}.json` response file: parse, extract fields, insert into `responses` with `INSERT OR IGNORE`
- Both encryption keys must be available as environment variables

### 5. Vendor Chart.js
```
mkdir -p assets/vendor/chartjs
curl -o assets/vendor/chartjs/chart.umd.min.js \
  https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js
```

### 6. Build pages in order
1. `surveys/index.php` -- simplest, proves DB works
2. `surveys/edit.php` -- admin config view
3. `surveys/update.php` -- POST handler
4. `surveys/report.php` -- the big one
5. `surveys/export-csv.php` -- split from report
6. `surveys/sync.php` -- CHEFS API integration

### 7. Test
- Verify survey list shows all imported surveys
- Verify report charts match legacy reports for the same survey
- Verify sync fetches new responses
- Verify CSV export works and is safe (no formula injection)
- Verify CSRF blocks direct POST requests
- Verify non-admin users can view but not edit/sync
