# Invariants

What an invariant is, why they are the fundamental thing to get right, and what LSApp's actually are.

## What an invariant is

An invariant is a condition that is true at every moment a piece of code could look at it. Not "we check this on save," not "the form validates this" — *always true*, at every observation point, for the lifetime of the thing it describes.

The distinction that matters is between an invariant and a rule you happen to enforce somewhere. "Email addresses must be valid" is a validation rule: it runs at one place, at one time, on one path. "Every row in `people` has a unique IDIR" is an invariant: no code anywhere, on any path, at any time, can observe two people with the same IDIR. The first is a thing you do. The second is a thing that *is*.

## Why they matter

An invariant is the only mechanism that lets you reason about code you aren't reading.

When you write `$course = getCourse($id)` and then use `$course['status']` in a switch with five arms, you are relying on an invariant: status is one of exactly those five values. You didn't check. You can't check — you'd have to read every writer of that column, forever, including the ones written next year. The invariant is what makes the local reasoning sound. Without it, every read is a negotiation with the entire codebase.

This is why bugs *are* invariant violations. Not "bugs sometimes violate invariants" — a bug is definitionally a moment where something you assumed was always true wasn't. The null you didn't expect, the duplicate row, the email sent twice: in each case some code assumed a condition held, the condition didn't hold, and the gap between those is the bug. Finding a bug is discovering an invariant you didn't know you had.

The practical payoff is that invariants are what you get to *not* write code for. If the database guarantees a foreign key resolves, you don't null-check the join. If `role_level` is guaranteed 0/1/2, you don't need a default arm that logs an alert. Every invariant you can genuinely rely on deletes defensive code, and every one you can't costs you a check at every use site — or, more commonly, costs you the bug from the check you forgot.

## The enforcement gradient

An invariant is only real if something enforces it. Otherwise it is an assumption wearing an invariant's clothes, and it is more dangerous than having no rule at all — because the code around it is written as though it holds.

That gives a gradient, and knowing where each rule sits on it is most of the skill:

| Tier | Enforced by | Can it be violated? |
|------|-------------|---------------------|
| 1 | The system — the database rejects the write | No. Not by anyone, including a DBA with a SQL console |
| 2 | Construction — the type or structure makes the bad state unrepresentable | No, within the language's guarantees |
| 3 | Discipline — every file is supposed to do the thing | Yes, the moment someone adds a file |
| 4 | Nothing — the code relies on it, nothing checks it | Yes, silently. This is where bugs live |

Tier 1 is the only one that is free. Tier 3 is where most applications actually live, and it degrades silently — nothing announces the day it stopped being true.

## LSApp's invariants

Sorted by that gradient, because that is the useful view.

### Tier 1 — genuinely enforced

Foreign keys are real here. `PRAGMA foreign_keys = ON` is set on every runtime connection (`includes/db_connection.php:32`, `includes/secondary_db.php:65`) and there is a regression test asserting it (`tests/Unit/DatabaseConnectionTest.php:26`). This is better than most SQLite applications manage, since the pragma is off by default and resets per-connection.

Roughly 95 CHECK constraints lock the value domains: `people.status`, `courses.status`, `classes.status`, `email_queue.status`, and every scheduling enum. Cardinality rules are real too — `UNIQUE(enrollment_id)` on `completions` means one completion per enrollment, full stop. And `idx_people_idir_nocase` makes IDIR unique case-insensitively.

### Tier 3 — enforced by discipline, and the app's spine

Four rules hold the security model together. None of them is checked by anything.

**Every routable page calls `requireAuth()` at top level.** There is no middleware. `includes/sitemap_service.php:5` states it outright:

> Access in this app is enforced per-file (there is no central route registry), so the only source of truth is the code.

**Every POST handler calls `requireCSRFToken()`.** The guard early-returns on non-POST (`auth.php:522`), which means the CSRF defense rests on a second unenforced rule: *every state-changing request is a POST*. `SECURITY.md:79` calls this "the POST-only mutation convention" — and convention is exactly the right word.

**Every user-supplied text field goes through `sanitizeText()`** before storage; structured values (URLs, emails, codes, IDs) get `trim()` only.

**Every audit trigger's `json_object()` column list matches its table.** [CLAUDE.md](../../CLAUDE.md) flags this already, and it is worse than it reads: adding one column to `people` needs five synchronized edits across two files plus a migration, because the update trigger repeats the ~30-column list *twice* (OLD and NEW). A miss produces a permanent silent audit gap — `audit_diff()` only reports keys it was handed.

#### The cheapest upgrade available

`settings/sitemap.php` is a good instinct — it promotes "every page has a guard" from tier 4 to something you can *observe*. But it stops one step short. `tests/Unit/SitemapServiceTest.php:200` asserts `assertArrayHasKey('unguarded', $map)` — that the key exists, never that it is empty. Nothing in `.githooks/` or CI fails when an unguarded page lands.

One line — `assertSame([], $map['unguarded'])` — moves the most important structural rule in the application from "a super user might notice" to tier 1.

### Tier 4 — assumed but not enforced

**`role_level` has no CHECK constraint.** It is the authorization tier, and `UPDATE people SET role_level = 999` inserts cleanly. Compare `people.status` immediately beside it, which is CHECKed. The schema and the tests also disagree:

| File | Definition |
|------|-----------|
| `database/schema.sql:41` | `role_level INTEGER DEFAULT 0` (nullable) |
| `tests/setup.sql:41` | `role_level INTEGER NOT NULL DEFAULT 0` |

Tests run against a stricter constraint than production, so the null case is untested by construction. The invariant survives only because `getUserRoleLevel()` coalesces with `?? 0` and fails closed.

**Role changes do not take effect until logout.** `$_SESSION['user_data']` is written once at `auth.php:185` and nothing invalidates it. A demotion is not effective while the session lives.

**Soft foreign keys** — logical references with no FK behind them:

| Column | Logically references | Enforcement |
|--------|---------------------|-------------|
| `courses.completion_model` | `completion_models.slug` (UNIQUE — an FK *is* declarable) | App-side only |
| `courses_changes.category` | `courses_changes_categories.category` | None |
| `courses.platform` | `platforms.id` / `.name` | None |
| `classes.delivery_method` | `delivery_methods.name` | None — while `courses.delivery_method_id`, the same concept, has a proper FK |

**Two competing authorship conventions.** The older core tables use `*_by_person_id INTEGER REFERENCES people(id)`. The newer subsystems (page_feedback, scheduling, cohorts) all chose unenforced IDIR strings.

**"One active assignment per (course, person, role)"** was PHP-only and racy, and the data had already drifted: `courses_people` held 11 duplicate-active groups (July 2026) — the same person, same role, same course, twice, both rows active. Because `date` sits inside the primary key, re-adding someone inserts a second row rather than conflicting, and `course.php` reads the team with no `DISTINCT`, so the person rendered twice. Fixed in [#252](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/252) with `idx_courses_people_one_active`.

This one is worth reading closely, because the obvious fix was wrong and nearly shipped.

`idx_courses_people_active ... WHERE ended_at IS NULL` *looks* exactly like a partial-unique index waiting to happen — the classic "one active X per Y" idiom, missing only the keyword. It is on **`(course_id, role)`**. Making *that* unique would mean one active person per role per course, and **80 courses already share a role between two people**. It would have rejected them outright.

The rule that is actually real keys on `(course_id, person_id, role)` — a *different* index. `role` belongs in the key because **318 people hold more than one role on a single course**; `person_id` belongs in it because several people share a role. The existing `(course_id, role)` index stays a plain lookup accelerator.

Two lessons, and the second is the general one:

- **An index's name and shape are not its semantics.** `_active ... WHERE ended_at IS NULL` reads as an intent-to-constrain, and the columns say otherwise. Read the columns.
- **The partial predicate is load-bearing, not decoration.** `WHERE ended_at IS NULL` is what lets someone steward a course, retire, and return years later with every stint preserved — a retired row leaves the index entirely. A non-partial unique index would forbid the second stint and quietly destroy the workflow. The rule is not "one assignment ever", it is "one assignment *at a time*", and only a partial index can say that.

This is the ordinary lifecycle of a tier-4 rule: it holds until it doesn't, and nothing tells you when it stopped.

## The negative invariant

`database/schema.sql:272` is a rule that the database must *not* be made consistent:

> They are NOT synced from courses/venues — divergence from the current parent record is expected... The `course_id` and `venue_id` FKs exist as integrity guards, not as live join sources. Application code must not "sync back" snapshot columns after creation.

That is the point-in-time delivery snapshot on `classes`, and it is a real invariant stated in the negative. It is worth calling out because a well-meaning developer "fixing the denormalization" would destroy data while believing they were improving integrity. Stating it in the schema, where the next person meets it, is exactly right.

## Violations found, and what they cost

All four below were reproduced with a failing test and fixed under [#250](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/250) in July 2026. They are kept here because *how* each one hid is more instructive than the fix.

Only one was reachable in production. The rest were latent — waiting on a first digest opt-in, a first admin typing `1-5`, or the NonSSO host ever moving off Pacific. Latent is not the same as harmless: nothing would have announced any of them.

### "Run Now" bypassed the scheduler's only mutex — was live

`tools/run_task.php` took no lock, while the scheduler's only mutual-exclusion mechanism is a per-task `flock` in `storage/scheduler/locks/`. Both entry points reach the same task through the same directory. Compounding it, `processEmailQueue` never claims its rows — they stay `pending` for the whole CHES call (`email_service.php:608-678`) — so two processors select the same batch and both deliver it. Clicking Run Now on `email_queue` mid-tick double-sent up to 30 emails.

The lock now lives in one place (`acquireScheduledTaskLock()`), used by both entry points. Two implementations of one rule is how the rule drifts.

### The cron matcher misread the grammar its own validator accepted — latent

The cleanest example of an invariant stated in one place and broken in another. `validateCronSchedule` admitted `,` and `-` via a character-class check, and `describeCronSchedule` renders `1-5` as "Weekdays at 09:00" — but `fieldMatches` fell through to `(int)$field === $value`, where `(int)'1-5'` is `1`.

| Schedule | Validator | UI says | Actually fired |
|----------|-----------|---------|----------------|
| `0 9 * * 1-5` | valid | Weekdays at 09:00 | Monday only |
| `0 9 * * 0,6` | valid | Weekends at 09:00 | Sunday only |
| `30 8 1,15 * *` | valid | (raw fallback) | 1st only, dropping the 15th |

An admin sets a weekday schedule, the UI confirms it, and it runs at a fifth of the intended frequency — silently, because `next_run_at` is computed by the same broken matcher, so the UI corroborates itself. No live schedule used `,` or `-`, so nothing was misfiring; it was a trap waiting for the first admin who typed `1-5`.

The grammar is now stated once (`cronPartSyntaxValid()`), and the validator rejects what the matcher cannot read rather than accepting and guessing.

### Digest items staged after the send minute were lost forever — latent

`stageDigestItem` stamps `digest_date` with the day the item was staged. `processDailyDigests` matched that date exactly, and the runner is gated to one configured minute per day (default 16:30). Nothing swept earlier dates. So anything staged from 16:31 onwards belonged to a date whose run had already been and gone — a ~7.5-hour window, every day.

That is loss, not delay: a staged item has already been withheld from instant delivery, and the digest run is the only thing that would ever send it. The runner already printed the growing pile ("Remaining pending items (all dates)") without anyone reading it as a symptom.

The build spec never contemplated the late-staging window, so this was a gap rather than a decision — but a test had pinned the buggy behaviour in place, conflating "earlier" (must send) with "later" (must not).

### iCal token expiry compared against the host's timezone — latent

`ical/feed.php` deliberately loads no application code, so it never gets `config.php`'s `date_default_timezone_set('America/Vancouver')`. Its expiry check used a bare `date()`, resolving against the host's `php.ini` — while expiries are written with `datetime('now','localtime')`, i.e. Pacific. It failed both ways: a host *ahead* of Pacific refuses live tokens hours early; a host *behind* it keeps serving expired ones.

Never fired: the NonSSO host is the same machine as the private side, running `America/Vancouver`. The bug was the unstated dependency on that staying true.

This one is worth studying, because it was **invisible by construction**. Dev and CI both run pages through `tests/support/render_page.php`, which requires `config.php` before including the page — so the endpoint always saw Pacific in tests, which is precisely what production never gives it. A test harness that is more generous than production cannot catch a bug about production's stinginess. Catching it needed a test that runs `feed.php` the way production does: standalone, no `config.php`, under an explicit host timezone.

## Takeaway

The database tier is in good shape — FKs on and tested, CHECKs comprehensive. The exposure is that the **most important** rules are the **least enforced** ones: auth guards, CSRF, POST-only mutation, audit column lists, and `role_level`'s domain. That is the common shape, and it is backwards from where you want it, because tier-3 rules degrade silently and the security-critical ones degrade expensively.

Promotions, in rough order of value-per-effort:

1. ~~Assert `$map['unguarded']` is empty in the test that already builds it.~~ Done in [#250](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/250).
2. Add `CHECK(role_level IN (0,1,2))` and reconcile the NOT NULL drift between schema and tests. All 130 rows conform (105/22/3 across 0/1/2), and `tools/migrate_add_courses_status_check.php` is a working template for the 12-step rebuild — `people` is a smaller job than the one it already did (3 triggers vs 6, 2 indexes vs 3, 130 rows vs 864).
3. ~~Make the two `_active` partial indexes UNIQUE.~~ Done in [#252](https://github.com/PSA-Corporate-Learning-Branch/lsapp5000/issues/252) — but **not** by touching those indexes, which key on `(course_id, role)` and would have capped each role at one person. A new `idx_courses_people_one_active` on `(course_id, person_id, role) WHERE ended_at IS NULL` carries the rule; the originals stay plain lookup indexes. See above.

### A note on when to do this kind of work

The instinct to freeze schema changes near a launch protects *users* from a botched migration. Before there are users, that rationale does not apply, and the calculus inverts: the same migration must eventually run against a live database with real traffic, or a quiet one now. Schema changes never get cheaper. The honest constraint on a pre-launch week is attention, not risk — and that is a scheduling decision, not a technical one.

The corollary: "this is dangerous surgery" is a claim, and claims get checked. The blast radius of the `people` rebuild was smaller than assumed, and the codebase already had four working precedents for exactly it.

## Related

- [Codebase Guide](codebase-guide.md) — page structure, auth, includes, services
- [Testing](testing.md) — PHPUnit setup and test structure
- [Migration Runbook](migrations.md) — how to land a schema change, including audit triggers
- [Database Schema](../reference/schema.md) — full table and column reference
