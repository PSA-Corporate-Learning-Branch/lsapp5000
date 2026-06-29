# Completion Models & GitHub Repo Scaffolding — Implementation Specification

**Status:** Draft for review (not yet approved for implementation)
**Author:** Drafted with Claude Code, 2026-06-08
**Related:** [KeplerLMS merge evaluation](../assessments/overall-technical/keplerlms-merge-evaluation.md) · [eLearning hosting strategy](../assessments/strategy-and-reporting/elearning-hosting-strategy-2026-05-07.md) · [Course Repo Publishing guide](../guides/course-repo-publishing.md)

---

## 1. Goal & scope

Bring KeplerLMS's **completion model** concept into LSApp as a first-class, **UI-manageable** feature, and add a KeplerLMS-style **"create a GitHub repo for this course"** capability whose starter content is chosen by the course's model.

In scope for this spec:

1. A **data-driven `completion_models` lookup** (CRUD) so admins can edit the four seeded models — `simple`, `advanced`, `cohort`, `resource` (plus the default `undefined` tier) — and add new ones, instead of the values being hard-coded.
2. **Wizard integration** — a new "Choose a completion model" step in `course_request.php`.
3. **Edit-form integration** — replace the hidden `completion_model` input in `course_edit.php` with a real control so existing courses can be assigned a model over time.
4. **Repo scaffolding** — when a course is created, optionally create a private GitHub repo seeded with a **model-specific starter template**, with a `README.md` composed from course data (name, description, delivery method, course team). Built to grow (more docs, default CSS, accessibility CI).

Out of scope (tracked, not built here): the enrollment/cohort/SCORM **delivery** subsystems (merge Phases 1–3, not started), a no-auth public **content gate**, and an LRS/xAPI store. This spec deliberately stops at *catalog metadata + repo scaffolding* and forward-declares the hooks the delivery phases will use.

---

## 2. What already exists (verified against the codebase)

The 2026-04-06 merge-prep work already laid a surprising amount of groundwork. Verified facts:

| Asset | State | Location |
|---|---|---|
| `courses.completion_model` column | **Exists.** `TEXT DEFAULT 'undefined' CHECK(completion_model IN ('undefined','simple','advanced','cohort'))` | `database/schema.sql:215` |
| `completion_model` in audit triggers | **Wired** in INS/UPD/DEL `json_object()` payloads | `schema.sql:1694,1729,1759,1793` (+ mirror in `tests/setup.sql`) |
| `completion_model` in save path | **Persisted** by `saveCourse()`; read/whitelisted in the dispatcher | `course_edit.php:51,57–58`; `includes/course_edit_service.php` |
| `completion_model` UI control | **Hidden input** ("hidden until feature is fully implemented") | `course_edit.php:285` |
| `completion_models` lookup table | **Does not exist** (the model is only a constrained string) | — |
| Learner-tracking tables (10) | **Exist & audited** (`learners`, `enrollments`, `completions`, `cohorts` w/ `completion_mode`, `cohort_sessions`, `cohort_enrollments`, `session_attendance`, `cohort_completions`, `scorm_data`, `facilitators`) | `schema.sql:2854–3028` |
| Publish-target columns | **Exist** (`repo_publish_target` private/public, `repo_published_at`, `repo_published_ref`, `repository_url`) | `schema.sql` `courses` |
| GitHub repo **creation** | **Exists & production-proven** — `githubCreateOrgRepo()` (`POST /orgs/{org}/repos`) | `includes/github_client.php:999` |
| GitHub **file commit** primitives | **Exist** — Git Data quartet `githubCreateBlob/Tree/Commit/Ref` (`:1047/1079/1107/1138`) and `githubWriteFile()` (`:692`) | `includes/github_client.php` |
| Async job harness | **Exists** — `course_repo_conversion_jobs` queue → scheduler key `course_repo_conversion` → worker, with atomic claim, self-heal, retry, email-on-finish | `course_repo_convert_service.php`, `scheduler.php:156`, `tools/process_course_repo_conversions.php` |
| Repo publishing (serve) | **Exists** — `course_publish_service.php` deploys a repo zipball to private/public junctions | `includes/course_publish_service.php` |

**Implication:** we are *extending an existing column and reusing an existing async/GitHub stack*, not building from zero. The principal net-new pieces are: the **lookup table**, a **model CRUD admin page**, **two small UI integrations**, and a **scaffold orchestrator + template set**.

---

## 3. The completion models (mapped from KeplerLMS → LSApp)

KeplerLMS defines the models as an inline whitelist + per-model repo templates (`admin/course.php`, `includes/github_sync.php`, `includes/course_gate.php`); `resource` is the most heavily branched (it's the only one short-circuited by name at runtime). LSApp adds an `undefined` tier as the default for the ~300 courses that have not had a completion model assigned.

| Slug | Label | Meaning in LSApp | Serving tier | Tracking | Default repo template |
|---|---|---|---|---|---|
| `undefined` | Undefined | This course has not had its completion model defined; not delivered via the LMS. The default for existing courses. | — | none | none (no repo offered by default) |
| `simple` | Simple / Self-paced | Self-paced content; learner self-certifies completion. | private (IDIR-gated) | completion (later) | `simple` |
| `advanced` | Advanced / Requirements | Self-paced with completion requirements (quiz/SCORM/H5P). | private | completion (later) | `simple` (v1); `scorm`/`h5p`/`manual` variants later |
| `cohort` | Cohort / Facilitated | Facilitated group learning; attendance-based completion via the `cohorts` family. | private | attendance (later) | `cohort` |
| `resource` | Resource / Public | Public reference content; no auth, enrollment, or tracking. **(New to LSApp.)** | **public** | none | `resource` |

In **v1**, "serving tier" and "tracking" are *declarative* — the delivery subsystems that consume them (enrollment gate, cohort attendance, SCORM) are later merge phases. v1 uses these attributes for: repo-template selection, the default publish target, UI labelling, and to pre-seed behavior for when delivery lands. See §11, risk R5.

---

## 4. Locked decisions

Confirmed with the product owner on 2026-06-08:

| # | Decision | Choice |
|---|---|---|
| D1 | **Where repo creation is triggered** | **Both entry points.** A requester can opt in during the `course_request.php` wizard (records *intent* only, no GitHub call), and an admin can trigger/retry from `course_edit.php`. The GitHub-cred-bearing action is always admin-driven and only fires for a real (approved) course — see §9.1. |
| D2 | **`resource` model in v1** | **Add it now, reuse the existing public publish target.** `resource` becomes selectable; its serving routes through `repo_publish_target='public'`. A true no-auth content gate is deferred to the delivery phase. |
| D3 | **Accessibility CI in templates** | **Port Kepler's Lighthouse workflow** (90% accessibility-score gate; Lighthouse's a11y audits run axe-core internally). Zero authoring, consistent with Kepler-hosted courses. A stricter standalone axe-core gate remains a future option. |

Technical decisions made in this spec (research-driven, open to your feedback on review):

| # | Decision | Choice & rationale |
|---|---|---|
| T1 | **Lookup keyed on slug, no new `courses` column** | Add `completion_models` keyed on the **existing** `courses.completion_model` TEXT slug. This avoids editing the five `json_object()` audit-trigger sites entirely (the project's headline schema hazard). The slug stays Kepler-compatible. |
| T2 | **Drop the `completion_model` CHECK constraint** | **Confirmed: full `courses` table-rebuild in Phase A** (no interim). True data-driven models (incl. `resource` and future additions) require removing the 4-value CHECK. The one-time rebuild migration **recreates the audit triggers verbatim from `schema.sql`** (no trigger-content edits). Validity is then enforced in the app/service layer against `completion_models.slug` — the same pattern `courses.platform` already uses (free TEXT, no DB constraint). |
| T3 | **Capability flags are descriptive; code dispatches** | Model rows carry declarative flags (`is_public`, `enables_enrollment`, `enables_cohorts`, …). Code reads them to pick among existing branches. Adding a model that needs a *genuinely new behavior* remains a code change — stated plainly so admins don't create models that silently do nothing. |
| T4 | **Reuse the async job harness with a `job_type` discriminator** | Extend `course_repo_conversion_jobs` with `job_type IN ('convert','scaffold')` rather than a second table. That table has **no audit triggers**, so extending it is cheap. Copy the claim/retry/self-heal/email machinery verbatim. |
| T5 | **Templates: inline files in v1, pointer for growth** | `completion_models.repo_template` names a template set under `includes/course_templates/<slug>/` (placeholder-substituted at scaffold time). The same column can later point at a template **GitHub repo** when templates grow. |
| T6 | **Model CRUD = admin; repo trigger = admin; token = super** | Model CRUD sits with taxonomy management (admin, `requireAuth(1)`). Enqueuing a scaffold job is admin (mirrors the existing `convert_to_repo` action). The GitHub token/settings stay super-only (`settings/github.php`). Requester opt-in (role 0+) only records intent. |

---

## 5. Data model

### 5.1 New table: `completion_models`

Mirrors the `topics`/`audiences` taxonomy shape, plus declarative capability flags (T3) and a repo-template pointer (T5).

```sql
CREATE TABLE completion_models (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    slug            TEXT NOT NULL UNIQUE,          -- joins to courses.completion_model; Kepler-compatible
    name            TEXT NOT NULL,                 -- display label, e.g. "Cohort / Facilitated"
    description     TEXT,                          -- admin-editable; sanitizeText() on save
    badge_class     TEXT,                          -- Bootstrap -subtle variant, e.g. 'bg-primary-subtle'
    display_order   INTEGER NOT NULL DEFAULT 0,
    is_active       INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0,1)),

    -- Declarative capability flags (code reads these to choose existing branches; see T3)
    is_public                   INTEGER NOT NULL DEFAULT 0 CHECK(is_public IN (0,1)),
    enables_enrollment          INTEGER NOT NULL DEFAULT 1 CHECK(enables_enrollment IN (0,1)),
    enables_completion_tracking INTEGER NOT NULL DEFAULT 1 CHECK(enables_completion_tracking IN (0,1)),
    enables_cohorts             INTEGER NOT NULL DEFAULT 0 CHECK(enables_cohorts IN (0,1)),
    default_completion_mode     TEXT CHECK(default_completion_mode IN ('content','attendance','hybrid')),
    default_publish_target      TEXT CHECK(default_publish_target IN ('private','public')),

    -- Repo template pointer (T5): null = no repo offered by default; slug = template-set name (or future template-repo)
    repo_template   TEXT,

    created_at      TEXT NOT NULL DEFAULT (datetime('now','localtime')),
    updated_at      TEXT
);

CREATE INDEX idx_completion_models_active ON completion_models(is_active, display_order);
```

### 5.2 Seed rows

Seed every existing slug (including `undefined`) so the soft-FK join from the ~300 unclassified courses never breaks.

```sql
INSERT INTO completion_models
 (slug, name, description, badge_class, display_order, is_active,
  is_public, enables_enrollment, enables_completion_tracking, enables_cohorts,
  default_completion_mode, default_publish_target, repo_template) VALUES
 ('undefined','Undefined','This course has not had its completion model defined.','bg-secondary-subtle',0,1, 0,0,0,0, NULL,NULL,NULL),
 ('simple','Simple / Self-paced','Self-paced content; the learner self-certifies completion.','bg-secondary-subtle',1,1, 0,1,1,0, 'content','private','simple'),
 ('advanced','Advanced / Requirements','Self-paced with completion requirements (quiz, SCORM, or H5P).','bg-info-subtle',2,1, 0,1,1,0, 'content','private','simple'),
 ('cohort','Cohort / Facilitated','Facilitated group learning; attendance-based completion.','bg-primary-subtle',3,1, 0,1,1,1, 'attendance','private','cohort'),
 ('resource','Resource / Public','Public reference content; no authentication, enrollment, or tracking.','bg-warning-subtle',4,1, 1,0,0,0, NULL,'public','resource');
```

### 5.3 How `courses` references it

No new column on `courses`. The existing `courses.completion_model` TEXT is the soft FK; `completion_models.slug` is the join key:

```sql
SELECT c.*, m.name AS model_name, m.is_public, m.enables_cohorts, m.repo_template, m.default_publish_target
FROM courses c
LEFT JOIN completion_models m ON m.slug = c.completion_model;
```

### 5.4 The CHECK-constraint change (T2)

`courses.completion_model` currently carries `CHECK(completion_model IN ('undefined','simple','advanced','cohort'))`. To allow `resource` and admin-added models it must be dropped. SQLite cannot drop a column constraint in place, so this is a **`courses` table rebuild** migration:

1. `PRAGMA foreign_keys=OFF;` then `BEGIN;`
2. `CREATE TABLE courses_new (… identical to current schema but without the `completion_model` CHECK …);`
3. `INSERT INTO courses_new SELECT … FROM courses;`
4. `DROP TABLE courses;` → `ALTER TABLE courses_new RENAME TO courses;`
5. Recreate **all `courses` indexes** and the **three audit triggers** (`audit_courses_ins/upd/del`) by extracting them verbatim from `database/schema.sql` (the exact regex-extract loop already used by `tools/migrate_course_repo_publish.php`).
6. `PRAGMA foreign_key_check;` → `COMMIT;` → `PRAGMA foreign_keys=ON;`
7. Verify with `tools/check_audit_triggers.php`.

This is the single most delicate migration in the project; it must run with a fresh backup and against the real dev DB (per the `feedback_run_migrations_on_dev` convention), then be verified by `composer ci`. **Note:** trigger *content* does not change — only the table is rebuilt — so the `json_object()` column lists are untouched (T1).

### 5.5 Audit triggers for `completion_models`

The new table is admin-editable config, so it gets its own `audit_completion_models_ins/upd/del` triggers, added to **both** `database/schema.sql` and `tests/setup.sql` (per the CLAUDE.md audit rule).

### 5.6 Job-table extension (T4)

```sql
ALTER TABLE course_repo_conversion_jobs
  ADD COLUMN job_type TEXT NOT NULL DEFAULT 'convert' CHECK(job_type IN ('convert','scaffold'));
```

Plus one new status value for the deferred wizard intent (D1): extend the status CHECK to include `'awaiting_approval'` (a scaffold job parked until an admin approves). This table has no audit triggers, so the change is limited to `schema.sql` + `tests/setup.sql` + a small migration.

---

## 6. Model CRUD admin

A standard-layout admin **tab in the Taxonomy hub** — `taxonomy.php?tab=completion_models` (sidebar + main table; the richer ~10-field form is rendered by the dedicated partial `includes/taxonomy_service_tab.php`), at **admin** level (`requireAuth(1)`). Shipped as a Taxonomy tab (alongside Hosting Platforms and Course Technologies) rather than a standalone page so all course taxonomies live together; the retired `course_models_admin.php` now 301-redirects here.

The **slug is locked once any course references it** (confirmed): editable on create and while unreferenced; rendered read-only thereafter (name/description/flags/template stay editable). This prevents orphaning courses whose `completion_model` would no longer match a row.

- **List:** all models with badge preview, slug, capability summary, `is_active`, drag-or-numeric `display_order`, course-count (`SELECT count(*) FROM courses WHERE completion_model = m.slug`).
- **Create/Edit form:** `name`, `slug` (immutable once referenced by courses — guard against orphaning), `description` (`sanitizeText`), `badge_class` (a `<select>` of `-subtle` variants), `display_order`, `is_active`, the capability-flag checkboxes, `default_completion_mode`, `default_publish_target`, and `repo_template` (`<select>` of available template sets under `includes/course_templates/`).
- **Delete / deactivate:** block hard-delete when any course references the slug; offer `is_active = 0` instead (keeps historical rows joinable, hides from pickers).
- **htmx:** optional inline row edit using the project's dual-path pattern (`HTTP_HX_REQUEST` + `ob_start`); plain `<form>` fallback required.
- **Business logic** goes in a new `includes/completion_model_service.php` (`listCourseModels`, `saveCourseModel`, `validateCourseModelForm`, `deactivateCourseModel`) per the "logic in services" rule. The page is a thin dispatcher.

Service shape (matches the project pattern — returns a result array, never redirects):

```php
function saveCourseModel(PDO $db, array $data, ?int $id): array {
    // validate (requireFields name/slug; slug regex; unique slug); sanitizeText(description);
    // INSERT or UPDATE; return ['message' => 'Model saved.', 'type' => 'success'];
}
```

---

## 7. Wizard integration (`course_request.php`)

`course_request.php` is a 7-step server-side PRG wizard; state lives in `$_SESSION['course_request_draft']`; **no htmx, native forms only** (`schema.sql`-backed). Steps today: `1 Name · 2 Taxonomies · 3 Details · 4 Content · 5 Team · 6 Notes · 7 Review` (`course_request.php:39–45`).

**Add a "Model" step.** Recommended placement: **append it as the new step 7, pushing Review to step 8** — this avoids renumbering steps 2–6 (lower risk than inserting at position 2). A model + an optional repo opt-in read naturally just before the final Review.

Concrete edits:

1. **Steps map** (`:39`): add `7 => 'Model'`, `8 => 'Review'`.
2. **POST handler** — new `case 7:` that validates the submitted slug against the **active** `completion_models` and stores it (plus the repo opt-in, D1):
   ```php
   case 7: // Model
       $valid = array_column($db->query(
           "SELECT slug FROM completion_models WHERE is_active = 1")->fetchAll(), 'slug');
       $model = $_POST['completion_model'] ?? 'undefined';
       $draft['completion_model']  = in_array($model, $valid, true) ? $model : 'undefined';
       $draft['repo_requested'] = isset($_POST['repo_requested']) ? 1 : 0;  // intent only
       break;
   ```
   (No `sanitizeText` — the allowlist is the sanitizer.)
3. **Render branch** — an `elseif ($step === 7)` block: a native Bootstrap radio group over the active models (cards with name + description + badge), re-selected from `$draft['completion_model']`; plus a single "Also create a GitHub repository for this course" checkbox (`repo_requested`) with helper text explaining an admin completes it on approval. CSRF via `csrfField()`, hidden `current_step`, Back/Next consistent with neighbours.
4. **Persist at submit** — in the final `INSERT INTO courses`, add `completion_model` to the column/VALUES/bind lists (the column already exists; the existing `audit_courses_ins` trigger logs it automatically). On submit, if `repo_requested`, enqueue a **deferred** scaffold job:
   ```php
   if (!empty($draft['repo_requested'])) {
       enqueueCourseRepoScaffold($db, $courseId, /* status */ 'awaiting_approval', $currentIdir);
   }
   ```
5. **Review step** — surface the chosen model and the repo opt-in as read-only `<dt>/<dd>` pairs.

Approval is unchanged: an admin opens the requested course in `course_edit.php` and flips `status` from `Requested` to active (`requested_courses.php` is a read-only triage list). The deferred scaffold job is surfaced to the admin there (§8) for a one-click "Create repo now."

---

## 8. Edit-form integration (`course_edit.php`)

Replace the hidden input at `course_edit.php:285` with a real control, in the existing **"Course Settings"** sidebar panel (sidebar controls attach to the main form via `form="course-form"`).

1. **Load options** near the other lookups:
   ```php
   $courseModels = $db->query(
     "SELECT slug, name FROM completion_models WHERE is_active = 1 ORDER BY display_order, name")->fetchAll();
   ```
2. **Control:** a `<select name="completion_model" form="course-form">` of active models, current value selected. (No FK column needed — `name="completion_model"` binds straight to the existing slug column.)
3. **Dispatcher/validation:** the existing `$formData['completion_model']` read (`:51`) and whitelist (`:57–58`) stay, but the whitelist becomes a DB lookup against `completion_models.slug` (replacing the hard-coded array) — keep an `undefined` fallback.
4. **Persistence:** unchanged — `saveCourse()` already writes `completion_model` on INSERT and UPDATE. **No audit-trigger work** (T1).

**Repo controls in the sidebar "Course Settings" panel** (D1, admin only):

- If a `scaffold` job exists for this course with status `awaiting_approval` → render a highlighted prompt: *"The requester asked for a GitHub repository. [Create repository now]"* — the button POSTs an action that promotes the job to `pending`.
- Otherwise, if no repo is linked yet → a "Create course repository" button that enqueues a fresh `pending` scaffold job (mirrors the existing `convert_to_repo` admin action on `course.php`).
- If a repo is linked → show the URL and last scaffold-job status (reuse the `latestCourseRepoConversion()` display pattern), with a "Retry" affordance on failure.

These actions call new thin service functions; the heavy lifting runs in the async worker (§9).

---

## 9. GitHub repo scaffolding

### 9.1 Trigger model (D1)

Repo creation is **always asynchronous and admin-completed**, never fired inside the public request flow:

```
Requester (wizard opt-in)  ──▶ scaffold job @ 'awaiting_approval'  ──┐
                                                                     ├──▶ admin clicks "Create repo now"
Admin (course_edit button) ──▶ scaffold job @ 'pending'  ───────────┘        (promotes to 'pending')
                                                                     │
                                          scheduler (≤60s) ──▶ worker claims 'pending' ──▶ orchestrator
```

The worker (CLI) holds the GitHub token; the web actions only insert/promote a queue row. No orphan repos are created for requests that are never approved.

### 9.2 Async job (reuse + extend — T4)

Mirror `course_repo_conversion_jobs` exactly, discriminated by `job_type = 'scaffold'`:

- **Enqueue:** `enqueueCourseRepoScaffold(PDO $db, string $courseId, string $status, ?string $requestedBy): array` — validates the repo name via `courseConvertValidRepoName()`, dup-guards on `status IN ('pending','running','awaiting_approval')` per course, inserts one row. Returns immediately.
- **Promote:** `promoteScaffoldJob(PDO $db, int $jobId): array` — `awaiting_approval → pending` (admin action).
- **Scheduler/worker:** **single worker (confirmed)** — the existing `course_repo_conversion` task handles both `convert` and `scaffold` jobs, branched by `job_type`. No new scheduler task or seed row.
- **Worker/engine:** add a `job_type='scaffold'` branch in the existing engine that calls the scaffold orchestrator (§9.3). Reuse `claimNextCourseRepoConversion()` (atomic claim), `courseConvertWriteWithRetry()` (SQLite-lock backoff), the stale-`running` self-heal, and `notifyCourseRepoConversion()` (email-on-finish) **verbatim** — they are job-type-agnostic.
- **Email templates:** seed `course.repo.scaffolded` and `course.repo.scaffold_failed` (mirror the existing `course.repo.converted` pair) in `schema.sql` + `tests/setup.sql`.

### 9.3 Orchestrator (the one genuinely new piece of GitHub logic)

```php
// includes/course_repo_scaffold_service.php
function createCourseRepoWithScaffold(PDO $db, string $courseId): array {
    // 1. Load course + joined completion_models row (repo_template, default_publish_target).
    // 2. Derive repo name via the existing slug helper; pre-flight githubRepoExists().
    // 3. githubCreateOrgRepo($org, $name, $description, private: true, autoInit: false).
    // 4. Build the file set from the model's template (§9.4) + composeCourseReadme() (§9.5).
    // 5. Commit via the Git Data quartet (blob → tree → commit(parents:[]) → createRef refs/heads/main),
    //    OR githubWriteFile() per file for a tiny set. (Both already wrapped, envelope convention.)
    // 6. Write courses.repository_url; optionally set repo_publish_target = model.default_publish_target.
    // 7. Return envelope; on "repo created but commit failed" adopt courseConvertPartialFailure()'s
    //    stance: leave the repo, do NOT link the course, surface the URL for admin retry.
}
```

All GitHub calls reuse `includes/github_client.php` (`getGitHubConfig`, `githubRepoExists`, `githubCreateOrgRepo`, `githubCreateBlob/Tree/Commit/Ref`, `githubWriteFile`, `githubFailureEnvelope`). **No new GitHub endpoint is needed.**

### 9.4 Template set (T5, D3)

v1 template sets live under `includes/course_templates/<slug>/` in the lsapp repo. Per the "start fairly simple" direction, **v1 ships two files** per applicable model, growing from there:

```
includes/course_templates/
  simple/   README.md            # composed from course data
            .github/workflows/lighthouse.yml   # ported verbatim from Kepler (global, not per-model)
  cohort/   README.md
            .github/workflows/lighthouse.yml
  resource/ README.md
            .github/workflows/lighthouse.yml
  _shared/  lighthouse.yml        # single source; symlinked/copied into each set
```

- The **Lighthouse workflow** is Kepler's `github_workflow_lighthouse.yml` copied unmodified (D3): runs `@lhci/cli` on push/PR to `main`, asserts a 90% accessibility score, uploads artifacts. It is identical across models, so it lives once in `_shared/` and is injected into every scaffold.
- `undefined` has `repo_template = NULL` → no repo is offered by default (an unclassified course can still be given a model/repo later via edit).
- `advanced` reuses the `simple` template set in v1; `scorm`/`h5p`/`manual` variants are a later increment tied to completion-type authoring.

**Growth path (forward-declared, not v1):** richer `README` docs, a default `styles.css`, an `index.html` starter landing page, and — if a stricter gate is ever wanted — a standalone axe-core action alongside Lighthouse. Because templates are a directory (and later, optionally, a template GitHub repo named by `repo_template`), growth is "add files," not schema work.

### 9.5 README composition

`composeCourseReadme(PDO $db, array $course, array $model): string` reads the template, then substitutes placeholders from course data — including the two fields Kepler does **not** use today (delivery method, team members), which is genuinely new code:

| Placeholder | Source |
|---|---|
| `{{COURSE_NAME}}` | `courses.course_name` |
| `{{COURSE_ID}}` | `courses.course_id` |
| `{{COURSE_DESCRIPTION}}` | `courses.course_description` (fallback "No description provided.") |
| `{{DELIVERY_METHOD}}` | `delivery_methods.name` via `courses.delivery_method_id` |
| `{{COMPLETION_MODEL}}` | `completion_models.name` |
| `{{COURSE_TEAM}}` | rendered list from `courses_people` ⨝ `people` — **all team roles, role label + name, no emails** (confirmed) |
| `{{DATE}}` | scaffold date |

All substituted values are inserted into a Markdown file; escape/normalize as needed.

### 9.6 Token scopes & settings (operational prerequisite)

The org PAT is currently documented as **read access** in `settings/github.php`. Repo creation needs **`administration:write`** (fine-grained) or `repo` + org repo-creation (classic), and file commits need **`contents:write`**. No new storage mechanism — same `app_settings` key `github_api_token_encrypted` + `github_org`. Work items: (a) re-issue the PAT with wider scopes, (b) update the `settings/github.php` help text. This is config/ops, gated by the existing super-only settings page.

---

## 10. RBAC summary

| Action | Level | Basis |
|---|---|---|
| Choose a model in the request wizard; opt into a repo | any auth (0+) | requesters already file requests; opt-in records intent only |
| Model CRUD (`completion_models`) | admin (1) | taxonomy-class management, like topics/audiences |
| Assign a model in `course_edit.php` | admin (1) | course editing is already admin |
| Trigger/promote/retry a scaffold job | admin (1) | mirrors existing `convert_to_repo` admin action |
| Manage the GitHub token & org | super (2) | `settings/github.php` is super-only |

---

## 11. Risks & gotchas

- **R1 — `courses` table-rebuild migration (T2).** The riskiest item. Mitigate with a backup, the verbatim-trigger-recreate loop from `migrate_course_repo_publish.php`, `tools/check_audit_triggers.php`, and `composer ci`. A lower-risk interim is available (§13, Phase A): widen the CHECK to add `resource` and defer the rebuild until "add new model" is actually needed.
- **R2 — No new `courses` column (by design, T1).** Keeps us out of the five-site `json_object()` audit-trigger edit. Don't regress this by "just adding a `course_model_id` FK."
- **R3 — Wizard step renumbering.** Appending the Model step as step 7 (Review→8) avoids touching steps 2–6. Whatever the placement, update every `?step=N` link, `current_step` hidden value, and `elseif ($step === N)` branch consistently. No htmx; native radios only.
- **R4 — Slug validation moves to the app layer.** With the CHECK gone, `completion_model` integrity depends on validating against `completion_models.slug` in `saveCourse()`/the wizard. Precedent: `courses.platform` is already an unconstrained TEXT name.
- **R5 — Data-driven ≠ behavioral.** Capability flags select among *existing* code paths. In v1 the delivery branches (enrollment/cohort/SCORM/gate) don't exist yet, so flags are mostly metadata + template/publish drivers. An admin creating a model that claims `enables_cohorts` does **not** thereby build cohort machinery. The CRUD UI should say so.
- **R6 — GitHub token scope.** Repo creation/commit needs wider scopes than today's read-only token (§9.6). Operational prerequisite, not code.
- **R7 — Idempotency.** Pre-flight `githubRepoExists()`; on partial failure (repo made, commit failed) follow `courseConvertPartialFailure()` (leave repo, don't link, surface URL). The per-course dup-guard prevents double-enqueue.
- **R8 — No GitHub rate-limit backoff helper exists.** Fine for low-volume per-course scaffolding (a handful of files); note it, don't build it now.
- **R9 — `resource` serving is deferred (D2).** v1 routes resources to the existing public publish target; it does **not** implement a no-auth content gate. Don't imply public courses are servable end-to-end until the delivery phase.

---

## 12. Test plan (TDD)

Per the `feedback_tdd_approach` convention, write failing tests first. New/changed coverage:

- **Schema/seed:** `completion_models` exists, is seeded with the 5 rows, has audit triggers; `tests/setup.sql` mirrors prod.
- **CHECK drop:** `courses.completion_model` accepts `resource` and an arbitrary new slug after migration; audit triggers still fire and capture `completion_model` (assert via `audit_log`).
- **Service:** `validateCourseModelForm` (required fields, slug regex/uniqueness), `saveCourseModel` (insert/update), `deactivateCourseModel` (blocks delete when referenced).
- **Wizard:** the Model step persists `completion_model` into the `courses` INSERT; invalid slug falls back to `undefined`; `repo_requested` enqueues an `awaiting_approval` scaffold job.
- **Edit:** `saveCourse` round-trips a changed `completion_model`; the whitelist now reads from `completion_models`.
- **Scaffold orchestrator:** drive `createCourseRepoWithScaffold()` against the **existing test HTTP hook** in `githubApiRequestRaw()` (no live GitHub) — asserts repo-create + N commits + `repository_url` write; partial-failure path leaves the course unlinked.
- **README composition:** placeholders (incl. delivery method + team) resolve; empty description/team handled.
- **Job engine:** atomic claim, `job_type` filtering, self-heal of stale `running`, status finalization, email-on-finish.

Run `composer ci` (lint + PHPStan + security + PHPUnit) before any push; migrations run against the real dev DB after commit.

---

## 13. Phased delivery

Sized to ship value early; each phase is independently mergeable. Branch off `main` (new feature work).

**Phase A — Lookup + CRUD + UI integration (no repo work).**
- `completion_models` table + seed + audit triggers (`schema.sql`, `tests/setup.sql`, migration).
- CHECK handling: **full `courses` table rebuild now (confirmed)** to drop the `completion_model` CHECK, so add/edit/delete model CRUD works from the start (T2). Run with a backup + `tools/check_audit_triggers.php` + `composer ci`.
- `includes/completion_model_service.php` + admin CRUD page.
- `course_edit.php`: hidden input → `<select>`; whitelist reads from DB.
- `course_request.php`: new Model step (no repo opt-in yet).
- Tests + CHANGELOG.

**Phase B — Repo scaffolding.**
- Extend `course_repo_conversion_jobs` (`job_type`, `awaiting_approval`); migration.
- `includes/course_repo_scaffold_service.php`: `enqueueCourseRepoScaffold`, `promoteScaffoldJob`, `createCourseRepoWithScaffold`, `composeCourseReadme`.
- Worker/engine (reuse harness); scheduler seed; email templates.
- `course_request.php` repo opt-in checkbox (deferred job); `course_edit.php` admin trigger/retry controls.
- `includes/course_templates/{simple,cohort,resource}/` + ported Lighthouse workflow.
- PAT scope bump + `settings/github.php` help-text update.
- Tests (HTTP-hook-mocked) + CHANGELOG + a short guide doc.

**Phase C — Template growth (incremental, as time allows).**
- Richer READMEs, default `styles.css`, `index.html` starter; optional `scorm`/`h5p`/`manual` template variants; optional move of `repo_template` to template GitHub repos; optional stricter axe-core gate.

---

## 14. Decision log (all resolved 2026-06-08)

Confirmed via decision wizard, on top of §4's D1–D3 (product) and T1–T6 (technical):

1. **Storage & constraint** — slug-keyed `completion_models` + **full `courses` table rebuild now** to drop the CHECK → add/edit/delete model CRUD from day one; no new `courses` column.
2. **`completion_type`** — **model-only template selection in v1**; no per-course `completion_type` persisted. `scorm`/`h5p`/`manual` variants deferred to Phase C.
3. **README team** — render **all `courses_people` roles, role label + name, no emails**.
4. **Job worker** — **single worker**: the existing `course_repo_conversion` task handles both `convert` and `scaffold` via `job_type`.
5. **Slug lifecycle** — **lock the slug once any course references it**; other fields stay editable.
6. **CRUD location** — **`taxonomy.php?tab=completion_models`** (a Taxonomy hub tab rendered by `includes/taxonomy_service_tab.php`; a richer form than the generic taxonomy rows).
7. **Model RBAC** — **admin (role 1)**, consistent with taxonomy management.

Nothing remains open. Ready to implement on approval, starting with Phase A.

The three product decisions from §4 (D1 both repo entry points · D2 `resource` reuses the public publish target · D3 port Kepler's Lighthouse) stand as confirmed earlier — flag if any should change.

---

## 15. File-touch checklist

**Schema & data**
- `database/schema.sql` — `completion_models` table + seed + audit triggers; `course_repo_conversion_jobs.job_type` + `awaiting_approval` status; scaffold scheduler seed row; `course.repo.scaffolded(_failed)` email templates; (Phase A) `courses` rebuilt without the `completion_model` CHECK.
- `tests/setup.sql` — mirror **all** of the above.
- `tools/migrate_completion_model_taxonomies.php` — new (clone the trigger-recreate pattern from `migrate_course_repo_publish.php`; includes the `courses` rebuild and the sibling `hosting_platforms` / `course_technologies` taxonomies).
- `tools/migrate_course_repo_scaffold_jobs.php` — new (`job_type`/status extension).

**Services (logic lives here)**
- `includes/completion_model_service.php` — new (CRUD).
- `includes/course_repo_scaffold_service.php` — new (enqueue/promote/orchestrate/compose).
- `includes/scheduler.php` — register/extend the scaffold worker.
- `includes/course_edit_service.php` — whitelist reads from `completion_models`.

**Pages (thin dispatchers)**
- `taxonomy.php` + `includes/taxonomy_service_tab.php` — completion-model CRUD as a Taxonomy hub tab (admin); `course_models_admin.php` is now a 301 redirect stub.
- `course_request.php` — Model step + repo opt-in.
- `course_edit.php` — `<select>` + admin repo controls.

**Workers & templates**
- `tools/process_course_repo_conversions.php` — handle `job_type='scaffold'` (single worker).
- `includes/course_templates/{simple,cohort,resource}/…` + `_shared/lighthouse.yml` — new.

**Docs**
- `CHANGELOG.md` — user-facing entries per phase.
- `docs/guides/course-repo-scaffolding.md` — new short guide (Phase B).
- `settings/github.php` — help-text scope update.

---

*No implementation has started. This document is for review; on approval we'll proceed phase by phase, TDD-first, branched off `main`.*
