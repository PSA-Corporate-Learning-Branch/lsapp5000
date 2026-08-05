# Course Repo Scaffolding (create a repo from a course model)

LSApp can create a **new private GitHub repository for a course**, seeded with a
starter template chosen by the course's [model](completion-models.md).
This is the "from scratch" counterpart to converting a legacy content folder —
both end with a repo linked to the course that you can then publish as a
[course site](course-repo-publishing.md).

- **Audience:** Requesters (any signed-in user) can *opt in*; Admins
  (`role_level >= 1`) trigger/approve the actual creation; Super sets up the
  GitHub token once.
- **Service:** `includes/course_repo_scaffold_service.php`
- **Templates:** `includes/course_templates/`
- **Related:** [Course Repo Publishing](course-repo-publishing.md) (serves a repo
  once it exists), [Completion Models guide](completion-models.md).

## What it does

When a course has a model with a starter template (`simple`, `advanced`,
`cohort`, or `resource` — `undefined` has none), LSApp can:

1. Create a new **private** repo in the configured org.
2. Commit the model's starter template — a `README.md` composed from the course's
   own data, a styled, accessible `index.php` landing page, a shared base
   `styles.css`, and a shared **Lighthouse accessibility** workflow
   (`.github/workflows/lighthouse.yml`). The 0.9 accessibility score is advisory, not a gate — it never blocks a content update; treat a sub-90% score as a to-do.
3. Write the repo URL back to the course and pre-fill its publish target from the
   model default, so it's ready to publish as a course site.
4. Email the requester when it finishes (or fails).

## Two entry points

Repo creation is **always asynchronous** — the web tier only ever queues a job;
the background worker holds the GitHub token and does the work.

- **Course request wizard** (`course_request.php`, Classification step → submit):
  the requester picks a completion model and, on the Details step, may paste an
  existing **GitHub Repository URL**. If they leave that field blank, submitting
  the request **auto-queues a scaffold job** (status `pending`) — the repo is
  created automatically, with no admin-approval gate. If they supplied a repo URL,
  nothing is scaffolded (the course already has one). A model with no
  `repo_template` (i.e. `undefined`) queues nothing.
- **Course editor** (`course_edit.php`, Course Settings sidebar — admin only):
  - **Create course repository** queues a fresh job directly.
  - If a parked `awaiting_approval` job exists (created by an admin workflow, not
    the wizard), the admin sees *"The requester asked for a GitHub repository"* and
    a **Create repository now** button that promotes it to `pending`.
  - After a failure, **Retry repository** re-queues it.

## How it works (technical)

Scaffolding **reuses the existing folder→repo conversion queue** rather than a
second one. The `course_repo_conversion_jobs` table carries a `job_type`
discriminator (`convert` | `scaffold`) and an extra `awaiting_approval` status:

```
wizard submit (no repo URL) ──▶ scaffold job @ 'pending' ──┐
admin "create now"          ──▶ scaffold job @ 'pending' ──┤
parked 'awaiting_approval'  ──▶ admin promotes ─▶ 'pending'┘
                                                           │
                                                           ▼
              scheduler (≤60s) ─▶ worker claims 'pending' ─▶ orchestrator
```

The single `course_repo_conversion` scheduler task / worker
(`tools/process_course_repo_conversions.php`) handles both job types — for a
`scaffold` job it calls `createCourseRepoWithScaffold()` instead of the folder
converter, and notifies via the `course.repo.scaffolded` /
`course.repo.scaffold_failed` email templates. The atomic claim, stale-job
self-heal, lock-retry, and partial-failure handling are shared verbatim.

### Templates

Each template set lives under `includes/course_templates/<name>/`. The model's
`repo_template` column names the set:

| Model | `repo_template` | Files committed |
|-------|-----------------|-----------------|
| `simple` | `simple` | `README.md`, `index.php`, `styles.css`, `.github/workflows/lighthouse.yml` |
| `advanced` | `advanced` | `README.md`, `index.php`, `styles.css`, `.github/workflows/lighthouse.yml` |
| `cohort` | `cohort` | `README.md`, `index.php`, `styles.css`, `.github/workflows/lighthouse.yml` |
| `resource` | `resource` | `README.md`, `index.php`, `styles.css`, `.github/workflows/lighthouse.yml` |
| `undefined` | *(none)* | no repo offered |

The base `styles.css` and the Lighthouse workflow are identical across models, so
they live once under `includes/course_templates/_shared/` and are injected into
every set. The landing page links `styles.css`; the stylesheet is theme-aware
(light/dark) and meets the same accessibility bar the workflow enforces.
The `README.md` is placeholder-substituted at scaffold time:

| Placeholder | Source |
|-------------|--------|
| `{{COURSE_NAME}}`, `{{COURSE_ID}}`, `{{COURSE_DESCRIPTION}}` | the `courses` row |
| `{{DELIVERY_METHOD}}` | `delivery_methods.name` |
| `{{COMPLETION_MODEL}}` | `completion_models.name` |
| `{{COURSE_TEAM}}` | `courses_people` ⨝ `people` (role + name, no emails) |
| `{{DATE}}` | scaffold date |

Growing a template is "add files to the directory" — no schema work.

## Token permission

Creating repos and committing files needs **more than read access**. The org PAT
in **Settings → GitHub** needs, for a fine-grained token, **Administration:
write** (create repos) and **Contents: write** (commit files) — or, for a classic
token, the `repo` scope plus org repo-creation rights. A read-only token will fail
at the create/commit step; the requester gets the failure email and the admin can
retry once the scopes are widened.

## Troubleshooting

- **"A repository named … already exists"** — the derived repo name is taken in
  the org. Rename the course (the name drives the repo slug) or delete the repo,
  then retry.
- **"The repository … was created but … the course was not linked"** — a partial
  failure (repo made, a commit or the link step failed). The repo is left in
  place and the course is *not* linked; open the URL, fix/delete as needed, and
  retry.
- **"The selected course model does not create a repository"** — the course's
  model has no `repo_template` (e.g. `undefined`). Pick a model like Simple or
  Cohort first.
- **Nothing happens after queuing** — the worker runs on the
  `course_repo_conversion` scheduler task (every minute). Check
  `/settings/scheduler.php` and the job's status on the course editor.
