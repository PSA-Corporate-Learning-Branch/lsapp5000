# Documentation Mini-CMS — Phase 1 Spec

**Status:** Ready to implement
**Date:** 2026-04-24
**Parent plan:** [documentation-cms-plan-2026-04-22.md](./documentation-cms-plan-2026-04-22.md)
**Scope:** Write primitives, settings, service layer, rate-limit table, audit, tests. **No user-facing UI in this phase.**
**Test repo:** `https://github.com/PSA-Corporate-Learning-Branch/lsapp-docs-test.git`

## Ship criterion

A CLI script (`tools/test_documentation_write.php`) can:

1. Read a known file from the test repo via the new fresh-fetch primitive.
2. Update its body and commit back to the test repo's `main` with a properly-attributed commit message.
3. Create a new file at a chosen path and commit it.
4. Delete that new file and commit the deletion.
5. Reproduce a 409 conflict by writing with a stale SHA and confirm the structured error shape comes back.
6. Confirm an audit row was written for each successful write.
7. Confirm the rate-limit table increments and blocks beyond the configured ceiling.

All steps run against the throwaway repo and leave no orphaned files.

## Decisions locked in (from review)

- **Test repo:** `PSA-Corporate-Learning-Branch/lsapp-docs-test`
- **Audit:** piggyback on the existing `github_docs` row trigger after we update the local row inline. **No** separate `documentation.write` audit logger in Phase 1.
- **Rate limit:** dedicated table `documentation_write_limits` (per-IDIR + UTC hour bucket).
- **Branch:** assume `main` everywhere; do **not** add a configurable default branch yet. (Adding it later is a one-column app-setting change — not architecturally load-bearing.)

## File-by-file change list

| File | Action | LoC est. |
|------|--------|----------|
| `includes/github_client.php` | Add 4 functions (see signatures) | ~120 |
| `includes/documentation_service.php` | **New** — orchestration, validation, rate limit, row refresh | ~180 |
| `database/schema.sql` | Add `documentation_write_limits` table; add 3 `app_settings` defaults | ~25 |
| `tests/setup.sql` | Mirror table addition | ~10 |
| `tools/migrate_documentation_writes.php` | **New** — idempotent CREATE TABLE for existing DBs | ~30 |
| `tools/test_documentation_write.php` | **New** — CLI ship-criterion harness, gated on test-repo env vars | ~150 |
| `tests/Unit/GithubClientWriteTest.php` | **New** — path validation, base64 round-trip, error shapes (HTTP mocked) | ~140 |
| `tests/Unit/DocumentationServiceTest.php` | **New** — rate limit, commit-message composition, conflict path | ~130 |
| `settings/github.php` | Add **Documentation write mode** dropdown (`disabled` \| `direct-to-main`) | ~20 |
| `includes/config.php` | Document the new `app_settings` keys (no constant needed) | ~5 |

**Total:** ~810 LoC including tests. Plan estimate was ~150 — that was production code only; tests/migration/harness pad it out, which is expected.

## 1. `includes/github_client.php` — write primitives

All four functions return a structured array for failures, never `null` on a partial response. Convention:

```php
// Success:
['ok' => true, 'data' => [...]]
// Failure:
['ok' => false, 'error' => 'conflict' | 'not_found' | 'forbidden' | 'validation' | 'network' | 'not_configured',
 'http_status' => int|null, 'message' => string, 'github_response' => array|null]
```

### 1.1 `githubGetFileFresh(string $owner, string $repo, string $path, string $branch = 'main'): array`

Bypasses `getCachedRepoFile` cache entirely. Calls `GET /repos/:o/:r/contents/:path?ref=:branch` and returns:

```php
['ok' => true, 'data' => ['content' => string /* decoded */, 'sha' => string, 'size' => int, 'html_url' => string]]
```

404 → `['ok' => false, 'error' => 'not_found', ...]` (used by "is this path free?" checks in later phases).

### 1.2 `githubWriteFile(string $owner, string $repo, string $path, string $content, string $commitMessage, ?string $sha, string $branch = 'main'): array`

Wraps `PUT /repos/:o/:r/contents/:path`. Body:

```php
['message' => $commitMessage, 'content' => base64_encode($content), 'branch' => $branch, 'sha' => $sha /* if updating */]
```

Status mapping:
- `200`/`201` → `['ok' => true, 'data' => ['sha' => string, 'commit_sha' => string, 'html_url' => string]]`
- `409` → `error: 'conflict'` (stale SHA — surface so the caller can re-fetch)
- `422` → `error: 'validation'` (path encoding, missing SHA on existing file, etc.)
- `403`/`404` → `error: 'forbidden'` / `'not_found'`
- curl/transport failure → `error: 'network'`

Adds `app_log('warn', ...)` on every non-2xx with the path and status (no body — may contain content snippets).

### 1.3 `githubDeleteFile(string $owner, string $repo, string $path, string $commitMessage, string $sha, string $branch = 'main'): array`

Wraps `DELETE /repos/:o/:r/contents/:path`. Same response shape as `githubWriteFile`. SHA is required (no "force delete" path).

### 1.4 `githubRenameFile(string $owner, string $repo, string $oldPath, string $newPath, string $commitMessage, string $oldSha, string $branch = 'main'): array`

Two-call helper:
1. `githubGetFileFresh($oldPath)` → grab content
2. `githubWriteFile($newPath, $content, $msg, null)` → create new
3. `githubDeleteFile($oldPath, $msg, $oldSha)` → delete old

Returns the new file's success envelope. If step 3 fails after step 2 succeeds, returns `error: 'partial_rename'` with both SHAs so the caller can decide whether to retry the delete or revert. **Phase 1 documents this; Phase 3 surfaces it in UI.** Not used by the test harness in Phase 1 — implemented for completeness so Phase 3 doesn't have to revisit `github_client.php`.

### Implementation notes

- Existing `githubApiWrite` returns `null` on any non-2xx, swallowing the status. Rather than alter its callers, the new functions call a small private helper `githubApiRequestRaw(string $method, string $endpoint, ?array $body): array` (returns `['status' => int, 'body' => array|null]`) and interpret the status themselves. Keep `githubApiWrite` and `githubApiRequest` as-is — they're used by issues/stats and shouldn't change behavior.

## 2. `includes/documentation_service.php` — service layer

```php
<?php
require_once __DIR__ . '/github_client.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_connection.php';

const DOC_WRITE_REPO_OWNER = 'PSA-Corporate-Learning-Branch';
// Read DOC_WRITE_REPO_NAME from app_settings 'documentation_write_repo'
// (default 'lsapp5000', set to 'lsapp-docs-test' during the Phase 1 ship test).

function isDocumentationWriteEnabled(): bool;
function getDocumentationWriteRepo(): string;       // app_setting → fallback 'lsapp5000'
function validateDocumentationPath(string $path): array; // ['ok' => bool, 'error' => string|null]
function composeDocumentationCommitMessage(string $action, string $path, array $user): string;
function checkDocumentationRateLimit(PDO $db, string $idir): array; // ['ok' => bool, 'remaining' => int]
function incrementDocumentationRateLimit(PDO $db, string $idir): void;

function saveDocumentationPage(
    PDO $db,
    string $path,        // e.g. 'docs/guides/leave-calendar.md'
    string $content,
    string $expectedSha, // from a prior githubGetFileFresh — required for updates
    array $user          // ['idir' => ..., 'displayName' => ..., 'role_level' => ...]
): array;

function createDocumentationPage(PDO $db, string $path, string $content, array $user): array;
function deleteDocumentationPage(PDO $db, string $path, string $expectedSha, array $user): array;
```

### Path validation rules (`validateDocumentationPath`)

- Must start with `docs/` (literal).
- Must end with `.md` (case-insensitive).
- No `..`, no `//`, no leading `/`, no NULL bytes, no backslashes.
- Each segment matches `/^[A-Za-z0-9._-]+$/` (no spaces — Phase 1 simplification; Phase 3 can relax with URL-encoding if needed).
- Total length ≤ 200 chars.

Test case for each rule listed below.

### Commit-message format

```
docs: <action> <path>

<action-past-tense> by <Display Name> (<IDIR>) via LSApp Documentation
```

Where `<action>` ∈ {`update`, `create`, `delete`, `rename`}. The suffix `via LSApp Documentation` is a constant — no `app_settings` knob. (The plan suggested making it configurable; defer that to whenever someone actually wants to change it.)

### Rate limit (`documentation_write_limits` table)

```sql
CREATE TABLE IF NOT EXISTS documentation_write_limits (
    idir TEXT NOT NULL,
    bucket_hour TEXT NOT NULL,        -- 'YYYY-MM-DD HH' UTC
    write_count INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (idir, bucket_hour)
);
```

- Ceiling read from `app_settings.documentation_write_rate_limit_per_hour` (default `30`).
- `checkDocumentationRateLimit` reads the row for `(idir, current_hour_utc)`; returns `ok: false` once `write_count >= ceiling`.
- `incrementDocumentationRateLimit` does an UPSERT (`INSERT ... ON CONFLICT DO UPDATE SET write_count = write_count + 1`).
- Buckets beyond 7 days are pruned by a one-line `DELETE` at the start of `incrementDocumentationRateLimit` (cheap; no scheduled task needed).

### Save flow (`saveDocumentationPage`)

1. `requireAuth(1)` is the **caller's** responsibility (CLI harness skips it). The service double-checks `$user['role_level'] >= 1` and returns `error: 'forbidden'` otherwise — defense in depth.
2. `isDocumentationWriteEnabled()` — return `error: 'disabled'` if not.
3. `validateDocumentationPath($path)` — return `error: 'invalid_path'` if not.
4. `checkDocumentationRateLimit($db, $idir)` — return `error: 'rate_limited'` if not.
5. `githubWriteFile(... , $expectedSha)` — passes through underlying error envelope on failure.
6. On success: update the local `github_docs` row inline (`UPDATE ... SET content = ?, sha = ?, synced_at = ? WHERE path = ?`). The existing row trigger fires → audit row written automatically.
7. `incrementDocumentationRateLimit`.
8. Return `['ok' => true, 'sha' => ..., 'commit_sha' => ..., 'html_url' => ...]`.

### Conflict (409) handling

The service does **not** auto-retry. It surfaces the conflict to the caller with the latest fresh content + SHA already fetched, so the caller (Phase 2 UI) can render the diff:

```php
['ok' => false, 'error' => 'conflict',
 'upstream' => ['content' => ..., 'sha' => ...],
 'attempted' => ['content' => $content, 'sha' => $expectedSha]]
```

## 3. `app_settings` keys (added in Phase 1)

| Key | Default | Purpose |
|-----|---------|---------|
| `documentation_write_mode` | `disabled` | `disabled` \| `direct-to-main` |
| `documentation_write_repo` | `lsapp5000` | Override to `lsapp-docs-test` for the ship-criterion run |
| `documentation_write_rate_limit_per_hour` | `30` | Per-IDIR ceiling |

These are seeded via the migration script with `INSERT OR IGNORE`. **No** value is encrypted — they're not secrets.

## 4. `settings/github.php` UI change (Phase 1 minimum)

Add three form fields below the existing PAT field:

- **Documentation write mode** — radio: `Disabled` / `Direct-to-main`
- **Repository** — text (placeholder: `lsapp5000`)
- **Rate limit (writes/hour per user)** — number, min 1, max 1000

Save handler writes the three keys via `setAppSetting`. No additional auth — page already requires super.

This is the **only** UI in Phase 1. No edit buttons on docs yet.

## 5. Migration script

`tools/migrate_documentation_writes.php`:

```php
<?php
require_once __DIR__ . '/../includes/runtime_guard.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/app_settings.php';

$db = getDb();
$db->exec("CREATE TABLE IF NOT EXISTS documentation_write_limits (
    idir TEXT NOT NULL,
    bucket_hour TEXT NOT NULL,
    write_count INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (idir, bucket_hour)
)");

setAppSetting('documentation_write_mode', getAppSetting('documentation_write_mode') ?: 'disabled');
setAppSetting('documentation_write_repo', getAppSetting('documentation_write_repo') ?: 'lsapp5000');
setAppSetting('documentation_write_rate_limit_per_hour', getAppSetting('documentation_write_rate_limit_per_hour') ?: '30');

echo "OK: documentation write tables and settings ensured.\n";
```

Run on existing DBs:

```bash
php tools/migrate_documentation_writes.php
```

Add the same `CREATE TABLE` to `database/schema.sql` (canonical) and `tests/setup.sql` (test fixture).

## 6. Test plan

### Unit tests — `tests/Unit/GithubClientWriteTest.php`

Mock the curl layer (extract a small `$githubHttp` callable indirection in `github_client.php` so tests can substitute it — same pattern as `DemographicClientTest`). Cases:

- `githubGetFileFresh` returns `['ok' => true, 'data' => [...]]` on 200 with base64 content decoded.
- `githubGetFileFresh` returns `error: 'not_found'` on 404.
- `githubWriteFile` constructs the right body for create (no `sha`) and update (with `sha`).
- `githubWriteFile` maps 409 → `error: 'conflict'`.
- `githubWriteFile` maps 422 → `error: 'validation'`.
- `githubWriteFile` base64-encodes content with embedded UTF-8.
- `githubDeleteFile` requires non-empty SHA (returns `error: 'invalid_argument'`).

### Unit tests — `tests/Unit/DocumentationServiceTest.php`

- `validateDocumentationPath` — one assertion per rule (valid + each invalid case).
- `composeDocumentationCommitMessage` — exact string match per action.
- `checkDocumentationRateLimit` returns `ok: true` with no row, `ok: false` at ceiling.
- `incrementDocumentationRateLimit` upserts; second call same hour → count = 2.
- Pruning deletes rows with `bucket_hour < UTC now - 7d`.
- `saveDocumentationPage` short-circuits with `error: 'disabled'` when mode = disabled.
- `saveDocumentationPage` short-circuits with `error: 'forbidden'` when `role_level < 1`.
- `saveDocumentationPage` happy path updates `github_docs` row when mocked write succeeds.
- `saveDocumentationPage` does **not** update the row when the underlying write fails (and does not increment the rate limit).
- 409 from underlying write → service fetches fresh content and returns the structured conflict envelope.

### Integration / ship harness — `tools/test_documentation_write.php`

CLI only (`runtime_guard.php`). Reads env:

```bash
DOC_TEST_OWNER=PSA-Corporate-Learning-Branch \
DOC_TEST_REPO=lsapp-docs-test \
DOC_TEST_PATH=docs/phase1-smoke.md \
php tools/test_documentation_write.php
```

Sequence:

1. Temporarily set `documentation_write_mode = direct-to-main`, `documentation_write_repo = lsapp-docs-test` via `setAppSetting`. Snapshot prior values; restore on exit (try/finally).
2. Create `docs/phase1-smoke.md` via `createDocumentationPage`.
3. Read it back via `githubGetFileFresh`; assert content matches.
4. Update it via `saveDocumentationPage`.
5. Re-attempt the same update with the **old** SHA → expect `error: 'conflict'`. Print the upstream/attempted payload.
6. Delete it via `deleteDocumentationPage`.
7. Loop: `incrementDocumentationRateLimit` 30+ times for a fake IDIR; assert `checkDocumentationRateLimit` flips to `ok: false`.
8. Assert at least one `audit_log` row exists with `table_name = 'github_docs'` and `action = 'UPDATE'` from step 4.
9. Print **PASS** / **FAIL** summary with step-level detail.

The harness leaves nothing behind on the test repo (every created file is deleted by the end of a successful run; orphan-cleanup logic at the start sweeps `docs/phase1-smoke.md` if it survived a previous failure).

## 7. Out of scope for Phase 1

- Edit / create / delete UI on `documentation/index.php` and `github-doc.php` — Phase 2/3.
- Rename UI — primitive shipped, UI deferred to Phase 3.
- Word upload / Pandoc — Phase 4.
- Per-user PAT attribution — explicitly deferred (plan §3).
- PR-flow mode — explicitly deferred (plan §1).
- Configurable default branch — assumed `main`; one-column add later if needed.
- Separate `documentation.write` audit logger — piggybacking on existing trigger per your call.

## 8. Suggested commit sequence

1. `feat(docs): add github write primitives + structured error envelopes` — `github_client.php` + `GithubClientWriteTest.php`.
2. `feat(docs): add documentation write service + rate limit table` — service file, schema/setup.sql/migration, `DocumentationServiceTest.php`.
3. `feat(settings): add documentation write mode and rate limit fields` — `settings/github.php` UI.
4. `chore(docs): add phase 1 ship-criterion harness` — `tools/test_documentation_write.php`. **Run against `lsapp-docs-test` and capture output in the commit message** before the merge.

Each commit is independently reviewable and revertable. None ship UI to end users.

## 9. Risks specific to Phase 1

- **The ship harness writes to GitHub.** Even though it's a throwaway repo, we should confirm the PAT in the dev environment can reach `lsapp-docs-test` (write permission). One-time check before the ship run.
- **Mocking curl in unit tests** — extracting the indirection layer is the only invasive change to existing code in this phase. Acceptable cost; the alternative (real HTTP in unit tests) is much worse.
- **`getDb()` vs. `$GLOBALS['db']` in service** — follow the same convention as `course_service.php` (take `PDO $db` as the first argument; never reach for globals).

## 10. Definition of done

- [ ] All four primitives implemented and unit-tested.
- [ ] Service layer implemented and unit-tested.
- [ ] Migration runs cleanly on a fresh checkout.
- [ ] `php tools/test_documentation_write.php` exits 0 against the test repo.
- [ ] `vendor/bin/phpunit tests/Unit/GithubClientWriteTest.php tests/Unit/DocumentationServiceTest.php` is green.
- [ ] No changes to `documentation/index.php` or `github-doc.php` (read side untouched).
- [ ] CLAUDE.md updated under "Helper Libraries" with a one-line entry for `documentation_service.php`.
