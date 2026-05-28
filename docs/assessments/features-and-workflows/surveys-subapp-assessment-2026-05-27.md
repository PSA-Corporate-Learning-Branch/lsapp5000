# Surveys Sub-App Assessment

Date: 2026-05-27

## Executive Summary

The surveys sub-app is a functional, self-contained system for syncing CHEFS form responses into LSApp and presenting aggregate reports. It covers the basics well: encrypted secret storage, idempotent sync, chart-based reporting, CSV export, and an inline survey tab on course pages.

However, the current data model enforces a **1-to-1 relationship between courses and surveys** (a single `chefs_form_id` column on the `courses` table). This prevents the three main future-state requirements: multiple surveys per course, standalone surveys not tied to courses, and consistent navigation from class offerings through to survey results.

The path forward is a junction table (`course_surveys`), incremental sync via the CHEFS `minDate` parameter, and automated scheduling — all built on infrastructure that already exists in LSApp.

## Scope of Review

This assessment is based on:

- Full inspection of the `surveys/` sub-app (all PHP files)
- Database schema review (`surveys.db`: `surveys`, `responses`, `sync_runs` tables)
- Course-side integration in `course.php` and `database/schema.sql`
- CHEFS API sync logic in `surveys/sync.php`
- CLI tools: `tools/migrate_surveys.php`, `tools/import_surveys_legacy.php`
- Connection wrapper: `includes/surveys_db.php`, `includes/secondary_db.php`

## Current State

### Data Model

The surveys system uses a **separate SQLite database** (`surveys.db`) to avoid audit trigger overhead and write-lock contention with the main database.

| Table | Purpose |
|-------|---------|
| `surveys` | Form metadata: CHEFS form ID, name, encrypted API secret, published version, extracted question schema, sync timestamps |
| `responses` | Individual submissions: full `response_json` blob, extracted `class_code`/`course_code`, `UNIQUE(survey_id, submission_id)` |
| `sync_runs` | Sync audit log: start/end times, response counts, status, errors, triggering user |

**Course linkage** is a single `chefs_form_id TEXT` column on the `courses` table in the main database. `course.php` looks up `surveys.form_id` matching this value to render the survey tab.

### Response JSON Structure

Each `response_json` blob contains the complete CHEFS submission, including a `form` envelope with respondent identity:

```json
{
  "form": {
    "submissionId": "a6b0b56a-cf06-4719-bbe7-ecb4f8eaca6b",
    "confirmationId": "A6B0B56A",
    "formName": "FM 210: Governance in Practice (Virtual) Course Survey",
    "version": 2,
    "createdAt": "2026-02-03T23:36:09.870Z",
    "fullName": "Moore, Tamara FIN:EX",
    "username": "TAMOORE",
    "email": "tamara.moore@gov.bc.ca",
    "submittedAt": "2026-02-03T23:36:09.874Z"
  },
  "classCode": "ITEM-1400-20",
  "courseCode": "ITEM-1400",
  "iWouldRecommendThisCourseToAColleague1": "agree",
  "iFeelConfidentInApplyingWhatILearnedToMyJob": "stronglyAgree",
  "whatWorkedWellInTheCourse": "The course was very interactive..."
}
```

**Email is captured.** Each respondent's full name, IDIR username, and `@gov.bc.ca` email are preserved inside `response_json.form`. They are not currently denormalized into their own columns on the `responses` table.

### Sync Mechanism

Sync is **manual and full-pull**: an admin clicks "Sync Responses" on the survey edit page, which calls the CHEFS export endpoint with no date filter. All submissions are fetched and inserted with `INSERT OR IGNORE` (deduplication via the `UNIQUE(survey_id, submission_id)` constraint).

The sync runs in two stages:

1. **Metadata sync**: `GET /app/api/v1/forms/{formId}` — updates name, description, detects published version changes, extracts question schema from the version's form components.
2. **Response sync**: `GET /app/api/v1/forms/{formId}/export?format=json&type=submissions` — fetches all submissions, inserts new ones.

Rate-limited to one sync per 60 seconds per survey. Errors are logged in `sync_runs`.

### Feature Set

| Feature | Status |
|---------|--------|
| Survey listing with stats | Done |
| Admin configuration (status, secret management) | Done |
| Manual sync from CHEFS API | Done |
| Response reporting with Chart.js charts | Done |
| Filter by class code and date range | Done |
| CSV export with formula-injection protection | Done |
| Inline survey tab on course pages | Done |
| Sync audit logging | Done |
| Automated scheduled sync | Not implemented |
| Incremental sync (minDate) | Not implemented |
| Multiple surveys per course | Not supported by schema |
| Standalone survey navigation | Minimal (only via `surveys/index.php`) |
| Survey link/badge on class pages | Not implemented |

## Colleague's Questions — Addressed

### Is email in the `response_json` field?

**Yes.** Every CHEFS submission includes `form.email`, `form.fullName`, and `form.username`. Respondent identity is fully captured in the stored JSON. It is not currently surfaced in the report UI or denormalized into columns, but it is available for any future reporting or ETL use.

### Incremental sync with `minDate`

The current full-pull approach is safe (the unique constraint prevents duplicates) but wasteful at scale. The `last_responses_synced_at` timestamp is already tracked per survey — it just isn't used as a filter parameter yet.

The recommended approach:

1. Pass `last_responses_synced_at` as a `minDate` preference to the CHEFS export endpoint, pulling only new submissions since the last successful sync.
2. Keep the `UNIQUE(survey_id, submission_id)` constraint as a safety net for boundary overlap.
3. Add automated sync via the existing scheduler (see "Automated Sync" below).

### ETL to data warehouse

The stored data is **close to ETL-ready** with some transformation needs:

**Can go as-is:**
- The `responses` table relational columns (`submission_id`, `class_code`, `course_code`, `submitted_at`) are clean structured data.
- The `form` envelope (name, email, IDIR) is consistent across all submissions.

**Needs transformation:**
- Question keys are camelCase identifiers auto-generated by CHEFS (e.g., `iWouldRecommendThisCourseToAColleague1`). A mapping layer using `questions_json` would produce human-readable column headers.
- Likert-scale values are stored as strings (`"stronglyAgree"`, `"agree"`) rather than numeric scores. The warehouse may want a numeric encoding.
- Different surveys have different question schemas, so a generic JSON-to-columns flattener (driven by `questions_json` as the schema definition) would be the core ETL step.

**Recommendation:** Extract the flattening logic already in `surveys/export-csv.php` into a reusable service function in `includes/surveys_service.php`. This would serve both the existing CSV export UI and any future warehouse ETL pipeline.

### What questions do we want to ask of the data?

Based on the current schema and question types (Likert scales, text feedback, class/course codes), the natural analytical questions are:

- **Per-class**: How did a specific offering score? *(already supported via `class_code` filter)*
- **Per-course over time**: Are satisfaction scores trending up/down across offerings?
- **Cross-course comparison**: Which courses score highest on "intent to apply" or "recommend to a colleague"?
- **Text analysis**: What themes appear in open-ended feedback?
- **Respondent tracking**: Did the same person respond to both a post-course and a 6-month follow-up? *(possible via `form.email`/`form.username` in `response_json`)*
- **Response rates**: What percentage of class enrollees completed the survey? *(requires joining against enrollments/completions data in the main database)*

## Future State Requirements

### 1. Multiple surveys per course

**Problem**: The current model stores a single `chefs_form_id` on the `courses` table — one course, one survey. Pilot evaluations, post-course surveys, and 6-month follow-ups all need to coexist.

**Solution**: Replace the direct column with a junction table:

```sql
CREATE TABLE course_surveys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    course_id TEXT NOT NULL,
    survey_id INTEGER NOT NULL,
    purpose TEXT NOT NULL DEFAULT '',
    display_order INTEGER DEFAULT 0,
    UNIQUE(course_id, survey_id)
);
```

This table belongs in `surveys.db` (since it references `surveys.id` and the course ID is a denormalized text key, consistent with how `responses.course_code` already works).

Drop `courses.chefs_form_id` from the main database schema. Drop `surveys.course_id` from the surveys schema. The survey tab on `course.php` would query `course_surveys` and list all associated surveys with their purpose labels, each expandable into its own report section.

The `purpose` column provides semantic labeling:

| Purpose | Use case |
|---------|----------|
| `post-course` | Standard end-of-course evaluation |
| `pilot` | Pilot offering evaluation |
| `6-month-followup` | Delayed impact assessment |
| `mid-course` | Mid-point check-in for longer programs |

### 2. Standalone surveys (not course-linked)

The database schema doesn't require a course association — `surveys.course_id` is nullable, and nothing in the `responses` table enforces it. However, there is currently **no UI to create or configure a survey without a course association**. The only entry point for adding a survey is the `chefs_form_id` field on the course edit form, which inherently ties the survey to that course. A standalone survey would need to be inserted directly into the database.

So the gap is not just navigational — it requires building a creation/configuration flow for surveys that exist independently of courses:

- A "New Survey" form on `surveys/index.php` (or a dedicated `surveys/create.php`) that accepts a CHEFS form ID and secret without requiring a course association.
- A filter on `surveys/index.php` to toggle between "Course surveys", "Standalone surveys", and "All".
- A card or link from the main dashboard for standalone survey results (similar to how other sub-apps are surfaced).
- Optionally, include standalone surveys in global search results via FTS.

### 3. Navigation: class offering → course → survey results

The user journey should flow naturally at each level:

```
class.php (a specific offering)
  → Survey response count badge visible on the page
  → Click through to survey report, pre-filtered to that class_code

course.php (the parent course)
  → Survey tab lists all associated surveys (via course_surveys junction)
  → Each survey shows aggregate results across all offerings
  → Can drill down by class_code within each survey

surveys/index.php (all surveys)
  → Includes standalone surveys not tied to any course
  → Each links to its report page
```

The `class_code` and `course_code` fields already extracted into `responses` columns make this drill-down technically possible. The work is primarily UI: adding a survey presence indicator to `class.php` and refactoring the `course.php` survey tab to iterate over multiple surveys.

## Recommended Implementation

### Automated Sync

Register a scheduled task using the existing scheduler infrastructure:

1. Create `tools/sync_surveys_cron.php` — iterates all active surveys, calls the same sync logic currently in `surveys/sync.php`.
2. Add a seed row to `scheduled_tasks` in `database/schema.sql` and `tests/setup.sql`.
3. Register in the `TASK_REGISTRY` array in `includes/scheduler.php`.

This avoids manual sync clicks and keeps response data current without admin intervention.

### Denormalize Respondent Identity (optional)

Add `respondent_email`, `respondent_name`, and `respondent_idir` columns to the `responses` table. Populate from `response_json.form` during sync. This simplifies reporting queries and makes respondent tracking (e.g., matching post-course and follow-up responses from the same person) possible without JSON parsing.

### Service Layer

Create `includes/surveys_service.php` following the existing service pattern:

| Function | Purpose |
|----------|---------|
| `getSurveysForCourse(PDO $surveyDb, string $courseId)` | Query junction table, return all surveys for a course |
| `flattenResponses(array $responses, array $questionsJson)` | Generic JSON-to-tabular flattener for export/ETL |
| `getResponseSummary(PDO $surveyDb, int $surveyId, ?string $classCode)` | Compiled stats for report rendering (extract from `course.php` inline logic) |

## Work Estimate

| Change | Scope | Effort |
|--------|-------|--------|
| Junction table (`course_surveys`) replacing `chefs_form_id` | Schema migration, update `course.php` survey tab, `course_edit.php` form, `sync.php` | Medium |
| Incremental sync with `minDate` | Modify `sync.php` API call, pass `last_responses_synced_at` | Small |
| Automated scheduled sync | New `tools/sync_surveys_cron.php`, scheduler registration | Small |
| Survey badge/link on `class.php` | UI addition, query against responses by `class_code` | Small |
| Multi-survey tab on `course.php` | Refactor inline report to loop over associated surveys | Medium |
| Standalone survey navigation improvements | Filter on `surveys/index.php`, dashboard card | Small |
| Service layer extraction | Move logic from `course.php` and `export-csv.php` into `includes/surveys_service.php` | Small |
| Denormalize respondent identity | Add columns to `responses`, populate during sync | Small (optional) |
