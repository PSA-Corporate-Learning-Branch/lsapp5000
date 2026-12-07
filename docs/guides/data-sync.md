# Data Sync

This guide covers the data synchronization system -- importing course and enrolment data from the Enterprise Learning Management system (ELM/PeopleSoft) and publishing a JSON feed for the LearningHUB website. The sync system lives at `/sync/`.

## Overview

The sync system bridges the Course Management System with ELM (the BC Government's Enterprise Learning Management system built on PeopleSoft). It handles two types of imports:

1. **Course Catalog Sync** -- imports and updates course data including status, partner, platform, delivery method, and LearningHUB fields
2. **Enrolment Sync** -- updates class-level enrolment numbers (enrolled, reserved, pending, waitlisted, dropped)

After importing, the system publishes JSON feeds that the LearningHUB website consumes.

## Sync Dashboard

Navigate to **Sync** from the main navigation to access the sync dashboard.

![Sync dashboard with upload forms and processing controls](../screenshots/data-sync/sync-dashboard.png)

The dashboard has three sections:

- **Course Catalog Sync** -- upload area for course data CSV files
- **Enrolment Sync** -- upload area for enrolment data CSV
- **Manual Processing** -- collapsed panel for re-running individual stages without re-uploading files

## Course Catalog Sync

The course sync is a two-step process: download from ELM, then upload to the sync dashboard.

### Step 1: Download from ELM

Run both queries on the ELM system and save the results as CSV files. Links to both queries are provided directly on the sync dashboard.

**GBC_LEARNINGHUB_SYNC2** -- the primary course data query. This returns:

- Course ID, name, short name, status
- Description and abstract
- Delivery method and audience
- Partner codes
- Platform information
- LearningHUB publication flags
- Active/inactive status

**GBC_ATWORK_CATALOG_KEYWORDS** -- search keywords associated with each course. These are merged with the course data during processing.

When downloading from ELM, choose **"CSV Text File"** format. Save both files to your local machine.

**Tip:** Run both queries close together in time to ensure consistency. If the keyword query is run hours after the course query, new courses may not have their keywords included.

### Step 2: Upload and Process

On the sync dashboard:

1. Select the course data CSV file (GBC_LEARNINGHUB_SYNC2)
2. Select the keywords CSV file (GBC_ATWORK_CATALOG_KEYWORDS)
3. Click **Upload and Process**

The system runs three stages automatically:

**Stage 1 -- Merge and Filter:**
- Combines the two CSV files, matching keywords to courses
- Groups keywords by course ID
- Maps partner codes to partner records in the database
- Filters to government-accessible courses
- Normalizes delivery method values

**Stage 2 -- Sync to Database:**
- Matches each feed course to a database course by **Item Code**, falling back to the **ELM Course ID** when the Item Code doesn't match (see [How courses are matched](#how-courses-are-matched) below)
- Updates changed fields on existing courses (each field change is logged)
- Inserts new courses that do not yet exist (skipping any whose name would collide with an existing course)
- Removes courses no longer in the feed from the LearningHUB listing (unless flagged as persistent)
- Reactivates previously deactivated courses if they reappear in the feed

**Stage 3 -- Publish JSON Feeds:**
- Generates three JSON files for the LearningHUB website:
  - **Course catalog** -- all active HUB courses with full metadata
  - **Active partners** -- partners with at least one active HUB course
  - **Development partners** -- development partner data alongside course information

All changes are logged to a sync log file and recorded in the audit trail. The log shows every field that changed, what it changed from and to, and whether each course was new, updated, reactivated, or unchanged.

### How courses are matched

Stage 2 reconciles each row in the processed feed against the `courses` table using a two-key strategy. This was **re-keyed in June 2026**: the sync previously matched on the ELM Course ID alone, which broke whenever the Course ID was blank. The matching/reconcile/sweep logic now lives in the tested, side-effect-free services `sync/includes/course_matcher.php` and `sync/includes/course_sync_service.php`.

- **Primary key — Item Code.** The course's ELM **Item Code** (`courses.item_code`, ELM's *Course Code*) is normalized (`UPPER(TRIM())`) and matched against the feed's Item Code. It is the stable, admin-entered identifier, so it is tried first. Blank Item Codes never match.
- **Fallback key — ELM Course ID.** When the Item Code doesn't match, the sync falls back to the **ELM Course ID** (`courses.elm_course_id`, the PeopleSoft `LM_CI_ID`). Blank Course IDs never match.

**Identity backfill (bidirectional).** When a course matches on one key but is missing the other, the sync fills the gap: matching on Item Code backfills a blank `elm_course_id` (which is what builds the registration link), and matching on the Course ID backfills a blank `item_code`. This is why an active PSA Learning System course that's missing its Course ID usually just needs a sync run — the sync populates it from the Item Code. (See [Course identifier readiness](#course-identifier-readiness-course-pages) below.)

**Conflict policy.** If both sides carry a value but they disagree, the **feed wins for the ELM Course ID** (ELM is the system of record for `LM_CI_ID`, so the DB value is overwritten and the change is logged), and the **database wins for the Item Code** (the admin-entered Course Code is authoritative, so the feed value is ignored and the discrepancy is flagged).

**Name-collision guard.** An *insert* that would create a second course with a name that already matches an existing course is skipped rather than duplicating the course, and a notification email (template `course-sync-duplicate-detected`) is sent to super-admins to reconcile by hand.

**Removal sweep.** Courses no longer present in the feed are matched for removal by the unique `course_id` — never by either ELM identifier — so a blank or shared ELM key can't cause the wrong course to be dropped from the HUB listing.

### Course identifier readiness (course pages)

An **Active** PSA Learning System course needs both identifiers: the **Item Code** (the sync's match key) and the **ELM Course ID** (which builds the registration link). `course.php` and `course_edit.php` flag a missing identifier, and — because the Course ID is normally backfilled by the sync from the Item Code — they distinguish two cases for a missing **Course ID** (logic shared in `psalsElmIdentifierAlert()`, `includes/course_edit_service.php`):

- **Pending (warning).** The Item Code is present but **no course sync has completed since the course was made Active**. The sync hasn't had its chance yet — running a course sync should backfill the Course ID from the Item Code.
- **Broken (danger).** A course sync **has** completed since the course was made Active, yet the Course ID is still empty. The Item Code isn't matching anything in the ELM feed (or the feed carries no `LM_CI_ID`) — verify the Item Code against ELM.

"Made Active" is read from the audit log — the most recent `status → Active` transition — so a course that is deactivated and reactivated is judged against its *current* active spell. A missing **Item Code** is always a danger: without it the sync has no key to match on, so the Course ID can never arrive on its own.

## How feed publishing decides what to include

A course's relationship to the LearningHUB feed is controlled by a small set of flags on the `courses` table. Reading them together can be confusing because they evolved in pieces — this section explains what each one does.

### The main gate: `hub_published`

`hub_published` is the **only** flag that determines whether a course is published to the feed. Stage 3 (`sync/feed-publish.php`) reads `WHERE status = 'Active' AND hub_published = 1 AND learninghub_partner_id IS NOT NULL AND (hub_expires_at IS NULL OR hub_expires_at = '' OR DATE(hub_expires_at) > DATE('now'))`. If the course doesn't pass that filter, nothing else matters — it's not on the feed.

`hub_published` is set by Stage 2 in two cases:
- **`1`** when a course is present in the current ELM feed
- **`0`** when a course was previously synced but is no longer in the ELM feed *and* is not flagged persistent (see below)

Admins can also edit `hub_published` directly via the course edit form, and partners creating courses through the partner portal get `1` automatically.

### Auto-drop date: `hub_expires_at`

`hub_expires_at` is an optional date that controls when a course automatically drops off the HUB feed. It applies to **all** courses regardless of platform or persistence state — particularly useful for courses added by corporate partners through systems other than the PSA Learning System (ELM), which don't go through the ELM sync machinery. When the date has passed, the publisher's WHERE clause excludes the course; no special "no longer available" treatment is shown.

### Not-yet-effective gate: `effective_date`

`effective_date` is the date a course becomes live. The publisher excludes a course while its effective date is still in the future, so a course staged ahead of time won't appear on the HUB until the date arrives — even if it is Active and `hub_published = 1`. The same rule blocks setting a course to **Active** before its effective date on the edit form, and `course.php` shows a "Not yet effective" banner until the date passes.

Only a valid ISO date (`YYYY-MM-DD`) in the future gates a course. Empty values, past dates, and legacy free-text (`DATE()` returns NULL) impose no gate — the WHERE clause is `(effective_date IS NULL OR effective_date = '' OR DATE(effective_date) IS NULL OR DATE(effective_date) <= DATE('now'))`. The shared `pendingEffectiveDate()` helper (`includes/helpers.php`) is the single source of truth for "not yet effective" across activation, publishing, and the banner.

### Excluding a course from the sync: `hub_include_sync`

`hub_include_sync` says whether the ELM sync manages a PSA Learning System course. It defaults to `1`, so every course is in the sync unless a person takes it out. `0` means exactly one thing: **a person excluded this course from the sync** (#575). The only way to change it is the **Managed by the ELM sync** checkbox on the course edit form, which is shown for PSA Learning System courses. The sync reads the flag and never writes it.

While the box is ticked, the sync owns the course's HUB listing. It publishes the course while the processed feed contains it and takes it off when it leaves (unless **Persist on HUB** is set). The **Include in HUB** checkbox is locked, and saving the form never changes `hub_published`. A new PSA Learning System course goes on the HUB once ELM carries it, not when someone ticks a box.

Untick it only when the sync has to leave a course alone. An excluded course affects two things:

1. **Stage 2 skips it entirely.** The sweep doesn't remove it when the processed feed lacks it. A feed match doesn't update its fields, publish it or pull it back into the sync, though it still counts as matched, so it is never inserted again as a duplicate. Both cases are logged as "Excluded from sync (left untouched)". This mirrors the legacy sync, which skipped `HubIncludeSync='no'` courses. It is for courses the processed feed can never carry, such as **Annual Review**, which Stage 1 always drops because ELM's keywords export has no learning-partner keyword (Type ID 1039) for it, but which must stay on the HUB anyway. The **Include in HUB** checkbox and the **Registration Link** field are editable for these courses.
2. **The registration URL.** For a sync-managed PSA Learning System course with an `elm_course_id`, the publisher constructs an ELM deep link. For an excluded course it uses the hand-entered `registration_link`, which can point at, for example, an ELM search-results URL. The publisher also uses `registration_link` for a sync-managed course that has no `elm_course_id` yet. Other platforms always use `registration_link`.

The deliberate exclusions: "Annual Review" (not carried through Stage 1) and "Fierce Conversations (Restricted to Supervisors)" (ELM URL suppressed; also persistent).

**Why it changed.** Until #575 the flag defaulted to `0`, so a `0` could mean "not picked up yet", "swept by the sync" or "excluded by a person". The sync guessed which from `hub_published`: it set the flag to `1` when it adopted a course and to `0` when it swept one. Ticking **Include in HUB** on a course the sync hadn't adopted yet therefore excluded it from the sync permanently, without saying so. `tools/migrate_hub_include_sync_default.php` moved every course to `1` except the two exclusions above.

### Persistence (the "keep this on the HUB after ELM drops it" escape hatch)

A small set of courses need to stay on the HUB even after they disappear from the ELM feed — typically because they're managed manually outside ELM, or because the registration has been moved elsewhere but partners still want learners to find the course listing. This is handled by three columns:

- **`hub_persistent`** — admin-set flag (the "Persist on HUB" checkbox on the course edit form). `1` means "keep this on the HUB if ELM drops the course." Stage 2 reads this when a course goes missing from the feed: if persistent, it leaves `hub_published` untouched and flips `hub_persist_state` to `'inactive'`. If not persistent (and not excluded from the sync — see `hub_include_sync` above, which is checked first), it sets `hub_published` to `0`. Note persistence only *shields* an already-published course — it never (re)publishes one: setting Persist on an unpublished course leaves it off the HUB.
- **`hub_persist_state`** — `'active'` or `'inactive'` (the "Persist State" dropdown, labelled **Active** / **Retired** in the UI). Controls whether the HUB shows a working Launch button. Stage 2 flips it to `'inactive'` automatically when a persistent course drops out of ELM. Stage 3 emits it as `_persist_state` in the feed JSON, **only when `hub_persistent = 1`**.
- **`hub_persist_message`** — admin-set text (the "Persist Message" field). Stage 3 emits it as `_persist_message`, **only when `hub_persistent = 1`**.

#### What each combination does on the HUB

| `hub_persistent` | `hub_persist_state` | `hub_persist_message` | Result on the HUB |
|---|---|---|---|
| `0` (off) | — | — | Normal course. If it drops from ELM, Stage 2 removes it from the HUB listing. |
| `1` (on) | `active` | *(empty)* | Stays on the HUB with a working Launch button. No note. |
| `1` (on) | `active` | *(text)* | Stays on the HUB with a working Launch button **plus an explanatory note**. Use this for a live course that needs a caveat (e.g. "Refreshed annually; next intake opens in January"). |
| `1` (on) | `inactive` | *(text)* | Stays on the HUB but the **Launch button is replaced by the message** — a tombstone for a retired course (e.g. "This course has retired; see [new version]"). |
| `1` (on) | `inactive` | *(empty)* | Discouraged: tombstone with no explanation. Always pair a Retired course with a message. |

The intent split: **`hub_persistent`** is admin *intent* ("retain this course"), while **`hub_persist_state`** is current *status* ("is it still launchable?"). Stage 2 owns the status — it auto-retires a persistent course when ELM stops listing it — but an admin can also set the state manually for courses that never came through ELM.

> **Theme caveat (as of this writing):** the live LearningHUB theme only renders `_persist_message` when `_persist_state` is `inactive`. The "active + message" combo above is supported by the feed and this app, but **the message will not appear on the HUB until the theme is updated** to render `persist_message` whenever it is present, independent of state. Tracked as a follow-up in the [`wp-learninghub-theme`](https://github.com/PSA-Corporate-Learning-Branch/wp-learninghub-theme) repo (`single-course.php` and `template-parts/course/single-course.php`). The `wp-learninghub-plugin` already writes both values to post meta.

Note that `hub_expires_at` is **not** persist-specific — see "Auto-drop date" above. It applies to all courses regardless of persistence.

In practice the persist sub-feature is used by a tiny number of courses (currently two).

## Where the feeds are published (production wiring)

Stage 3 writes three files into **`PUBLISH_DIR`**:

- `bcps-corporate-learning-courses.json` — the course catalog (JSON Feed 1.0)
- `bcps-corporate-learning-partners.json` — active partners, admin contacts stripped
- `bcps-development-partners.json` — development partners with contacts

`PUBLISH_DIR` defaults to `storage/publish/` and can be overridden with a `define('PUBLISH_DIR', ...)` in `config.local.php`. Production uses the default.

The public side serves that directory at **`https://learn.bcpublicservice.gov.bc.ca/learning-hub/publish/`** via an NTFS directory junction on the NonSSO host:

```
E:\WebSites\NonSSOLearning\learning-hub\publish  →  E:\WebSites\keplerlms-data\storage\publish
```

The NonSSO app pool only needs **read** access on the publish folder — the app never writes into the public webroot (that direct-write approach is what broke in the legacy app when app-pool identities changed). This mirrors how the iCal feed is served (`storage/ical-publish` behind its own junction).

The public base URL lives in the **`FEED_PUBLIC_BASE`** constant (`includes/config.php`, overridable in `config.local.php`). It feeds the `feed_url` metadata inside the course feed and the "Published Feeds" links on the sync page — if the serving URL ever moves again, change it there.

Two cautions:

- **Never point the junction (or `PUBLISH_DIR`) at a folder that contains anything but the feeds.** `keplerlms-data\` itself holds `storage\` — the SQLite database, logs, and uploads — and junctioning the webroot there would make the database a downloadable URL.
- **The feeds lived at `/learning-hub/*.json` (no `/publish/`) until 2026-07-23**, written by the legacy app. Anything still fetching the old path gets a frozen copy of legacy's final publish, not an error — consumers must use the `/publish/` URLs.

The sync page's **Published Feeds** panel shows each feed's last-published time and size (read from `PUBLISH_DIR`) with a link to its live URL — the quickest way to confirm a publish actually landed.

## Enrolment Sync

The enrolment sync updates class-level numbers from a separate ELM query.

![Enrolment sync upload form](../screenshots/data-sync/sync-enrolment.png)

### Running an Enrolment Sync

1. Run the **GBC_CURRENT_COURSE_INFO** query on ELM -- this returns all upcoming classes with enrolment numbers
2. Download as CSV
3. On the sync dashboard, switch to the **Enrolment Sync** tab
4. Upload the CSV file
5. Click **Upload and Process**

Classes are matched by Item Code (the ELM class identifier). For each matched class, the following numbers are updated:

- **Enrolled** -- confirmed registrations (ELM's Enrolled + In-Progress, combined)
- **Reserved** -- reserved seats
- **Pending Approval** -- registrations awaiting manager approval
- **Waitlisted** -- overflow waitlist
- **Dropped** -- cancelled registrations

Classes in the database that are not in the CSV are left unchanged. Offerings that exist in the CSV but not in the database (for example, external partner offerings that are not managed as LSApp classes) update no class row -- but they are **not** discarded: every offering is captured in the enrolment feed snapshot (below).

### Enrolment feed snapshot (`elm_course_stats`)

Every enrolment sync also lands the **entire** `GBC_CURRENT_COURSE_INFO` export -- one row per offering, all eleven enrollment-status buckets (including Denied, Completed, Not Completed, In-Progress, Planned, Waived), and the descriptive columns -- into the `elm_course_stats` table, tagged with the sync run and a `captured_at` "as of" timestamp. This is a machine-written cache (no audit triggers); history is kept per run.

The point is to stop discarding data at ingest: the enrolment sync now *lands the full feed* and *separately* updates matched classes. Anything the `classes` table can't hold -- external offerings, the extra status buckets -- survives here for reporting.

- **`elm_course_stats_latest`** is a view returning only the most recent completed enrolment run, so a report needs no run-picking logic.
- To attribute an offering to a course/partner, `LEFT JOIN courses ON courses.item_code = elm_course_stats.course_item_code` (the offering code minus its trailing `-N`), then `LEFT JOIN partners`. External offerings simply don't match and show unenriched.

**Weekly partner stats.** The weekly partner enrolment report is a scheduled newsletter campaign with a saved-query Excel attachment, evaluated fresh at send time against `elm_course_stats_latest`. Because it evaluates at send time, **run the enrolment sync before the weekly campaign goes out** -- the ELM export is a manual upload (there is no API to schedule against), so a stale or skipped sync means stale numbers. Include the snapshot's `captured_at` as a column so the attachment carries its own vintage.

## Sync History

Navigate to **Sync > History** to review all past sync runs.

![Sync history showing past runs with change counts](../screenshots/data-sync/sync-history.png)

The history page shows:

- **Date and time** of each sync run
- **Type** -- course sync or enrolment sync
- **Status** -- completed, failed, or in progress
- **Change counts:**
  - New courses added
  - Courses updated (with changed fields)
  - Courses reactivated
  - Courses unchanged
  - Courses removed from HUB listing

Click any run to view its detailed log, which shows every individual change that was made during that sync.

## Manual Processing

The manual processing panel is collapsed by default on the sync dashboard. Expand it to access controls for re-running individual stages.

This is useful when:

- A sync completed but you need to **re-publish the JSON feeds** after correcting data in the database
- You want to **re-run the merge** step with different filtering logic
- **Debugging** -- you can re-run a single stage to isolate where an issue occurred

The panel shows the most recent uploaded files and allows you to re-process them through any combination of stages.

## Sync Log Details

Each sync run produces a detailed log that records:

- Start and end timestamps
- File names and sizes of uploaded CSVs
- Number of rows read from each file
- For each course: whether it was new, updated, unchanged, reactivated, or removed
- For updated courses: the specific fields that changed with before/after values
- Any errors or warnings encountered
- Summary counts at the end

Logs are stored in `storage/sync/logs/` and are also viewable through the sync history UI.

## Tips

- **Run syncs regularly** -- the course catalog sync should be run whenever significant changes are made in ELM. A weekly cadence works well for most teams. Enrolment syncs should be more frequent (daily or before any reporting).
- **Check the log after each sync** -- review the summary counts and scan for unexpected changes.
- **Use manual processing for corrections** -- if you fix a course directly in the database, re-publish the JSON feeds so the LearningHUB picks up the change.
- **CSV encoding** -- use UTF-8 encoding when downloading from ELM. If you see garbled characters after a sync, the CSV may have encoding issues.
- **Persistent courses** -- courses flagged as "persistent" in the database will not be removed from the HUB listing even if they disappear from the ELM feed. This is used for courses that are managed manually outside of ELM. See [How feed publishing decides what to include](#how-feed-publishing-decides-what-to-include) for the full column-by-column breakdown.

## Cross-References

- Course data imported by sync is displayed in the [Course Catalog](courses.md)
- Class enrolment numbers appear on the [Class Detail](classes.md) page
- Sync changes are recorded in the [Audit Log](admin/audit-log.md)
- Published JSON feeds are consumed by the LearningHUB partner portal
- Dashboard metrics reflect the latest sync data -- see the [Dashboard guide](dashboard.md)
