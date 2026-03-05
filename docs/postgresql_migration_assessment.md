# PostgreSQL Migration Assessment

Assessment of the effort required to port this application from SQLite to PostgreSQL.

**Date:** 2026-03-04
**Current Database:** SQLite 3.43 via PDO
**Current Data Volume:** ~14,500 rows across 17 active tables

---

## Executive Summary

This is a **moderate-effort migration**. The codebase already uses PDO abstraction, which eliminates the hardest part of most database ports. However, there are several SQLite-specific features (FTS5 full-text search, PRAGMAs, `INSERT OR REPLACE`, `strftime()` defaults) that require targeted rewrites. The estimated effort is **3-5 days** for an experienced developer, including data migration and testing.

---

## Current Database Profile

### Tables and Row Counts

| Table | Rows | Notes |
|-------|------|-------|
| people | 127 | TEXT primary key (IDIR) |
| venues | 306 | INTEGER primary key |
| courses | 829 | TEXT primary key (CourseID) |
| classes | 3,448 | TEXT primary key (ClassID) |
| classes_changes | 6,534 | TEXT primary key (creqID) |
| classes_notes | 1,828 | TEXT primary key (creqID) |
| courses_people | 1,095 | Composite PK (CourseID, IDIR, Role, Date) |
| partners | 31 | INTEGER primary key |
| partner_contacts | 49 | AUTOINCREMENT |
| platforms | 24 | TEXT primary key |
| topics | 16 | AUTOINCREMENT |
| audiences | 4 | AUTOINCREMENT |
| delivery_methods | 5 | AUTOINCREMENT |
| courses_changes | 236 | TEXT primary key (changeid) |
| courses_changes_categories | 9 | AUTOINCREMENT |
| sync_runs | 0 | AUTOINCREMENT |
| course_changes | 0 | AUTOINCREMENT |
| + 4 supporting tables | — | comments, timeline, links, files |

### Database Objects

- **17 core tables** + FTS5 internal tables
- **24 indexes**
- **3 triggers** (FTS sync)
- **1 FTS5 virtual table** (`courses_fts`)
- **1 CHECK constraint** (scope on courses_changes)

---

## Compatibility Analysis

### What Works As-Is (Low/No Effort)

These aspects of the codebase are already PostgreSQL-compatible:

1. **PDO abstraction layer** — The entire codebase uses PDO with prepared statements. The connection in `includes/db_connection.php` is the only place the SQLite driver string appears. Changing `new PDO("sqlite:$dbFile")` to a PostgreSQL DSN is trivial.

2. **Standard SQL queries** — The vast majority of queries (SELECT, INSERT, UPDATE, DELETE with JOINs, WHERE, ORDER BY, LIMIT) are standard SQL and will work without modification.

3. **Prepared statements with named parameters** — All queries use `:paramName` style binding, which PDO supports identically for PostgreSQL.

4. **Transaction patterns** — All `beginTransaction()` / `commit()` / `rollBack()` calls are PDO-level and work identically.

5. **Foreign key constraints** — PostgreSQL enforces foreign keys by default (no PRAGMA needed).

6. **CHECK constraints** — The `CHECK(scope IN ('Minor', 'Moderate', 'Major'))` constraint on `courses_changes` works as-is.

7. **Index definitions** — All `CREATE INDEX` statements are standard SQL.

8. **`CURRENT_TIMESTAMP` defaults** — Supported natively in PostgreSQL.

9. **`LIKE` operator** — Works in PostgreSQL (though case-sensitivity differs; see below).

10. **`ON DELETE CASCADE`** — Fully supported.

### Files Affected: ~45 PHP files reference the database

---

## Required Changes

### 1. Connection Layer (Trivial — 1 file)

**File:** `includes/db_connection.php`

Change from:
```php
$db = new PDO("sqlite:$dbFile");
```
To:
```php
$db = new PDO("pgsql:host=$host;dbname=$dbname", $user, $password);
```

Update `includes/config.php` to define PostgreSQL connection parameters instead of `DATABASE_PATH`.

**Effort:** 30 minutes

---

### 2. Schema Translation (Moderate — 1 file)

**File:** `database/schema.sql`

| SQLite | PostgreSQL | Occurrences |
|--------|-----------|-------------|
| `INTEGER PRIMARY KEY AUTOINCREMENT` | `SERIAL PRIMARY KEY` | 10 tables |
| `TEXT` (used loosely for all strings) | `TEXT` or `VARCHAR(n)` | All tables — TEXT is fine in PG |
| `REAL` | `DOUBLE PRECISION` or `REAL` | 1 column (Weight) |
| `DATETIME` (stored as TEXT) | `TIMESTAMP` or `TIMESTAMPTZ` | Several columns |
| `strftime('%s', 'now')` in DEFAULT | `EXTRACT(EPOCH FROM NOW())::INTEGER` | 6 column defaults |
| `CREATE TABLE IF NOT EXISTS` | Works as-is | Several tables |
| `INSERT OR IGNORE` | `INSERT ... ON CONFLICT DO NOTHING` | 1 occurrence (seed data) |

**Effort:** 2-3 hours

---

### 3. Full-Text Search Replacement (Significant — 3 files)

This is the **single largest effort** in the migration. SQLite's FTS5 has no direct equivalent in PostgreSQL — you must use PostgreSQL's native full-text search, which has different syntax but equivalent (or superior) capabilities.

**Files affected:**
- `database/schema.sql` — FTS5 virtual table and triggers
- `courses.php` — FTS MATCH queries and BM25 ranking
- `tools/setup_fts.php` — FTS setup script

**SQLite FTS5 (current):**
```sql
CREATE VIRTUAL TABLE courses_fts USING fts5(...);
SELECT ... FROM courses_fts WHERE courses_fts MATCH :search;
SELECT bm25(courses_fts) as rank ...;
```

**PostgreSQL equivalent approach:**

Option A — **tsvector column + GIN index** (recommended):
```sql
ALTER TABLE courses ADD COLUMN search_vector tsvector;

CREATE INDEX idx_courses_fts ON courses USING GIN(search_vector);

-- Trigger to auto-populate
CREATE FUNCTION courses_search_update() RETURNS trigger AS $$
BEGIN
  NEW.search_vector := to_tsvector('english',
    coalesce(NEW.CourseName, '') || ' ' ||
    coalesce(NEW.CourseShort, '') || ' ' ||
    coalesce(NEW.CourseDescription, '') || ' ' ||
    coalesce(NEW.CourseAbstract, '') || ' ' ||
    coalesce(NEW.Topics, '') || ' ' ||
    coalesce(NEW.Audience, '') || ' ' ||
    coalesce(NEW.Keywords, '') || ' ' ||
    coalesce(NEW.Prerequisites, '')
  );
  RETURN NEW;
END $$ LANGUAGE plpgsql;

-- Query becomes:
SELECT ..., ts_rank(search_vector, query) as rank
FROM courses, plainto_tsquery('english', :search) query
WHERE search_vector @@ query;
```

Option B — **Generated column** (PostgreSQL 12+, simpler but less flexible).

**Effort:** 4-6 hours (including testing search quality parity)

---

### 4. SQLite-Specific SQL Functions (Moderate — ~8 files)

| SQLite Function | PostgreSQL Equivalent | Files Affected |
|----------------|----------------------|----------------|
| `datetime('now')` | `NOW()` or `CURRENT_TIMESTAMP` | course_edit.php, course_request.php, sync/elm-course-sync.php |
| `date('now')` | `CURRENT_DATE` | upcoming_classes.php, course_edit.php |
| `strftime('%s', 'now')` | `EXTRACT(EPOCH FROM NOW())::INTEGER` | Schema defaults, possibly application code |
| `INSERT OR REPLACE INTO` | `INSERT ... ON CONFLICT ... DO UPDATE` (UPSERT) | tools/import_csv_data.php, tools/clean_and_import.php |
| `INSERT OR IGNORE INTO` | `INSERT ... ON CONFLICT DO NOTHING` | database/schema.sql |

**Effort:** 2-3 hours

---

### 5. PRAGMA Statements (Easy — 3 files)

All PRAGMA statements must be removed or replaced:

| PRAGMA | PostgreSQL Equivalent | Files |
|--------|----------------------|-------|
| `PRAGMA foreign_keys = ON` | Always on by default | schema.sql, db_connection.php |
| `PRAGMA foreign_keys = OFF` | `SET session_replication_role = 'replica';` or defer constraints | tools/import_csv_data.php, tools/clean_and_import.php |
| `PRAGMA table_info($table)` | `SELECT column_name FROM information_schema.columns WHERE table_name = $table` | tools/import_csv_data.php |

**Effort:** 1 hour

---

### 6. LIKE Case Sensitivity (Easy — ~6 files)

SQLite's `LIKE` is case-insensitive by default. PostgreSQL's `LIKE` is case-sensitive.

**Fix:** Replace `LIKE` with `ILIKE` in all search queries, or use `LOWER()` on both sides.

**Files:** courses.php, upcoming_classes.php, people.php, person_view.php, requested_courses.php, partners.php

**Effort:** 30 minutes

---

### 7. Admin/Tooling Scripts (Moderate — 4 files)

| Script | Change Needed |
|--------|--------------|
| `tools/wipe_database.php` | Replace `sqlite_master` queries with `information_schema` queries. Remove `VACUUM`. Replace DROP/CREATE logic. |
| `tools/admin_wipe_database.php` | Same as above |
| `tools/import_csv_data.php` | Replace `INSERT OR REPLACE`, `PRAGMA` calls |
| `tools/clean_and_import.php` | Same as import_csv_data.php |

**Effort:** 2-3 hours

---

### 8. `lastInsertId()` Behaviour (Easy — 1 file)

SQLite's `lastInsertId()` works automatically. PostgreSQL requires specifying the sequence name, or using `RETURNING id` in the INSERT statement.

**File:** `sync/elm-course-sync.php`

**Fix:** Append `RETURNING sync_id` to the INSERT and fetch from the result, or pass the sequence name: `$db->lastInsertId('sync_runs_sync_id_seq')`.

**Effort:** 15 minutes

---

### 9. Test Suite Updates (Moderate — 5 files)

| Test File | Changes |
|-----------|---------|
| `tests/TestCase.php` | Update DB connection for test database |
| `tests/bootstrap.php` | Point to PostgreSQL test instance |
| `tests/Unit/DatabaseConnectionTest.php` | Remove PRAGMA assertions, add PG-specific checks |
| `tests/Unit/CrudOperationsTest.php` | Verify test queries are PG-compatible |
| `tests/Unit/CsvImportTest.php` | Update import logic assertions |

**Effort:** 1-2 hours

---

### 10. Setup and Deployment Scripts (Easy — 2 files)

`scripts/setup.sh` currently creates the SQLite file and runs schema. Needs to instead connect to a running PostgreSQL instance and run the translated schema.

**Effort:** 1 hour

---

## Effort Summary

| Category | Effort | Complexity |
|----------|--------|-----------|
| Connection layer | 30 min | Low |
| Schema translation | 2-3 hrs | Low-Moderate |
| Full-text search replacement | 4-6 hrs | High |
| SQL function replacements | 2-3 hrs | Low |
| PRAGMA removal | 1 hr | Low |
| LIKE → ILIKE | 30 min | Low |
| Admin/tooling scripts | 2-3 hrs | Moderate |
| lastInsertId | 15 min | Low |
| Data migration script (SQLite → PG) | 3-4 hrs | Moderate |
| Test suite | 1-2 hrs | Moderate |
| Setup/deployment | 1 hr | Low |
| **Integration testing & QA** | **4-6 hrs** | **Moderate** |
| **Total** | **~23-30 hrs (3-5 days)** | **Moderate** |

---

## Risk Assessment

### Low Risk
- **Data migration** — The dataset is small (~14,500 rows), but the SQLite database is the source of truth. Data must be extracted from SQLite and loaded into PostgreSQL with care to preserve all values, sequences, and relationships. A scripted `sqlite3` → CSV → `COPY` pipeline or a purpose-built PHP migration script is needed.
- **Query compatibility** — 90%+ of queries are standard SQL that will work without changes.
- **PDO abstraction** — Already in place, so no ORM migration or driver swap headaches.

### Medium Risk
- **Full-text search parity** — PostgreSQL's `ts_rank` behaves differently from SQLite's `bm25()`. Search result ordering may need tuning after migration.
- **Date/time handling** — The codebase stores some dates as TEXT strings (e.g., `StartDate`, `EndDate` in classes). These would ideally be migrated to proper `DATE` or `TIMESTAMP` columns, but could remain as TEXT initially.
- **Case sensitivity** — Beyond `LIKE`, PostgreSQL is case-sensitive for string comparisons in `WHERE` clauses. Need to audit any `= :value` comparisons that might rely on SQLite's loose typing.

### Low Risk but Worth Noting
- **Type strictness** — SQLite is dynamically typed (any column can hold any type). PostgreSQL enforces column types strictly. Some data may need cleaning before import if TEXT columns contain values that should be integers, etc.
- **Boolean handling** — SQLite uses `0/1` integers for booleans. PostgreSQL has a native `BOOLEAN` type. The `urgent INTEGER DEFAULT 0` column could optionally be migrated to `BOOLEAN DEFAULT FALSE`, but INTEGER works fine in PG too.

---

## Operational Considerations

### What You Gain
- **Concurrent write access** — SQLite locks the entire database on writes. PostgreSQL supports full concurrent multi-user access.
- **Better full-text search** — PostgreSQL's FTS supports stemming, language-aware search, phrase search, and custom dictionaries out of the box.
- **Scalability** — No practical row/size limits. Relevant if the dataset grows significantly.
- **Proper date/time types** — Native `TIMESTAMP WITH TIME ZONE` support.
- **Richer query capabilities** — Window functions, CTEs, JSON operators, array types if needed in future.

### What You Lose
- **Zero-config deployment** — SQLite requires no server process. PostgreSQL requires a running server, connection credentials, and ongoing maintenance.
- **File-based portability** — Currently the entire database is a single file in `storage/`. With PostgreSQL you need a running instance and backup strategy.
- **Simplified dev setup** — Developers currently just run `setup.sh` and have a working database. With PostgreSQL, they need a running PG instance (or a container).

### Infrastructure Requirements
- PostgreSQL 14+ server (for latest FTS improvements and `GENERATED` column support)
- Connection credential management (environment variables or config file)
- Backup strategy (pg_dump, WAL archiving, etc.)
- Dev environment: add PostgreSQL to the Podman/Docker dev container

---

## Recommended Migration Approach

1. **Create a `db_connection_pgsql.php`** alongside the existing one, with a config switch to select the backend during transition
2. **Translate `schema.sql`** to PostgreSQL syntax in a new `schema_pgsql.sql`
3. **Replace FTS5** with PostgreSQL tsvector + GIN index
4. **Find-and-replace** SQLite functions across the ~8 affected application files
5. **Update import scripts** to use `ON CONFLICT` syntax
6. **Update tooling scripts** to use `information_schema` instead of `sqlite_master`
7. **Add `ILIKE`** to all search queries
8. **Build a data migration script** to extract all data from the SQLite database and load it into PostgreSQL (the SQLite database is the source of truth — the original CSV/JSON import files are a one-time bootstrap and will be archived). This script should:
   - Export each table from SQLite in insertion order respecting foreign key dependencies
   - Handle type coercion (e.g., SQLite's loose TEXT dates → PostgreSQL TIMESTAMP if columns are retyped)
   - Reset PostgreSQL sequences (`SERIAL` / `AUTOINCREMENT` columns) to match the max existing ID after import
   - Validate row counts match between source and target
9. **Update test suite** for PostgreSQL test database
10. **Integration test** all pages and sync workflows

---

## Conclusion

The migration is straightforward but not trivial. The use of PDO is the single biggest advantage — it means no driver-level rewrite is needed. The full-text search replacement is the most complex piece of work and the area most likely to require iteration to match current search quality. Data migration requires a dedicated script since the SQLite database is the authoritative source of truth — the original CSV/JSON files were a one-time bootstrap and will be archived. The migration script must extract all data from SQLite, handle type differences, and reset PostgreSQL sequences after import. Everything else is mechanical find-and-replace work across a manageable number of files.
