# Documentation Mini-CMS — Phase 3 Spec

**Status:** Ready to implement
**Date:** 2026-04-25
**Parent plan:** [documentation-cms-plan-2026-04-22.md](./documentation-cms-plan-2026-04-22.md)
**Phase 1 spec:** [documentation-cms-phase-1-spec-2026-04-24.md](./documentation-cms-phase-1-spec-2026-04-24.md) (shipped)
**Phase 2 spec:** [documentation-cms-phase-2-spec-2026-04-25.md](./documentation-cms-phase-2-spec-2026-04-25.md) (shipped + verified in production)
**Scope:** Create new pages, rename/move pages, delete pages. All three lifecycle ops in one phase.

## Why this scope

The original plan put **Create** in Phase 3 and **Word upload** in Phase 4. Looking at what's actually shipped:

- The `createDocumentationPage()` and `deleteDocumentationPage()` service functions are **already implemented and unit-tested** (Phase 1). All that's missing is UI.
- `[skip ci]` is already in the commit messages.
- Audit triggers fire on insert and delete already.
- The GitHub primitives handle all error cases.

So Phase 3 is essentially **UI work on top of finished service code**, and bundling Create + Delete (which are symmetric admin lifecycle operations) keeps the cognitive surface tight. The plan's Phase 3 didn't mention delete, but the primitive is there and the omission feels accidental — the alternative is "to delete a doc, go to GitHub.com and delete there," which is fine but inconsistent with the rest of the in-app workflow.

**Rename/move is included in this phase** (locked in during review). The primitive (`githubRenameFile`) shipped in Phase 1 already handles the dance; this spec adds a service wrapper, a small UI in the edit form, and the corresponding tests. Same posture as delete: an admin-only action behind a `<details>` reveal, no JS, server-side validation.

## Ship criterion

An admin (`role_level >= 1`) with `documentation_write_mode = direct-to-main` can:

1. Click **New page** on `/documentation/` (the directory browser).
2. Land on a form with: folder dropdown (existing folders + "New folder…" fallback), filename, title, EasyMDE body.
3. Submit. The page commits to GitHub `main`, the local row is inserted, and the user is redirected to the new viewer page with a success flash.
4. Open any existing page, click **Edit**, and at the bottom of the editor see two `<details>` reveals: **Move or rename this page** and **Delete this page**.
5. Expand **Move or rename**, type a new path (e.g. change folder, change filename, or both), confirm — the file moves on GitHub (`main` gets a create-new + delete-old pair) and locally, with a redirect to the new path's viewer and a success flash.
6. Expand **Delete**, confirm — the page is removed from GitHub `main` + local mirror, with a redirect back to the directory browser and a success flash.

Manual smoke test against `lsapp5000`:
- Create `docs/_test/phase3-smoke.md`, see it in the directory browser, render it.
- Edit it, expand "Move or rename", change the path to `docs/_test/phase3-renamed.md`, confirm. Verify the new path renders and the old returns "Document Not Found".
- Edit the renamed page, expand "Delete", confirm.
- Audit log has insert + insert + delete + delete rows for the two paths (rename is create-new + delete-old).

## Decisions to lock in (push back on any)

1. **Full page for create, not modal.** EasyMDE needs ~500px of vertical space and a wide column; cramming it into a Bootstrap modal is ugly. New URL: `/documentation/new.php?dir=docs/guides/`. The `?dir=` pre-fills the folder dropdown.
2. **No "New page" button on individual viewer pages** — only on the directory browser (`/documentation/`). Creating a doc isn't a "while I'm reading this other doc" action; it belongs at the folder level.
3. **Folder dropdown + free-text fallback.** Dropdown is `SELECT DISTINCT directory FROM github_docs ORDER BY directory`. Last option is `New folder…`, which reveals a text field. Server validates the new path either way.
4. **Title is a separate field.** If the body doesn't start with a markdown `#` heading, prepend `# <title>\n\n` server-side before committing. This gives users one obvious place to put the title without forcing them to remember the markdown convention.
5. **Filename is required, but auto-derived from title if left blank.** Server-side slugify (lowercase, dashes for spaces, drop punctuation) on submit. Reject if filename collides with an existing path (check both local cache and a fresh GitHub HEAD).
6. **Delete UI lives inside the edit form**, below the editor — not on the viewer card-header. Rationale: you're already in edit mode, you've engaged with the page, friction is appropriate. A trash-can button on the viewer would invite accidents.
7. **Two-step delete confirmation, no JS.** Click "Delete this page" → expand `<details>` → "Yes, delete" button. Single page, no JS, no confirm() popup.
8. **Rename/move UI also lives inside the edit form**, in its own `<details>` block above delete. One text field — the new full path (`docs/...`). Server-side `validateDocumentationPath` handles all the rules. No separate "folder" + "filename" inputs — power users can type the full path; it's a rare action and a single field is clearer than three.
9. **Rename is a separate POST**, not bundled into save. Rationale: keeps save semantics clean (path doesn't change between GET and POST) and produces a cleaner audit trail (rename = `create new` + `delete old` rows; subsequent edits hit the new path normally).
8. **`?dir=` deep-link respects path validation.** If someone hits `/documentation/new.php?dir=../etc/passwd`, the dropdown defaults to "New folder…" with the cleaned path or just `docs/`. Never trust the query string.
9. **Conflict on create.** The service already does a fresh-fetch HEAD before committing to detect collisions and returns `error: 'already_exists'`. The UI surfaces this as a flash on the new-page form ("A page already exists at that path") with the user's draft preserved.
10. **Audit rows.** Already covered by the existing `audit_github_docs_ins` and `audit_github_docs_del` triggers from Phase 2. No new schema work.

## File-by-file change list

| File | Action | LoC est. |
|------|--------|----------|
| `documentation/new.php` | **New** — combined form + POST handler. GET renders the form; POST creates the page and redirects | ~180 |
| `documentation/delete.php` | **New** — POST-only handler. Validates, calls `deleteDocumentationPage`, redirects to directory browser | ~70 |
| `documentation/rename.php` | **New** — POST-only handler. Validates new path, calls `renameDocumentationPage`, redirects to new viewer | ~80 |
| `documentation/index.php` | Add "New page" button (admin + writes-enabled only) | ~15 |
| `documentation/edit_form.php` | Add two `<details>` blocks below the save row: rename + delete | ~70 |
| `includes/documentation_service.php` | Add `slugifyDocumentationFilename()` + `composeDocumentationContent()` helpers and a new `renameDocumentationPage()` service function (validates new path, rate-limit, calls `githubRenameFile`, swaps the local row) | ~95 |
| `tests/Unit/DocumentationServiceTest.php` | Tests for the new helpers and `renameDocumentationPage` (including partial-rename handling) | ~130 |
| `tests/Integration/DocumentationCreateTest.php` | **New** — render new-page form, submit happy path, collision handling, slug fallback, non-admin rejection | ~150 |
| `tests/Integration/DocumentationDeleteTest.php` | **New** — render edit form (with delete UI), confirm flow, non-admin rejection | ~100 |
| `tests/Integration/DocumentationRenameTest.php` | **New** — render rename UI, happy path move, collision on new path, non-admin rejection | ~120 |
| `docs/guides/documentation-hub.md` | Add "Creating new pages", "Renaming or moving pages", and "Deleting pages" sections | ~70 |

**Total:** ~1080 LoC including tests + docs. Originally estimated ~685 for create+delete only; rename adds another ~370 LoC for the UI, handler, service, and matching unit + integration tests.

## 1. `documentation/new.php` — combined form + handler

```php
<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

if (!isDocumentationWriteEnabled()) {
    redirectWithFlash(APP_BASE_PATH . '/documentation/',
        'Documentation writes are currently disabled.', 'danger');
}

$base = APP_BASE_PATH;
$existingDirs = $db->query(
    "SELECT DISTINCT directory FROM github_docs ORDER BY directory"
)->fetchAll(PDO::FETCH_COLUMN);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCSRFToken();
    // ... build $path from folder + filename (or slugified title), call createDocumentationPage,
    // redirect on success, render form with errors on failure.
} else {
    $defaultDir = trim($_GET['dir'] ?? '');
    // sanitize/clamp to "docs/<sub>" via validateDocumentationPath checks
    // ... render form with $existingDirs and $defaultDir
}
```

### Form layout

- **Folder** — `<select>` populated from `$existingDirs`, plus a final `<option value="__new__">New folder…</option>`. When `__new__` is selected, the form shows a second text input for the new folder path. (No JS — both inputs are always rendered; server uses the new-folder text only if the dropdown was set to `__new__`.)
- **Filename** — text input, placeholder `auto-generated from title if blank`, `.md` suffix auto-appended on submit if not present.
- **Title** — text input.
- **Body** — `<textarea data-easymde>`, optional. Server prepends `# <title>\n\n` if body doesn't start with a heading.

### Validation order (POST)

1. CSRF token.
2. Title required (filename is auto-derivable from title; one of the two must produce a slug).
3. Build `$folder` (dropdown choice, or new-folder text). Reject if not under `docs/` or contains invalid segments.
4. Build `$filename` (form field, or slugified title). Reject if empty or invalid.
5. Build `$path = $folder . '/' . $filename`. Run `validateDocumentationPath`.
6. Build `$content` from title + body via `composeDocumentationContent`.
7. Call `createDocumentationPage($db, $path, $content, $user)`.
8. On `error = 'already_exists'`: render form with all the user's input preserved + a flash on the form.
9. Other errors: render form with mapped error message.
10. Success: `redirectWithFlash` to the new viewer URL.

### `composeDocumentationContent($title, $body)`

```php
function composeDocumentationContent(string $title, string $body): string
{
    $body = trim($body);
    if (preg_match('/^\s*#\s+/', $body)) {
        return $body . (str_ends_with($body, "\n") ? '' : "\n");
    }
    return "# {$title}\n\n{$body}" . (str_ends_with($body, "\n") || $body === '' ? '' : "\n");
}
```

### `slugifyDocumentationFilename($title)`

```php
function slugifyDocumentationFilename(string $title): string
{
    $slug = strtolower($title);
    $slug = preg_replace('/[^a-z0-9._-]+/', '-', $slug);
    $slug = trim($slug, '-');
    if ($slug === '') {
        return '';
    }
    if (!str_ends_with($slug, '.md')) {
        $slug .= '.md';
    }
    return $slug;
}
```

## 2. `documentation/delete.php` — POST-only handler

```php
<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/documentation/');
    exit;
}

requireCSRFToken();

$path = trim($_POST['path'] ?? '');
$expectedSha = trim($_POST['expected_sha'] ?? '');
$confirmed = ($_POST['confirmed'] ?? '') === '1';

if (!$confirmed) {
    // Should be unreachable through the normal UI; redirect back to viewer.
    redirectWithFlash(
        $base . '/documentation/github-doc.php?path=' . urlencode($path),
        'Delete must be confirmed.', 'danger'
    );
}

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => (getCurrentUser() ?? [])['Name'] ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = deleteDocumentationPage($db, $path, $expectedSha, $user);

if ($result['ok']) {
    redirectWithFlash($base . '/documentation/', "Deleted: {$path}", 'success');
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to delete this page.',
    'invalid_path' => 'Invalid page path: ' . ($result['message'] ?? ''),
    'invalid_argument' => 'Invalid request: ' . ($result['message'] ?? ''),
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'conflict' => 'The page changed upstream; refresh and try again.',
    'not_found' => 'Page not found on GitHub.',
    default => 'Delete failed: ' . ($result['message'] ?? $result['error'] ?? 'unknown'),
};

redirectWithFlash(
    $base . '/documentation/github-doc.php?path=' . urlencode($path),
    $msg, 'danger'
);
```

## 3. Rename + delete UI in `edit_form.php`

Two stacked `<details>` blocks below the existing Save/Cancel row. Both follow the same no-JS reveal pattern; rename is on top because it's the less drastic action.

```html
<hr class="my-4">

<details>
    <summary class="text-warning small" style="cursor: pointer;">
        <i class="bi bi-arrows-move me-1" aria-hidden="true"></i>Move or rename this page
    </summary>

    <div class="alert alert-warning mt-3">
        <p class="mb-2">
            Renames or moves the file. GitHub records this as a create at the new path
            plus a delete at the old path; the in-app history will show two audit rows.
        </p>
        <form method="post" action="<?= $base ?>/documentation/rename.php">
            <?= csrfField() ?>
            <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
            <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">
            <div class="mb-2">
                <label for="new_path" class="form-label small mb-1">New path</label>
                <input type="text" class="form-control form-control-sm" id="new_path" name="new_path"
                       placeholder="docs/folder/new-name.md"
                       value="<?= htmlspecialchars($path) ?>">
                <div class="form-text">Must start with <code>docs/</code> and end with <code>.md</code>.</div>
            </div>
            <button type="submit" class="btn btn-sm btn-warning">Move/rename</button>
        </form>
    </div>
</details>

<details>
    <summary class="text-danger small mt-2" style="cursor: pointer;">
        <i class="bi bi-trash me-1" aria-hidden="true"></i>Delete this page
    </summary>

    <div class="alert alert-danger mt-3">
        <p class="mb-2">
            Deleting commits a removal to GitHub <code>main</code> immediately and removes
            the page from the local mirror. The page can be restored from GitHub history
            via the GitHub UI, but no in-app undo.
        </p>
        <form method="post" action="<?= $base ?>/documentation/delete.php">
            <?= csrfField() ?>
            <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
            <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">
            <input type="hidden" name="confirmed" value="1">
            <button type="submit" class="btn btn-sm btn-danger">
                Yes, delete <code><?= htmlspecialchars($path) ?></code>
            </button>
        </form>
    </div>
</details>
```

`<details>` gives a no-JS reveal animation. For delete, the `confirmed=1` hidden field guards against form-tampering accidents (a stray POST without it returns to the viewer with an error flash). For rename, the act of typing a new path *is* the confirmation — same as how the editor's save button works.

## 3b. `documentation/rename.php`

```php
<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);

$base = APP_BASE_PATH;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . $base . '/documentation/');
    exit;
}

requireCSRFToken();

$oldPath = trim($_POST['path'] ?? '');
$newPath = trim($_POST['new_path'] ?? '');
$expectedSha = trim($_POST['expected_sha'] ?? '');

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => (getCurrentUser() ?? [])['Name'] ?? (getAuthenticatedUser() ?: 'unknown'),
    'role_level' => getUserRoleLevel(),
];

$result = renameDocumentationPage($db, $oldPath, $newPath, $expectedSha, $user);

if ($result['ok']) {
    redirectWithFlash(
        $base . '/documentation/github-doc.php?path=' . urlencode($newPath),
        "Moved to {$newPath}.", 'success'
    );
}

$msg = match ($result['error'] ?? '') {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to rename this page.',
    'invalid_path' => 'Invalid new path: ' . ($result['message'] ?? ''),
    'already_exists' => 'A page already exists at the new path.',
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'partial_rename' => 'New file was created but the old file could not be deleted. Visit the new path and try a delete on the old one manually.',
    'not_found' => 'The original page no longer exists on GitHub.',
    default => 'Move/rename failed: ' . ($result['message'] ?? $result['error'] ?? 'unknown'),
};

redirectWithFlash(
    $base . '/documentation/github-doc.php?path=' . urlencode($oldPath),
    $msg, 'danger'
);
```

## 3c. `renameDocumentationPage` service function

```php
function renameDocumentationPage(
    PDO $db,
    string $oldPath,
    string $newPath,
    string $expectedOldSha,
    array $user
): array {
    // Standard preflight on the OLD path (write enabled, role, valid path, rate limit).
    $pre = preflightDocumentationWrite($db, $oldPath, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    // Validate the new path independently.
    $newValidation = validateDocumentationPath($newPath);
    if (!$newValidation['ok']) {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => $newValidation['error']];
    }

    if ($oldPath === $newPath) {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'New path is the same as old path.'];
    }

    if ($expectedOldSha === '') {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'expectedSha is required.'];
    }

    $repo = getDocumentationWriteRepo();

    // Collision check on the new path.
    $existing = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $newPath, DOC_WRITE_BRANCH);
    if ($existing['ok']) {
        return ['ok' => false, 'error' => 'already_exists', 'message' => 'A page already exists at the new path.'];
    }
    if (($existing['error'] ?? '') !== 'not_found') {
        return $existing;  // network / forbidden / etc.
    }

    $message = composeDocumentationCommitMessage('rename', $oldPath . ' -> ' . $newPath, $user);

    $result = githubRenameFile(
        DOC_WRITE_REPO_OWNER, $repo,
        $oldPath, $newPath,
        $message,
        $expectedOldSha,
        DOC_WRITE_BRANCH
    );

    if (!$result['ok']) {
        return $result;
    }

    // Local mirror: insert at new path, delete at old path. Audit triggers fire for both.
    $oldRow = getDocumentationRow($db, $oldPath);
    $content = $oldRow['content'] ?? '';
    refreshDocumentationRow($db, $newPath, $content, (string)$result['data']['sha']);
    removeDocumentationRow($db, $oldPath);
    incrementDocumentationRateLimit($db, $user['idir']);

    return [
        'ok' => true,
        'sha' => (string)$result['data']['sha'],
        'commit_sha' => (string)$result['data']['commit_sha'],
        'old_path' => $oldPath,
        'new_path' => $newPath,
    ];
}
```

The rename service uses `composeDocumentationCommitMessage('rename', ...)` — the existing `composeDocumentationCommitMessage` already supports the `rename` action (it returns `Renamed by <name> ... [skip ci]`). No service-side change to the commit-message helper is needed.

## 4. `documentation/index.php` — "New page" button

Find the existing layout's directory-listing card-header (or wherever the "Documentation" page title renders) and add:

```php
<?php if (isAdmin() && isDocumentationWriteEnabled()) : ?>
    <a href="<?= $base ?>/documentation/new.php<?= $currentDir ? '?dir=' . urlencode($currentDir) : '' ?>"
       class="btn btn-sm btn-primary">
        <i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New page
    </a>
<?php endif; ?>
```

`$currentDir` is the directory the user is currently browsing — that becomes the pre-selected dropdown value on the new-page form.

## 5. Test plan

### Unit tests (additions to `DocumentationServiceTest.php`)

- `slugifyDocumentationFilename` cases: title with spaces → `with-spaces.md`; title with special chars → punctuation dropped; mixed case → lowercased; empty title → empty string; title already ending `.md` → not double-suffixed; non-ASCII → reduced to dashes.
- `composeDocumentationContent`: body starting with `#` → returned as-is; body empty → just `# <title>`; body without heading → `# <title>\n\n<body>`; trailing newline preservation.

### Integration tests — `tests/Integration/DocumentationCreateTest.php`

- Anonymous user redirected from `new.php`.
- Non-admin gets 403 on `new.php`.
- Admin GETs `new.php`, sees folder dropdown populated from existing `github_docs.directory` values + "New folder…" option.
- Admin GETs `new.php?dir=docs/guides` — that folder is selected.
- Admin GETs `new.php?dir=../etc` — invalid; defaults to `docs/`.
- Admin POSTs valid create with explicit filename → redirects to viewer, row inserted, audit row written.
- Admin POSTs with empty filename + title → server slugifies title → row created at expected path.
- Admin POSTs with body starting with `# Heading` → no double-prepend.
- Admin POSTs with body without heading → `# Title` prepended.
- Admin POSTs to existing path → form re-rendered with `already_exists` flash; user input preserved.
- Admin POSTs with bad CSRF → 403.
- Admin POSTs with disabled writes → flash + redirect.

### Integration tests — `tests/Integration/DocumentationRenameTest.php`

- Non-admin POST to `rename.php` → 403.
- Admin POST with bad CSRF → 403.
- Admin POST with `new_path === path` → flash with "same as old path".
- Admin POST with invalid new path → flash with `invalid_path`.
- Admin POST when new path already exists upstream (mock 200 on the collision check) → flash with `already_exists`.
- Admin POST happy path → redirect to new viewer URL with success flash; new row exists at new path; old row gone; two new audit rows (insert at new, delete at old).
- Admin POST when underlying GitHub returns `partial_rename` → flash with the documented recovery instructions.

### Integration tests — `tests/Integration/DocumentationDeleteTest.php`

- Admin viewer page does NOT show a delete button (only via edit form).
- Admin edit form shows the `<details>`-wrapped delete UI.
- Non-admin POST to `delete.php` → 403.
- Admin POST to `delete.php` without `confirmed=1` → flash + redirect, no GitHub call made.
- Admin POST to `delete.php` happy path → redirects to `/documentation/`, row removed, audit `delete` row written.
- Admin POST when underlying GitHub returns 409 (someone else just deleted) → flash with mapped error.

### Manual smoke test against `lsapp5000`

1. Open `/lsapp/documentation/`, confirm New page button.
2. Click it, fill in title only (leave filename blank), pick `docs/_test` from "New folder…", submit.
3. Confirm new page renders, audit log has insert row.
4. Click Edit, scroll to delete `<details>`, expand, confirm.
5. Confirm directory browser no longer shows it; audit log has delete row.

## 6. Out of scope for Phase 3

- **Bulk operations** (delete many, move many) — Phase 5+ if ever.
- **Drafts / autosave** — same call as Phase 2 (no).
- **Soft-delete / trash** — delete is final (recoverable via GitHub history).
- **Word upload** — Phase 4.
- **Per-page permission overrides** — too granular for this phase.
- **In-app history/diff viewer for renamed pages.** The new path's history does not include the old path's history; that's how GitHub's API works without Git-tree-walking. If a user wants the full pre-rename history, they go to GitHub's UI. Acceptable.

## 7. Rollout sequence

Three commits, each independently shippable and reviewable:

1. `feat(docs): create new documentation pages` — `new.php`, `index.php` button, the two new content/slug helpers + their unit tests, integration test for create.
2. `feat(docs): rename or move documentation pages` — `rename.php`, the rename `<details>` block in `edit_form.php`, `renameDocumentationPage()` service function + unit tests, integration test for rename.
3. `feat(docs): delete documentation pages from the editor` — `delete.php`, the delete `<details>` block in `edit_form.php`, integration test for delete. Folds in the `docs/guides/documentation-hub.md` updates for all three sections (create / rename / delete).

## 8. Risks

- **Slug collisions on auto-derived filenames** — two titles that slugify to the same filename will collide on the second create. The service already returns `already_exists`, the UI surfaces it, the user picks an explicit filename. Acceptable.
- **The viewer for a deleted page renders "Document Not Found".** That's existing behavior; no regression. After delete we redirect to `/documentation/` anyway.
- **Audit row count grows.** Every create + every delete + every rename (which is `create + delete`) writes audit rows. Acceptable; same magnitude as the existing `github-docs-sync.php` cron's writes.
- **`partial_rename`** is a real failure mode: the new file gets created, then the delete on the old fails (network blip, 409 from concurrent edit). The service surfaces this, the UI flashes the recovery instructions, but the user is left with two pages of the same content until they manually delete the old. Recoverable but not pretty. The mitigation is rate-limit + GitHub's own write reliability; if it happens, instructions are clear.
- **Internal links break on rename.** If `docs/guides/leave-calendar.md` is renamed and other pages link to it via `[…](leave-calendar.md)`, those links 404 after the rename. There's no in-app link-checker yet; users must update inbound links manually. Documented in the guide.

## 9. Definition of done

- [ ] New page form renders for admins; respects `?dir=` deep-link.
- [ ] Submitting a valid form creates the page on GitHub `main`, inserts the local row, writes an audit row, and redirects to the viewer.
- [ ] Already-existing path returns to the form with the user's input preserved + a clear flash.
- [ ] Filename auto-slugifies from title when blank.
- [ ] Body without a heading gets `# <title>` prepended; body with a heading is left alone.
- [ ] Rename `<details>` UI in edit form; submitting a valid new path commits create-new + delete-old to GitHub, swaps the local rows, writes audit rows, and redirects to the new viewer.
- [ ] Rename refuses when new path equals old path, when new path is invalid, or when new path already exists upstream.
- [ ] Rename surfaces `partial_rename` in a user-actionable flash when the underlying delete fails after the new file is created.
- [ ] Delete `<details>` UI in edit form; non-confirmed POST is a no-op with a flash.
- [ ] Confirmed delete commits to GitHub, removes the local row, writes an audit row, and redirects to the directory browser.
- [ ] `composer lint`, `composer phpstan`, `vendor/bin/phpunit` all green.
- [ ] Manual smoke test passes against `lsapp5000`.
- [ ] CLAUDE.md and `docs/guides/documentation-hub.md` updated to mention create/rename/delete.

## 10. Decisions confirmed during review (2026-04-25)

- **Bundle create + delete** in Phase 3.
- **Delete UI lives inside the edit form**, not the viewer. Two-step confirmation via `<details>` reveal.
- **Rename/move folded in** with a single "new path" text field in another `<details>` block above delete. Posts to a separate `rename.php` handler — not bundled into the save flow.
