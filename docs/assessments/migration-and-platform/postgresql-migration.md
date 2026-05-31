# PostgreSQL Migration Assessment

Assessment of the effort required to port this application from SQLite to PostgreSQL.

**Date:** 2026-05-30 (re-evaluated against the current database shape)
**Supersedes:** the 2026-03-04 assessment, which described a 14,500-row single-database app. That profile is now badly out of date — see [What Changed Since the Last Assessment](#what-changed-since-the-last-assessment).
**Current Database:** SQLite 3.43 via PDO — **four separate databases**
**Current Data Volume:** ~384,000 rows total across four databases

---

## Executive Summary

This is now a **substantial migration — roughly 3–4 weeks** for an experienced developer, not the 3–5 days the previous assessment estimated. The PDO abstraction is still the single biggest advantage and still eliminates any driver-level rewrite. But the application has grown enormously since March: it now spans **four SQLite databases**, **74 tables**, **182 audit/FTS triggers** that call **custom SQL functions registered in PHP**, **two FTS5 search indexes**, and **~789 calls to SQLite JSON functions** across the codebase. None of those last four items existed (or were noticed) in the prior assessment, and the audit-trigger layer — not full-text search — is now the largest and riskiest piece of work.

The migration is still mechanical in character (no ORM, no exotic SQL), but the *surface area* is an order of magnitude larger than before. The realistic question is no longer "how many days" but "is the operational gain worth multiple weeks of porting plus permanent loss of zero-config deployment." See [Should You Even Do This?](#should-you-even-do-this).

---

## What Changed Since the Last Assessment

The 2026-03-04 assessment is superseded. The intervening normalization work (Phases E–J), the audit-everywhere rollout, and a wave of new sub-applications changed the database beyond recognition:

| Dimension | 2026-03-04 assessment | Current reality | Source |
|-----------|----------------------|-----------------|--------|
| Databases | 1 | **4** (main, `newsletters.db`, `surveys.db`, `content_inventory.db`) | `storage/` |
| Tables (main DB) | 17 | **74** (84 live incl. FTS shadow tables) | `database/schema.sql` |
| Total rows (all DBs) | ~14,500 | **~384,000** | live count |
| Triggers (main schema) | 3 (FTS only) | **182** (≈174 audit + 8 FTS) | `database/schema.sql` |
| FTS5 virtual tables | 1 (`courses_fts`) | **2** (`courses_fts`, `github_docs_fts`) | `database/schema.sql` |
| Indexes (main) | 24 | **101–107** | live / schema |
| CHECK constraints | 1 | **82** | `database/schema.sql` |
| Custom SQL functions | none noted | **3** (`audit_actor`, `audit_ip`, `audit_diff`), registered in 90+ files | `includes/db_connection.php` |
| JSON-function call sites | not noted | **~789** (`json_object`/`json_extract`/`json_group_*`) | codebase grep |
| PHP files touching the DB | ~45 | **~194** | codebase grep |
| Column naming | mixed PascalCase | **snake_case** everywhere (Phase E) | `database/schema.sql` |

Two structural facts the old document also missed entirely:

1. **The schema is now audited end-to-end.** Almost every business table has INSERT/UPDATE/DELETE triggers that write to `audit_log` via custom functions. This is the dominant porting cost.
2. **There are four databases, not one.** Any migration plan that treats this as a single-file port is wrong from the first step.

---

## Current Database Profile

### The four databases

| Database | Tables | Rows | Size | Role |
|----------|-------:|-----:|-----:|------|
| `course_management.db` (main) | 74 | ~44,700 | 25 MB | Core app: courses, classes, people, scheduling, feedback, leave, learners, audit |
| `content_inventory.db` | 7 | ~318,400 | 259 MB | `/Learning` folder inventory — **the bulk of all row volume** (317,847 file rows) |
| `newsletters.db` | 7 | ~17,800 | 4 MB | Newsletter/campaign management |
| `surveys.db` | 3 | ~3,250 | 8 MB | CHEFS survey integration |
| **Total** | **91** | **~384,000** | **~296 MB** | |

Connections are created via `getDb()` (main) and `getSecondaryDb($name)` (the three secondaries, with `getNewsletterDb()` / `getContentInventoryDb()` / `getSurveysDb()` wrappers). One `ATTACH DATABASE` exists in the codebase.

### Largest tables (main DB)

| Table | Rows |
|-------|-----:|
| audit_log | 17,502 |
| classes_changes | 6,601 |
| classes_people | 4,567 |
| classes | 3,580 |
| courses_changes_timeline | 2,801 |
| classes_notes | 1,902 |
| courses_people | 1,126 |
| courses (+ `courses_fts` mirror) | 867 |
| venues | 306 |
| github_docs (+ `github_docs_fts` mirror) | 155 |

### Database objects (main DB, per `database/schema.sql`)

- **74 tables** + 2 FTS5 virtual tables (each with 4–5 internal shadow tables)
- **107 indexes** (2 partial), **52 `AUTOINCREMENT`** / **54 `INTEGER PRIMARY KEY`**
- **82 CHECK constraints** (enum/boolean enforcement added in the normalization phases)
- **182 triggers** — ≈174 audit triggers (245 `json_object()` calls inside them) + 8 FTS sync triggers
- No `GENERATED` columns, no `STRICT` tables, no `WITHOUT ROWID` tables (all PG-friendly absences)

---

## ⚠️ Live database ≠ canonical schema (verify before migrating)

The live dev `course_management.db` has only **15 triggers** installed (audit triggers for `courses`, `courses_links`, `link_types`, plus the 8 FTS triggers) — versus **182 declared in `schema.sql`**. The audit-trigger rollout has not been fully applied to the running database.

**Implication for migration:** the *canonical* source of truth for structure is `schema.sql`, but the *data* lives in a database whose triggers and possibly columns lag behind it. Before any port, reconcile the two (run outstanding migrations against the real dev DB, then diff `schema.sql` against `.schema` of the live file). Migrating from a drifted database will silently carry the drift into PostgreSQL. The same caution applies to the three secondary databases.

---

## Compatibility Analysis

### What still works as-is (low/no effort)

These remain true and are still the foundation that makes this feasible:

1. **PDO abstraction** — `new PDO("sqlite:…")` appears only in `includes/db_connection.php` and `includes/secondary_db.php`. Driver swap is localized.
2. **Standard SQL** — the bulk of SELECT/INSERT/UPDATE/DELETE with JOIN/WHERE/ORDER BY/LIMIT is portable unchanged.
3. **Named parameters** (`:name`) — identical under the PG driver.
4. **Transactions** — PDO `beginTransaction()`/`commit()`/`rollBack()` are identical.
5. **Foreign keys** — enforced by default in PG (no PRAGMA needed); the schema's `ON DELETE CASCADE`/`SET NULL` clauses port directly.
6. **CHECK constraints** — all 82 are plain `CHECK(col IN (...))` / range checks and port verbatim.
7. **`CURRENT_TIMESTAMP` defaults** — native in PG.
8. **No SQLite-only schema constructs** — no `STRICT`, `WITHOUT ROWID`, or generated columns to unwind.

### What does NOT port without work

The list below is what actually drives the multi-week estimate.

---

## Required Changes

### 1. Audit trigger layer — the largest single effort (NEW)

**This did not appear in the prior assessment and is now the #1 cost.**

Almost every business table has three triggers (`audit_<table>_ins/upd/del`) that insert into `audit_log`. They call three **custom SQL functions registered in PHP via `sqliteCreateFunction()`**:

- `audit_actor()` — authenticated IDIR / `'cli'` / `'anonymous'`
- `audit_ip()` — `REMOTE_ADDR` or `'cli'`
- `audit_diff(oldJson, newJson)` — field-level JSON diff (UPDATE triggers only)

These functions are registered in **90+ files** — `includes/db_connection.php` for the web app, and once in nearly every one of the **157 one-off migration scripts** in `tools/`, plus sync scripts, `run_scheduler.php`, `run_task.php`, and `tests/TestCase.php`.

PostgreSQL **cannot call PHP functions from a trigger**, so the entire mechanism must be re-implemented server-side. The good news: the intended path is already documented in `includes/audit_service.php`:

```
audit_actor()  → current_setting('app.current_user', true)
audit_ip()     → current_setting('app.client_ip', true)
audit_diff()   → jsonb diff in plpgsql
Per-table triggers → single generic trigger function + EXECUTE FUNCTION
json_object()  → jsonb_build_object() / row_to_json()
```

Work required:
- Write a **single generic plpgsql trigger function** using `row_to_json(NEW)`/`row_to_json(OLD)` and `TG_TABLE_NAME`/`TG_OP`, replacing ~174 hand-written triggers with one function attached to each table. (This is *better* than the current per-column `json_object()` lists, which are a known maintenance hazard — see the audit-trigger note in `CLAUDE.md`.)
- Implement a `jsonb` diff for the UPDATE case in plpgsql.
- Set the session GUCs (`SET app.current_user = …; SET app.client_ip = …;`) on **every connection open** — one place in `db_connection.php`/`secondary_db.php`, replacing the `sqliteCreateFunction()` calls, and a CLI default for the tooling scripts.

**Effort:** 1.5–3 days (design the generic trigger + diff, port/regenerate all triggers, wire session GUCs, verify `audit_log` rows match shape across a sample of every entity type).

---

### 2. JSON function surface (NEW — ~789 call sites)

SQLite JSON functions are used heavily in application queries (~789 grep hits across `json_object`, `json_extract`, `json_group_array`, `json_each`). These differ from PostgreSQL:

| SQLite | PostgreSQL |
|--------|-----------|
| `json_object('k', v)` | `jsonb_build_object('k', v)` |
| `json_extract(col, '$.k')` | `col->>'k'` (text) / `col->'k'` (json) |
| `json_group_array(x)` | `jsonb_agg(x)` |
| `json_each(col)` | `jsonb_array_elements(col)` |
| `json_array_length(col)` | `jsonb_array_length(col)` |

Not all 789 are distinct query shapes — many repeat — but every distinct one needs translation and re-testing. Triage by file, fix the unique patterns, grep-verify the rest.

**Effort:** 2–4 days (depends how many are in triggers vs. app queries; the trigger ones are folded into item 1).

---

### 3. Full-text search replacement — now TWO indexes

Both `courses_fts` and `github_docs_fts` are FTS5 virtual tables with sync triggers and `bm25()` ranking (4 `bm25()` sites, 181 `MATCH` sites — note many `MATCH` hits are false positives like `array_match`, so audit before counting).

Port each to a `tsvector` column + GIN index + `to_tsvector`/`plainto_tsquery` + `ts_rank`, replacing the FTS sync triggers with a generated column or a small trigger. The previous assessment's example used PascalCase columns (`CourseName`, …) — **columns are snake_case now** (`course_name`, `course_short`, `course_description`, `course_abstract`, `keywords`, `prerequisites`, …), so any prior snippet must be rewritten.

**Files:** `database/schema.sql`, `courses.php`, `search.php`, `documentation/` search, `tools/setup_fts.php` (if present).

**Effort:** 1–1.5 days (two indexes, plus search-quality parity tuning — `ts_rank` ≠ `bm25`).

---

### 4. `INSERT OR REPLACE` / `INSERT OR IGNORE` → UPSERT (61 sites)

61 occurrences across import, sync, and settings code. Convert to `INSERT … ON CONFLICT (cols) DO UPDATE` / `DO NOTHING`. The codebase already uses `ON CONFLICT` in 12 places, so the idiom is familiar. Each needs the correct conflict target named explicitly.

**Effort:** 0.5–1 day.

---

### 5. PRAGMA + `sqlite_master` + tooling (340 + 109 sites)

- **340 `PRAGMA` references** — most are `PRAGMA table_info()` / `foreign_keys` in the 157 migration scripts and import tools. Replace with `information_schema.columns` and remove FK pragmas (PG defers via `SET CONSTRAINTS` or `session_replication_role`).
- **109 `sqlite_master` references** — replace with `information_schema` / `pg_catalog` queries (wipe/admin tooling, schema introspection).
- `tools/wipe_database.php`, `tools/admin_wipe_database.php`, `tools/import_csv_data.php`, `tools/clean_and_import.php` need rework; `VACUUM` semantics differ.

Note: most of the 157 `tools/migrate_*.php` scripts are **historical one-offs already applied to the live DB**. They do not need to run against PostgreSQL — only the *current* `schema.sql` does. They matter only as a source of audit-function-registration boilerplate (item 1). Budget time to *triage* them, not to port them all.

**Effort:** 1.5–2.5 days.

---

### 6. SQLite date/time functions (6 sites) and `lastInsertId` (97 sites)

- `strftime()` appears in only **6** PHP sites; `datetime('now')`/`date('now')` mostly live in schema defaults. Map to `NOW()` / `CURRENT_DATE` / `EXTRACT(EPOCH FROM NOW())::INT`.
- **97 `lastInsertId()` sites** — SQLite needs no argument; PostgreSQL needs the sequence name or a `RETURNING` clause. Most will work via the default sequence-name convention (`<table>_<col>_seq`), but composite/renamed-PK tables and the surrogate `people.id` need checking. Prefer adding `RETURNING id` where ambiguous.

**Effort:** 1–1.5 days (the 97 `lastInsertId` sites are the bulk; most are trivial but must be eyeballed).

---

### 7. `LIKE` case sensitivity (~112 sites)

SQLite `LIKE` is case-insensitive; PostgreSQL's is not. Replace with `ILIKE` (or `LOWER()` both sides) in search paths. ~112 ` LIKE ` hits, though not all are user-facing searches — audit each. Also audit `=` comparisons that rely on SQLite's loose typing/collation.

**Effort:** 0.5–1 day.

---

### 8. Connection layer & four-database topology

- `includes/db_connection.php` and `includes/secondary_db.php` switch DSNs and add the session-GUC setup from item 1.
- Decide the **multi-database topology in PostgreSQL**: either four separate PG databases (cleanest mapping, but cross-DB queries impossible — matches today) or one database with four **schemas** (`public`, `newsletters`, `surveys`, `content_inventory`). The single-`ATTACH DATABASE` usage and any cross-database assumptions must be checked.
- `includes/config.php` gains host/credentials instead of file paths.

**Effort:** 0.5–1 day.

---

### 9. Type strictness & data cleaning (elevated risk)

SQLite is dynamically typed; PostgreSQL is strict. With ~384,000 rows — and `content_inventory.files` holding 317,847 of them — any TEXT column carrying values that should be INTEGER/TIMESTAMP/BOOLEAN will fail on import. The normalization phases converted TEXT booleans to INTEGER and added CHECK constraints, which *helps*, but date-as-TEXT columns (e.g. class `start_date`/`end_date`) and the large content-inventory dataset need a profiling pass before load.

**Effort:** 1–2 days (profiling + cleaning, dominated by the content-inventory table).

---

### 10. Data migration scripts — four of them

A per-database extract→load pipeline (SQLite → CSV/`COPY` or a PHP script) for each of the four databases, respecting FK insertion order, coercing types, and **resetting every sequence** (`SELECT setval(...)`) to `max(id)` after load. Row-count validation per table per database. The content-inventory load (318k rows) dominates wall-clock.

**Effort:** 2–3 days.

---

### 11. Test suite

`tests/TestCase.php` registers the audit functions via `sqliteCreateFunction()` and builds the test DB from `tests/setup.sql`; `tests/bootstrap.php` points at SQLite. A PostgreSQL test target means a running PG instance (or container) in CI, a PG `setup.sql`, and replacing the function-registration with session GUCs. `composer ci` (the local-first gate) must be able to spin this up. Several migration-specific unit tests (e.g. `MigrateRenameVenuesSnakeCaseTest`) assume SQLite.

**Effort:** 1.5–2.5 days.

---

## Effort Summary

| Category | Effort | Complexity |
|----------|--------|-----------|
| Audit trigger layer (generic plpgsql + GUCs) | 1.5–3 days | **High** |
| JSON function surface (~789 sites) | 2–4 days | High |
| FTS replacement (2 indexes) | 1–1.5 days | High |
| `INSERT OR REPLACE/IGNORE` → UPSERT (61) | 0.5–1 day | Low-Mod |
| PRAGMA / `sqlite_master` / tooling | 1.5–2.5 days | Moderate |
| Date functions + `lastInsertId` (97) | 1–1.5 days | Moderate |
| `LIKE` → `ILIKE` (~112) | 0.5–1 day | Low |
| Connection layer + 4-DB topology | 0.5–1 day | Moderate |
| Type strictness / data cleaning | 1–2 days | Moderate |
| Data migration scripts (×4 DBs) | 2–3 days | Moderate |
| Test suite (PG in CI) | 1.5–2.5 days | Moderate |
| **Integration testing & QA** (194 DB-touching files, all sub-apps) | **3–5 days** | **High** |
| **Total** | **~17–28 days (≈3–4 weeks)** | **High** |

The previous "3–5 days" estimate reflected a database that no longer exists. The growth in tables (4×), triggers (60×), databases (4×), and JSON usage is what moves this from "a few days of find-and-replace" to "a multi-week project with a high-risk audit-layer rewrite at its core."

---

## Risk Assessment

### High risk
- **Audit-layer behavioural parity.** Re-implementing 174 triggers as one generic plpgsql function + session GUCs is the riskiest change. Actor/IP must be set on *every* connection (web, CLI, scheduler, sync) or audit rows silently lose attribution. Verify `audit_log` output shape against the current SQLite output for a sample of all 28 live entity types.
- **JSON semantics.** SQLite `json_extract` returns text and is permissive about malformed JSON; `jsonb` is strict and will reject bad data on cast. 789 call sites is a wide net for subtle behavioural drift.
- **FTS ranking drift.** `ts_rank` ≠ `bm25`. Result ordering will change and needs product sign-off, on two separate search surfaces.
- **Live/schema drift** (see warning above) — migrating a drifted DB carries the drift forward.

### Medium risk
- **Type coercion at load**, dominated by the 318k-row content-inventory table.
- **`lastInsertId` (97 sites)** — composite/renamed PKs and `people.id` surrogate need explicit `RETURNING` or sequence names.
- **Case sensitivity** beyond `LIKE` — any `= :value` that relied on SQLite collation.

### Low risk
- Query portability for the standard 90%+ of statements.
- Schema constructs — no `STRICT`/`WITHOUT ROWID`/generated columns to unwind; CHECK constraints port verbatim.
- PDO abstraction — still the project's biggest asset.

---

## Should You Even Do This?

The prior assessment framed this as nearly free. At current scale it isn't, so the trade-off deserves an explicit decision before committing 3–4 weeks.

**Reasons that would justify it:**
- **Concurrent writes.** SQLite serializes writers and locks the whole file. The recent WAL/`SQLITE_BUSY` retry fixes (commits `5ef1a2e`, `7972b9e`) are symptoms of write contention under the digest/publish/scheduler load. If concurrency pain is growing, that is the strongest single argument for PG.
- Language-aware FTS, native `TIMESTAMPTZ`, window functions/CTEs/`jsonb` operators, no practical size ceiling.

**Reasons to stay on SQLite (or defer):**
- **Zero-config deployment and file portability** are lost permanently — every dev and the CI gate (`composer ci`) would need a running PG instance.
- The 259 MB content-inventory database is append-mostly batch data with little concurrency pressure; it may not belong in PG at all.
- WAL mode + the `busy_timeout`/retry work already in place may resolve the concurrency symptoms far more cheaply than a multi-week port.

**Middle path worth considering:** migrate only the **main `course_management.db`** (where concurrent writes actually happen) to PostgreSQL, and leave `content_inventory.db` / `surveys.db` / `newsletters.db` on SQLite as batch/secondary stores. That removes the largest data-cleaning load (318k rows) and the bulk of the secondary-DB tooling from scope, cutting the estimate materially.

---

## Recommended Migration Approach (if proceeding)

1. **Reconcile the live DBs with `schema.sql` first** (run outstanding migrations on the real dev DB; diff against canonical). Do not migrate a drifted database.
2. **Decide topology** — four PG databases vs. one DB with four schemas — and decide whether content-inventory is even in scope.
3. **Rebuild the audit layer** as a single generic plpgsql trigger function + session GUCs; wire GUC-setting into `db_connection.php` / `secondary_db.php` and a CLI default. This is the critical-path item — do it first and validate `audit_log` parity.
4. **Translate `schema.sql`** to PostgreSQL (`SERIAL`/`IDENTITY`, `TIMESTAMP`, `jsonb`, CHECK constraints verbatim) as `schema_pgsql.sql`.
5. **Replace both FTS5 indexes** with `tsvector` + GIN.
6. **Translate JSON functions** — triage by file, fix distinct patterns, grep-verify.
7. **Convert** `INSERT OR …` → `ON CONFLICT`, `PRAGMA`/`sqlite_master` → `information_schema`, `LIKE` → `ILIKE`, `lastInsertId` → `RETURNING` where ambiguous.
8. **Build per-database data-migration scripts** (FK order, type coercion, `setval()` on every sequence, row-count validation).
9. **Stand up PostgreSQL in the test harness** and make `composer ci` provision it.
10. **Integration-test every sub-app** — the 194 DB-touching files span courses/classes/people, scheduling, feedback, leave, newsletters, surveys, content-inventory, sync, and audit.

---

## Conclusion

PDO still means no driver-level rewrite, and that remains the project's biggest advantage. But the database this assessment originally described — 17 tables, 14,500 rows, three triggers, one file — has been replaced by a four-database, 74-table, 384,000-row system with an end-to-end audit-trigger layer, two full-text indexes, and ~789 JSON-function call sites. The migration is still mechanical in nature, but its surface area is roughly an order of magnitude larger, and the audit layer (custom PHP-registered SQL functions that PostgreSQL cannot run) is a genuine rewrite rather than a find-and-replace. Budget **3–4 weeks**, treat the audit layer as the critical path, reconcile the live/canonical schema drift before starting, and seriously weigh the **main-DB-only** middle path — the concurrency benefit that justifies the move is concentrated there, while the largest data and tooling costs live in the secondary databases.
