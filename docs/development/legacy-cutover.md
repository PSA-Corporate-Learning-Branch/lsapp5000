# Legacy Cutover Runbook

The plan to retire the legacy `/lsapp/` app and promote `/lsapp5000/` to the
canonical production app. Designed around a Friday-PM shutdown / Monday-AM
relaunch with the app dark over the weekend.

> **Audience**: this is for the operator running the cutover (Allan). Comms
> and audience-facing messaging live elsewhere.

---

## Strategy overview

- **Friday 16:00**: legacy goes read-only, then offline. User-facing
  "We're upgrading — back Monday" page replaces both apps.
- **Friday 16:00 – Saturday**: final data dump from legacy → import locally
  into a clean lsapp5000 DB → reconcile → ship to production.
- **Sunday**: smoke test, fix anything found, rest.
- **Monday 08:00**: open access, watch logs.

The new app stays at `/lsapp5000/` forever — we do **not** rename
directories. `/lsapp/` becomes a redirect. This is the single biggest
risk-reducer in the whole plan: no path renames, no IIS site reconfig
beyond a rule, no "did we miss a hardcoded URL" worry.

---

## T-2 weeks: dress rehearsal

The cutover runs a script we've already run dozens of times. Build that
muscle memory now.

- [ ] Confirm nightly sync (`tools/import_csv_data.php` + freshen) is
      running on production lsapp5000. If not, get it scheduled.
- [ ] Run `php tools/verify-import.php` against production lsapp5000 and
      confirm it returns a clean PASS. Fix any FAIL/WARN that shouldn't be
      there.
- [ ] Walk this runbook end-to-end on a local copy. Time each step. Note
      where you got stuck.
- [ ] Prepare the "we're upgrading" static HTML page that will sit at
      both `/lsapp/` and `/lsapp5000/` over the weekend.

## T-1 week: announce + freeze churn

- [ ] Send the all-staff announcement: "Legacy LSApp goes offline Friday
      <date> at 16:00. App returns Monday <date> at 08:00 on the new
      version at the same URL."
- [ ] Stop merging non-critical changes to lsapp5000. Anything risky
      should land *next* Monday, not cutover Monday.
- [ ] Tag the lsapp5000 commit you intend to cut over with:
      `git tag cutover-candidate && git push --tags`.

## T-1 day (Thursday): final dry-run

- [ ] Pull latest legacy CSV/JSON dump (whatever the nightly does).
- [ ] Run `./scripts/cutover-import.sh --confirm` (see below) into a
      scratch storage dir locally.
- [ ] Run `php tools/verify-import.php`. Expect **PASS**.
- [ ] Spot-check 5 random courses, 5 classes, 5 people in the local app
      browser. Looking for: dates parse, names render, images load,
      taxonomies attached.
- [ ] Confirm rollback: production lsapp's DB and `legacy-data/` are
      backed up somewhere you can find under stress.

---

## Friday — cutover day

### 15:30 — final warning

- [ ] Send "going dark in 30 minutes" reminder.
- [ ] On the lsapp5000 production server, take a fresh backup of the
      current DB (`storage/course_management.db`) and the secondary DBs
      (`newsletters.db`, `content_inventory.db`, `surveys.db`) — these
      contain user-generated data from the testing period that we want to
      preserve through the cutover.

### 16:00 — legacy goes offline

- [ ] Drop a `App_Offline.htm` (or equivalent IIS maintenance page) into
      both `/lsapp/` and `/lsapp5000/` web roots. Both apps now show the
      same "back Monday morning" page.
- [ ] Confirm in a private window that you cannot reach either app.

### 16:15 — final data export from legacy

- [ ] On the legacy server, run:
      `php export-for-lsapp5000.php /tmp/legacy-cutover --tar`
      That writes the export directory and a `.tar.gz` next to it
      containing all the CSV/JSON files lsapp5000 expects, plus the
      `reviews/` and `course-change-requests/` subdirectories.
- [ ] Capture the timestamp printed by the script.
- [ ] Copy the tarball to a safe location AND to your local machine.

### 17:00 — local migration

On your laptop:

- [ ] `git checkout cutover-candidate` in lsapp5000.
- [ ] Drop the fresh `legacy-data/` tarball into place.
- [ ] Run the cutover script (see "Cutover script" below).
- [ ] `php tools/verify-import.php` → expect **PASS**.
- [ ] `php tools/cutover-reconcile.php` (see below) → compares row counts
      between legacy SQLite and new lsapp5000 SQLite directly.
- [ ] Open the local app in a browser. Smoke test:
  - [ ] Login works (DEV_USER override)
  - [ ] Dashboard renders
  - [ ] Search returns results
  - [ ] A known course's detail page renders with team, classes,
        partners, content folder
  - [ ] /classes shows upcoming classes correctly
  - [ ] /teams renders the org chart

### 19:00 — ship to production

- [ ] Tarball the freshly-imported `storage/` directory (the DB + any
      secondary DBs). Exclude `uploads/`, `sync/`, `audit/`, etc. — those
      stay on the production server.
- [ ] SCP/copy to the production lsapp5000 server.
- [ ] On production: stop IIS app pool for lsapp5000.
- [ ] Move the existing `course_management.db` to
      `course_management.db.pre-cutover-<date>`.
- [ ] Drop in the new DB.
- [ ] **Preserve carefully** these tables from the pre-cutover backup
      (they contain testing-period data created in lsapp5000):
  - [ ] `audit_log`
  - [ ] `page_feedback_threads`, `page_feedback_comments`,
        `page_feedback_comment_mentions`, `page_feedback_attachments`,
        `page_feedback_relationships`, `page_feedback_sync_runs`
  - [ ] `saved_queries`
  - [ ] `app_settings` — DO NOT overwrite, contains encrypted CHES
        creds, etc. (Or re-apply settings from settings UI post-cutover.)
  - [ ] `email_templates` — if templates were edited in lsapp5000,
        merge those back over the seeded versions.
  - [ ] `storage/partner_contact_requests.json`
  - [ ] `uploads/` directory entirely (profile images, change-request
        attachments)
  - [ ] secondary DBs: `newsletters.db`, `content_inventory.db`,
        `surveys.db` — keep production versions, the import doesn't
        touch them.
- [ ] Start IIS app pool. Smoke test in a private window.
- [ ] Remove the `App_Offline.htm` from `/lsapp5000/`.

### 20:00 — flip /lsapp/ → redirect

- [ ] Replace `/lsapp/`'s `App_Offline.htm` with a small `index.php` (or
      IIS rewrite rule) that 301-redirects every URL to the same path
      under `/lsapp5000/`. Or, if URLs differ, redirect to home.
- [ ] Test a known legacy URL — confirm it lands somewhere sensible on
      the new app.

---

## Saturday — buffer day

Reserved for fixing whatever Friday surprised you with. If everything
went clean Friday, don't touch anything. This is your safety net, not a
work day.

- [ ] Spot-check the production lsapp5000 app once. Smoke test only.
      Don't poke at things.

## Sunday — final readiness

- [ ] Final smoke test from a fresh browser session.
- [ ] Confirm scheduled tasks are running (`/settings/scheduler.php`).
      No alarms in the run history.
- [ ] Confirm CHES email send works (trigger a test from
      `/settings/email-notifications.php`, super only).
- [ ] Update any banner messages or "this is the new system" notices.

## Monday 08:00 — open

- [ ] Watch the audit log and PHP error log live for the first 30
      minutes. Have a hotfix branch checked out.
- [ ] Be available on Slack/Teams for the first hour.
- [ ] Keep `/lsapp/` redirect in place indefinitely — drop it only after
      a quarter or two when no one's hitting it.

---

## Cutover script

Distinct from `scripts/setup.sh` — that script runs the historical
migration scripts, which are no-ops on a fresh schema (the columns they
add are already in `database/schema.sql`). For the cutover, use the
boring, single-purpose `scripts/cutover-import.sh`:

```
./scripts/cutover-import.sh --confirm
```

It does exactly this:

1. Refuse to run if `--confirm` is not passed.
2. Back up the existing DB to `course_management.db.cutover-backup-<ts>`.
3. Create fresh DB from `database/schema.sql`.
4. `php tools/import_csv_data.php`
5. `php tools/verify-import.php`
6. `php tools/cutover-reconcile.php` (legacy DB vs new DB row counts)
7. Print a clear PASS/FAIL banner.

Skipped vs setup.sh:
- All `migrate_*.php` scripts (already in schema)
- Newsletter / surveys / content inventory imports — these run separately
  if needed; they don't change at cutover.

---

## Rollback plan

The window is the weekend. If Monday morning shows a blocking issue:

1. Stop the lsapp5000 app pool.
2. Restore `course_management.db.pre-cutover-<date>`.
3. Remove the `/lsapp/` redirect; restore the old IIS config that had
   `/lsapp/` serving the legacy app.
4. Bring legacy back online.
5. Send "we hit a snag — back on the old version while we fix it" comms.

You should be able to do this in <30 minutes. Practice it once during
the dress rehearsal.

---

## Open questions to resolve before cutover day

- [ ] What's the `app_settings` migration story? Either re-enter via UI
      post-cutover, or copy that table specifically from the production
      backup.
- [ ] Is the `LSAPP_ENCRYPTION_KEY` env var stable across the cutover?
      If it changes, all encrypted `app_settings` are unreadable.
- [ ] Confirm which `course-change/requests/` directory path the
      production legacy server actually uses (singular or plural) — the
      export script tries both, but document the canonical location once
      verified.
