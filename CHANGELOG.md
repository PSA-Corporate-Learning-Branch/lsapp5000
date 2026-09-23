# Changelog

All notable user-facing and operational changes to lsapp5000 are recorded here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
This project deploys continuously rather than cutting tagged semver releases, so
entries are grouped by date and reference the merged PR (`#NNN`). Internal-only
churn (refactors, test-only changes, doc edits) is generally omitted — the full
history lives in git and the pull requests.

This changelog begins **2026-06-07**; for changes before that point, see the git
history and closed PRs.

## [Unreleased]

### Added
- **Service Requests separates Courses and Classes.** (#448) Course requests
  and changes are grouped together, while the Classes section supports new
  offerings and an inline course-to-class picker for existing class changes.
  The class picker shares the class page's Service Request form and returns
  to the class after submission.
- **The course filter sidebar explains its own terms.** (#450) Every filter term
  now carries a small icon that reveals what it means. Topics, delivery methods,
  completion models and audiences show the description already held against them
  in the taxonomy, so the words are maintained in one place rather than written
  twice. Statuses and the publishing flags have descriptions written for them.
  The four publishing flags additionally link through to the relevant guide,
  since they describe how the app behaves rather than what a term means.
- **Courses now default to showing Active courses.** (#450) Untick every status
  to see all of them, as before. **Draft** is also filterable now — it is a real
  course status that previously had no checkbox, so those courses could not be
  found from this page.

### Changed
- **The publishing filters are no longer labelled as statuses.** (#450)
  LearningHUB, Open Access, Persistent and GitHub sat under the Status heading
  but do not behave like statuses: ticking one narrows the results, where
  ticking a status widens them. They now have their own **Publishing** group.
  Existing bookmarked filter links are unaffected.
- The filter sidebar is tidier — groups are separated by rules rather than wide
  margins, and a collapsed group shows how many of its options are selected.

### Fixed
- **CLP admins can make courses inactive without setting an expiration date.** (#495)
  The LearningHUB partner dashboard now offers Active/Inactive controls for approved
  non-ELM courses, with a CLP Admin Guide linked from the dashboard.
- **Change request attachments can be removed, and more file types can be
  attached.** (#439, #440, #446) Three separate faults in the same feature.
  In the create wizard, **Remove** next to the first file did nothing and jumped
  to the next step — the button posts the file's list position, and position `0`
  read as "nothing to remove". On the edit page there was no way to remove an
  attachment at all; each file now has a **Remove** tick box that applies when
  you save. HTML, PowerPoint and saved Outlook messages (`.msg`/`.eml`) can now
  be attached — previously an unsupported file did not merely fail to attach, it
  discarded the description, links and comment you had just written, and on the
  create wizard the entire eight-step draft. An attachment that cannot be
  accepted is now skipped and named, and the rest of your work is saved.
- **Attachments carried over from the previous system are labelled instead of
  offering a broken link.** (#439) The migration recorded which files each
  request had but never copied the files themselves, so every pre-cutover
  attachment — 73 files across 63 requests — was a link that reported "file not
  found" when clicked. Those are now shown as **File missing** with an
  explanation. Run `tools/migrate_legacy_change_files.php --source=<legacy
  files dir> --apply` on the server to copy the files across; the labels
  disappear as the files arrive.
- Downloaded attachments keep their original name. Spaces and other characters
  were percent-encoded into the saved filename, so `My Report.pdf` arrived as
  `My%20Report.pdf`.

### Added
- **Partner administrators are identified as such in the people directory and on
  their profiles.** (#458) Since #453 moved them into the `people` table they
  have been indistinguishable from Corporate Learning Branch staff. A profile
  now names the partner organization(s) the person administers, links through to
  the partner, and says plainly that they are not a Branch employee; the people
  list shows the organization name beside a **CLPA** badge rather than a bare
  flag. The role label follows the stored role, so a CLP Committee member is not
  described as an administrator and legacy `Unknown` values are not rendered at
  all.

### Security
- **Learning-partner administrators are now a distinct kind of account.** (#453)
  Partner admins are moving into the shared `people` table so the app keeps one
  identity store instead of two, but a `people` row has always meant "internal
  staff" and grants `role_level` 0 — which is the whole internal app. A new
  `people.account_type` (`staff` | `partner` | `external`) separates *what kind
  of account this is* from *what it may do*, and `requireAuth()` sends a
  `partner` account to the LearningHUB rather than into the app. Partner
  accounts are excluded from assignment pickers, are audited against the
  employee directory for name/email/title but never filed into a Corporate
  Learning team, and are labelled **Partner** in the people directory. Nobody
  holds a `partner` account until the backfill runs — this change only makes it
  safe to create one. Run `tools/migrate_people_account_type.php`.

### Fixed
- **The Claim button on an already-assigned change request works again below
  1200px, and now works with JavaScript off.** (#477, closes #456) The shared
  person card wrapped its extra-content slot in `d-none d-xl-inline`, which is
  right for the decorative role badges the slot was built for and wrong for an
  action — so a change request assigned to someone else could not be claimed on
  a laptop or a tablet, with no visible reason why. The slot is now always
  visible and owns its own spacing, and both the assigned and the unassigned
  branch render one shared Claim control instead of a button each, which is how
  they drifted apart in the first place. Claiming is a plain form submission
  rather than a `fetch()` that reloaded the page anyway, so it no longer depends
  on JavaScript, and `update-claim.php` redirects back to the request with a
  flash message instead of answering with JSON. Change request pages now display
  flash messages at all, which they never did.
- **Facilitators can sync survey responses and export them.** (#478, closes #476)
  Evaluation results were behind an admin-only Sync Responses button, so a
  facilitator wanting to review feedback with the room right after a session had
  to find an admin or wait for the nightly sync — by which point nobody goes
  back to it. Sync and CSV export are now open to any authenticated user, which
  matches what the surveys area already allowed: its report view has always been
  readable by everyone, so this is the same data with a working button in front
  of it. Editing a survey's configuration stays admin-only and a full re-sync,
  which can rewrite the stored question set, stays super-only. Messages from a
  sync — the 60-second rate limit especially, which is what a room full of
  facilitators will hit — now come back to the page you started from instead of
  redirecting into an admin-only page nobody else can open, and the surveys list
  displays them at all, which it never did.
- **Anyone can add and remove a class facilitator.** (#486) Assigning who teaches
  a class is scheduling work rather than administration, but it was admin-gated,
  so the people actually doing the scheduling had to find an admin first.
  Removal is open for the same reason — an assignment you can add but not take
  back is half a tool. Every change is recorded in the audit log against the
  person who made it. **Assigned Admin** is deliberately not affected: that is
  who owns the class record, and stays admin-only.
- **The people picker stops claiming it did something when it didn't.** (#486)
  Adding a facilitator who was already on the class reported "Facilitator
  added.", and removing someone who was not on it reported "Facilitator
  removed." — so a stale page, or two people working on the same class, looked
  like success. Both now say plainly that nothing changed, as does removing
  someone who is not the assigned admin.
- **Legacy `partner_contacts` import artefacts cleaned up.** (#453, closes #69)
  14 placeholder contacts left by the legacy import (`unknown` /
  `unknown@gov.bc.ca`) are removed — a partner with no contact is more useful
  than one with a fake contact, because it is visibly missing and can be
  chased. Mixed-case IDIRs are lowercased and the two `added_at` formats
  normalized so the column sorts chronologically. Deletions are recorded by the
  existing audit triggers with full prior state. Run
  `tools/partner_contacts_hygiene.php` (dry run by default, `--apply` to
  commit).
- **Two CI security scanners were passing without checking anything.** (#395,
  #396) The Nuclei job had never scanned: `reports/` is gitignored so the
  directory did not exist after checkout, Nuclei aborted trying to create its
  output file, the `| tail` pipe discarded the non-zero exit status, and the
  "is the results file non-empty?" test then read the missing file as *nothing
  found*. Semgrep reported 244 findings and passed too — not because of its
  `continue-on-error`, but because **Semgrep exits 0 on findings unless
  `--error` is passed**. Nuclei now fails when a scan does not complete and
  runs nightly as tier 4 (it takes ~20 min, well over the tier 3 budget);
  Semgrep gates on findings a pull request *introduces* via
  `--baseline-commit`, so the pre-existing set is reported without blocking
  every PR. Findings now upload as a `semgrep-results` artifact — the previous
  `upload-sarif` step had never once succeeded, because code scanning requires
  GitHub Advanced Security, which is not enabled here, so it 403'd silently
  behind its own `continue-on-error` and the findings were recorded nowhere.
- **All GitHub Actions pinned to commit SHAs.** (#399, #400) 36 references used
  mutable tags (`@v4`), which the action's owner can repoint — a rewritten tag
  would execute in CI with repository credentials without a line changing here.
  Adds `.github/dependabot.yml` to keep the pins current, with a 7-day cooldown
  so a newly published version is never proposed on day zero.

### Removed
- **The Codecov upload step.** (#399) It had never uploaded anything —
  `Token required - not valid tokenless upload` — and `fail_ci_if_error: false`
  reported that failure as success, so coverage was generated and discarded on
  every run. Coverage now uploads as a `coverage-clover` artifact. Removing it
  also drops the highest-risk third-party action in the pipeline (Codecov's
  uploader was compromised in 2021) and one more Node 20 action.
- **The `security-checks` CI job.** (#395) Four grep steps that emitted
  `::warning::` on every branch and had no `exit 1` anywhere — it could not
  fail. `scripts/security-scan.php` already runs the same four checks at tiers
  2 and 3 with codebase-tuned allowlists and a real exit code, so the greps
  only added noise (they flagged PDO's `$db->exec(...)` as shell `exec()` on
  every run). Its one unique check, `find -perm /o+w`, cannot fire on a runner:
  git records only the executable bit, so a fresh checkout cannot produce a
  world-writable file.

### Fixed
- **Images in Word imports pointed at the conversion server's own hard drive.**
  (#434) Pandoc rewrites every image reference using the `--extract-media` path
  exactly as it was handed to it, and the documentation importer handed it an
  absolute one — so a page imported from Word committed links like
  `E:\WebSites\keplerlms-data\storage\uploads\docs-conversion\<id>\media\...`,
  which resolve on the conversion host and nowhere else. The pictures themselves
  uploaded correctly the whole time; only the links were wrong. The importer now
  strips the work directory out of pandoc's output before anything downstream
  touches it, so the preview and the committed page both use repo-relative
  `media/` links. **Pages already imported keep their broken links** — re-upload
  the Word document over the page (Update from Word) to repair them.
- **Weekly stats update was missing external partner offerings.** (#375) The
  enrolment sync matched each ELM offering to an LSApp class and updated its
  numbers, discarding everything that didn't match — so partner offerings with
  no LSApp class (and six of the eleven enrollment-status buckets) never reached
  the weekly partner stats report. The sync now **lands the full
  `GBC_CURRENT_COURSE_INFO` export** into a new `elm_course_stats` snapshot every
  run (every offering, every status bucket, tagged with the run and an "as of"
  timestamp) *in addition to* updating matched classes. Point the weekly
  partner-stats saved query at the `elm_course_stats_latest` view (LEFT JOIN
  `courses`/`partners` for attribution) and external offerings reappear. Run the
  enrolment sync before the weekly campaign so the numbers are fresh.

### Changed
- **Analytics: privacy horizons now hold in the backup set and the visitors
  table, and the deletion-safety feed refuses to publish a guess.** (#424)
  Backup snapshots of `analytics.db` are reduced before they are kept — the
  visitors table is dropped and visitor keys, division and branch are cleared,
  then the file is VACUUMed so the deleted pages are actually gone — because a
  monthly snapshot retained for 12 months would otherwise preserve a plaintext
  IDIR and live visitor keys for a year past the 7- and 35-day promises. What
  the snapshot exists to protect is untouched: frozen rollups, freeze state,
  ingest cursors and attribution rules. Visitor rows are now retired as soon as
  no keyed hit still needs them, instead of surviving to the 400-day raw
  retention cutoff as a standing per-person record. The content-inventory
  traffic feed is no longer rebuilt when maintenance detects that ingest is
  behind — it replaced a known-good snapshot with one that marked live content
  as untouched, and the inventory reads a missing row as "no traffic", which is
  the answer that authorises a deletion. The last healthy snapshot is retained,
  its provenance is recorded, and the deletion queue shows a warning when the
  figures are not current. Also: a source that stopped exactly on a batch
  boundary could stay flagged behind forever, blocking rollups and
  de-identification; the hit that triggered a stale-visitor refresh kept the old
  ministry; all-time summaries could report zero hits alongside a positive
  visitor estimate once raw hits were pruned; unknown visitor counts were
  dropped in overview totals and charts; and the Pages report could merge
  several courses sharing a path and link to an arbitrary one of them.
- **Analytics: forged beacons can no longer inflate stats or suppress a
  deletion warning.** (#424) `analytics/collect.php` is public by design, and
  every course auto-accepts its own id as a site key — an id any authenticated
  user knows. A beacon naming one of our own hosts is now rejected: those hosts
  are already covered by their access logs, so accepting one was double
  counting even before considering forgery. The content-inventory traffic feed
  is also restricted to hits parsed from the web server's own logs, since it
  decides whether a file looks abandoned enough to delete and must not be
  writable by anyone who can send an HTTP request.
- **Analytics: the visitor-key pepper is no longer silently replaceable, and
  maintenance cannot stall unnoticed.** (#424) `getAppSetting()` returns null
  both for "no such setting" and for "stored but could not be decrypted", so a
  missing or mismatched `LSAPP_ENCRYPTION_KEY` looked exactly like a first run
  and the pepper was quietly regenerated — orphaning every visitor key ever
  recorded, with no rotation stamp and no log line. It now refuses, and leaves
  the stored value alone since it is still good with the right key. The
  "ingest is behind" skip no longer counts sources that are no longer
  configured (a decommissioned source's last stalled run blocked
  de-identification site-wide and indefinitely while the retention prune
  carried on), and a run of consecutive skips is now counted, reported and
  logged as an error rather than left to be noticed. Manual attribution rules
  pointing at a deleted course are retired so their traffic falls back to the
  unattributed worklist instead of being credited to an id that no longer
  exists. New `appSettingExists()` in `includes/app_settings.php`.
- **Analytics: attribution rules stop churning, and published courses get
  attributed at all.** (#424) The auto-rule sync's "nothing changed" check
  compared a SQLite `ORDER BY` (binary collation) against a PHP sort (which
  compares numeric strings numerically), and course ids are 14-digit numeric
  strings of differing lengths — so the check essentially never matched and the
  entire ~900-row rule set was deleted and reinserted every five minutes.
  Re-attribution now compares the full set of courses claiming each prefix
  rather than only which prefixes exist, so a folder that two courses claimed
  and one abandons no longer leaves its hits credited to the course that walked
  away. And the `auto:published` rule now uses the GitHub repo name the
  publisher actually deploys to instead of the course-name slug — two different
  namespaces, so the rule had matched nothing and a published course site
  recorded no traffic. `parseGitHubRepoUrl()` and `coursePublishSlug()` moved to
  `includes/helpers.php`: they are pure string parsing, and living behind
  `github_client.php` forced every caller through a database connection just to
  read a repo name off a URL.
- **Analytics: ingest cursors are per-directory, and the no-JS beacon works.**
  (#424) `log_files` was keyed on `(source, filename)` with no directory, so
  repointing a source's `log_dir` at a share using the same daily filenames
  made every file look already-read — the historical window was silently
  skipped while new dailies ingested normally, so the source looked healthy.
  The cursor is now keyed on the directory too; existing cursors are migrated
  onto their source's configured directory rather than reset, since resetting
  would re-ingest every log and `hits` has no unique constraint to catch the
  duplicates. `--ignore-before` can now widen the window as its help has always
  claimed: a file closed out *without being read* is recorded as such and
  reconsidered, where previously the "already complete" check ran first and the
  flag could only ever narrow. And the documented `<noscript>` beacon pixel is
  no longer discarded on arrival — it sends only a site key, so it now falls
  back to the Referer for the page URL, while a beacon carrying an unusable
  `u=` is still dropped rather than quietly substituting a different source.
- **Analytics: data minimisation and a crash guard.** (#424) De-identification
  now drops `division` and `branch` from a hit along with its visitor key.
  Nulling only the key left `(ministry, division, branch)` on every row at full
  second precision, and a real `level3_branch` is a handful of people — so
  grouping de-identified rows on that tuple reconstructed the individual trail
  the horizon exists to destroy. Ministry, the actual reporting dimension,
  is unaffected. Job title (`jobcode_desc`) and employment status are no longer
  collected at all — nothing ever read them, and job title beside ministry and
  branch is close to a direct identifier; values already stored are cleared on
  the next maintenance run. The beacon now sends origin and path only, instead
  of full URLs whose query strings landed verbatim in the collector's access
  log next to the username. And an array-valued `?from[]=`/`?to[]=` no longer
  throws an uncaught TypeError on the six analytics pages and the course stats
  tab.
- **Analytics: four correctness fixes from the #424 review.** (#424) Unique
  visitors on the Pages and Ministries views were badly inflated for any range
  that started mid-month — day rollups exist only for the site/source/course
  scopes, so a partially covered month contributed its *entire* unique count
  (a page with 2 real visitors read as ≈42). Partial months are now capped by
  the hit count in the covered window, which is an exact ceiling needing no
  visitor keys. Where two courses claim the same URL prefix, a hand-written
  rule now outranks a derived one instead of the tie breaking on whichever
  course id sorted first with no way to override it, and the attribution page
  distinguishes an identical-prefix collision (one course takes all the
  traffic) from a merely nested prefix, which the old "longest prefix wins"
  note explained wrongly. `tools/analytics-ingest.php` now takes the
  scheduler's per-task lock, so the documented first backfill can no longer
  run concurrently with the every-5-minutes scheduled ingest and silently
  double-count. And `analytics.db` joined the backup registry — its frozen
  rollups hold unique counts that exist nowhere else and cannot be rebuilt by
  re-ingesting.
- **Analytics: the frozen-month rule is now derived from the data, not from the
  current settings.** (#424) A month's unique-visitor figures stop being
  recomputable the moment de-identification destroys the keys behind them, so
  "frozen" is recorded as a fact (`month_state.deidentified_at`) rather than
  re-derived from the horizon each night. Previously, widening the horizon — an
  ordinary settings change — un-froze already de-identified months and rewrote
  their unique counts as zero, irreversibly. Three related failures go with it:
  de-identification is now gated on a per-row watermark, so a late-arriving hit
  can never have its key destroyed before anything counted it; freezing waits
  until every source has ingested past the month end (bounded by a grace window,
  so a dormant source cannot stall it); and re-attribution now invalidates the
  rollups it invalidates — a still-keyed month is recomputed, while a frozen one
  has its hit counts recomputed exactly and its uniques marked **unknown** and
  rendered as "—" rather than left silently wrong.
- **Content Inventory no longer requires superuser access.** (#426) Content search,
  link reports and the deletion queue were gated to super while the content index
  bedded in (#307 Phase 2); all three are now admin, along with approving and
  rejecting deletion batches and the Content Index card on the inventory dashboard.
  Nothing became *more* restrictive — browsing, exporting, inspecting duplicates,
  viewing scan changes and flagging files for deletion stay open to any
  authenticated user. `ContentInventoryAccessTest` pins the levels against the real
  source files so they can't drift back.
- **Docs landing: the Unfiled bucket is grouped by type.** (#372) Rather than one
  long flat list, unfiled pages (no function, team, or section) are now grouped by
  their **type** (Guide / Reference / …) as collapsed sections, matching the
  Browse-by-type facet — since every page already has a type from its path.
- **Docs viewer header redesigned.** (#370) A documentation page now leads with what
  it *is* — its **Section**, **Team**, and **Function** as plain labelled text at the
  top (Section + Team inline above Function; functions link to the function map, teams
  to their team page, and a section's Team resolves from its team scope) — replacing
  the breadcrumb trail so the underlying type folders stay out of the way. Everything
  else moves into the sidebar, inline (no popovers): an **Owner** panel (a person card
  with a hover popover for View Profile / Email / Teams, plus claim/release/assign),
  a **Links** panel (function & section management, each in its own sub-card), and an
  **Actions** menu (Edit / History / GitHub / Export / Update / Archive). **Bookmark**
  stays with the content, and the sync date is abbreviated (`Jul 25, '26`).
- **Docs sidebar consistency.** (#370) The Import Word and New page screens now carry
  the same sidebar as the rest of the hub, and the current page's menu item is
  highlighted (search results highlight nothing — searching is its own state). **Your
  bookmarks** move up under the main menu as a collapsible **card**. On the landing, a
  **For [Team]** section with more than three pages starts collapsed.
- **Docs landing browses by labels, not raw folders.** (#367, Phase 2) The landing's
  "Browse the docs" folder tree is retired. Pages are now surfaced by their app-side
  labels — team sections, **By function**, and a new **Unfiled** bucket (pages not
  yet linked to a function, team, or section — a nudge to organise them via the
  page's Links). The folder tree is reborn as a clean **Browse by type** facet
  (Guide / Reference / Development / …) using the type labels instead of raw folder
  names.
- **New docs are filed by "type", not a raw folder.** (#367, Phase 1) Creating a
  page or importing a Word document now asks for a **type** — Guide, Reference,
  Development, or General — instead of a folder. The type *is* the physical folder
  (`docs/<type>/`); functions, teams, and sections do the in-app organising. The old
  free-form folder picker (and "New folder…") is gone, and an unrecognised type
  falls back to `docs/general/`, never the bare `docs/` root. Existing pages already
  carry their type in their path, so nothing moves.
- **Docs viewer caps the reading width.** (#365) Rendered documentation content no
  longer stretches the full width of the column — it's capped at a comfortable
  prose measure so text stays readable on wide/4K screens. Wide tables scroll
  within the column; the page header and toolbar are unaffected.
- **Documentation dashboard feels like the rest of the hub.** (#361) The dashboard
  now uses the same left sidebar as every other docs page — search box, menu, and
  bookmarks — with its section nav folded in, instead of a bespoke one. The docs
  sidebar menu picks up the `list-group` "navlist" styling (with an active-item
  highlight), and on the **Linkages** section the function and team names are now
  clickable — functions link to the function map, teams to their card on the teams
  page.
- **Documentation dashboard is now progressive-disclosure.** (#357) The dashboard
  no longer renders a dozen panels in one wall. It has a left **section nav** —
  **Overview** (totals + pages-by-folder), **Ownership** (owners, recent claims,
  unowned worklist), **Activity** (recently updated, stalest, most bookmarked), and
  **Linkages** (docs by function, functions-without-docs, docs by team) — and only
  the selected section's queries run (down from eleven per view). Switching sections
  swaps the panel in place via htmx with the URL kept in sync, and falls back to a
  full page load with no JavaScript. The Unowned count rides along as a nav badge.
- **Documentation hub now uses the standard app sidebar.** (#356) The docs landing,
  every rendered doc page, and the **Sections** admin carry the same left
  **sidebar** as the rest of the app, holding **search**, your **Your bookmarks**
  list (archived pages excluded), and the hub menu — **Documentation home**,
  **Dashboard**, and (for admins) **Sections**, **Import Word**, and **New page**.
  The old top toolbar and the bookmarks widget beside "For your team" are gone. In
  the **page editor**, the **Move or rename** and **Delete** controls now live in a
  dedicated sidebar (decluttering the editor). The sidebar collapses on narrow
  screens via the toggle button and stays open with no JavaScript.
- **Archived docs are fully hidden in-app.** (#349) Once a page is archived
  (moved under `docs/archive/`) it no longer appears in search, the folder browser,
  the page picker, or documentation sections — the `docs/archive` folder isn't
  shown, and navigating to it redirects to the docs home. An archived page is
  reachable only by its direct link (which still shows **Restore**) or on GitHub.
  This fixes archived pages leaking into the page picker. The documentation
  **landing is also rebuilt** and no longer dumps the hand-maintained
  `docs/README.md`: curated team/**Everyone** sections stay expanded (with a
  **Your bookmarks** widget beside "For your team" when you have any), while the
  doc **folders** (Guides, Development, Reference, …) become **collapsed** sections
  listing all their pages — everything one click away without a wall of links
  (native `<details>`, works with no JavaScript). The README still lives in the
  repo and opens via its direct link.

### Added
- **Front-end analytics — Phase 4: real usage in the content inventory, and a
  dashboard widget.** (#424) Nightly maintenance now maps the last 12 months
  of hits onto content-inventory files (`file_hits`), so the inventory shows
  real usage instead of NTFS timestamps: *Hits (12 mo)* / *Last hit* columns
  and a **No hits in 12 months** filter in the file browser, folder traffic
  totals on folder pages, a warning on deletion-queue batches containing files
  hit in the last 90 days (and per-file hits in the batch view), and a *No
  Hits in 12 Months* card on the inventory dashboard. New **Content traffic**
  dashboard widget (last 30 days site-wide + busiest courses).
- **Front-end analytics — Phase 3: drop-in tracking for content hosted
  elsewhere.** (#424) `analytics/a.js` (~15 lines, no dependencies) reports a
  page view to `analytics/collect.php` as an image request; the collector
  returns a 1×1 GIF and writes nothing — the IIS access-log line is the record,
  so beacon hits get the same filtering, attribution and privacy treatment as
  native ones. Public beacon views are anonymous; IDIR-based ministry
  reporting comes from authenticated private-site access logs. Every course now accepts its own id as a beacon site key
  (`auto:site_key` rules); the course tab shows the paste-in snippet, and a new
  **Analytics → Beacon** page generates snippets for registered keys using
  the configured public beacon URL and lists site keys and hosts reporting.
- **Front-end analytics — Phase 2: ministries, privacy lifecycle, settings.**
  (#424) The **visitor resolver** (`analytics_resolve_visitors`, every minute,
  rate-limited) matches each new authenticated visitor to the demographic
  directory once, keeps ministry (`Organization`) / division / branch, back-fills
  their hits, and **deletes the IDIR** (not-found visitors are dropped and not
  retried; API-down retries stop after 7 days). Ministry participation now
  fills the course tab's Ministries panel and a new **Ministries** page in
  `/analytics/`. Nightly **maintenance** (`analytics_maintenance`) freezes
  unique-visitor rollups per day/month per site/source/course/page/ministry,
  then removes visitor keys from hits older than the de-identification horizon
  (35 days) — never recomputing a frozen month — and prunes hits beyond retention
  (400 days). Unique-visitor figures beyond the horizon are shown as **≈**
  (rollup-estimated; hits are always exact). Hits now carry a coarse browser /
  OS / device class (overview breakdown). New **Settings → Analytics** (super):
  source health, resolver and maintenance status, horizon/retention, ignore
  lists for usernames and path prefixes, and pepper rotation.
- **Front-end analytics — Phase 1.** (#424) A new **Front-end Stats** tab on
  every course page and an `/analytics/` sub-app (Courses menu → *Front-end
  Stats*): hits, downloads, unique visitors and active days over a date range,
  a hits/visitors chart, the pages within the course, referrers, and a
  ministries panel (filled once the Phase 2 demographic resolver lands). Data
  comes from the IIS access logs of both hosts — nothing is added to served
  content — tailed every 5 minutes by the new `analytics_ingest` scheduled task
  into a separate `analytics.db`. Hits are tied to courses by URL path prefix,
  with rules derived automatically from Production/NIK path links, *Live path*,
  the Legacy Content folder and the published course-site slug (re-attributing
  existing traffic when a course is tied to a folder), plus manual rules on the
  tab or from the **Unattributed** worklist. Privacy is structural: hits store
  an HMAC visitor key only, the plaintext IDIR is held solely until its ministry
  is resolved and then deleted, and client IPs / cookies are never parsed out
  of the log. Requires `ANALYTICS_LOG_SOURCES` in `config.local.php` and IIS
  logging enabled on the intranet site (it was found switched off).
- **Docs landing: your functions and their docs.** (#363) The **For [Team]**
  section on the documentation landing is now a two-column layout — the team's
  featured sections on the left, and a new **Your functions** panel on the right
  listing the functions you're assigned to (via the org function map) that have
  documentation, with each one's linked docs. Function names link to the function
  map; docs open in the viewer. Archived docs are excluded, and functions with no
  docs yet are omitted.
- **Assign a doc page to functions & sections from the page.** (#350) Admins can
  now manage a page's function links and section membership directly from the doc
  page — a **Links** popover in the toolbar with a type-ahead add picker (a
  `<combo-picker>` progressive enhancement over a native select) and remove chips
  for each. The header badges (#352) show the current linkages; this makes them
  editable in place, no trip to the function map or sections admin required.
- **Landing: browse docs by function.** (#352) The documentation landing has a new
  collapsed **By function** group (beside "Browse the docs") listing docs grouped
  by the function they support — another way in beyond team and folder. This
  completes the #352 pass surfacing the function/team linkages (dashboard widgets,
  page badges, and now the landing).
- **Doc pages show their function & section linkages.** (#352) Each documentation
  page now displays, in its header, the **functions** it supports and the
  **sections** it belongs to as badges (team-scoped sections are flagged) — a
  read-only view of the linkages right where you read the page. Editing them from
  the page is #350.
- **Documentation dashboard: function & team coverage.** (#352) The docs
  dashboard now surfaces the function and team linkages beyond a lone count:
  **Docs by function** (functions grouped by category, each expandable to its
  linked docs), **Functions without docs** (a coverage worklist mirroring
  Unowned pages), and **Docs by team** (section and doc counts scoped per team).
  Archived docs are excluded throughout.
- **Team-scoped documentation sections.** (#344) Admins can group doc pages into
  ordered **sections** and scope each to teams at `/documentation/sections.php`
  (**Sections** in the docs toolbar). The documentation landing then **features
  those sections up front for each viewer** — a section with no teams shows to
  everyone; a team-scoped section shows to that team and its sub-teams
  (`teams.parent_team_id` roll-up), grouped as "For your team" and "Everyone".
  Scoping is *surfacing*, not access control — every page stays viewable and
  searchable by anyone regardless of section. Migration:
  `tools/migrate_doc_sections.php`.
- **Paste from the web as Markdown in the doc editor.** (#343) Pasting content
  copied from a web page into the documentation editor now converts it to
  Markdown automatically — server-side via Pandoc (reusing the Word import/export
  binary), so scripts and styling are stripped and headings/lists/links/tables
  survive. Plain-text pastes are untouched, and any failure falls back to pasting
  the plain text, so paste always works. Progressive enhancement on the EasyMDE
  editor; degrades to a normal textarea with no JS. Requires `PANDOC_BINARY_PATH`.
- **Export documentation pages to Word.** (#340) Any viewer can download a
  hub page as a `.docx` from the page's **⋮ More → Export to Word** menu.
  Pandoc converts the stored Markdown (reusing the Word-import binary and
  shell-free runner) and embeds the page's images. An invisible marker records
  which page the file came from, completing round-trip editing: edit in Word,
  then either use **⋮ More → Update from Word** on the page or re-upload through
  Import Word to **update the same page in place** — the review screen offers
  Update vs. Create, and because the path is unchanged the page keeps its owner,
  bookmarks, and function links (the owner is notified as with any edit).
  Requires the same `PANDOC_BINARY_PATH` as Word import; degrades to a clear
  message when Pandoc isn't configured.
- **Enrolment sync heartbeat.** (#318) The ELM enrolment sync now emails the
  Telemetry Monitoring function group on every run — classes parsed/updated
  plus the ELM export file's own timestamp (a stale export is a warning even
  when the sync runs). Silence means the enrolment sync stopped. Wire-up:
  `tools/migrate_enrolment_sync_heartbeat.php`.

### Fixed
- **Sync-created courses carry request provenance, and new catalog courses
  are never silent.** (#317) Courses created by the ELM course sync now
  record `requested` (the sync run time) and `requested_by_person_id` (the
  "Sync Bot" person, self-created per environment); admin-created courses
  record the acting admin as requester and modifier. Two new notifications
  via the standard email system: an email to the **New Partner ELM Course
  Monitor** function group whenever the sync adds a brand-new course, and a
  run-summary heartbeat to **Telemetry Monitoring** on every sync run — if
  the heartbeat stops arriving, the sync has stopped running. Existing
  sync-created courses are backfilled by
  `tools/migrate_elm_sync_provenance.php`, which also creates/wires the
  function groups and activates the templates.

### Fixed
- **URL lookup now finds who links to a DEAD location.** (#307) Found live
  on day one: pasting a 404ing URL returned nothing, because inbound links
  could only be found through the target file — which, being dead, had no
  file row — and relative spellings (`../embc/Resources/x.pdf`) never
  string-match an absolute URL. Every internal link now stores its
  **canonical resolved identity** (source + normalized target path) at
  extraction time, even when broken; the lookup resolves the pasted URL to
  the same identity and matches on it, dead or alive. Bonus: the Dead URLs
  and Missing files reports now group spelling variants of one target into
  a single row, with drill-down by canonical identity. Prod: run
  `tools/migrate_content_inventory_content_index.php` (or let the indexer
  self-heal), then `php tools/content-index.php --full --loop` to backfill
  identities onto existing links.

### Added
- **Unified link lookup across content and course repos.** (#307 Phase 4 —
  the read-only milestone) The URL lookup in Link Reports now answers "who
  links to this?" across BOTH planes at once: production content
  (resolution-based, so every spelling of an internal link is found) and
  the course-repo index (matched against all the URL's spellings — scheme
  variants, root-relative, protocol-relative). Repo hits deep-link straight
  to the file and line on GitHub. Works even while one index is still
  filling.

### Changed
- **Broken links now means dead URLs.** (#307) The Link Reports default view
  is now **Dead URLs** — links written as web addresses (absolute or
  root-relative) whose target no longer exists on our sites, the report the
  feature was always for. Document-relative in-package breakage moved to its
  own **Missing files** view (package integrity), and unresolved JS/JSON
  string literals — AMD module IDs and token names inside vendored course
  players that were flooding the report — are now recorded as unverifiable
  rather than broken (`tools/migrate_broken_link_semantics.php` re-flags
  existing rows). The dashboard card headline is the dead-URL count.

### Added
- **GitHub repo index: course-repo content + link inventory.** (#307 Phase 3)
  The Git-plane twin of the content index: a scheduled worker
  (`repo_index`, every 15 minutes) enumerates the org's repositories
  (metadata only) and indexes text content (FTS-searchable) and outbound
  links with exact byte offsets from a single zipball per repo — one API
  call per repo, rate-limit governed. **Content indexing is scoped**: only
  repos referenced by a course (`courses.repository_url`) or tagged with
  the `lsapp-index` GitHub topic are downloaded — the org's unrelated repos
  stay inventory-only. Link targets share the filesystem index's
  normalization, setting up the Phase 4 unified "who links to this?" search
  across repos and both content shares. The GitHub HTTP layer now captures
  response headers (rate limits, pagination, ETags), and Markdown joins the
  link extractors. Migration: `tools/migrate_github_repo_index.php`.

- **Content search and link reports in the content inventory.** (#307 Phase 2,
  super-only) New "Search Content" page — ranked full-text search with
  highlighted snippets across everything the content index has stored, plus a
  case-sensitive exact-match mode — and a "Link Reports" page: broken internal
  links grouped by missing target (drillable to every occurrence), external
  domains ranked by link count, and a URL lookup that resolves the pasted
  address to an inventory file so every spelling of a link (relative,
  root-relative, absolute, default-document) is found. The inventory dashboard
  gains a Content Index summary card.

- **Content index: full-text + link inventory for production content.** (#307)
  New content-inventory engine (`includes/content_index_service.php` +
  `tools/content-index.php`, scheduled task `content_index` every 10 minutes)
  that reads the text files the scanner has inventoried and stores their
  content in an FTS5 search index plus every outbound link with its exact
  byte offset, normalized form, and resolution status (resolved / broken /
  external, cross-source aware). JS files are links-only by default. Backed
  by new tables in `content_inventory.db`
  (`tools/migrate_content_inventory_content_index.php`); search/links UI
  follows in Phase 2.

- **Published Feeds panel on the sync page.** (#303) The Course Catalog Sync
  tab now shows each of the three published JSON feeds with its last-published
  time and size (read from the publish directory) and a link to its live URL
  under `https://learn.bcpublicservice.gov.bc.ca/learning-hub/publish/`. The
  public base URL is the new `FEED_PUBLIC_BASE` constant (also used for the
  course feed's `feed_url` metadata), and the data-sync guide gained a
  "Where the feeds are published" section documenting the production junction
  wiring.

### Fixed
- **Registration Link is editable on manually managed PSALS courses.** (#303)
  The course edit form locked the Registration Link field for every ELM
  course, but for manually managed ones (`hub_include_sync = 0`) that field
  is exactly what the HUB feed publishes — so it must be editable. The lock
  now applies only to sync-managed ELM courses, and the field's help text
  explains where the link goes when the course is manually managed.
- **Feed emits the hand-entered Registration Link for manually managed
  courses again.** (#303) The publisher's URL rule compared `hub_include_sync`
  against the legacy string `'no'`, but the column is an integer `0/1` in the
  new schema — so the check never matched and every PSA Learning System course
  got a constructed ELM deep link. Manually managed courses (e.g. Annual
  Review, which links to ELM search results because org-specific variants
  exist rather than one canonical course) now publish their Registration Link,
  matching the legacy feed's behaviour.
- **ELM sync no longer removes manually managed courses from the LearningHUB.**
  A PSA Learning System course that is published with `hub_include_sync = 0`
  (manually managed — e.g. Annual Review, which Stage 1 always drops because
  ELM's keywords export carries no learning-partner keyword for it) is now
  skipped by the removal sweep and logged as "Manually managed (left on Hub)",
  matching the legacy sync's behaviour. A feed match no longer flips such a
  course back under sync management either, so its hand-entered registration
  link survives. The "Include in HUB" checkbox on the course edit form is now
  enabled for manually managed PSALS courses so admins can publish/unpublish
  them without the sync fighting back.
- **Sync page no longer reports success when a stage failed.** The
  Upload &amp; Process flow checked the workflow output for a "✗" character
  that no stage ever emits, so failures (including a silent Stage 3 feed
  publish failure) always flashed "completed successfully". It now detects
  the stages' actual "Error:" markers, and the full stage output survives
  the redirect so what happened — including the publish result — is visible.

### Removed
- **Test-site data-reset banner.** (#290) The site-wide "Test site — last
  reset …" notice shown during the pre-launch testing period is gone, along
  with its dismissal endpoint and the `last_legacy_reset_*` bookkeeping the
  Live Legacy Import recorded for it. Successful imports are still written to
  the audit log.

### Changed
- **Edit buttons now live in one predictable place on every detail page.**
  (#60) The rule: pages with a left sidebar keep their Edit button in a
  top-of-sidebar actions block (as the course page always has); pages without
  a sidebar put it in the upper-right of the view. Moved accordingly: Class
  (Edit and Delete out of the content header into the sidebar), Person (out of
  the profile-card footer into the sidebar), Change Request view (out of the
  request card into the sidebar), Newsletter dashboard (out of the header
  cluster into the sidebar), Resource Review (bottom of the header card to its
  upper-right), and Development Partner (bottom of the details card to the
  page's upper-right). Partner view's existing sidebar actions moved from the
  bottom to the top of the sidebar. Placement is now pinned by tests.

### Fixed
- **Former course stewards and developers no longer show as active.** (#280)
  The legacy CSV records a role change as a new row with a later date — it has
  no "ended" column — but the importer brought every row in as currently
  active, so 80 courses showed two or more "active" people in one role (e.g. a
  steward who retired in June still listed alongside their successor). The
  importer now closes each superseded row at its successor's date before
  inserting, so only the most recent person per role is current — matching
  what legacy displays. Computing this pre-insert also means a steward who
  leaves and later returns imports correctly instead of tripping the
  one-active-assignment constraint. Databases imported before the fix get the
  same repair from `tools/migrate_courses_people_close_succession.php`
  (already applied to dev); re-importing databases pick it up automatically.
- **Change requests on a person's profile no longer show "Dec 31, 1969" as
  their created date.** (#50) The Requests tab was the one renderer passing the
  epoch-integer `date_created` through `strtotime()`, which fails on numeric
  input and collapses to the Unix epoch. A codebase sweep confirmed no other
  epoch-typed column is rendered this way.

### Added
- **Admins can now add a person directly.** (#281) LSApp remains self-serve —
  staff are onboarded automatically on first sign-in — but the People page now
  has an **Add Person** button for everyone who hasn't signed in yet. Enter an
  IDIR and details pre-fill from the employee directory (same resolution as
  onboarding, works with JavaScript off); brand-new hires the directory doesn't
  know yet can be completed manually and are reconciled by the nightly people
  audit. External people (no IDIR) can be added with just a name and email,
  reusing the same de-duplicated records the course-team picker creates. The
  new person gets the standard welcome email. No migration required.
- **The content inventory now records exactly which files each scan added,
  updated, or removed.** (#282) The dashboard's per-run tallies ("493 added / 9
  updated / 608 removed") are now links into a new Scan Changes report showing
  the precise files behind the numbers — filterable by change type, with
  old→new size and modified-date deltas for updates, live links for files that
  still exist, and a most-affected-folders summary that makes folder renames
  instantly legible. When a completed scan recorded changes, a summary email
  goes to the new **File System Audits** function group (assign members on the
  function map; at most one email per source per day). The change log is kept
  indefinitely by design — it doubles as a record of how the filesystem evolves
  — with an optional `--prune-days` retention cap on the scanner. Run
  `tools/migrate_scan_change_log.php` on deploy.
- **Super users can now delete a course change request, a class, or a whole
  course.** A general super-only delete capability (#272). On a change request
  (its "Danger zone"), a class ("Delete Class"), or a course ("Delete Course"),
  supers get a confirmation page listing exactly what will be destroyed and must
  type the record's ID to proceed. The confirmation is validated on the server
  (it works with JavaScript off), the whole delete runs in one transaction, and
  every removed row — including everything that hangs off it — is written to the
  audit log. Deleting a course is the deep one: it removes the course and all its
  classes, cohorts, sessions, enrollments, completions, change requests (and
  their files on disk), notes, links, team, scheduling, and reviews, then removes
  the published course-site folders and republishes the calendar and open-access
  feeds. The confirmation page spells out the blast radius, and **the course's
  GitHub repository is deliberately left untouched** — remove it there separately
  if you want it gone. Deleting a change request also unlinks its attachment
  files; deleting a class republishes the calendar feed. Supers can also delete
  **access requests, resource reviews, venues, and development partners** the
  same way — deleting a development partner clears its course associations (the
  courses are untouched), fixing that you previously couldn't delete one that had
  any. The People page now shows supers a **Denied requests** list with a delete
  on each, so a
  denied request no longer permanently locks that person out of re-requesting
  access (deleting it clears the block). A venue that still has classes refuses
  to delete until those classes are reassigned. Operators: run
  `php tools/migrate_delete_audit_triggers.php` once (adds audit-on-delete
  coverage for a few tables that lacked it). (#272)
- **Two new dashboard widgets, and a way to find new ones.** **Course change
  requests** shows what's outstanding at a glance — open requests broken down by
  progress, each linking to the filtered list, plus how many are waiting on
  approval. (Not to be confused with the existing Service Requests chart, which
  covers class service requests.) **External resources** brings the managed links
  — Platforms, Support, Communications — onto the dashboard where you can place
  them, instead of only at the bottom of the page. Newly added widgets are badged
  **New** in the Customize screen for 30 days and sorted to the top, since a
  dashboard you've already customized never picks up a new widget on its own.
  (#266)

### Changed
- **The footer is now a site map.** It used to carry a hand-maintained list of 12
  links that had quietly fallen behind the main menu's ~30, and showed the same
  links to everyone regardless of what they could actually open. It now renders
  the main menu with its dropdowns exploded — Classes, Courses, Colleagues, More
  — from the same definition the navbar uses, so the two can't drift apart again.
  Links you don't have access to don't appear. Admin tools stay in the navbar
  rather than the footer. (#268)
- **External Resources has moved out of the footer.** Those links now live in the
  "External resources" dashboard widget and nowhere else. If you've customized
  your dashboard you'll need to add the widget to get them back — look for the
  **New** badge under Customize. Everything else in the footer is unchanged. As a
  side effect every page in the app got a little lighter: the footer was running
  two link queries on all 99 pages that include it. (#266)
- **Build your own dashboard.** The dashboard's sections are now *widgets* you
  can mix, match, and rearrange. "Customize" opens an editor showing your
  dashboard on one side and the widgets you aren't using on the other: drag to
  reorder, ✕ to remove, + to add, Save to keep. Your layout is stored against
  your profile, so it follows you to any browser or device, and only you see it.
  Everything works without JavaScript (chevrons move a widget one spot at a
  time, and the editor is a plain form at `/?edit=1`). If you never open the editor,
  the dashboard looks exactly as it did. A side effect worth having: the page now
  runs only the queries the widgets you've enabled actually need, instead of all
  ~36 on every visit — seven of which were dead and rendered nothing at all.
  Operators: run `php tools/migrate_add_people_dashboard_widgets.php` once. (#264)
- **Retire a partner contact instead of deleting them.** The partner edit page
  (super users, `/partners/`) now lets you *retire* a contact — keeping the
  record for history while hiding them from course pages, global search,
  partner-approval emails, dashboards, and the LearningHUB partner portal
  (including the check that decides who may manage a partner there, so a retired
  contact loses portal access). Retired contacts move to a collapsible "Retired
  contacts" list where they can be restored or permanently removed. Operators:
  run `php tools/migrate_partner_contacts_retire.php` once. (#68)

### Fixed
- **Deleting a team no longer errors out.** On Manage Teams, deleting a team that
  had org-function mappings or sub-teams failed with a database error. It now
  clears the function mappings as part of the delete, refuses (with a clear
  message) when the team still has active members or sub-teams, and reports any
  other problem instead of erroring. (#272)
- **"Save Changes" on a partner no longer deletes it.** The Edit Partner page
  nested the Delete form inside the edit form. Browsers drop a nested `<form>`
  and hand its hidden inputs to the outer one, so every **Save Changes** submit
  carried both `action=update` and `action=delete` — and PHP keeps the last. A
  partner with linked courses silently discarded your edit; one without was
  deleted outright; one with aliases lost its contacts and then errored, with no
  transaction to roll back. The forms are now separate, the delete runs in one
  transaction that clears aliases and contacts in order, and a failure rolls back
  and reports instead of 500ing. A test now asserts no page nests a form. (#271)
- **`APP_PUBLIC_URL` tolerates the app path.** Setting `APP_PUBLIC_URL` to
  `https://host/lsapp5000` (instead of just `https://host`) used to double the
  base path in links (`…/lsapp5000/lsapp5000/…`). The origin is now derived with
  `parse_url()`, so only scheme+host(+port) is used and any path is ignored —
  the misconfiguration is harmless. The iCal feed link builder was routed through
  the same helper. (#248)
- **Links in notification emails now work.** Email links were root-relative
  (e.g. `/lsapp/course-changes/view.php?id=…`) with no `https://<host>`, so they
  were dead when clicked from a mail client. Outbound email/notification links
  are now built as absolute URLs via a new `absoluteUrl()` helper. Operators must
  set `APP_PUBLIC_URL` (scheme + host, e.g. `https://gww.bcpublicservice.gov.bc.ca`)
  in `config.local.php` — it's a `define()`, not an env var. (#246)
- **Partner contacts can now be edited in place.** Previously the only way to
  change an existing contact's name, email, IDIR, title, or role was to delete
  and re-add them. On the partner edit page each contact is now directly
  editable with a Save button, and Role is a fixed dropdown (`CLP Admin`,
  `CLP Committee member`). (#68)
- **Change-request comments now live in their own table.** Comments were being
  written into the change-request activity timeline as pseudo-events, leaving
  the dedicated `courses_changes_comments` table empty and orphaned. They are
  now stored as first-class records (a single source of truth) and still appear
  in the change-request comments sidebar and the course activity feed exactly as
  before — this unblocks planned comment features (editing, replies, resolve,
  reactions, @-mentions). Operators: run
  `php tools/migrate_change_comments_to_table.php` once to move existing comments
  out of the timeline. (#243)

### Changed
- **The Change Requests list no longer sends you to the wrong place.** The
  course name in each row used to be a link to the course page — while the
  request itself hid behind a "View" button at the end of the row. The course
  name is now plain text with two labelled links right under it: "View
  request" and "View course". The internal Request ID column and the
  View/Edit buttons are gone (editing is one click away inside the request
  itself), leaving a cleaner six-column list. (#242)

### Changed
- **The Learning Partners table now says where each link takes you.** The
  "Hub" button actually opened the partner's own website — everyone expected
  their LearningHUB page and landed somewhere unfamiliar. The table's actions
  are now plain links that go where they say: **View on Hub** opens the
  partner's public LearningHUB profile (new — this destination wasn't linked
  anywhere before), and supers also get **Partner Dashboard** (their admin
  panel in the LearningHUB partner portal, previously only reachable from
  notification emails) and **Edit Partner**. The redundant View button is gone
  (the partner's name already links to the same detail page), and the
  Employee-Facing Contact and Admin Contacts columns moved out of the table —
  that info lives on the partner detail page, one click away. The partner's
  website link remains on the detail page, labelled "Partner Website". The
  Review actions on the Course Submissions and Requests tabs are now links
  too, since they navigate rather than change anything. (#241)
- **The Learning Partners sidebar search now works on every tab, and the
  Aliases page looks like part of the family.** Previously the sidebar's
  Search/Status/Sort only affected the Partners tab — on Course Submissions
  and Requests they submitted and silently did nothing, and Clear All dumped
  you back to the Partners tab. Search now filters whichever tab you're on
  (submissions by course/partner; requests by name, email, or partner),
  Status and Sort appear only on the Partners tab where they apply, Clear All
  keeps you on your tab, and the header count reflects the active tab. The
  tab badges still show the full pending workload while you search. The
  Aliases page traded its one-off layout for the standard one — header
  banner, the same tab bar (Aliases now shows as the active tab, with live
  badge counts), a working sidebar search over aliases/partners/notes, and
  house table styling that respects dark mode. (#241)

### Added
- **The Courses table columns are now customizable — both which and in what
  order.** A new "Columns" picker next to the export buttons lets you choose
  which columns appear — drop ones you don't use (e.g. Partner) and add course
  meta that was never surfaced before: Registration Platform, Completion
  Model, Item Code, Short Name, ELM Course ID, Effective Date, Modified,
  Enrollment, and LearningHUB / Open Access / Persistent / GitHub badges.
  Columns can be rearranged with the chevron arrows in each header (the
  course name stays locked first). Most new columns are sortable via their
  headers, and CSV/Excel exports mirror whatever columns are on screen, in
  order. Short columns stay on one line instead of getting squished by long
  course names, the picker (a native light-dismiss popover) keeps its
  Apply/Reset buttons visible, and the sidebar's Apply Filters/Clear All
  stay reachable instead of scrolling away. Your arrangement is remembered
  across visits (per browser). The header row stays pinned while you scroll
  the list, the chrome above the table is compact so more rows fit on screen,
  and Partner is no longer shown by default (add it back via the picker).
  The filter sidebar collapses like other browse pages, with its state
  carried in the URL — it survives sorting/filtering and you can share a
  link with the sidebar pre-collapsed. The whole page works without
  JavaScript, including the sidebar toggle (a real link) and the picker.
  (#240)
- **GitHub commits made through LSApp are now credited to the person who made
  them.** Documentation-hub edits (create/edit/delete/rename/archive/restore),
  course-repo scaffolds, and legacy-folder imports used to show up on GitHub as
  the owner of the app's shared token. They now carry the acting person as the
  commit author: set your GitHub username on your profile and commits link to
  your GitHub account (avatar and all) via GitHub's noreply address; without a
  handle your display name is still credited in the commit log. Issues and
  comments created by the app (page-feedback sync) are unaffected — GitHub
  offers no author override there; the existing "Created By" line in the issue
  body remains the attribution until per-user GitHub sign-in lands.

### Fixed
- **A denied change request no longer sinks the whole legacy import.** The
  legacy app has always offered "Denied" as a change-request approval status,
  but the new database's CHECK constraint didn't allow the value — the first
  actually-denied request made the nightly Live Legacy Import throw and roll
  back wholesale. The constraint now accepts `Denied`
  (`tools/migrate_courses_changes_approval_denied.php`), the importer
  canonicalizes legacy variants (`Pending Approval` → `Pending`, `Rejected` →
  `Denied`, unknown values → NULL with a logged warning), and a bad
  change-request file is now skipped and reported instead of rolling back the
  entire import. The new app's own create/edit forms also submitted two values
  the constraint rejects (`Pending Approval`, `Denied`) — they now submit the
  stored forms.
- **Sessions no longer expire at birth on hosts whose OS timezone differs from
  the app's.** The database session handler stamped `expires_at` with PHP's
  clock (America/Vancouver) but compared it against SQLite's OS-timezone clock;
  on a UTC host every session was born ~7 hours expired, so logins/CSRF tokens
  never survived between requests. Both sides now use PHP's clock.

### Added
- **Learning Outcomes on courses.** Courses now carry a shared list of learning
  outcomes ("what you'll be able to do after this course"), shown as a panel on
  the course page. Admins add outcomes right there with a searchable picker —
  typing an outcome that doesn't exist yet creates it on the spot and makes it
  available to every other course, no separate taxonomy step needed. Outcomes
  keep their pedagogical order per course, and the shared list is manageable
  (rename, describe, merge-by-hand, delete-when-unused) from a new **Learning
  Outcomes** tab on the Taxonomy admin page. Seeded from the corporate course
  objectives inventory (`tools/import_course_objectives.php`), which matched
  27 of its 32 rows to existing courses by item code (76 distinct outcomes,
  97 attachments).

### Fixed
- **Content inventory folder links survive scan-layout changes.** Folder paths
  are now resolved against the database instead of the first path segment that
  happens to match: a root folder whose name collides with a scan-root segment
  in different casing (the production `…\Learning\learning` case) no longer
  produces links with a stale `Learning/` prefix, and previously stored links
  that carry such a prefix (e.g. a course's legacy content folder) now heal to
  the canonical path instead of showing "Folder Not Found".
- **Content inventory source switcher no longer 404s from a folder page.** The
  sidebar's Content Source links on folder detail pages pointed at a
  nonexistent `folders.php`; they now return to the dashboard.

- **Course requests without a partner no longer fail to submit.** Submitting the
  New Course Request wizard for any course that isn't tied to a LearningHUB
  partner (e.g. a PSA Learning System course) errored out at the final step with
  "Integrity constraint violation: FOREIGN KEY constraint failed" and lost the
  request. The blank partner dropdown was being saved as an empty string rather
  than "no partner"; it's now stored correctly so the request goes through.

### Changed
- **Content inventory folder table is sortable.** The dashboard's folder
  breakdown (previously fixed to size, biggest first) now has clickable
  Folder / Files / Size column headers — first click sorts by that column in
  its natural direction (name A→Z, numbers biggest-first), clicking again
  reverses it. Size-descending remains the default.
- **Folder detail tables are sortable too.** On a folder page, the Subfolders
  table (Folder / Files / Size) and the Files table (Name / Size / Modified)
  sort the same way, independently of each other. When a folder holds more
  than 200 direct files the caption now says which 200 you're seeing ("the
  200 largest" vs "the first 200 in this order").
- **File names on a folder page link to the live file.** The Files table on
  folder detail now links each name to the file on the production server
  (opening in a new window), matching the Browse Files view; hovering shows
  the full server path.
- **Content inventory scan deltas are labelled.** The dashboard's Last Scan and
  Scan History deltas now read "121 added / 33 updated / 0 removed" instead of
  the unexplained `+121 / ~33 / -0` shorthand.
- **Learning Partner is now required on a course request, defaulting to PSA
  Corporate Learning Branch.** The Classification step pre-selects PSA Corporate
  Learning Branch (the owner of most internally-run courses) and no longer lets
  you submit with no partner chosen. This matches how the rest of the app treats
  course ownership — the scheduling tools, for instance, already expect internal
  courses to be attributed to the Branch.

### Added
- **Site Map & Access Audit (super only).** Settings now has a **Site Map &
  Access** page listing every page in the app, grouped by area, with the access
  level each one enforces for itself — any signed-in user, admin, super, partner,
  public (code/token gated), or CLI-only. The map is derived live from the code
  (each page's own `requireAuth()` guard or sub-app auth realm), so it can't
  drift from what's actually enforced, and it flags any routable page that
  declares no guard. A "Notes" column surfaces stricter pockets inside a page —
  e.g. the content-inventory pages are open to any signed-in user, but their
  approval actions are super-only.
- **Archive stale documentation pages.** The documentation viewer now has an
  **Archive** button (admins) that tucks a page under `docs/archive/`, keeping
  its original folder structure and full GitHub history — it's a move, not a
  delete. Viewing an archived page offers **Restore**, which puts it back exactly
  where it came from, and shows an "Archived" badge. In search, archived pages no
  longer clutter the main list: they're collected behind a **"N archived
  results"** disclosure below the active results (auto-expanded only when there
  are no active matches), and the archive folder sorts last in the directory
  browser with a distinct icon.
- **Help icons now preview instead of navigating away.** The small documentation
  icons scattered through the UI are now a universal **?** ("get help") rather
  than an **i**, and clicking one opens a short in-place popover explaining what
  that thing is — with a clearly labelled "opens in a new tab" link to the full
  guide — so you can get a quick answer without losing your place. The preview
  text is drawn from the actual documentation. Help icons were also added to many
  places that were missing one (admin edit/request forms, several sub-app pages,
  and non-obvious in-page sections like completion models, course-site publishing,
  access-request queues, and the daily digest), a handful of icons were
  re-pointed at the more specific guide, and three short new guides were written
  (course relationships, course technologies, import verification). With
  JavaScript off, each icon still works as a plain link to its documentation page.
- **Page feedback is easier to give, with guidance built in.** The feedback
  drawer now has a **Leave feedback** button that opens the note form directly —
  no need to drop a pin or select text first. By default the note is tied to the
  page you're on; a **"This isn't about a specific page"** toggle files it as
  general, site-wide feedback instead. The note field is now a rich Markdown
  editor (bold, lists, links, preview), and notes render as formatted Markdown on
  the thread page. Both the drawer and the note form carry short, expandable
  guidance on writing a useful report — whether it's a **bug** (what you did,
  expected, and actually saw) or an **idea** (the problem you're solving). Pinning
  a note to an exact spot still works exactly as before.
- **Requesting class dates now has a review step, a summary, and a confirmation
  email.** On the "Request New Class Dates" page, **Submit** is now **Review &
  submit**: it shows a read-only summary of every date you entered — with times,
  location, facilitators and notes — and asks you to **Confirm & submit** before
  anything is created, so a series can't be sent by accident. After confirming you
  see a completion summary linking to each new class, and the requestor receives an
  email confirming the request and noting that the Learning Support Team (LST) will
  process it. The confirmation email is a standard editable template
  (Settings → Email Templates); a second, dormant LST-notification template is
  seeded ready to switch on once a function group is chosen. Submissions are now
  validated up front (no past dates, end after start, min ≤ max, and a required
  webinar link / venue city for the relevant delivery methods), with your entries
  preserved if anything needs fixing.
- **Courses can now be linked to each other.** A course page has a new **Related
  Courses** panel where admins can mark another course as a **Prerequisite** or
  add it to a **Series** (and remove those links). Prerequisites read both ways —
  a course lists its prerequisites, and each prerequisite shows the courses it is
  "Prerequisite for" — while a Series reads the same on every member. The set of
  relationship kinds is fully manageable under **Taxonomy → Relationship Types**
  (admin), where each type is marked directional (with its own inverse label,
  e.g. "Prerequisite for") or symmetric, so new kinds of relationship can be
  added without a code change.
- **The class Calendar is now searchable.** The sidebar search, status, and
  enrolment filters apply to the Calendar tab as well as the lists, so you can narrow
  the month view to just the classes you care about. The header shows how many
  classes match in the visible month.
- **Class scheduling is now hidden behind an admin switch.** The tentative class
  scheduling sub-app (`/scheduling/`) ships turned **off** so the rest of the app
  can go live first, and it is switched on later — once the affected teams are
  ready — from **Settings → Class Scheduling** (super only). While it is off, the
  navbar link, the course-page Scheduling tab, and every `/scheduling/` page stay
  hidden; direct links return a "Scheduling Unavailable" page. Super users keep
  full access the whole time so they can preview and validate the feature before
  launch. Flipping the switch on opens it to admins (dashboard + course tab) and
  facilitators (their *My Schedule* page) with no code change.

### Fixed
- **Content inventory scan now actually finishes — foreign-key crash in finalize
  fixed.** Every `/Learning` scan reached the finalize step and then failed with
  `FOREIGN KEY constraint failed`, so it never completed and was abandoned hours
  later. Orphan removal deletes inventory rows for files that have vanished from
  disk, but `deletion_queue.file_id` has a foreign key to `files(id)`: a file that
  was once flagged then rejected keeps its queue record while its `queue_status`
  returns to empty, so when it later disappeared the delete was rejected. Orphan
  removal now skips any file still referenced by the deletion pipeline (matching
  how it already skips files mid-pipeline), so finalize completes. This was the
  real reason scans never reached "Completed."
- **Content inventory scan is fast again (~70× ) — one mis-planned query fixed.**
  The `/Learning` scan had slowed from finishing in a few passes to taking most of
  a day. The resumable scanner preloads each directory's known files with a
  `WHERE directory = ? AND source = ?` query, run once per directory (~11,000
  times). With no table statistics, SQLite was choosing the low-selectivity
  `source` index and **rescanning the entire ~264k-row table on every directory**
  — a read-only tree walk that takes ~27 seconds was ballooning into hours of
  database work. Adding a `(directory, source)` composite index (which the planner
  prefers with no stats needed) makes each preload an indexed seek. The scanner
  self-heals the index on its next run; `tools/migrate_content_scan_directory_index.php`
  applies it immediately and runs `ANALYZE`. Filesystem/AV were ruled out — the
  raw walk of all 263,534 files clocked 26.6s.
- **Content inventory scan no longer gets stuck "Abandoned" partway through.**
  After the resumable rewrite, the `/Learning` (intranet) scan would finish
  walking the tree but then wedge in the final summary-rebuild step and, hours
  later, show as **Abandoned** at the same file count — over and over — while the
  public scan completed fine. Two causes: finalize rebuilt the summary tables for
  **all** sources in a single, unbounded transaction (so once the public scan's
  ~340k rows landed, the intranet finalize grew too big to finish inside the
  host's process window and was killed and retried forever), and a legacy quirk
  where a file with no extension could be stored two different ways collided on a
  unique key and aborted finalize outright. Finalize is now **budgeted and
  resumable** like the scan itself — it runs in small, individually-committed
  steps, rebuilds summaries for **only the source being scanned**, and picks up
  where it left off if interrupted — so the scan reliably reaches "Completed."
  Requires `php tools/migrate_content_scan_resumable_finalize.php` (adds a resume
  column and two indexes, and normalises legacy no-extension rows). A read-only
  `tools/diagnose_content_scan.php` is included for inspecting a stuck run.
- **The Classes page filters, sort, and count now always match the tab you're on.**
  Switching between Upcoming / Past / Calendar previously left the sidebar filters,
  the result count, and the sort control stuck on the prior tab, so searching or
  sorting could silently bounce you back to Upcoming. Tab, sort, and filter changes
  now re-render the whole page consistently (the same way Courses and People work).
- **Content inventory scanner no longer times out on the production folder.** The
  `/Learning` scan (~70GB, 300k+ files) was dying partway through (exit 255, no
  trace) — one process couldn't finish before the host's process timeout, and the
  post-scan orphan-cleanup/summary step ran outside error handling, so a failure
  there killed the run silently and left it stuck "running". The scanner is now
  **resumable**: it walks a directory worklist, processes for a short time budget
  (default 40s) per invocation, and resumes where it left off, driven by an
  hourly scheduler cadence (a fresh full pass is still gated to once a day around
  02:00). Memory stays flat, the write-ahead log is kept in check, orphan removal
  and summary rebuilds run in an idempotent finalize step (later made per-source
  and resumable — see above), and a run that stops making progress is
  auto-abandoned after a few hours. The rewrite
  also closes several data-loss edges: a crash mid-startup can no longer leave an
  empty worklist that wipes the inventory; a transient directory-read error
  (common on the Windows share) skips orphan removal for that run instead of
  deleting the unreadable subtree; and summary tables are rebuilt atomically so
  the dashboard never reads them half-empty. Requires
  `php tools/migrate_content_inventory_resumable.php`.

### Changed
- **People-picker rollout: assign multiple facilitators with the searchable picker.**
  The class editor's "Facilitating" list, the "Add class" facilitators (which still
  default to the course team and refresh when you change the course), and the
  bulk class-date creator now use repeating type-a-name picker rows instead of the
  old IDIR autocomplete with badges. The bulk creator keeps per-date facilitators —
  each class date you add has its own facilitators list. Each picker accepts a name
  pick and still tolerates a legacy IDIR.
- **People-picker rollout: more places to assign staff now use the searchable
  picker.** Assigning a facilitator, tech-support person, or onboarding helper on a
  tentative scheduled class — or a whole series — now uses the type-a-name picker
  instead of an IDIR autocomplete; same for the class editor's "Assigned" admin
  field and the org-function "Add person" control. These match how course teams and
  class facilitators already work, and each accepts a name pick (and still tolerates
  a legacy IDIR).
- **Course change requests: assign with the people-picker instead of typing an
  IDIR.** The "Assign To" field on the change-request wizard and edit form is now
  the searchable people-picker (type a name, pick from the list), matching how
  course teams and class facilitators are assigned. Behind the scenes the assignee
  is stored as a real link to the person record (`assign_to_id`) rather than a
  free-text name, so the change list, filters, person page, dashboards and emails
  show a consistent display name and survive an IDIR rename. Claiming a request
  assigns it to you the same way. Existing assignments were migrated automatically.
- **New-course request wizard: pick team members with the searchable picker.** Step 5
  (Team) now uses the same people-picker for each team-member row — type a name and
  pick from the list instead of scrolling a long dropdown — keeping the Course
  Steward / Developer rows and "Add another" as before. Members are stored against
  the person record.

### Added
- **Courses can't be made Active with an incomplete registration setup.** Setting a
  course to Active now requires a working way for learners to enrol: PSA Learning
  System courses must have an ELM Item Code, and any other course must have a
  registration link — unless its completion model is **Resource / Public**, which
  needs no enrolment. The course editor blocks the save and explains what's
  missing. The course page also flags misconfigured Active courses with a danger
  alert: a non-PSALS course missing its registration link shows a banner at the top
  of the page, while an Active PSALS course missing its **ELM Item Code** or **ELM
  Course ID** (needed to build the registration link) is flagged right beside the
  registration actions.
- **Saved queries: join across the surveys and content inventory databases.** The
  read-only query runner now attaches `surveys.db` and `content_inventory.db`
  (when present) as the `surveys` and `ci` schemas, so saved queries can join
  survey responses or inventory files against live course and class data — e.g.
  `JOIN classes cl ON cl.item_code = r.class_code` for per-class survey response
  rates. Both attaches are engine-enforced read-only; user-supplied `ATTACH`
  remains blocked by the validator. The schema browser sidebar shows each
  database as its own collapsible section (main open by default, attached
  databases collapsed) so the attached tables are browsable without making
  the sidebar scroll any longer.
- **Saved queries: a real SQL editor.** The query box on the new/edit pages is now
  a CodeMirror editor (vendored, scoped to these two pages): SQLite syntax
  highlighting, line numbers, bracket matching, highlighted `{param}` placeholders,
  and schema-aware autocomplete — type `cl.` after aliasing a table and get its
  columns, type `surveys.` and get the attached tables, or press Ctrl-Space
  anywhere. Light/dark follows the site's color-mode toggle live. Clicking a table
  or column in the schema browser inserts it at the cursor (clicking right after
  another identifier comma-separates it, so click-click-click builds a SELECT
  list; after a keyword like `FROM` it just inserts the name), and each table
  offers a one-click `SELECT * FROM …` starter. Undo (Ctrl-Z) covers inserts.
  Without JavaScript the page degrades to the plain textarea and the sidebar
  becomes a read-only schema reference.
- **Content inventory: recursive folder navigation.** Drilling into a subfolder now keeps the
  folder view all the way down — at every depth you see that folder's immediate subfolders
  (each sized over its whole subtree) and only the files that live directly in it, instead of
  every descendant file flattened into one list. Breadcrumbs span the full path, and a folder
  at any depth can be assigned to a course (e.g. `fin_mgmt/courses/fm111_website`). `files.php`
  becomes the explicit "all files under here" flat view, with breadcrumbs and per-file folder
  links back into the folder tree. Path matching is case-insensitive (the filesystem is), and
  the "flag folder" action now flags the folder's whole subtree. Where a folder holds more than
  200 files directly, the view shows "showing 200 largest of N" with a link to the full,
  direct-files-only list.
- **Curriculum Manager dashboard.** A new admin-only page (`/curriculum-manager.php`,
  linked from the **Courses** menu) gives curriculum managers one pane on catalog health.
  A KPI strip plus grouped widgets surface where work and gaps are: active courses missing
  taxonomy terms (with a per-dimension coverage breakdown), courses with no Course Steward,
  courses without a GitHub repo, courses missing a description, courses overdue for review
  (not edited in 12+ months), new courses awaiting approval, open resource reviews, draft
  courses, the change-request workload (counts by progress / urgency / approval and by
  assignee), recent *committed* course writes from the audit log (distinct from change
  requests), the most recently changed courses, and partner churn — most recent partners,
  new partner administrators, and recently retired administrators. Read-only; all queries
  live in `includes/curriculum_dashboard_service.php` and are unit-tested.
- **Content inventory: assign a folder to a course.** From any root-folder view
  (`/content-inventory/folder-detail.php` and the folder-scoped file browser), an admin
  can link the folder to a course — a **Course content folder** card lists active courses
  that don't yet have a content folder and writes the chosen one's
  `legacy_content_folder` / `legacy_content_source` (the inverse of the existing
  course→folder panel on `course.php`). It also surfaces any course already claiming the
  folder name (across both sources, each tagged) so assignments can't hide or silently
  duplicate. The card is a shared component; assign/unassign post through the existing
  content-inventory controller (admin-gated, CSRF-protected, audited).
- **Content inventory: duplicate-file detection + folder-aware browsing.** The file
  browser (`/content-inventory/files.php`) now continues the folder drill-down it was
  reached from — matching breadcrumb, folder title, and a *Folder overview* link —
  instead of dropping into a context-free list. Every file shows a **Copies** badge
  when byte-identical siblings exist (same name + exact size), and a new **Duplicates**
  report (`/content-inventory/duplicates.php`, in the sidebar) ranks duplicate groups by
  reclaimable space — the boilerplate copied into every published course (`captivate.css`,
  `img_trans.gif`, `slides.min.js`, …) — with a per-group locations view that flags
  redundant copies into the existing deletion queue. Detection keys on
  `(source, name, size_bytes)` (there is no content hash); already-trashed copies are
  excluded so reclaimable totals stay honest. Backed by a new `idx_files_dup` index
  (migration `tools/migrate_content_inventory_duplicate_index.php`).
- **Completion models.** Courses now carry a completion *model* — `undefined`,
  `simple`, `advanced`, `cohort`, or `resource` — from a new data-driven
  `completion_models` lookup, managed by admins at
  `/taxonomy.php?tab=completion_models` (add / edit / deactivate, with per-model
  capability flags and a repo-template pointer for the upcoming repo scaffolding).
  The course **detail page** shows a *Completion Model* panel — the model, its
  full description, and a link to a new
  [completion models guide](docs/guides/completion-models.md); the request
  wizard's **Taxonomies** step gains a completion-model picker; and the course
  editor exposes a **Completion Model** selector. An unclassified course defaults
  to `undefined`. The legacy `CHECK` constraint on `courses.completion_model` is
  dropped (migration `tools/migrate_completion_model_taxonomies.php`, a rowid- and
  FTS-preserving table rebuild) so models are fully data-driven; a model's slug
  locks once a course uses it.
- **Course repository scaffolding.** A course's model can now seed a brand-new
  private GitHub repository from a starter template. Requesters opt in on the
  course request wizard's **Taxonomies** step (records intent only); an admin
  completes it from the course editor — **Create repository now** to honour a
  request, or **Create course repository** directly. A background worker creates
  the repo, commits the model's template — a `README` composed from the course's
  data, a styled and accessible `index.php` landing page, a shared base
  `styles.css`, and a Lighthouse accessibility workflow — links it to the course,
  and emails the requester. Each model has its own template set (the **Advanced**
  model ships a distinct quiz/SCORM/H5P starter rather than reusing **Simple**;
  its template is seeded by `tools/migrate_completion_model_taxonomies.php`).
  Reuses the existing async repo queue via a `job_type` discriminator (migration
  `tools/migrate_course_repo_scaffold_jobs.php`). See the
  [Course Repo Scaffolding guide](docs/guides/course-repo-scaffolding.md).

### Changed
- **Curriculum Manager is now the Catalog Manager, with a reworked Catalog gaps view.**
  The dashboard moved to `catalog-manager.php`. Its single "Courses missing taxonomy
  terms" card — which only covered topic/audience/delivery/registration — is replaced
  by two sub-tabs: **Taxonomy coverage** (a left-hand list of all seven taxonomies —
  adding completion model, hosting platform, course technology — each driving a
  right-hand drill-down of the courses missing just that term, swapped in place via
  htmx) and **Other Gaps** (the course-level gaps — no steward, no repo, no
  description, overdue for review — as a left-nav of widgets, one course list at a
  time). So the page shows one focused list at a time instead of every gap across
  hundreds of courses. Hosting platform and course technology are counted only where
  they're expected — both apply to any non-classroom course (a classroom course has no
  digital content to host or build).
- **Completion model, hosting platform, and course technology now display as plain
  text, not badges.** These three taxonomies render as plain text wherever they appear
  (the course page's Key Details, the sidebar Hosting line, and the course-request
  wizard), matching how the registration-platform and delivery-method taxonomies read.
  The **Badge style** option has been removed from the taxonomy editor for all three.
- **"Include in HUB" is now read-only for every PSA Learning System course.** In the
  course editor's LearningHUB panel, the **Include in HUB** checkbox is shown but
  disabled for any PSALS course — previously only once it had an ELM Course ID — with
  a note that the flag is managed by the ELM sync (which includes the course while
  it's in the ELM feed and drops it when it leaves, unless **Persist on HUB** is set).
  Non-PSALS courses are unaffected, and the stored value is preserved on save.
- **Course page "Key Details" is now a card grid with descriptions.** The horizontal
  chain of taxonomy terms at the top of a course's Course Info tab (Registration ›
  Delivery › Completion › Technologies) is now a set of cards, each showing the term's
  name **and** its taxonomy description. Blank terms — and the "Undefined" completion
  model — are highlighted with a warning background so the gaps stand out; an empty
  Course Technologies card stays neutral for classroom-delivery courses, where having
  none is expected.
- **A missing ELM Course ID now reads as "pending" vs "broken".** An Active PSA Learning
  System course missing its **ELM Course ID** used to always show a danger alert. Because
  the sync backfills that ID from the Item Code, the course page and editor now
  distinguish two cases: if no course sync has run since the course was made Active it's a
  gentler **warning** ("run a sync and it should populate"); only once a sync has run and
  the ID is still empty does it escalate to **danger** ("didn't sync — check the Item Code
  matches ELM"). A missing Item Code remains a danger throughout.
- **Course request wizard: the step-2 "Taxonomies" step is now "Classification",**
  reorganised so a course's shape is settled up front. The step opens with the
  completion-model picker, then groups **Registration Platform** beside **Hosting
  Platform** (moved up from the Details step), followed by topic, audience, delivery
  method, learning partner, and the registration link. The **Registration Link**
  field now hides itself for PSA Learning System courses (which enrol through ELM)
  via htmx, and the value is cleared server-side for that platform even without
  JavaScript.
- **Course request wizard: a course repository is now scaffolded automatically on
  submit.** The old "Also create a GitHub repository" opt-in checkbox is gone;
  instead, submitting a request with the GitHub Repository URL left blank
  auto-queues a scaffold job that runs without an admin-approval gate (for
  completion models that define a starter template). Supplying an existing repo URL
  skips scaffolding. Admins can still create/retry a repo from the course editor.
- Type-safety hardening (Phase 3): typed and added `declare(strict_types=1)` to
  the ELM/PeopleSoft CSV ingestion path (`sync/process.php`,
  `sync/elm-course-sync.php`, `tools/import_csv_data.php`), with the pure
  transformation logic extracted into unit-tested helpers
  (`sync/includes/sync_helpers.php`, `includes/import_helpers.php`). Also fixes
  latent ingestion bugs: out-of-range datetime components no longer produce an
  invalid timestamp (falls back to date-only), and ragged partner-contact CSV
  rows no longer abort the import. (#175)

### Fixed
- **Course change requests now record people, not free-text names.** The change-request
  system was stamping the author/editor's display name (e.g. "Allan Haggett") into
  plain-text columns, so the same person could appear inconsistently and a directory
  IDIR rename would orphan their history. Every actor column on the change-request
  tables (`created_by`, `modified_by`, the timeline's `changed_by`, file `uploaded_by`)
  is now a proper foreign key to the `people` record, resolved from the signed-in user
  at write time — matching the convention already used elsewhere (issue #78). Existing
  rows were migrated by matching the stored value back to a person (100% resolved).
  Creator/editor/commenter names now render via that link, the change list's search
  matches a creator by name **or** IDIR, and an update now records who made it. (The
  assignee field remains free text for now — a separate follow-up.)
- **ELM course sync now matches on Item Code.** The course sync matched feed rows to
  courses by ELM Course ID only. A PSA Learning System course that originates in LSApp —
  where an admin pastes in the Item Code but the ELM Course ID is awkward to obtain —
  therefore wouldn't match its feed row: the sync re-created it as an `ELM_…` duplicate
  and never stored the Item Code at all. Matching is now
  keyed on the admin-entered Item Code (case/whitespace-insensitive), falling back to
  ELM Course ID. On a match the sync backfills whichever identity column is blank from
  the feed; when a populated value disagrees, the feed wins for ELM Course ID and the
  admin value is kept for Item Code (both logged). A restored name-collision guard skips
  inserting a course that matches an existing one by name and emails super-admins with
  the pairs to resolve, and the "no longer in feed" sweep is now keyed by the unique
  course ID so blank Item Codes can never collide and drop a course (the cause of a 2025
  data-loss incident). New courses are inserted with both identity columns populated. As
  blank Item Codes get backfilled, the public course-feed `id` for those rows changes
  from the internal course ID to the Item Code; the LearningHUB consumer keys on a
  separate stable field, so this is transparent. (Stale-course deactivation remains a
  separate, deferred cleanup.)
- **Saved queries: clicking a schema-browser field no longer erases your query.** The
  sidebar's table/column links carried the SQL as it was when the page was rendered, so
  clicking one after typing in the editor reloaded the page with just the inserted
  snippet — wiping everything typed since load. The link-based insertion mechanism is
  gone entirely, replaced by the client-side editor insertion described under Added.
- **Course-site publish target changes no longer strand orphan copies.** Changing the
  **Publish course site** dropdown in course edit only updated the database — the deployed
  folder stayed where it was until the next manual **Sync repo**, and switching to
  *Not published* never removed it at all (the Unpublish button disappears once the target
  is cleared, so the copy was stranded with no UI to remove it). Saving the form now
  reconciles the deployed folders itself: a private ↔ public switch **moves** the content
  to the other side (same-volume rename, no re-download, sync state kept), *Not published*
  removes it from both sides and clears the publish state exactly like **Unpublish**, and
  changing or clearing the repository URL removes the old repo's folder from both sides
  (the new repo needs a fresh Sync). A publish target without a repository URL is no
  longer stored.
- **Content inventory dashboard no longer times out on large datasets.** The dashboard
  built its summary cards with six separate full-table scans, which could exceed the
  30-second execution limit on the full ~318k-row inventory under load. They are now a
  single conditional-aggregation pass over one scan (identical numbers).
- **Course repo scaffolding is recoverable after a lock-induced partial.** When a
  scaffold created the GitHub repo but the final course-link write lost a database
  lock race (leaving an orphan repo), retrying used to fail with "a repository …
  already exists." The worker now **resumes** instead: if the repo exists, no
  other course is linked to it, and it looks like one of ours (its README carries
  the scaffold marker), it re-commits the starter files (in place) and links the
  course — so **Retry repository** finishes the job. A genuine name collision (the
  repo is linked to a different course) still bails, and an unrelated pre-existing
  repo that merely shares the derived name is left untouched. The worker
  also runs the job-status and notification writes on a **separate connection**, so
  a connection degraded by the lock storm can't cascade into a `SQLITE_MISUSE` that
  drops the failure email.

## 2026-06-17

### Changed
- **"Delivery Model" renamed to "Completion Model" throughout.** The classifier
  that records how a course is completed is now called the **Completion Model**
  everywhere — the course detail panel, the request wizard, the course edit form,
  and the help text ("What are completion models?"). The underlying database table
  `course_models` was renamed to `completion_models` and the `courses.course_model`
  column to `courses.completion_model`. An unclassified course now defaults to the
  new **Undefined** model (slug `undefined`, formerly "Catalog only" / `catalog`),
  whose description states the completion model has not yet been defined. The
  completion-model admin moved from the standalone `course_models_admin.php` page
  into the taxonomy hub at `taxonomy.php?tab=completion_models`; the standalone page
  was retired.
- **Platforms relabelled "Registration Platform."** The existing platforms
  taxonomy (system of record for registration — e.g. PSA Learning System / ELM) is
  now labelled **Registration Platform** in the UI to distinguish it from the new
  Hosting Platform axis. The table and `courses.platform` column are unchanged.

### Added
- **Hosting Platform taxonomy.** A new multi-select course attribute (the `courses_hosting_platforms` junction) records
  *where the course content runs* — Moodle, a website, or GitHub Pages — managed at
  `taxonomy.php?tab=hosting_platforms`. This replaces the retired `courses.is_moodle`
  flag: "is it a Moodle course?" is now `hosting_platform = 'moodle'`.
- **Course Technologies taxonomy.** A new multi-select course attribute records
  *what the course is built with* — H5P, Articulate Storyline, Articulate Rise,
  SCORM, or custom JavaScript — managed at `taxonomy.php?tab=course_technologies`
  and stored via the `courses_course_technologies` junction.

## 2026-06-07

### Added
- **iCal calendar subscriptions.** Classes can be subscribed to as live internet
  calendars (iCal/ICS) that auto-update in Outlook, Apple Calendar, Google
  Calendar, etc. Each user creates and manages their own subscription links from
  the in-app manager at `/documentation/ical-subscribe.php` (linked from the
  Classes calendar tab and each course page). Feeds come in three scopes — all
  upcoming classes (firehose), per course, and per team — with the scope baked
  into the token so the URL carries only an opaque value. A publisher
  (`ical_publish` scheduled task, every 5 minutes and on token create/revoke)
  rebuilds a self-contained `feed-data.json` artifact that the public
  `ical/feed.php` endpoint on the NonSSO host reads with no database access.
  (#171)
- **Timed calendar events.** Classes with a start and end time now appear as
  timed events (converted from Vancouver local time to UTC); multi-day classes
  expand to one timed event per day, and classes with no usable time fall back to
  all-day events. Legacy free-text `start_time`/`end_time` values were normalized
  to 24-hour `HH:MM` (`tools/migrate_normalize_class_times.php`), and the feed
  normalizes defensively at read time via `parseClassTime()`. (#174)

### Changed
- Progress bar styling and class enrollment tweaks. (#168)
- Type-safety hardening: PHPStan level-6 island (Phase 0/1) and `array{}` return
  shapes plus native-type guards (Phase 2). (#172, #173)

### Security
- **Removed IDIR/network passwords from calendar subscription URLs**
  (audit finding LSA-01). The previous design told users to embed
  `IDIR:password@host` in the subscription URL behind IIS Basic Auth, disclosing
  a reusable network credential. Subscriptions are now gated by per-user,
  revocable, sha256-hashed feed tokens (`calendar_tokens`) with a rolling 12-month
  expiry; the credential-bearing `classes-ical.php` endpoint was removed. (#171)

## 2026-06-04

### Changed
- `people.id` promoted to a formal `PRIMARY KEY` (issue #78, Phase 6). (#169)
