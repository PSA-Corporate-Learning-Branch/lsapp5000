# Documentation Mini-CMS — Phase 2 Spec

**Status:** Ready to implement (after review)
**Date:** 2026-04-25
**Parent plan:** [documentation-cms-plan-2026-04-22.md](./documentation-cms-plan-2026-04-22.md)
**Phase 1 spec:** [documentation-cms-phase-1-spec-2026-04-24.md](./documentation-cms-phase-1-spec-2026-04-24.md) (shipped: `f53f30d`..`811bdf3` on `main`)
**Scope:** Edit-existing-page UI on `documentation/github-doc.php`, conflict resolution, audit triggers on `github_docs`. **No create / no delete in this phase.**

## Ship criterion

An admin (Allan, role_level >= 1) can:

1. Open a docs page on the running app.
2. Click an **Edit** button — only visible to admins, only when `documentation_write_mode = direct-to-main`.
3. See the existing markdown in an EasyMDE editor, pre-populated from the local `github_docs` row.
4. See a **stale-content banner** above the editor when the upstream SHA differs from the cached SHA at the moment the edit form was rendered.
5. Save changes — the page commits to GitHub `main`, the local row updates inline, the user is redirected back to the rendered page with a success flash, and a row appears in `audit_log`.
6. On 409 conflict (someone edited the same file upstream after step 3): see a side-by-side conflict screen showing upstream vs. attempted, with **Reload upstream and re-edit** as the only path forward (no force-write).
7. Without JS, every step still works via plain form submit + redirect (no htmx required).

End-to-end test: edit `docs/guides/leave-calendar.md`, hit save, see the change on GitHub within a couple of seconds, see the local view reflect it immediately, see the audit row.

## Guarded by

- `documentation_write_mode = direct-to-main` (set via `settings/github.php` from Phase 1).
- `requireAuth(1)` on every write path — admin-only.
- The Phase 1 service layer enforces a defense-in-depth role check anyway.

## Decisions locked in (subject to your push-back)

1. **Edit on the same page**, not a modal.
   `github-doc.php` continues to render the page; when `?edit=1` is present *and* the user is an admin *and* writes are enabled, render the editor instead of the rendered HTML. This keeps the URL stable, lets the back button work, and avoids a separate page just to host EasyMDE.
2. **Optimistic concurrency via fresh-fetch on form GET, not on POST.**
   When the edit form renders, we fetch the file from GitHub fresh and embed its SHA in a hidden field. POST passes that SHA back to `saveDocumentationPage`. If the SHA went stale between GET and POST, `saveDocumentationPage` already returns the conflict envelope — Phase 1 work.
3. **htmx is optional.**
   The save form posts normally with `action="..." method="post"` and gets redirected. We do not use htmx in Phase 2 — the editor takes the user out of "browse mode" anyway, so a full reload is fine and simpler. (Phase 3+ may add htmx for inline previews.)
4. **No autosave, no draft persistence.**
   The browser holds the unsaved text. If the user navigates away mid-edit, they lose their work. Adding drafts is more complexity than this phase warrants — defer.
5. **Title is derived, not edited.**
   Title is whatever `extractDocumentationTitle()` finds (first `#` heading or filename fallback). The user changes it by changing the heading. No separate "title" field.
6. **Audit triggers on `github_docs` are added in this phase**, not deferred. They're three triggers (insert/update/delete) following the existing `courses_links` pattern. Migration script + schema.sql + setup.sql update.
7. **No "Open editor on GitHub" button** — the existing "View on GitHub" link already covers the escape hatch when someone wants the GitHub UI for revert / history / blame.

## File-by-file change list

| File | Action | LoC est. |
|------|--------|----------|
| `documentation/github-doc.php` | Branch `?edit=1` admin path → render editor instead of viewer; add Edit button + View history link to viewer | ~155 |
| `documentation/save.php` | **New** — POST handler: validate, call `saveDocumentationPage`, flash + redirect or render conflict view | ~120 |
| `documentation/conflict.php` | **New** — renders side-by-side conflict UI when 409 returns; included from `save.php` (not a separate URL) | ~90 |
| `database/schema.sql` | Add 3 audit triggers on `github_docs` | ~30 |
| `tests/setup.sql` | Mirror | ~30 |
| `tools/migrate_documentation_audit.php` | **New** — DROP IF EXISTS + CREATE the 3 triggers (idempotent) | ~50 |
| `includes/documentation_service.php` | One small addition: `getDocumentationRow(PDO, string)` helper for the editor + a `loadDocumentationFromGithubAndCache()` to pre-fetch on edit-GET | ~40 |
| `tests/Unit/DocumentationServiceTest.php` | Tests for the two new helpers (mocked HTTP) | ~50 |
| `tests/Integration/DocumentationEditTest.php` | **New** — render edit form as admin, save happy path, save with stale SHA → conflict view, non-admin → 403 | ~180 |
| `CLAUDE.md` | One-line update under "Sub-Applications" — note that `documentation/` now has admin write capability | ~3 |

**Total:** ~740 LoC including tests. Plan estimate was ~250 (production code only); tests + audit triggers + migration push it up.

## 1. `documentation/github-doc.php` — viewer with Edit button + edit branch

Add this near the top, after the existing `requireAuth()` and the `$path` normalization:

```php
require_once __DIR__ . '/../includes/documentation_service.php';

$isAdmin = isAdmin();
$writesEnabled = isDocumentationWriteEnabled();
$isEditMode = $isAdmin && $writesEnabled && ($_GET['edit'] ?? '') === '1';
```

### Viewer change (when not in edit mode)

In the existing card-header div, alongside the "View on GitHub" link:

```php
<a href="<?= $base ?>/audit/?entity_type=github_docs&amp;q=<?= urlencode($path) ?>"
   class="btn btn-sm btn-outline-secondary me-2">
    <i class="bi bi-clock-history me-1" aria-hidden="true"></i>History
</a>
<?php if ($isAdmin && $writesEnabled) : ?>
    <a href="?path=<?= urlencode($path) ?>&amp;edit=1"
       class="btn btn-sm btn-outline-primary me-2">
        <i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit
    </a>
<?php endif; ?>
```

The History link is shown to all authenticated users (read-only audit view) — it's a deep-link into the existing `/audit/` sub-app filtered to `entity_type = github_docs` with the path passed as a search term. `/audit/` doesn't currently expose a top-level `entity_id` filter; the `q` (LIKE search) covers it. If we later want a tighter exact-match filter, that's a one-line addition to `audit/index.php`.

### Edit branch (when `$isEditMode`)

After the existing `$doc` lookup and *before* any markdown processing:

```php
if ($isEditMode) {
    // Fetch upstream fresh so the embedded SHA reflects the latest commit.
    $fresh = githubGetFileFresh(DOC_WRITE_REPO_OWNER, getDocumentationWriteRepo(), $path, DOC_WRITE_BRANCH);

    if (!$fresh['ok']) {
        // Surface the failure rather than letting the user save against a wrong SHA.
        renderEditorFetchError($fresh, $path);  // small inline render helper
        include __DIR__ . '/../includes/footer.php';
        exit;
    }

    $upstreamContent = $fresh['data']['content'];
    $upstreamSha = $fresh['data']['sha'];
    $cachedContent = $doc['content'];
    $cachedDiffers = $cachedContent !== $upstreamContent;

    // Render the editor (template below). Do NOT run Parsedown.
    include __DIR__ . '/edit_form.php';
    include __DIR__ . '/../includes/footer.php';
    exit;
}
```

### `documentation/edit_form.php` (template fragment, lives next to github-doc.php)

```html
<div class="container py-4">
    <nav aria-label="breadcrumb" class="mb-3">… same breadcrumb as viewer …</nav>

    <?php if ($cachedDiffers) : ?>
        <div class="alert alert-warning" role="alert">
            <strong>Upstream is ahead of our cache.</strong>
            This page was updated on GitHub after we last synced.
            You're editing the latest upstream version — your changes
            will overwrite whatever is currently on <code>main</code>.
        </div>
    <?php endif; ?>

    <form method="post" action="<?= $base ?>/documentation/save.php">
        <?= csrfField() ?>
        <input type="hidden" name="path" value="<?= htmlspecialchars($path) ?>">
        <input type="hidden" name="expected_sha" value="<?= htmlspecialchars($upstreamSha) ?>">

        <div class="mb-3">
            <label for="doc_content" class="form-label">Markdown</label>
            <textarea id="doc_content" name="content" class="form-control"
                      rows="24" data-easymde
                      data-easymde-min-height="500px"><?=
                htmlspecialchars($upstreamContent)
            ?></textarea>
        </div>

        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary">Save changes</button>
            <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
               class="btn btn-outline-secondary">Cancel</a>
        </div>
    </form>
</div>

<?php include __DIR__ . '/../includes/easymde.php'; ?>
```

The textarea is **always** populated with `$upstreamContent`, never `$cachedContent`. We don't want admins editing a stale view.

## 2. `documentation/save.php` — POST handler

```php
<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/db_connection.php';
require_once __DIR__ . '/../includes/documentation_service.php';

requireAuth(1);
requireCSRFToken();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . APP_BASE_PATH . '/documentation/');
    exit;
}

$path = trim($_POST['path'] ?? '');
$expectedSha = trim($_POST['expected_sha'] ?? '');
$content = $_POST['content'] ?? '';
// Note: do NOT sanitizeText() the markdown body — markdown legitimately uses
// `--`, `>`, smart-quote-prone characters. Sanitization is for plaintext fields.

$user = [
    'idir' => getAuthenticatedUser() ?: 'unknown',
    'displayName' => getCurrentDisplayName(),
    'role_level' => getUserRoleLevel(),
];

$result = saveDocumentationPage($db, $path, $content, $expectedSha, $user);

$base = APP_BASE_PATH;

if ($result['ok']) {
    redirectWithFlash(
        $base . '/documentation/github-doc.php?path=' . urlencode($path),
        'Page saved.',
        'success'
    );
}

if ($result['error'] === 'conflict') {
    // Render the conflict view inline. Caller never reaches the redirect below.
    $upstream = $result['upstream'];
    $attempted = $result['attempted'];
    include __DIR__ . '/conflict.php';
    exit;
}

// All other errors → flash + redirect back to viewer.
$msg = match ($result['error']) {
    'disabled' => 'Documentation writes are currently disabled.',
    'forbidden' => 'You do not have permission to edit this page.',
    'invalid_path' => 'The page path is invalid: ' . ($result['message'] ?? ''),
    'rate_limited' => $result['message'] ?? 'Hourly write limit reached.',
    'validation' => 'GitHub rejected the request: ' . ($result['message'] ?? ''),
    'forbidden' => 'GitHub rejected the request (forbidden).',
    'network' => 'Could not reach GitHub. Please try again.',
    default => 'Save failed: ' . ($result['message'] ?? $result['error']),
};

redirectWithFlash(
    $base . '/documentation/github-doc.php?path=' . urlencode($path),
    $msg,
    'danger'
);
```

## 3. `documentation/conflict.php` — side-by-side conflict screen

```html
<?php $page_title = 'Conflict — ' . $path; include __DIR__ . '/../includes/header.php'; ?>

<div class="container py-4">
    <div class="alert alert-warning">
        <strong>Someone else edited this page upstream while you were editing.</strong>
        Compare the two versions below, then reload upstream to start over with the latest content.
    </div>

    <div class="row g-3">
        <div class="col-md-6">
            <h2 class="h6">Latest on GitHub</h2>
            <pre class="border rounded p-2 small bg-body-tertiary"
                 style="max-height: 60vh; overflow:auto;"><?= htmlspecialchars($upstream['content'] ?? '') ?></pre>
            <p class="text-body-secondary small">SHA: <code><?= htmlspecialchars($upstream['sha'] ?? '') ?></code></p>
        </div>
        <div class="col-md-6">
            <h2 class="h6">Your attempted save</h2>
            <pre class="border rounded p-2 small bg-body-tertiary"
                 style="max-height: 60vh; overflow:auto;"><?= htmlspecialchars($attempted['content'] ?? '') ?></pre>
        </div>
    </div>

    <div class="mt-4 d-flex gap-2">
        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>&amp;edit=1"
           class="btn btn-primary">Reload upstream and re-edit</a>
        <a href="<?= $base ?>/documentation/github-doc.php?path=<?= urlencode($path) ?>"
           class="btn btn-outline-secondary">Cancel — discard my changes</a>
    </div>
</div>

<?php include __DIR__ . '/../includes/footer.php'; ?>
```

No "force overwrite" button. If the user genuinely wants their version to win, they reload upstream, re-paste their changes, and save — the friction is intentional.

## 4. Audit triggers on `github_docs`

This is the gap I flagged in commit 4 (`811bdf3`). Triggers follow the existing `courses_links` pattern.

```sql
-- github_docs
CREATE TRIGGER audit_github_docs_ins AFTER INSERT ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('github_docs.inserted', 'github_docs', NEW.path, 'insert', audit_actor(), audit_ip(),
        json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
            'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size));
END;
CREATE TRIGGER audit_github_docs_upd AFTER UPDATE ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, changes_json)
    VALUES ('github_docs.updated', 'github_docs', NEW.path, 'update', audit_actor(), audit_ip(),
        audit_diff(
            json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
                'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size),
            json_object('path', NEW.path, 'name', NEW.name, 'directory', NEW.directory,
                'title', NEW.title, 'sha', NEW.sha, 'size', NEW.size)));
END;
CREATE TRIGGER audit_github_docs_del AFTER DELETE ON github_docs BEGIN
    INSERT INTO audit_log (event_type, entity_type, entity_id, action, actor, ip_address, context_json)
    VALUES ('github_docs.deleted', 'github_docs', OLD.path, 'delete', audit_actor(), audit_ip(),
        json_object('path', OLD.path, 'name', OLD.name, 'directory', OLD.directory,
            'title', OLD.title, 'sha', OLD.sha, 'size', OLD.size));
END;
```

**`content` is intentionally excluded from the JSON payloads.** Audit rows live forever; embedding full markdown bodies would balloon the table fast. The SHA gives the audit trail a pointer to the GitHub commit, which is the canonical body history.

`tools/migrate_documentation_audit.php`:

```php
<?php
require_once __DIR__ . '/../includes/runtime_guard.php';
enforceCliOnly();
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/db_connection.php';

global $db;
$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_ins");
$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_upd");
$db->exec("DROP TRIGGER IF EXISTS audit_github_docs_del");

$db->exec("/* CREATE TRIGGER audit_github_docs_ins ... (full text from above) */");
$db->exec("/* CREATE TRIGGER audit_github_docs_upd ... */");
$db->exec("/* CREATE TRIGGER audit_github_docs_del ... */");

echo "OK: github_docs audit triggers (re)created.\n";
```

**Side effect to be aware of:** the existing `tools/github-docs-sync.php` cron does inserts/updates/deletes on `github_docs` once an hour. After this migration, every sync run will create audit rows. The actor is whatever `audit_actor()` returns from CLI context — which is the literal string `"cli"` (verified in `tests/TestCase.php:45`). That's fine; CLI sync rows are visible in the audit log but distinguishable from user-driven rows by the `cli` actor.

If that's noisy, an alternative is to add `audit_actor() != 'cli'` guards to the triggers — but I'd recommend against it. Knowing when the cron last touched a doc is useful.

## 5. Two new service helpers

```php
function getDocumentationRow(PDO $db, string $path): ?array
{
    $stmt = $db->prepare(
        "SELECT path, name, directory, title, content, sha, size, synced_at
         FROM github_docs WHERE path = :path"
    );
    $stmt->execute([':path' => $path]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Used at edit-form GET time. Calls githubGetFileFresh; if upstream content
 * differs from our cached row, optionally sync the row inline so subsequent
 * viewers see the latest before the admin even saves.
 *
 * @return array Same envelope as githubGetFileFresh, plus 'cached_differs' bool.
 */
function loadDocumentationFromGithubAndCache(PDO $db, string $path): array
{
    $repo = getDocumentationWriteRepo();
    $fresh = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $path, DOC_WRITE_BRANCH);
    if (!$fresh['ok']) {
        return $fresh;
    }

    $cached = getDocumentationRow($db, $path);
    $cachedDiffers = $cached !== null && $cached['content'] !== $fresh['data']['content'];

    if ($cachedDiffers) {
        // Sync the row so the rest of the app sees the upstream version.
        // The audit trigger fires here — that's a feature, not a bug.
        refreshDocumentationRow($db, $path, $fresh['data']['content'], $fresh['data']['sha']);
    }

    $fresh['cached_differs'] = $cachedDiffers;
    return $fresh;
}
```

`github-doc.php` calls `loadDocumentationFromGithubAndCache` instead of `githubGetFileFresh` directly.

## 6. Test plan

### Unit tests — additions to `DocumentationServiceTest.php`

- `getDocumentationRow` returns null for missing path, hydrated array for existing.
- `loadDocumentationFromGithubAndCache` does **not** refresh the row when upstream matches cache.
- `loadDocumentationFromGithubAndCache` **does** refresh the row when upstream differs, and sets `cached_differs => true`.
- 404 on upstream → returns the `not_found` envelope without touching the row.

### Integration tests — `tests/Integration/DocumentationEditTest.php` (new)

Mock the HTTP hook the same way the unit tests do. Render via `requestPage()`.

- Anonymous user gets redirected to login on `?edit=1`.
- Non-admin user (level 0) does **not** see the Edit button on the viewer; `?edit=1` falls through to the viewer (no editor).
- Admin with writes disabled does **not** see the Edit button.
- Admin with writes enabled sees the Edit button and `?edit=1` renders the editor.
- Stale-content banner appears when cached content differs from upstream.
- POST to `save.php` happy path: redirect to viewer with success flash; `github_docs.content` updated; `audit_log` has an `update` row with `entity_type = 'github_docs'`.
- POST to `save.php` with stale SHA → renders conflict view (status 200, body contains "Latest on GitHub" and "Your attempted save").
- POST to `save.php` from non-admin → 403 redirect.
- POST to `save.php` with bad CSRF → fails CSRF check.
- POST to `save.php` with rate-limit hit → flash with "Hourly write limit reached".

### Manual check (CLAUDE.md requires this for UI changes)

1. `php -S localhost:8383 dev_router.php`
2. `LSAPP_ENCRYPTION_KEY=$(cat storage/.dev_encryption_key) php tools/process_email_queue.php` (irrelevant — just confirming queue still ticks)
3. Navigate to `/lsapp/documentation/github-doc.php?path=docs/guides/leave-calendar.md`
4. Click **Edit**, change a heading, click **Save changes**.
5. Confirm: redirect back to viewer, success flash, change visible, GitHub commit landed.
6. Open the same page in a second browser tab, click Edit. In tab 1, edit and save. In tab 2 (now stale), edit and save → conflict screen.

## 7. Rollout sequence

I'd ship this as **three commits** rather than four — Phase 2 is more cohesive than Phase 1:

1. `feat(audit): add github_docs audit triggers + migration` — schema + setup + migrate. Run the migration locally to confirm the existing sync cron's next run produces audit rows.
2. `feat(docs): admin edit on documentation pages` — `github-doc.php` branch, `save.php`, `conflict.php`, `edit_form.php`, service helpers + their unit tests.
3. `test(docs): integration tests for documentation edit flow` — `DocumentationEditTest.php`. Separated so the test scaffolding (which involves htmx-style page rendering with an HTTP hook) is reviewable in isolation.

Each commit independently testable; commit 1 is reversible without reverting 2 (it just stops creating new audit rows).

## 8. Out of scope for Phase 2

- **Create a new page** — Phase 3.
- **Word upload / Pandoc** — Phase 4.
- **Rename / move pages** — Phase 3 (primitive shipped in Phase 1).
- **Per-user PAT attribution** — deferred indefinitely per Phase 1.
- **Diff view in the conflict screen.** Phase 2 ships side-by-side raw text. A real diff would need a client-side diff library. Defer until users actually ask.
- **Edit history list per page.** Could be a query into the new `audit_log` rows, but adds UI surface. Defer.
- **Markdown linting / preview tab.** EasyMDE has a built-in preview button — that's enough for now.

## 9. Risks

- **Sync cron creating audit rows.** Documented above. Acceptable; flag in the migration script's output.
- **CSRF token timing.** The edit form is rendered with a token, but if the user leaves the editor open for hours, the token might expire (depends on CSRF implementation). If `requireCSRFToken()` rejects on stale tokens, the user loses their work. Worth checking how `requireCSRFToken()` ages tokens — if it's bound to session lifetime, this is a non-issue at typical edit durations. If it's a sliding window, we may want to extend it for this form. **Action: confirm during implementation, before merging.**
- **EasyMDE escapes.** EasyMDE handles markdown specially — the textarea content goes in literally. Verify that mermaid blocks, raw HTML blocks, and YAML front-matter (if any docs use it) round-trip cleanly.
- **`getCurrentDisplayName()` may not exist** — I'm assuming there's an auth helper that returns the admin's display name. If not, fall back to `IDIR\<idir>` and call out in the commit message. Will verify in implementation.

## 10. Definition of done

- [ ] Three audit triggers on `github_docs` exist in schema.sql, setup.sql, and run cleanly via the migration.
- [ ] Admin sees Edit button on docs pages when writes enabled; non-admin / disabled never sees it.
- [ ] Editing a page commits to GitHub `main` and updates the local row inline.
- [ ] Stale-content banner appears when upstream differs from cache at edit-GET time.
- [ ] Conflict view renders when 409 returns; reload-and-re-edit is the only path forward.
- [ ] Audit rows appear with `entity_type = 'github_docs'` for both user edits and the existing sync cron's writes.
- [ ] `vendor/bin/phpunit` is green.
- [ ] Manually verified end-to-end against `lsapp5000`.
- [ ] CLAUDE.md "Sub-Applications" entry for `documentation/` mentions admin write capability.

## Decisions confirmed during review (2026-04-25)

- **Write target is `lsapp5000` directly.** No `lsapp-docs-test` step for Phase 2 — every change is a normal commit on `main` and revertable in the GitHub UI in two clicks. The test repo remains useful only for the Phase 1 CLI harness, where junk commits would otherwise clutter `lsapp5000`'s history.
- **Add a "View history" link** on the viewer card-header, next to "View on GitHub". Links to `/audit/?entity_type=github_docs&entity_id=<urlencoded path>`. ~5 lines; gives users a built-in answer to "who changed this doc, and when?" using the audit rows the new triggers produce.
- **No "Editing" badge** in the breadcrumb during edit mode. EasyMDE's toolbar is unmistakable on its own — extra visual chrome is not worth the surface area.
- **Append `[skip ci]` to every doc-edit commit message** (first line). Every doc-edit on `main` would otherwise trigger a full CI run for changes that touch nothing CI cares about. This applies to all four actions (create/update/delete/rename). Implemented in `composeDocumentationCommitMessage()`.

## Next step

If acceptable, start with commit 1 (audit triggers + migration). It's the cheapest, riskiest-to-leave-out piece (audit history depends on it) and ships independently.
