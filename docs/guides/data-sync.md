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
- Matches courses by ELM Course ID
- Updates changed fields on existing courses (each field change is logged)
- Inserts new courses that do not yet exist
- Removes courses no longer in the feed from the LearningHUB listing (unless flagged as persistent)
- Reactivates previously deactivated courses if they reappear in the feed

**Stage 3 -- Publish JSON Feeds:**
- Generates three JSON files for the LearningHUB website:
  - **Course catalog** -- all active HUB courses with full metadata
  - **Active partners** -- partners with at least one active HUB course
  - **Development partners** -- development partner data alongside course information

All changes are logged to a sync log file and recorded in the audit trail. The log shows every field that changed, what it changed from and to, and whether each course was new, updated, reactivated, or unchanged.

## How feed publishing decides what to include

A course's relationship to the LearningHUB feed is controlled by a small set of flags on the `courses` table. Reading them together can be confusing because they evolved in pieces — this section explains what each one does.

### The main gate: `hub_published`

`hub_published` is the **only** flag that determines whether a course is published to the feed. Stage 3 (`sync/feed-publish.php`) reads `WHERE Status = 'Active' AND hub_published = 1 AND LearningHubPartner IS NOT NULL AND (hub_expires_at IS NULL OR DATE(hub_expires_at) > DATE('now'))`. If the course doesn't pass that filter, nothing else matters — it's not on the feed.

`hub_published` is set by Stage 2 in two cases:
- **`1`** when a course is present in the current ELM feed
- **`0`** when a course was previously synced but is no longer in the ELM feed *and* is not flagged persistent (see below)

Admins can also edit `hub_published` directly via the course edit form, and partners creating courses through the partner portal get `1` automatically.

### Auto-drop date: `hub_expires_at`

`hub_expires_at` is an optional date that controls when a course automatically drops off the HUB feed. It applies to **all** courses regardless of platform or persistence state — particularly useful for courses added by corporate partners through systems other than the PSA Learning System (ELM), which don't go through the ELM sync machinery. When the date has passed, the publisher's WHERE clause excludes the course; no special "no longer available" treatment is shown.

### Not-yet-effective gate: `effective_date`

`effective_date` is the date a course becomes live. The publisher excludes a course while its effective date is still in the future, so a course staged ahead of time won't appear on the HUB until the date arrives — even if it is Active and `hub_published = 1`. The same rule blocks setting a course to **Active** before its effective date on the edit form, and `course.php` shows a "Not yet effective" banner until the date passes.

Only a valid ISO date (`YYYY-MM-DD`) in the future gates a course. Empty values, past dates, and legacy free-text (`DATE()` returns NULL) impose no gate — the WHERE clause is `(effective_date IS NULL OR effective_date = '' OR DATE(effective_date) IS NULL OR DATE(effective_date) <= DATE('now'))`. The shared `pendingEffectiveDate()` helper (`includes/helpers.php`) is the single source of truth for "not yet effective" across activation, publishing, and the banner.

### Registration URL behaviour: `HubIncludeSync`

`HubIncludeSync` controls how the **registration URL** is built for a feed item. It does **not** control whether the course appears.

For PSA Learning System courses, the publisher constructs an ELM deep-link from `ELMCourseID`. For other platforms, it uses `RegistrationLink`. The `HubIncludeSync` flag overrides the PSA Learning System default: when set to `'No'`, the publisher falls back to `RegistrationLink` even though the platform is PSA Learning System.

The legitimate use case is a course that should appear on the HUB but where the ELM URL must be suppressed — for example, a supervisor-restricted course where exposing the public ELM URL is undesirable. Today the database has one such row: "Fierce Conversations (Restricted to Supervisors)". For everyday courses managed by Stage 2, `HubIncludeSync` is set to `'Yes'`/`'No'` in lockstep with `hub_published` and has no independent effect.

### Persistence (the "keep this on the HUB after ELM drops it" escape hatch)

A small set of courses need to stay on the HUB even after they disappear from the ELM feed — typically because they're managed manually outside ELM, or because the registration has been moved elsewhere but partners still want learners to find the course listing. This is handled by three columns:

- **`hub_persistent`** — admin-set flag (the "Persist on HUB" checkbox on the course edit form). `1` means "keep this on the HUB if ELM drops the course." Stage 2 reads this when a course goes missing from the feed: if persistent, it leaves `hub_published` untouched and flips `hub_persist_state` to `'inactive'`. If not persistent, it flips `hub_published` to `0` and `HubIncludeSync` to `'No'`.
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

- **Enrolled** -- confirmed registrations
- **Reserved** -- reserved seats
- **Pending Approval** -- registrations awaiting manager approval
- **Waitlisted** -- overflow waitlist
- **Dropped** -- cancelled registrations

Classes that exist in the CSV but not in the database are logged as skipped (they may belong to courses not yet synced). Classes in the database that are not in the CSV are left unchanged.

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

- Course data imported by sync is displayed in the [Course Catalog](courses-and-classes.md)
- Class enrolment numbers appear on the [Class Detail](courses-and-classes.md) page
- Sync changes are recorded in the [Audit Log](admin/audit-log.md)
- Published JSON feeds are consumed by the LearningHUB partner portal
- Dashboard metrics reflect the latest sync data -- see [Analytics and Reports](analytics-and-reports.md)
