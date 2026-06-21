# Course Models & Repo Scaffolding — Production Deployment Run Book

First-time production rollout of the course-models feature (completion models +
GitHub repo scaffolding), Phases A + B + C. Nothing in here is in production yet.
It covers the database migrations, one operational GitHub-token change, and the
code deploy.

> ⚠️ The riskiest step is the **`courses` table rebuild** in
> `migrate_completion_model_taxonomies.php` (it drops and recreates the triggers +
> indexes to rename `course_model` → `completion_model`, add `hosting_platform`,
> and drop `is_moodle`). **Back up the database first** and run during a quiet
> window.

## Scope & branch state

- `main` carries Phases A + B (PR #176).
- `course-models-dev` is ahead with the WAL-snapshot fix, the request-wizard
  refactor, and **Phase C** (template growth: styled landing page + shared
  `styles.css`, richer READMEs, the Advanced model's own template).
- Merge `course-models-dev` → `main` before deploying; production deploys from
  `main`.

All commands run on the production host with the production config in scope
(`config.local.php` sets `STORAGE_DIR`; `LSAPP_ENCRYPTION_KEY` exported), so the
migrations resolve `DATABASE_PATH` to the production database.

## 0. Pre-flight checklist

- [ ] `course-models-dev` → `main` merged; `composer ci` green on the merge commit.
- [ ] Production host has the new code; `STORAGE_DIR` + `LSAPP_ENCRYPTION_KEY` set.
- [ ] A low-traffic maintenance window; ability to pause the scheduler cron.

## 1. Back up the database

```bash
cp "$STORAGE_DIR/course_management.db" \
   "$STORAGE_DIR/course_management.db.bak-$(date +%Y%m%d-%H%M%S)"
# Verify the copy exists and is non-zero before continuing.
```

## 2. (Optional) Pause the scheduler

The `courses` rebuild takes a write lock. To avoid contention with the per-minute
worker, pause the unified scheduler cron (`tools/run_scheduler.php`) for the
migration window, or run during a known-idle minute. Re-enable in step 5.

## 3. Run the migrations — in this order

All three are **idempotent** (guarded) and safe to re-run. Re-running prints an
"already…/left as-is" note.

| # | Command | What it does | Notes |
|---|---------|--------------|-------|
| 1 | `php tools/migrate_course_repo_conversions.php` | Creates `course_repo_conversion_jobs`, registers the `course_repo_conversion` scheduler task, seeds the convert email templates | No-op if the legacy convert feature already shipped. **Prerequisite for #3.** |
| 2 | `php tools/migrate_completion_model_taxonomies.php` | **Phase A + C.** Creates `completion_models` from the schema (+ seed + audit triggers) and adds the sibling `hosting_platforms` + `course_technologies` taxonomies; **rebuilds `courses`** to rename `course_model` → `completion_model` and drop `is_moodle`, recreating the triggers + indexes verbatim; creates the `courses_course_technologies` **and** `courses_hosting_platforms` junctions, porting `is_moodle = 1` into a `courses_hosting_platforms` link to the `moodle` platform (both course technology and hosting platform are multi-select) | ⚠️ **Riskiest.** Requires the step-1 backup. On a fresh prod DB it handles the old `course_model` CHECK and the legacy `is_moodle` column, and canonicalises the `courses` schema (so columns like `repo_publish_target` exist). Single script — no separate hosting-platform migration. |
| 3 | `php tools/migrate_course_repo_scaffold_jobs.php` | **Phase B.** Rebuilds `course_repo_conversion_jobs` to add `job_type` + `awaiting_approval`; seeds `course.repo.scaffolded` / `scaffold_failed` email templates | Requires #1. |

Each prints a human-readable report ending in `Migration complete.`

The old `migrate_course_models.php` and
`migrate_course_models_advanced_template.php` scripts are **superseded** by
`migrate_completion_model_taxonomies.php` and have been removed.

## 4. GitHub token scope bump (operational — no code change)

The settings UI already prompts for the wider scopes; the **token itself** must
be re-issued:

- [ ] Re-issue the org PAT with **Administration: write** + **Contents: write**
      (fine-grained), or classic `repo` + org repo-creation.
- [ ] Paste it at **Settings → GitHub** (`settings/github.php`, super-only); it is
      stored encrypted (`app_settings.github_api_token_encrypted`). Confirm
      `github_org` is set.

Without this, repo creation/commit fails: the course request is still saved, the
scaffold job errors, and the requester receives the `scaffold_failed` email.

## 5. Confirm the worker

- [ ] Re-enable the scheduler cron if paused (step 2).
- [ ] Confirm `tools/run_scheduler.php` runs and the `course_repo_conversion` task
      (cron `* * * * *`, platform `any`, `tools/process_course_repo_conversions.php`)
      is enabled. This single worker processes both `convert` and `scaffold` jobs.

## 6. Post-deploy verification

```bash
php tools/check_audit_triggers.php          # expect: all triggers match the schema
sqlite3 "$STORAGE_DIR/course_management.db" \
  "SELECT slug, repo_template FROM completion_models ORDER BY display_order;"
# expect: undefined|  · simple|simple · advanced|advanced · cohort|cohort · resource|resource
```

- [ ] `taxonomy.php?tab=completion_models` loads (admin).
- [ ] Course request wizard **step 2 (Classification)** shows the completion-model
      picker, the registration & hosting platforms, and (for a non-PSALS platform)
      the Registration Link field. Submitting with a blank repository URL auto-queues
      a scaffold job.
- [ ] `course_edit.php` shows the Completion Model `<select>` and the repo controls.
- [ ] **End-to-end smoke:** on a throwaway test course with the `advanced` model,
      trigger **Create course repository**. Within ~1 minute the worker creates a
      private repo containing `README.md`, a styled `index.php`, `styles.css`, and
      `.github/workflows/lighthouse.yml`, links the course, and emails the
      requester. Delete the test repo afterward.

## 7. Rollback

- **Database:** stop the app/scheduler and restore the step-1 backup
  (`cp …bak… course_management.db`). The `courses` rebuild is the only
  structurally destructive step — the backup is the safety net.
- **Code:** revert the `main` merge.
- **Token:** the scope bump is additive; no rollback needed.

## Notes & gotchas

- **Idempotent + ordered.** Safe to re-run; respect the order (#1 before #3).
- **Audit triggers.** Only #2 alters audited-table structure (it recreates the
  `courses` triggers verbatim and adds triggers for the new taxonomies).
  `check_audit_triggers.php` in step 6 is the gate.
- **`undefined` offers no repo** (`repo_template = NULL`) — expected. This is the
  default model for an unclassified course (formerly "Catalog only" / `catalog`).
- **`courses.completion_model`** (renamed from `course_model`) and the new
  **`courses.hosting_platform`** are slug soft-FKs; integrity is enforced in the
  app layer, not by a CHECK/FK. The old `courses.is_moodle` flag is dropped —
  "is it a Moodle course?" is now `hosting_platform = 'moodle'`. Course
  Technologies are multi-select via `courses_course_technologies`.
- **Phase C content** — the Advanced model's `advanced` repo template and other
  template files deploy with the code; migration #2 seeds `completion_models`
  (including the Advanced row's `repo_template`) directly from the schema.

See also: the [Course Repo Scaffolding guide](course-repo-scaffolding.md) and the
[implementation spec](../specs/course-models-and-repo-scaffolding.md).
