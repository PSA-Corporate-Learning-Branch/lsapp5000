# Type-Safety Assessment

**Application:** LSApp 5000
**Branch / revision:** `main` at `d5bd2fe` (remediation on `feature/type-safety-phase-0-1`)
**Assessment date:** 2026-06-07
**Assessment type:** Deep multi-agent static type-safety review (read-only analysis + tooling runs)

> ## ⚠️ Correction — Phase 2 execution (2026-06-07): the all-strings premise is false on this runtime
>
> Before flipping `PDO::ATTR_STRINGIFY_FETCHES=false`, Phase 2 verified the premise **empirically against the real dev database with the current connection attributes** — and it does not hold:
>
> **`pdo_sqlite` returns native PHP types (INTEGER → `int`, REAL → `float`, TEXT → `string`) by DEFAULT since PHP 8.1.** Verified on dev (PHP 8.4.6 / pdo_sqlite 8.4.6 / SQLite 3.53.1); production is **PHP 8.3.30** and CI pins **8.4** — every environment is ≥ 8.1. All four attribute configurations (default / `STRINGIFY=false` / `+EMULATE_PREPARES=false` / `+EMULATE=true`) return **byte-identical native-typed results**, including `COUNT(*)` → `int 0`.
>
> Consequences (each item below in this document should be read through this correction):
>
> 1. **Setting `ATTR_STRINGIFY_FETCHES=false` is a verified runtime no-op here, not a behaviour change.** The "all-strings DB boundary" claim (executive summary, "The root cause" section, the headline-metrics row) describes **pre-8.1** behaviour and is inaccurate for the deployed stack. The flip was therefore **skipped** — it changes nothing and cannot be TDD'd red→green.
> 2. **The "78% `mixed`-debt collapses when you flip" expectation does not follow.** PHPStan models `PDOStatement::fetch()` as returning `mixed` from its bundled PDO stubs **regardless of the runtime attribute** — it never observes `STRINGIFY_FETCHES`. The `mixed` debt only resolves when explicit `array{…}` / `array<…>` shapes are added. That — not the flip — is the real lever, and is what Phase 2 actually did.
> 3. **The two High "`=== 0`-on-`COUNT()`" findings were not live bugs on this runtime.** On 8.1+ `COUNT()` returns native `int 0`, so `$count === 0` is `true` and the Delete affordances render. The Phase 0 cast-before-compare edits are harmless/defensive, not bug fixes. *(The Phase 0 `checkdate` fix **was** legitimate and is unaffected — `substr()`/`explode()` return strings regardless of PDO, so it remains a real `strict_types` hazard.)*
> 4. **Re-sequence Phase 3+ accordingly.** "Do not roll out `strict_types` before fixing the DB boundary" rested on string-from-SQLite hitting `int` params — but those values are **already `int`**. The genuine `strict_types` risks are elsewhere (string-typed `substr()`/`explode()`/superglobal values flowing into typed params, per the `checkdate` case), not the DB read path.
>
> **What Phase 2 shipped instead of the flip:** `array{…}`/`array<…>` return- and param-shapes on the hottest fetch sites in `vacation_service`, `scheduling_service`, and `page_feedback_github_service` (the iCal/calendar services were already shaped); the L6 `includes/` baseline regenerated and shrunk **257 → 174** entries; and a regression lock for the native-type contract (`tests/Unit/DbNativeTypesTest.php` + native-type assertions in `tests/Integration/CourseEditRequestTest.php`) that goes red if `STRINGIFY_FETCHES` is ever forced `true` or the runtime drops below PHP 8.1. `EMULATE_PREPARES` was not touched (and is moot for typing here, per the verification above).

## Executive summary

The codebase runs **entirely in PHP's coercive (weak) typing mode** — `declare(strict_types=1)` appears in **2 of 553 files** — on top of a PDO layer that returns **every SQLite column as `string|null`**. Neither connection factory (`includes/db_connection.php`, `includes/secondary_db.php`) sets `PDO::ATTR_STRINGIFY_FETCHES=false` or `ATTR_EMULATE_PREPARES=false`, so integer IDs, `role_level`, `0/1` boolean flags, and TEXT dates all arrive as strings.

The paradox of this codebase is that **signature-level typing is genuinely strong** (91.5% of functions carry a return type; only 7.8% of parameters are untyped; the service layer is at 100%) yet those hints are **decorative at runtime**: under coercive mode an `int $id` parameter silently accepts the string `"5"` from a DB row, and `"42abc"` coerces to `42` with only a notice. Real correctness is carried not by the type system but by **hand-maintained casting discipline** — 1,579 `(int)` casts repo-wide — and that discipline demonstrably leaks.

**Overall maturity grade: C.** A clean, genuinely-green PHPStan level 5; a real input-validation helper layer; and pervasive (if manual) casting provide a floor. Two already-shipped string-vs-int bugs and a PHPStan-max error profile that is **78% `mixed`-related** cap it below B.

### Headline metrics

| Dimension | Measurement |
|---|---|
| Files with `declare(strict_types=1)` | **2 / 553** (0.36%) — both in `sync/includes/` |
| PHPStan level | **5** of 9–10; passes clean (verified, not baselined-away) |
| PDO `STRINGIFY_FETCHES=false` | **0** occurrences — but ⚠️ **not needed on PHP 8.1+**: `pdo_sqlite` already returns native `int`/`float`/`string` (verified; see Correction banner). The "every fetched column is `string\|null`" inference is pre-8.1 only. |
| Function return-type coverage | 645 / 705 (**91.5%**); untyped params 109 / 1396 (7.8%) |
| Production value objects / DTOs / enums | **0 / 0 / 0** — every domain concept is a bare associative array |
| `(int)` casts (manual normalization) | **1,579** repo-wide (1,106 in non-test code) |
| `(int)$_GET/$_POST` boundary casts vs `validateInt()` | **167** vs **25** |
| Input-reading files using the validation layer | **16 / 133** |
| PHPStan errors in `includes/` at level max | **1,573**, of which **1,220 (78%) are `mixed`-related** |

## The root cause: an all-strings DB boundary

> **Corrected (Phase 2):** This section's central claim is **false for the deployed runtime (PHP 8.1+)** — `pdo_sqlite` returns native `int`/`float` by default. See the Correction banner at the top. The reasoning below (`grep STRINGIFY` → zero hits → "therefore all strings") was a deduction from the *absence* of the setting, never verified against a live query; the deduction holds only on PHP < 8.1.

A single structural fact drives almost every downstream symptom. `grep STRINGIFY` across the non-vendor tree returns **zero hits**; both PDO factories set only `ERRMODE_EXCEPTION` + `FETCH_ASSOC` (`db_connection.php:30-31`, `secondary_db.php:62-63`). Therefore:

- **Every** column from `fetch()` / `fetchAll()` is a PHP string (or `null`).
- The app survives mostly via two safe idioms: defensive casting (1,106 `(int)$…` in non-test code) and *truthy* checks on flag columns (`if ($row['is_active'])` works because `"0"` is falsy).
- **RBAC is solid** — `getUserRoleLevel()` casts with `(int)` at `auth.php:214` and every privileged check routes through it; no `role_level` is ever strict-compared to a bare int.
- But where a cast is **forgotten**, a strict `=== N` comparison against a DB string is **silently always-false dead code**, invisible to PHPStan level 5.

## Findings

### High — Strict `=== N` against uncast DB strings (two confirmed shipped bugs)

> **Corrected (Phase 2):** Not live bugs on PHP 8.1+. `COUNT()` returns native `int 0`, so `$count === 0` is `true` and both affordances render. See the Correction banner. The Phase 0 casts are harmless; keep them as defence-in-depth, but they fixed nothing on the deployed runtime.

`COUNT()` aggregates come back as the string `"0"`, and `"0" === 0` is `false` in PHP, so two delete affordances are **permanent dead code**:

```php
// course-changes/guidance.php:398  — usage_count is (SELECT COUNT(*) …) AS usage_count (line 121)
<?php if ($category['usage_count'] === 0) :   // never true → Delete button never renders

// partners-development/index.php:293 — course_count is COUNT(cdp.course_id) (line 95)
<?php if ($partner['course_count'] === 0) :   // same
```

The adjacent `> 0` checks (`guidance.php:382`, `index.php:283`) work because `>` coerces — which masks the broken `=== 0` sibling. The correct pattern already exists at `taxonomy.php:461` (`(int)$item['course_count'] === 0`). ~376 uncast `fetchColumn()` scalars are each one comparison away from repeating this; the next one could gate a security or data-integrity branch rather than a button. **Status: fixed on the remediation branch (Phase 0).**

### High — A hidden `checkdate` coercion bug masked by `phpstan.neon`

`phpstan.neon` carried a blanket ignore `#…checkdate expects int, string given#` that hid a real bug at `tools/import_csv_data.php:315/329/344/356`: `checkdate($month, $day, $year)` where all three args come straight from `substr()`/`explode()` as strings. It works today only by coercion; under `declare(strict_types=1)` each becomes a **fatal TypeError mid-CSV-import**. The mask hid exactly the bug class the project is nominally trying to eliminate. **Status: fixed on the remediation branch (Phase 0) — args cast to `int`, mask removed.**

### High — No domain modeling; everything is a shapeless associative array

Across 553 files: **0** value objects, **0** DTOs, **0** enums. Of 107 `class` declarations, 102 are PHPUnit tests; the 5 production classes are all infrastructure (`XlsxWriter`, `CHESClient`, …). 280 functions return bare `: array`. PHPStan level 5 **cannot see inside** an untyped array, so `$row['stauts']` typos, renamed columns, and missing JOIN fields surface as `null` at runtime (then get masked by one of 2,665 `?? ` defaults) rather than as static errors. Closed-set status fields are duplicated magic-string literals that drift: scheduling lifecycle (`'draft'|'open'|'finalized'|'submitted'`, 29 sites), `email_notification_mode` (`'instant'|'daily_digest'`, 37 sites across 11 files), page-feedback status, calendar-token scope.

### High — The data-ingestion path is the least-typed code writing the most-critical tables

`sync/elm-course-sync.php` (10/10 functions untyped, 38/38 params), `sync/process.php`, and `tools/import_csv_data.php` are ~0% typed yet write directly into `courses`/`classes`/`people` from external ELM/PeopleSoft CSV. A malformed or NULL column propagates untyped into INSERT/UPDATE with only SQLite constraints as a guardrail. Separately, `auth.php` — the RBAC/CSRF boundary — sits at only 52% return coverage, with `verifyCSRFToken($token)` taking an untyped parameter.

### Medium — The HTTP input boundary is ad hoc

- **329** raw `$_GET` reads, **851** `$_POST`, across 133 files — only **16** touch the `validation.php` helper layer. `filter_input()` is used **0** times.
- **167** inline `(int)` casts on superglobals vs **25** `validateInt()` calls. `(int)"abc"` → `0` silently, colliding with a real id 0 and bypassing range checks; `validateInt()` returns `null` (a clean reject path).
- Canonical detail pages bind an uncast id string straight to SQL: `course.php:13` `$courseId = $_GET['id'] ?? 0;` → `if (!$courseId)` → `execute([':id'=>$courseId])`. Not injection (parameterized), but correctness rests entirely on SQLite's TEXT→INTEGER affinity, and `?id=abc` passes the truthy guard and silently returns an empty set with no 404.
- Helper adoption is isolated to the two newest sub-apps: `timeoff/` (4/4 files), `partners-development` (2/4). Ten sub-apps use it **zero** times.

### Medium — Net-new code is not adopting the strict pattern

The four iCal/calendar services added on the concurrent feature branch (`calendar_token_service.php`, `ical_service.php`, `ical_publish_service.php`, `ical/feed.php`) are clean, fully-typed, *ideal* strict candidates — and all non-strict. Without a lint gate the 2/553 ratio is frozen and each new file widens the coercive surface.

## PHPStan posture — what climbing the levels reveals

Repo-wide level 5 is **genuinely green** (verified at both 512M and 1G). Escalating scoped to `includes/` (56 files) produces a curve whose *shape* is the diagnosis:

| Level | Errors (`includes/`) | Character |
|---|---:|---|
| 5 (current) | 0 | clean |
| 6 | 244–260 | **100% "no value type specified in iterable type array"** — docblock debt, zero runtime risk |
| 7 | 333 | +25 unchecked `PDOStatement\|false`, +`int\|false`→`date()` coercions — **first real bugs** |
| 8 | 347 | +nullable-not-handled (`string\|null` where `string` required) |
| max | **1,573** | the cliff — **1,220 (78%) are `mixed`-related** |

The `mixed` explosion at level max is the **mechanical consequence** of all-string fetches + zero declared array shapes: every DB value is `mixed` and lights up the moment level 7+ tracks it into a `string`/`echo`/cast context. **This is fixed structurally (type the DB boundary), not with 1,573 individual edits.** Note: the level-7 `PDOStatement|false` list includes brand-new code — `calendar_token_service.php:103,138` and `ical_publish_service.php:67` use `prepare()`/`query()` results without false-guards.

### Masks worth revisiting in `phpstan.neon`

- `#…checkdate expects int, string given#` — **removed** (Phase 0); hid a real bug.
- `#will always evaluate to (true|false)#` / `#is always (true|false)#` / `#always exists…#` — a blanket regex over **all** dead-condition diagnostics. Most masked cases are harmless defensive guards, but a global pattern also blinds the analyzer to genuinely inverted/dead security conditions. Prefer line-scoped `@phpstan-ignore-line` on the few true false-positives.
- `#Variable \$db might not be defined#`, constant-not-found group — **legitimate** framework-pattern suppressions (global `$db` + config constants); keep, or replace with a PHPStan bootstrap/stub later.
- `tests/` (≈22,901 LOC, ~17% of non-vendor code) is **entirely unanalyzed** — worth bringing under analysis to protect the TDD workflow.

## Remediation roadmap

Sequencing is load-bearing: **do not roll out `strict_types` before fixing the DB boundary**, or every string-from-SQLite hitting an `int` param throws TypeErrors at once.

| Phase | Action | Effort | Status |
|---|---|---|---|
| **0 — Hotfixes** | Cast-before-compare at `guidance.php:398` + `partners-development/index.php:293`; `(int)`-cast the 4 `checkdate` args; delete the `checkdate` ignore | Small | **Done (this branch)** |
| **1 — Cheapest floor** | Per-path PHPStan **L6 island for `includes/`** (rest stays L5) + baseline so the gate stays green while debt burns down | Low–Medium | **Done (this branch)** |
| **2 — Fix the DB boundary** | ~~`PDO::ATTR_STRINGIFY_FETCHES=false` in both factories~~ — **flip skipped: verified no-op on PHP 8.1+** (see the Correction banner at the top; `pdo_sqlite` already returns native types). Pre-flight audit completed: no `=== ''` on numeric columns breaks; TEXT `course_id`/`class_id` round-trip unaffected; no raw-row JSON wire format changes from the two factories. **Done instead:** `array{…}`/`array<…>` shapes on the hottest fetch sites (`vacation_service`, `scheduling_service`, `page_feedback_github_service`); L6 baseline shrunk 257→174; native-type regression lock added (`DbNativeTypesTest` + tightened `CourseEditRequestTest`). | Medium–High | **Done — premise corrected, flip skipped** |
| **3 — Harden input + auth/sync** | Type `auth.php`'s 12 untyped accessors and the ~25 untyped ingestion functions; route id/page GET params through `validateInt()` with explicit `null`→404; fix the 25 `PDOStatement\|false` sites | Medium | Pending |
| **4 — Enforce `strict_types` on new code, then roll out** | `composer ci` grep gate failing new/changed files lacking `declare(strict_types=1)`; retrofit the 4 iCal services; then batch `strict_types` into the already-100%-typed services behind PHPUnit (after Phase 2) | Small gate + Large rollout | Pending |
| **5 — Enums + selective DTOs** | Backed enums for closed-set status/mode/scope fields (one source of truth, typos become parse-time errors); optional `readonly fromRow()` DTOs for Person/Course/Class/CalendarToken | Medium–Large | Pending |

## Verification caveats

The findings were cross-checked by an adversarial synthesis pass. Three corrections to keep the record honest:

- The `resolveDeliveryMode()` `'digest'` vs DB `'daily_digest'` mismatch (`includes/digest_service.php`) is a real **type-smell** (two vocabularies for one concept) but **not a live bug** — its only consumer (`email_service.php:396`) checks `=== 'digest'`, matching the function's internal vocabulary.
- "Two confirmed bugs" is the accurate count. Do **not** over-read the broader "28 `=== N` comparisons" as 28 bugs; 26 operate on genuine PHP-computed ints (curl status, counts, exit codes) and are correct.
- The 1,573 / level-curve figures are scoped to **`includes/` only** (56 files), not the whole repo. The per-path L6 island accounts for this.

## Methodology

This assessment was produced by a multi-agent workflow: five specialist finder agents (strict-types adoption, signature coverage, the DB string-coercion boundary, the HTTP input boundary, and data modeling) plus a PHPStan-escalation agent that ran the analyzer at levels 6/7/8/max against `includes/` for real error counts. All quantitative claims were derived from `grep`/`find`/`phpstan` runs against the source, then reconciled by an adversarial synthesis pass. The Phase 0 fixes and Phase 1 island were implemented and verified (`composer phpstan` green on both passes, `phpcs` clean) in an isolated worktree off `main`.
