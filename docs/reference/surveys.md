# Course Surveys

The surveys sub-app (`surveys/`) manages course evaluation surveys connected to the BC Government's CHEFS form system (submit.digital.gov.bc.ca). It stores survey configurations and responses in a separate SQLite database (`surveys.db`).

## How It Works

1. **Courses reference CHEFS forms** via the `CHEFSFormID` field on the `courses` table
2. **Surveys are discovered** by scanning courses for CHEFS form IDs (legacy import or manual creation)
3. **Admin configures** the survey: sets the CHEFS form secret (encrypted at rest) and activates it
4. **Sync fetches** form metadata (name, description, questions) and responses from the CHEFS API
5. **Reports display** aggregated results with pie charts and text response listings
6. **CSV export** provides filtered response data with formula injection protection

## Pages

| Page | Access | Description |
|------|--------|-------------|
| `surveys/index.php` | Any user | Survey listing with response counts, status badges, course links |
| `surveys/edit.php` | Admin | View/edit survey config, question table, sync button |
| `surveys/update.php` | Admin | POST handler for saving status and form secret changes |
| `surveys/report.php` | Any user | Response reports with Chart.js pie charts, progress bars, text responses. Filterable by class code and date range |
| `surveys/export-csv.php` | Admin | CSV export with formula injection prevention (prefixes `=+-@` cells with tab) |
| `surveys/sync.php` | Admin | POST handler that fetches form metadata and responses from CHEFS API |

## Database

Stored in `storage/surveys.db` (separate from main database).

**Why separate:** The main database has audit triggers on every table. Bulk-inserting hundreds of survey responses would fire triggers for each row, bloating the audit log with noise and holding write locks that could block other users.

### Tables

**`surveys`** — One row per CHEFS form. Stores form ID, name, status, encrypted secret, published version, and question mapping (JSON).

**`responses`** — Individual survey submissions. Deduplication via `UNIQUE(survey_id, submission_id)` so re-syncing is safe. Key fields (`class_code`, `course_code`, `submitted_at`) are extracted for SQL filtering; the full response is stored as JSON in `response_json`.

**`sync_runs`** — Audit trail of sync operations (who triggered, when, how many responses added/total, success/failure).

### Migration

```bash
php tools/migrate_surveys.php              # Create schema
php tools/import_surveys_legacy.php        # Import from legacy JSON files
php tools/import_surveys_legacy.php --skip-secrets  # Import without re-encrypting secrets
```

The import script reads `legacy-data/surveys/config.json` and per-form response JSON files. Secrets can be re-encrypted from legacy OpenSSL (AES-256-GCM) to lsapp5000's libsodium by providing both `CHEFS_ENCRYPTION_KEY` and `LSAPP_ENCRYPTION_KEY` environment variables.

## CHEFS API Integration

The sync process calls two CHEFS API endpoints:

1. **Form metadata**: `GET /app/api/v1/forms/{formId}` — returns name, description, published versions
2. **Version schema**: `GET /app/api/v1/forms/{formId}/versions/{versionId}` — returns question definitions
3. **Response export**: `GET /app/api/v1/forms/{formId}/export?format=json&type=submissions` — returns all submissions

Authentication is HTTP Basic with `formId:formSecret` (base64 encoded). The form secret is stored encrypted in the `surveys` table using lsapp5000's libsodium encryption (`encryptValue()`/`decryptValue()`).

A 60-second rate limit prevents rapid consecutive syncs.

## Course Integration

Courses with a `CHEFSFormID` value show a "Survey Report" button in the sidebar on `course.php`, linking directly to the survey's report page.

## Question Types

The recursive question parser (`extractQuestions()` in `sync.php`) handles:

- **radio** — Multiple choice with predefined options → pie charts
- **text/textfield/textarea** — Free text → collapsible response lists
- **simpleselectadvanced/select** — Dropdown select → pie charts

Questions are stored as a JSON mapping in `surveys.questions_json`, keyed by the CHEFS question key with label, input type, and option values.

## Configuration

In `includes/config.php`:
```php
SURVEYS_DB_PATH  // Default: STORAGE_DIR . 'surveys.db'
```

DB connection helper: `includes/surveys_db.php` — call `getSurveysDb()` for a PDO connection.
