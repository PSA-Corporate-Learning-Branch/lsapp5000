# ELM Learner Roster System Design

**Status:** Design Phase (pre-implementation)  
**Scope:** Persisted roster storage + Phase 1 manual upload + Phase 2 automated sync framework  
**Related Issue:** [TBD — create tracking issue]

---

## Executive Summary

Replace ad-hoc manual CSV downloads from GBC_ROSTER_EXPANDED with a persisted learner enrollment system. Phase 1 enables facilitators to upload rosters; Phase 2 (future) automates sync from ELM API. Email campaigns can target enrolled learners by class and status.

**Design constraint:** Build for multiple data sources from day 1 (manual upload, ELM direct sync, eventual KeplerLMS integration). The `source` column is load-bearing for phased rollout and future system integration.

---

## Part 1: Data Model

### Core Tables

#### `learners`
Canonical learner identity. Keyed by email (globally unique). BCPS employees may also link to `people.idir`.

```sql
CREATE TABLE learners (
  id INTEGER PRIMARY KEY,
  email TEXT NOT NULL UNIQUE,
  idir TEXT,  -- nullable; BCPS employees only; FK to people.idir
  first_name TEXT NOT NULL,
  last_name TEXT NOT NULL,
  emp_id TEXT,  -- PeopleSoft employee ID; NOT unique (contractors may reuse)
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_learners_idir ON learners(idir);
CREATE INDEX idx_learners_email ON learners(email);
```

**Notes:**
- Email is PK because GBC rosters use email as the stable identity (IDIR is optional for non-BCPS).
- `idir` may be null (contractors, external partners).
- `emp_id` is denormalized from audit snapshot (used in GBC reports); stored for historical consistency, not unique.
- No direct FK to `people` — link via `idir` when needed for person lookups (e.g., team assignment).

#### `learner_enrollments`
Per-class enrollment records. Composite key: (learner_id, class_id). Only one active enrollment per learner per class per term.

```sql
CREATE TABLE learner_enrollments (
  id INTEGER PRIMARY KEY,
  learner_id INTEGER NOT NULL,
  class_id INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'Enrolled',  -- 'Enrolled', 'Pending Approval', 'Dropped', 'Completed'
  enrollment_date DATE,
  status_changed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  
  -- Demographic snapshot at time of enrollment (denormalized from learners + ELM)
  ministry TEXT,
  job_title TEXT,
  
  -- Sync metadata
  source TEXT NOT NULL DEFAULT 'manual_upload',  -- 'manual_upload', 'elm_sync', 'keplerlms_sync'
  elm_sync_run_id INTEGER,  -- FK to sync_runs; NULL if source != 'elm_sync'
  
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  
  FOREIGN KEY (learner_id) REFERENCES learners(id) ON DELETE CASCADE,
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY (elm_sync_run_id) REFERENCES elm_sync_runs(id),
  
  UNIQUE(learner_id, class_id)
);

CREATE INDEX idx_learner_enrollments_class ON learner_enrollments(class_id);
CREATE INDEX idx_learner_enrollments_status ON learner_enrollments(status);
CREATE INDEX idx_learner_enrollments_sync_run ON learner_enrollments(elm_sync_run_id);
```

**Notes:**
- `status_changed_at` tracks last status update (for filtering "recently dropped").
- `ministry` / `job_title` are snapshots at time of enrollment upload/sync. Historical changes are audited, not stored in a separate table (see Audit Strategy below).
- **`source` is load-bearing for multi-phase rollout.** Tracks where the record originated: 
  - `manual_upload` — facilitator uploaded CSV (Phase 1)
  - `elm_sync` — from GBC_ROSTER_EXPANDED query (Phase 2)
  - `keplerlms_sync` — from KeplerLMS enrollments during merge (future). When KeplerLMS integration arrives, this bridges course-level enrollments to class-level rosters.
  - Useful for auditing "where did this enrollment come from?", tracing conflicts, and filtering by sync source.
- `elm_sync_run_id` links the enrollment to the sync event that created/updated it (for traceability and re-sync); only populated when source='elm_sync'.

#### `elm_sync_runs` (Metadata for Phase 2)
Tracks each automated sync attempt. Used to audit which learners came from which sync, detect missing learners (dropped in ELM), and re-run syncs.

```sql
CREATE TABLE elm_sync_runs (
  id INTEGER PRIMARY KEY,
  class_id INTEGER NOT NULL,
  started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME,
  status TEXT NOT NULL DEFAULT 'in_progress',  -- 'in_progress', 'success', 'failed'
  error_message TEXT,
  
  records_inserted INTEGER DEFAULT 0,
  records_updated INTEGER DEFAULT 0,
  records_unchanged INTEGER DEFAULT 0,
  records_dropped INTEGER DEFAULT 0,  -- found in DB but not in ELM response
  
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
);

CREATE INDEX idx_elm_sync_runs_class ON elm_sync_runs(class_id);
```

**Notes:**
- One row per sync attempt per class. Allows auditing "did learner X appear in ELM sync Y?"
- `records_dropped` counts learners who were enrolled last sync but absent this sync (potentially dropped in ELM).

### Audit Strategy

Audit all changes to `learner_enrollments` (status, ministry, job_title). Similar to existing `courses_people` audit model.

```sql
CREATE TRIGGER learner_enrollments_audit AFTER UPDATE ON learner_enrollments
  WHEN NEW.status IS NOT OLD.status 
    OR NEW.ministry IS NOT OLD.ministry 
    OR NEW.job_title IS NOT OLD.job_title
BEGIN
  INSERT INTO audit_log (table_name, record_id, actor_idir, action, before, after, timestamp)
  VALUES (
    'learner_enrollments',
    NEW.id,
    (SELECT idir FROM people WHERE idir = COALESCE(json_extract(current_context, '$.user_idir'), 'system')),
    'update',
    json_object(
      'status', OLD.status,
      'ministry', OLD.ministry,
      'job_title', OLD.job_title,
      'source', OLD.source
    ),
    json_object(
      'status', NEW.status,
      'ministry', NEW.ministry,
      'job_title', NEW.job_title,
      'source', NEW.source
    ),
    CURRENT_TIMESTAMP
  );
END;
```

**Audit Design:**
- Track: status changes (Enrolled → Dropped), ministry changes, job_title changes, source changes.
- Do NOT audit: learner_id or class_id changes (these are immutable; new records if re-enrollment).
- Action: `'update'` for all learner_enrollment changes, `'insert'` on first upload/sync.
- Who: `actor_idir` = current logged-in user (or 'system' if scheduler sync).

---

## Part 1b: Design Compatibility with KeplerLMS Integration

### Data Model Distinction: Course-Level vs. Class-Level

This roster system operates at a different granularity than the planned KeplerLMS integration:

| Dimension | KeplerLMS `enrollments` | Roster `learner_enrollments` |
|-----------|------------------------|------------------------------|
| Scope | Learner + *Course* (content/SCORM tracking) | Learner + *Class* (specific scheduled offering) |
| Enrollment flow | ELM → CData → KeplerLMS (course-level) | ELM → GBC_ROSTER_EXPANDED → LSApp (class instance-level) |
| Use case | Track content progress, SCORM completion | Track roster, facilitate email targeting |
| Granularity | One enrollment per learner per course | One enrollment per learner per class per term |
| Data source in Phase 2 | Not yet integrated | GBC_ROSTER_EXPANDED query (ELM direct) |

**How they coexist:** 
- KeplerLMS enrollments track *what content* learners completed (course-level, SCORM data, completion posting to ELM).
- Roster enrollments track *which class they're in* (class instance, ministry/job snapshot, email targeting).
- A learner can be enrolled in a KeplerLMS course AND appear in the roster of multiple class instances of that course (or other courses).
- The `source='keplerlms_sync'` path enables future bridging: when KeplerLMS and LSApp merge, course enrollments can be broken down to class level via cohort_sessions (class dates) and ingested into the roster system.

### Phase 1 Scope Clarification: What Gets Uploaded

**Phase 1 upload workflow targets "Enrolled" learners** — facilitators are expected to upload CSVs containing their currently enrolled learners for a specific class.

**However, the database schema stores all statuses from day 1:**
- `Enrolled` — active, eligible for email
- `Pending Approval` — not yet approved, but in the intake flow
- `Dropped` — withdrew or was removed
- `Completed` — finished (terminal status)

**Why both all statuses:**
1. **Future-proof for Phase 2:** When ELM sync arrives, it will send mixed statuses. We need the schema ready.
2. **Status transitions:** When a learner's status changes (e.g., Enrolled → Dropped in next week's upload), the DB can track the transition via audit.
3. **Email filtering:** Email targeting queries can filter by status (`WHERE status = 'Enrolled'`), so we can safely capture all statuses at upload time without sending unwanted emails.
4. **Re-enrollment:** If a learner is Dropped and then re-appears as Enrolled in a future upload, the audit trail shows both states.

**Implementation note:** Phase 1 UI/validation can optionally warn facilitators if non-Enrolled statuses are detected ("found 3 dropped learners; include them?"), but the backend accepts all valid statuses.

---

## Part 2: Phase 1 – Manual CSV Upload (Interim)

### Workflow Overview

**Entry point:** New page `/roster/upload.php` OR integrated into `class.php` detail sidebar.

**Steps:**
1. Facilitator or admin navigates to class detail → Roster tab
2. Clicks "Upload Roster CSV"
3. Selects CSV file, chooses merge strategy (upsert vs. replace)
4. System parses, validates, upserts records
5. Shows summary: "Inserted 45 learners, Updated 12, Unchanged 5"

### CSV Format

Expected header row (case-insensitive, optional if inferring from content):

```
Email,IDIR,FirstName,LastName,EmpID,EnrollmentStatus,EnrollmentDate,Ministry,JobTitle
jane.doe@gov.bc.ca,IDIR\jdoe,Jane,Doe,123456,Enrolled,2026-07-01,Ministry of Health,Manager
```

**Field mapping:**
| CSV Column | DB Column | Required | Notes |
|------------|-----------|----------|-------|
| Email | learners.email | Yes | Format validation |
| IDIR | learners.idir | No | Optional; BCPS employees only |
| FirstName | learners.first_name | Yes | Trim, sanitize |
| LastName | learners.last_name | Yes | Trim, sanitize |
| EmpID | learners.emp_id | No | Denormalized; not unique |
| EnrollmentStatus | learner_enrollments.status | Yes | Enum: Enrolled, Pending Approval, Dropped, Completed |
| EnrollmentDate | learner_enrollments.enrollment_date | No | Parse as DATE; default to upload date |
| Ministry | learner_enrollments.ministry | No | Store as snapshot |
| JobTitle | learner_enrollments.job_title | No | Store as snapshot; sanitize |

**Additional fields in CSV (optional, ignored in Phase 1):**
- `EmployeeStatus` (Active, On Hold, Left) — useful for Phase 2 filtering
- `DepartmentCode`, `ReportingManager` — future
- `CompletionDate` — only if status='Completed'

### Parsing & Validation

**Pseudo-code:**

```php
function uploadRoster(PDO $db, int $classId, array $file, string $mergeStrategy = 'upsert'): array {
  // 1. Parse CSV
  $rows = parseCsv($file['tmp_name']);
  $errors = [];
  $inserts = [];
  $updates = [];
  
  // 2. Validate each row
  foreach ($rows as $i => $row) {
    $email = trim($row['Email'] ?? '');
    $firstName = sanitizeText(trim($row['FirstName'] ?? ''));
    $lastName = sanitizeText(trim($row['LastName'] ?? ''));
    $idir = strtoupper(trim($row['IDIR'] ?? ''));
    $status = trim($row['EnrollmentStatus'] ?? '');
    $ministry = sanitizeText(trim($row['Ministry'] ?? ''));
    $jobTitle = sanitizeText(trim($row['JobTitle'] ?? ''));
    $enrollmentDate = $row['EnrollmentDate'] ?? null;
    
    // Validation
    if (!validateEmail($email)) {
      $errors[] = "Row " . ($i + 2) . ": Invalid email '$email'";
      continue;
    }
    if (empty($firstName) || empty($lastName)) {
      $errors[] = "Row " . ($i + 2) . ": Missing name";
      continue;
    }
    if (!in_array($status, ['Enrolled', 'Pending Approval', 'Dropped', 'Completed'])) {
      $errors[] = "Row " . ($i + 2) . ": Invalid status '$status'";
      continue;
    }
    
    // Try to parse enrollment date
    if ($enrollmentDate) {
      $parsed = DateTime::createFromFormat('Y-m-d', $enrollmentDate);
      if (!$parsed) $enrollmentDate = null;
    }
    $enrollmentDate ??= date('Y-m-d');
    
    // Get or create learner
    $learner = getOrCreateLearner($db, $email, $firstName, $lastName, $idir);
    if (!$learner) {
      $errors[] = "Row " . ($i + 2) . ": Failed to create learner";
      continue;
    }
    
    // Check if enrollment exists
    $existing = $db->prepare('
      SELECT id FROM learner_enrollments
      WHERE learner_id = ? AND class_id = ?
    ')->execute([$learner['id'], $classId])->fetch();
    
    if ($existing) {
      $updates[] = [
        'id' => $existing['id'],
        'learner_id' => $learner['id'],
        'status' => $status,
        'ministry' => $ministry,
        'job_title' => $jobTitle,
        'enrollment_date' => $enrollmentDate
      ];
    } else {
      $inserts[] = [
        'learner_id' => $learner['id'],
        'class_id' => $classId,
        'status' => $status,
        'ministry' => $ministry,
        'job_title' => $jobTitle,
        'enrollment_date' => $enrollmentDate,
        'source' => 'manual_upload'
      ];
    }
  }
  
  // 3. Handle merge strategy
  if ($mergeStrategy === 'replace') {
    // Delete all existing for this class, then insert all
    $db->prepare('DELETE FROM learner_enrollments WHERE class_id = ?')->execute([$classId]);
    $inserts = array_merge($inserts, $updates); // treat updates as inserts
    $updates = [];
  }
  
  // 4. Upsert
  // [Implementation in service file]
  
  return [
    'type' => empty($errors) ? 'success' : 'warning',
    'message' => sprintf(
      'Inserted %d, Updated %d, Skipped %d due to errors.',
      count($inserts), count($updates), count($errors)
    ),
    'errors' => $errors,
    'inserted' => count($inserts),
    'updated' => count($updates),
    'skipped' => count($errors)
  ];
}
```

### UI: Upload Form

**Location:** New tab on `class.php` OR standalone `/roster/upload.php`

**Form:**
```html
<div class="card">
  <div class="card-header">
    <h5>Upload Roster</h5>
  </div>
  <div class="card-body">
    <form method="post" enctype="multipart/form-data" action="/roster/upload-handle.php">
      <input type="hidden" name="class_id" value="<?= htmlspecialchars($classId) ?>">
      
      <div class="mb-3">
        <label for="roster_file" class="form-label">CSV File</label>
        <input type="file" class="form-control" id="roster_file" name="file" accept=".csv" required>
        <div class="form-text">
          Expected columns: Email, FirstName, LastName, EnrollmentStatus, (optional) Ministry, JobTitle, EnrollmentDate
        </div>
      </div>
      
      <div class="mb-3">
        <label for="merge_strategy" class="form-label">If learners already exist:</label>
        <select class="form-select" id="merge_strategy" name="merge_strategy">
          <option value="upsert" selected>Update their status / ministry / job title</option>
          <option value="replace">Replace entire roster (delete existing, import new)</option>
        </select>
      </div>
      
      <button type="submit" class="btn btn-primary">Upload</button>
    </form>
  </div>
</div>
```

**Permission guard:** Facilitator of class OR admin/super.

### Error Handling

- **Parse errors:** "Could not parse CSV (missing Email column?)"
- **Row-level errors:** Show line number + reason ("Row 5: invalid email"; "Row 12: missing status")
- **Database errors:** "Failed to insert learner X (database error)"
- **Summary:** Always show counts regardless of errors; warn if any row skipped.

### Known Unknowns (Phase 1)

1. **Can a learner be in the same class twice?** Assume no (UNIQUE constraint on (learner_id, class_id)). If re-enrollment is possible, we'd need (learner_id, class_id, attempt_number) or use enrollment_date as tiebreaker.
2. **What's "Completed" status?** Is it terminal? Do we still email Completed learners? Assume yes for now; email targeting can filter.
3. **Who can upload rosters?** Facilitator of class, or admin only? Recommend: facilitator or admin (not super-only to encourage data ownership).
4. **Phase 1 workflow scope:** Do facilitators typically upload "Enrolled only" CSVs, or will GBC_ROSTER_EXPANDED exports contain mixed statuses? If mixed, Phase 1 should accept all but default email queries to Enrolled only.

---

## Part 3: Phase 2 – Automated ELM Sync (Future Framework)

### Architecture Overview

**Polling model:**
- Scheduled task (e.g., `elm_sync`, runs nightly or every 4 hours)
- Queries GBC_ROSTER_EXPANDED via ELM API (item_code binding)
- Diffs current DB state vs. API response
- Upserts all learner_enrollments, records sync_run metadata
- Audit trail captures all changes (status, ministry, job changes)

**Idempotency:** Sync is re-runnable; same API response produces identical DB state.

### Credential Storage

**Option A (Recommended):** app_settings encrypted table

```php
// In /settings/elm-sync.php (super-only)
$settings = [
  'elm_api_url' => 'https://gbc-api.gov.bc.ca/roster/...',
  'elm_api_key' => '***',  // encrypted in app_settings
  'elm_sync_enabled' => false,
  'elm_sync_interval' => '4h'  // cron expression or interval
];

// Store in app_settings:
updateAppSetting('elm_api_url', $url);
updateAppSetting('elm_api_key', $apiKey);  // auto-encrypted by app_settings layer
```

**Option B:** Environment variables (alternative)

```bash
ELM_API_URL=...
ELM_API_KEY=...
```

Prefer Option A (auditable via app_settings log, per-environment override in config.local.php).

### Sync Service

**Entry point:** `includes/elm_sync_service.php`

```php
function elmSyncClass(PDO $db, int $classId): array {
  // 1. Load class metadata (item_code, etc.)
  $class = $db->prepare('SELECT id, item_code FROM classes WHERE id = ?')
    ->execute([$classId])->fetch();
  if (!$class) {
    return ['type' => 'error', 'message' => 'Class not found'];
  }
  
  // 2. Query ELM API
  $roster = elmApiQuery($class['item_code']);
  if (!$roster) {
    return ['type' => 'error', 'message' => 'ELM API failed'];
  }
  
  // 3. Create sync run
  $syncRun = $db->prepare('
    INSERT INTO elm_sync_runs (class_id, status)
    VALUES (?, "in_progress")
  ')->execute([$classId]);
  $syncRunId = $db->lastInsertId();
  
  // 4. Diff and upsert
  $result = elmMergeRoster($db, $classId, $syncRunId, $roster);
  
  // 5. Finalize sync run
  $db->prepare('
    UPDATE elm_sync_runs
    SET status = ?, completed_at = CURRENT_TIMESTAMP,
        records_inserted = ?, records_updated = ?, records_unchanged = ?, records_dropped = ?
    WHERE id = ?
  ')->execute([
    $result['status'],
    $result['inserted'],
    $result['updated'],
    $result['unchanged'],
    $result['dropped'],
    $syncRunId
  ]);
  
  return $result;
}

function elmMergeRoster(PDO $db, int $classId, int $syncRunId, array $elmRoster): array {
  $inserted = 0;
  $updated = 0;
  $unchanged = 0;
  $dropped = 0;
  
  // Track which learners appeared in this sync
  $elmEmails = [];
  
  foreach ($elmRoster as $row) {
    $email = strtolower(trim($row['email']));
    $elmEmails[$email] = true;
    
    // Get or create learner
    $learner = getOrCreateLearner($db, $email, $row['first_name'], $row['last_name'], $row['idir'] ?? null);
    
    // Check existing enrollment
    $existing = $db->prepare('
      SELECT * FROM learner_enrollments
      WHERE learner_id = ? AND class_id = ?
    ')->execute([$learner['id'], $classId])->fetch();
    
    if ($existing) {
      // Compare
      $hasChanges = $existing['status'] !== $row['status']
                 || $existing['ministry'] !== ($row['ministry'] ?? null)
                 || $existing['job_title'] !== ($row['job_title'] ?? null);
      
      if ($hasChanges) {
        $db->prepare('
          UPDATE learner_enrollments
          SET status = ?, ministry = ?, job_title = ?, elm_sync_run_id = ?, updated_at = CURRENT_TIMESTAMP
          WHERE id = ?
        ')->execute([
          $row['status'], $row['ministry'] ?? null, $row['job_title'] ?? null,
          $syncRunId, $existing['id']
        ]);
        $updated++;
      } else {
        $unchanged++;
      }
    } else {
      // Insert new
      $db->prepare('
        INSERT INTO learner_enrollments
        (learner_id, class_id, status, ministry, job_title, source, elm_sync_run_id, enrollment_date)
        VALUES (?, ?, ?, ?, ?, "elm_sync", ?, ?)
      ')->execute([
        $learner['id'], $classId, $row['status'], $row['ministry'] ?? null, $row['job_title'] ?? null,
        $syncRunId, date('Y-m-d')
      ]);
      $inserted++;
    }
  }
  
  // Find dropped learners (in DB but not in ELM response)
  $dbEnrollments = $db->prepare('
    SELECT le.id, l.email FROM learner_enrollments le
    JOIN learners l ON le.learner_id = l.id
    WHERE le.class_id = ? AND le.status != "Dropped"
  ')->execute([$classId])->fetchAll();
  
  foreach ($dbEnrollments as $enrollment) {
    if (!isset($elmEmails[$enrollment['email']])) {
      // Learner missing from ELM; mark as dropped
      $db->prepare('
        UPDATE learner_enrollments
        SET status = "Dropped", elm_sync_run_id = ?, updated_at = CURRENT_TIMESTAMP
        WHERE id = ?
      ')->execute([$syncRunId, $enrollment['id']]);
      $dropped++;
    }
  }
  
  return [
    'type' => 'success',
    'message' => "Synced $inserted inserted, $updated updated, $unchanged unchanged, $dropped dropped",
    'inserted' => $inserted,
    'updated' => $updated,
    'unchanged' => $unchanged,
    'dropped' => $dropped,
    'status' => 'success'
  ];
}
```

### Scheduled Task

**Entry in `database/schema.sql` seeded data:**

```sql
INSERT INTO scheduled_tasks (name, command, interval_cron, enabled, platform)
VALUES (
  'elm_sync',
  'php tools/elm-sync.php',
  '0 */4 * * *',  -- every 4 hours
  0,  -- disabled by default until configured
  'any'
);
```

**CLI tool:** `tools/elm-sync.php`

```php
<?php
require_once __DIR__ . '/../includes/runtime_guard.php';

$db = getDbConnection();

// Sync all classes that have item_code set
$classes = $db->prepare('
  SELECT id FROM classes WHERE item_code IS NOT NULL AND item_code != ""
')->fetchAll();

foreach ($classes as $row) {
  $result = elmSyncClass($db, $row['id']);
  echo "Class {$row['id']}: {$result['message']}\n";
}
```

### Trade-offs & Decisions

**Q: Do we sync "dropped" learners out of the DB?**  
A: No. Once dropped, we keep the audit trail. ELM sends "Dropped" status in API; we mark them as such and exclude them from email campaigns.

**Q: What if ELM API is down?**  
A: Sync fails, records error_message in elm_sync_runs, retries at next scheduled interval. UI (settings/scheduler) shows last status.

**Q: Can we manually re-run a sync for a specific class?**  
A: Yes. Add a button on class.php → "Sync from ELM now" (calls elmSyncClass synchronously, shows result). Permission: class facilitator or admin/super.

**Q: What if learner's email changes in ELM?**  
A: Email is the stable PK in our system. If email changes in ELM, we'd treat it as a new learner (new row). This is a known limitation; we'd need a separate "previous emails" table to handle true email renames. Defer to Phase 3 if needed.

---

## Part 4: Email Targeting

### Query Shape

"Send email to all enrolled learners in class X":

```php
function getEnrolledLearnersForClass(PDO $db, int $classId): array {
  return $db->prepare('
    SELECT DISTINCT
      l.id,
      l.email,
      l.first_name,
      l.last_name,
      l.idir,
      le.ministry,
      le.job_title,
      le.status
    FROM learner_enrollments le
    JOIN learners l ON le.learner_id = l.id
    WHERE le.class_id = ? AND le.status = "Enrolled"
    ORDER BY l.last_name, l.first_name
  ')->execute([$classId])->fetchAll();
}
```

### Email Template

Add new email template to seeded data (or allow facilitators to choose existing template):

```sql
INSERT INTO email_templates (
  slug, name, subject, body, allow_daily_digest
) VALUES (
  'learner.class_notification',
  'Class Notification (Learners)',
  '{{course_name}} - {{class_name}}: {{subject}}',
  '<p>Hello {{learner_first_name}},</p>
   <p>{{body}}</p>
   <p>Ministry: {{learner_ministry}}</p>
   <p>Questions? Contact {{class_facilitator_email}}</p>',
  1
);
```

**Token resolution:**
```php
$tokens = [
  'course_name' => $course['name'],
  'class_name' => $class['name'],
  'subject' => $emailSubject,
  'body' => $emailBody,
  'class_facilitator_email' => $facilitator['email'],
  'learner_first_name' => $learner['first_name'],
  'learner_last_name' => $learner['last_name'],
  'learner_email' => $learner['email'],
  'learner_ministry' => $learner['ministry'],
  'learner_job_title' => $learner['job_title'],
];
```

### Sending UI

**Option A:** Simplified modal on class.php
```html
<form method="post" action="/roster/send-email.php">
  <input type="hidden" name="class_id" value="<?= $classId ?>">
  
  <div class="mb-3">
    <label>Email template:</label>
    <select name="template_slug" required>
      <option value="learner.class_notification">Class Notification</option>
      <!-- other learner-specific templates -->
    </select>
  </div>
  
  <div class="mb-3">
    <label>Subject:</label>
    <input type="text" name="subject" required>
  </div>
  
  <div class="mb-3">
    <label>Body (supports {{learner_first_name}}, {{learner_ministry}}, etc):</label>
    <textarea name="body" required></textarea>
  </div>
  
  <div class="alert alert-info">
    Will send to <strong>XX enrolled learners</strong> in this class.
  </div>
  
  <button type="submit" class="btn btn-primary">Send Email</button>
</form>
```

**Option B:** Dedicated `/roster/email.php` page (more discoverable)

### Permission Model

**Who can send emails to learners?**
- Facilitator of the class: YES (send to "their" class)
- Admin: YES (send to any class)
- Super: YES
- Regular user: NO

```php
$isFacilitator = $db->prepare('
  SELECT 1 FROM courses_people
  WHERE idir = ? AND course_id = ? AND role = "Facilitator"
')->execute([getUserIdir(), $course['id']])->fetch();

if (!isAdmin() && !isFacilitator) {
  require_once __DIR__ . '/../includes/auth.php';
  requireAuth(1);  // admin check; will 403 if user not admin/super
}
```

### Implementation

**Service function:** `includes/email_service.php` (extend existing)

```php
function sendEmailToEnrolledLearners(PDO $db, int $classId, string $templateSlug, array $customTokens): array {
  $learners = getEnrolledLearnersForClass($db, $classId);
  $template = getEmailTemplate($db, $templateSlug);
  
  $queued = 0;
  foreach ($learners as $learner) {
    $tokens = array_merge($customTokens, [
      'learner_first_name' => $learner['first_name'],
      'learner_email' => $learner['email'],
      'learner_ministry' => $learner['ministry'],
      'learner_job_title' => $learner['job_title'],
    ]);
    
    $subject = substituteTokens($template['subject'], $tokens);
    $body = substituteTokens($template['body'], $tokens);
    
    queueEmail($db, $learner['email'], $subject, $body);
    $queued++;
  }
  
  return ['type' => 'success', 'message' => "Queued $queued emails"];
}
```

---

## Part 5: Schema Summary & Migration Strategy

### New Tables

```sql
-- learners.sql (new file in database/)
CREATE TABLE learners (
  id INTEGER PRIMARY KEY,
  email TEXT NOT NULL UNIQUE,
  idir TEXT,
  first_name TEXT NOT NULL,
  last_name TEXT NOT NULL,
  emp_id TEXT,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX idx_learners_idir ON learners(idir);
CREATE INDEX idx_learners_email ON learners(email);

CREATE TABLE learner_enrollments (
  id INTEGER PRIMARY KEY,
  learner_id INTEGER NOT NULL,
  class_id INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'Enrolled',
  enrollment_date DATE,
  status_changed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  ministry TEXT,
  job_title TEXT,
  source TEXT NOT NULL DEFAULT 'manual_upload',
  elm_sync_run_id INTEGER,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (learner_id) REFERENCES learners(id) ON DELETE CASCADE,
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
  FOREIGN KEY (elm_sync_run_id) REFERENCES elm_sync_runs(id),
  UNIQUE(learner_id, class_id)
);

CREATE INDEX idx_learner_enrollments_class ON learner_enrollments(class_id);
CREATE INDEX idx_learner_enrollments_status ON learner_enrollments(status);
CREATE INDEX idx_learner_enrollments_sync_run ON learner_enrollments(elm_sync_run_id);

CREATE TABLE elm_sync_runs (
  id INTEGER PRIMARY KEY,
  class_id INTEGER NOT NULL,
  started_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  completed_at DATETIME,
  status TEXT NOT NULL DEFAULT 'in_progress',
  error_message TEXT,
  records_inserted INTEGER DEFAULT 0,
  records_updated INTEGER DEFAULT 0,
  records_unchanged INTEGER DEFAULT 0,
  records_dropped INTEGER DEFAULT 0,
  FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
);

CREATE INDEX idx_elm_sync_runs_class ON elm_sync_runs(class_id);

-- Trigger
CREATE TRIGGER learner_enrollments_audit AFTER UPDATE ON learner_enrollments
  WHEN NEW.status IS NOT OLD.status 
    OR NEW.ministry IS NOT OLD.ministry 
    OR NEW.job_title IS NOT OLD.job_title
BEGIN
  INSERT INTO audit_log (table_name, record_id, actor_idir, action, before, after, timestamp)
  VALUES (
    'learner_enrollments',
    NEW.id,
    COALESCE((SELECT idir FROM people WHERE people.idir = COALESCE(json_extract(json('{}'), '$.user_idir'), 'system')), 'system'),
    'update',
    json_object('status', OLD.status, 'ministry', OLD.ministry, 'job_title', OLD.job_title, 'source', OLD.source),
    json_object('status', NEW.status, 'ministry', NEW.ministry, 'job_title', NEW.job_title, 'source', NEW.source),
    CURRENT_TIMESTAMP
  );
END;
```

### Migration Script

**File:** `tools/migrate_learner_roster_schema.php`

```php
<?php
require_once __DIR__ . '/../includes/runtime_guard.php';

$db = getDbConnection();

// Execute schema
$schema = file_get_contents(__DIR__ . '/../database/learners.sql');
$db->exec($schema);

echo "✓ Learner roster schema created\n";
```

**Run:** Post-deployment, before Phase 1 UI goes live.

---

## Part 6: Implementation Roadmap

### Phase 1 - Manual Upload (Immediate)

1. **Schema migration** (1–2 hours)
   - Create learners, learner_enrollments, elm_sync_runs tables
   - Add audit trigger
   - Run migrate_learner_roster_schema.php on prod

2. **Service layer** (2–3 hours)
   - `includes/roster_service.php`: parseCsv, getOrCreateLearner, uploadRoster
   - `includes/elm_sync_service.php`: stub (elmSyncClass, elmMergeRoster placeholders)
   - Error handling, validation helpers

3. **UI: Upload form** (1–2 hours)
   - `/roster/upload.php` or class.php tab
   - Form: file input, merge strategy, submit
   - Result: summary (inserted/updated/skipped)

4. **Tests** (1–2 hours)
   - RosterServiceTest: parsing, validation, upsert logic
   - RosterUploadTest: e2e form + service integration

5. **Documentation** (0.5 hour)
   - CSV format expected
   - Troubleshooting (encoding, columns)

**Total Phase 1:** ~5–8 hours

### Phase 2 - Automated ELM Sync (Future, Gated)

1. **Settings UI** (1 hour)
   - `/settings/elm-sync.php` (super-only): API URL, key, interval, enabled toggle
   - Test API connection

2. **Service layer finalization** (1–2 hours)
   - Implement elmSyncClass, elmMergeRoster (beyond stubs)
   - ELM API client (HTTP + auth)
   - Error handling, retry logic

3. **Scheduled task** (1 hour)
   - Add elm_sync row to scheduled_tasks
   - tools/elm-sync.php CLI runner
   - Register in TASK_REGISTRY

4. **Sync monitoring UI** (1–2 hours)
   - Class.php: "Last synced X minutes ago" + "Sync now" button
   - elm_sync_runs browser (super-only): view past syncs, errors, diff counts

5. **Tests** (1–2 hours)
   - ElmSyncServiceTest: mock API, merge logic
   - Idempotency tests (same response → no second changes)

**Total Phase 2:** ~5–8 hours

### Phase 3 - Email Integration (Concurrent with Phase 2)

1. **Email template** (0.5 hour)
   - New template seed: learner.class_notification
   - Token definitions

2. **Send UI** (1–2 hours)
   - Modal or dedicated page
   - Subject / body input
   - Preview (preview count, token substitution)

3. **Service integration** (1 hour)
   - sendEmailToEnrolledLearners() in email_service.php
   - Permission checks (facilitator, admin)

4. **Tests** (1 hour)
   - EmailToLearnersTest: template rendering, queue counts

**Total Phase 3:** ~3–4 hours

---

## Part 7: Known Unknowns & Trade-offs

### Unknowns

1. **Re-enrollment in same class:** Can a learner take the same class twice (e.g., repeating a course)? Current design assumes UNIQUE(learner_id, class_id). If repeats are possible, we'd need:
   - (learner_id, class_id, attempt_number) PK
   - OR (learner_id, class_id, enrollment_date) with manual dedup logic
   - **Decision needed:** Ask stakeholders.

2. **Email change in ELM:** If a learner's email changes in ELM (identity merge), we'd create a new learner record in our system. This is a data quality issue. Defer to Phase 3 (add email_aliases table if needed).

3. **Dropped learner re-enrollment:** If a learner's status is "Dropped" and then re-appears as "Enrolled" in a future sync, do we:
   - Mark them re-enrolled (status='Enrolled' again)?
   - OR archive the old dropped record and create a new one?
   - **Recommendation:** First option (simplicity). Audit trail preserves history.

4. **Permission for manual upload:** Can facilitators upload, or admin/super only? Current design allows facilitator (data ownership). If admin-only, tighten permission check.

5. **CSV encoding:** Assume UTF-8. If GBC exports Latin-1, parse may fail silently. Add encoding detection (chardet or heuristic).

6. **Learner identity across systems:** Should learner_id be stable across different classes/cohorts? Yes (it's the PK in learners table). Good.

### Trade-offs

| Trade-off | Chosen | Rationale |
|-----------|--------|-----------|
| **Learner storage** | Separate learners table | Non-BCPS learners can't map to people.idir; email is stable identity across classes. |
| **Demographic snapshot** | Columns in learner_enrollments | Avoids join; audit trail captures changes. If demographics become complex, split to new table later. |
| **Audit model** | Explicit trigger, json_object | Matches existing courses_people model; explicit field lists prevent silent column misses. |
| **Sync idempotency** | Email as PK, upsert on status change | Simpler than version numbers; ELM sends full state each time. |
| **Dropped learner cleanup** | Keep in DB, mark as dropped | Preserves audit trail. Email queries filter by status. |
| **Email templates** | Reuse existing table + new tokens | No separate table; add learner_* token namespace. |
| **Credentials storage** | app_settings encrypted | Auditable; per-environment override in config.local.php. |

---

## Part 8: Open Questions for Stakeholder Review

1. **Can learners re-take the same class?** If yes, how do we distinguish attempts (date-based, attempt number, separate record)?
2. **Who can upload rosters — facilitator, admin, or super only?**
3. **Dropped learner email:** Should "Dropped" status exclude learner from email campaigns automatically, or is it a filter choice?
4. **ELM API availability:** When is ELM API accessible for Phase 2? Who provides credentials / documentation?
5. **Learner identification:** Should we support linking existing learners to people.idir via admin merge UI, or is email-based identity sufficient?
6. **CSV template:** Can we get a sample export from GBC_ROSTER_EXPANDED to validate column names and encodings?
7. **KeplerLMS integration timeline:** When will the KeplerLMS merge (Phase 1–3 of keplerlms-merge-evaluation.md) begin? The roster system's `source='keplerlms_sync'` path depends on that roadmap.

---

## Appendix: Glossary

- **Learner:** Person taking a course in a class. Not necessarily a BCPS employee (may be contractor, external partner).
- **Enrollment:** Association between learner and class. Includes status (Enrolled, Dropped, etc.) and demographic snapshot.
- **Sync run:** Single execution of ELM API query + upsert. Metadata for auditing which learners came from which sync attempt.
- **ELM:** Government Learning Management System (GBC); source of truth for learner rosters.
- **Roster:** CSV or API response listing all learners in a class (name, email, IDIR, status, ministry, job).

---

## Appendix: Related Issues & Systems

### Direct Dependencies
- GBC_ROSTER_EXPANDED query (current manual download link on class.php)
- Email templating (existing email_service.php, templates table)
- Audit logging (existing audit_log table + triggers)
- People management (existing people.idir, role_level, teams)
- Scheduled tasks (existing scheduled_tasks table, tools/run_scheduler.php)

### Future Integration: KeplerLMS Merge
This roster system is designed to coexist with the planned KeplerLMS integration (see `docs/assessments/overall-technical/keplerlms-merge-evaluation.md`). When the merge proceeds:

- KeplerLMS's `enrollments` table (course-level, SCORM tracking) will remain separate.
- The roster system will optionally ingest from `enrollments` via `source='keplerlms_sync'`, filtered by course + cohort_sessions to map course enrollments to class-level rosters.
- This is a future bridge, not a Phase 1 blocker.
- The `source` column is intentionally designed to support this path without schema rework.
