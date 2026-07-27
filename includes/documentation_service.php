<?php

/**
 * Documentation mini-CMS service (Phase 1).
 *
 * Orchestrates writes from the documentation sub-app to the configured
 * GitHub repository. Wraps `includes/github_client.php` write primitives
 * with path validation, rate limiting, and inline `github_docs` row
 * refreshes so the local view reflects upstream immediately.
 *
 * No HTTP / HTML output — service functions return result arrays.
 */

require_once __DIR__ . '/github_client.php';
require_once __DIR__ . '/app_settings.php';
require_once __DIR__ . '/documentation_bookmark_service.php';
require_once __DIR__ . '/function_docs_service.php';
require_once __DIR__ . '/documentation_owner_service.php';

const DOC_WRITE_REPO_OWNER = 'PSA-Corporate-Learning-Branch';
const DOC_WRITE_BRANCH = 'main';
const DOC_WRITE_COMMIT_SUFFIX = 'via LSApp Documentation';
const DOC_WRITE_MAX_PATH_LENGTH = 200;
const DOC_WRITE_RATE_LIMIT_PRUNE_DAYS = 7;

// Documents whose path lives under this prefix are considered "archived":
// tucked out of the way, de-emphasised in search, but still versioned in
// GitHub and browsable. Archiving is a plain move into this folder that
// preserves the original sub-path so a restore can put it back exactly.
const DOC_ARCHIVE_PREFIX = 'docs/archive/';

/* -------------------------------------------------------------------- */
/* Configuration                                                        */
/* -------------------------------------------------------------------- */

function isDocumentationWriteEnabled(): bool
{
    $mode = getAppSetting('documentation_write_mode') ?: 'disabled';
    return $mode === 'direct-to-main';
}

function getDocumentationWriteRepo(): string
{
    return getAppSetting('documentation_write_repo') ?: 'lsapp5000';
}

function getDocumentationWriteRateLimit(): int
{
    $limit = (int)(getAppSetting('documentation_write_rate_limit_per_hour') ?: 30);
    return $limit > 0 ? $limit : 30;
}

/* -------------------------------------------------------------------- */
/* Filename + content helpers                                           */
/* -------------------------------------------------------------------- */

/**
 * Convert a free-text title into a kebab-case filename suitable for
 * `validateDocumentationPath()`. Always ASCII-only; non-ASCII characters
 * collapse to dashes. Returns empty string for an empty/punctuation-only
 * title (caller should treat that as "user must provide a filename").
 */
function slugifyDocumentationFilename(string $title): string
{
    $slug = strtolower($title);
    // Drop anything that isn't a letter, digit, period, underscore, or dash.
    $slug = preg_replace('/[^a-z0-9._-]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-');
    if ($slug === '') {
        return '';
    }
    if (!str_ends_with($slug, '.md')) {
        $slug .= '.md';
    }
    return $slug;
}

/**
 * Build the markdown body for a new page. If the user-provided body
 * already starts with a markdown heading, return it unchanged. Otherwise
 * prepend `# <title>` so every doc has a top-level title.
 */
function composeDocumentationContent(string $title, string $body): string
{
    $body = trim($body);
    if ($body !== '' && preg_match('/^\s*#\s+/', $body)) {
        return $body . "\n";
    }
    if ($body === '') {
        return "# {$title}\n";
    }
    return "# {$title}\n\n{$body}\n";
}

/* -------------------------------------------------------------------- */
/* Path validation                                                      */
/* -------------------------------------------------------------------- */

/**
 * @return array ['ok' => bool, 'error' => string|null]
 */
function validateDocumentationPath(string $path): array
{
    if ($path === '') {
        return ['ok' => false, 'error' => 'Path is required.'];
    }
    if (strlen($path) > DOC_WRITE_MAX_PATH_LENGTH) {
        return ['ok' => false, 'error' => 'Path exceeds ' . DOC_WRITE_MAX_PATH_LENGTH . ' characters.'];
    }
    if (str_contains($path, "\0")) {
        return ['ok' => false, 'error' => 'Path contains null byte.'];
    }
    if (str_contains($path, '\\')) {
        return ['ok' => false, 'error' => 'Path must use forward slashes.'];
    }
    if (str_starts_with($path, '/')) {
        return ['ok' => false, 'error' => 'Path must not start with /.'];
    }
    if (!str_starts_with($path, 'docs/')) {
        return ['ok' => false, 'error' => 'Path must start with docs/.'];
    }
    if (str_contains($path, '//')) {
        return ['ok' => false, 'error' => 'Path must not contain //.'];
    }
    if (!preg_match('/\.md$/i', $path)) {
        return ['ok' => false, 'error' => 'Path must end with .md.'];
    }

    foreach (explode('/', $path) as $segment) {
        if ($segment === '.' || $segment === '..') {
            return ['ok' => false, 'error' => 'Path must not contain . or .. segments.'];
        }
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $segment)) {
            return ['ok' => false, 'error' => 'Path segments may only contain letters, numbers, ".", "_", and "-".'];
        }
    }

    return ['ok' => true, 'error' => null];
}

/**
 * Documentation "type" registry (#367 Phase 1). Type is the single physical-folder
 * axis for a doc — one per doc, mapping to its top-level folder under docs/. It's
 * chosen at create time; the many-to-many function/team/section links are separate,
 * app-side labels that never move the file. Seeded from the existing top-level
 * folders; extend here (or promote to a table) as new types are needed.
 *
 * @return array<string,string> folder slug => human label, in display order
 */
function documentationDocTypes(): array
{
    return [
        'guides' => 'Guide',
        'reference' => 'Reference',
        'development' => 'Development',
        'general' => 'General',
    ];
}

/**
 * Build the storage path for a new doc of the given type: docs/<type>/<filename>.
 * An unknown or empty type falls back to docs/general/ — never the bare docs/ root
 * (#367). The filename is used as-is (callers slugify/append .md first).
 */
function documentationPathForType(string $typeSlug, string $filename): string
{
    $slug = isset(documentationDocTypes()[$typeSlug]) ? $typeSlug : 'general';
    return 'docs/' . $slug . '/' . ltrim($filename, '/');
}

/**
 * The type slug a doc path belongs to — its top-level folder under docs/. A
 * root-level doc (docs/foo.md) or a non-docs path maps to 'general'. The returned
 * slug is the raw folder and may not be a registered type (e.g. a legacy folder);
 * callers that need a label should check documentationDocTypes() (#367).
 */
function documentationTypeFromPath(string $path): string
{
    if (!str_starts_with($path, 'docs/')) {
        return 'general';
    }
    $rest = substr($path, strlen('docs/'));
    $slash = strpos($rest, '/');
    return $slash === false ? 'general' : substr($rest, 0, $slash);
}

/**
 * Group doc rows by their type (top-level folder), labelled from the type registry.
 * Registry types come first in registry order; any other folders follow A–Z. Each
 * group is ['name' => label, 'pages' => rows]. Powers both the landing's
 * "Browse by type" facet and its type-grouped "Unfiled" bucket (#367/#372).
 *
 * Generic over the row shape: whatever extra fields the caller passes on each row
 * (e.g. the linkage columns of documentationDocsWithLinkages()) are preserved on
 * the grouped pages, so the "Browse by type" table can read them.
 *
 * @template T of array{path:string}
 * @param array<int,T> $rows
 * @return list<array{name:string,pages:list<T>}>
 */
function documentationGroupByType(array $rows): array
{
    $labels = documentationDocTypes();
    $grouped = [];
    foreach ($rows as $row) {
        $grouped[documentationTypeFromPath((string)$row['path'])][] = $row;
    }
    // Registry types first (registry order), then any leftover folders A–Z.
    $ordered = [];
    foreach (array_keys($labels) as $slug) {
        if (isset($grouped[$slug])) {
            $ordered[$slug] = $grouped[$slug];
            unset($grouped[$slug]);
        }
    }
    ksort($grouped);
    $out = [];
    foreach ($ordered + $grouped as $type => $pages) {
        $out[] = [
            'name' => $labels[$type] ?? ucwords(str_replace(['-', '_'], ' ', (string)$type)),
            'pages' => $pages,
        ];
    }
    return $out;
}

/* -------------------------------------------------------------------- */
/* Commit message                                                       */
/* -------------------------------------------------------------------- */

/**
 * Compose a commit message of the form:
 *   docs: <action> <path>
 *
 *   <action-past> by <Display Name> (<IDIR>) via LSApp Documentation
 *
 * @param string $action 'update' | 'create' | 'delete' | 'rename' | 'archive' | 'restore'
 * @param array  $user   ['idir' => string, 'displayName' => string]
 */
function composeDocumentationCommitMessage(string $action, string $path, array $user): string
{
    $past = match ($action) {
        'create' => 'Created',
        'update' => 'Edited',
        'delete' => 'Deleted',
        'rename' => 'Renamed',
        'archive' => 'Archived',
        'restore' => 'Restored',
        'upload' => 'Uploaded',
        'repoint' => 'Repointed a link in',
        default => 'Modified',
    };

    $idir = $user['idir'] ?? 'unknown';
    $name = $user['displayName'] ?? $idir;

    return sprintf(
        "docs: %s %s [skip ci]\n\n%s by %s (%s) %s",
        $action,
        $path,
        $past,
        $name,
        $idir,
        DOC_WRITE_COMMIT_SUFFIX
    );
}

/* -------------------------------------------------------------------- */
/* Rate limit                                                           */
/* -------------------------------------------------------------------- */

function documentationCurrentBucketHour(): string
{
    return gmdate('Y-m-d H');
}

/**
 * @return array ['ok' => bool, 'limit' => int, 'used' => int, 'remaining' => int]
 */
function checkDocumentationRateLimit(PDO $db, string $idir): array
{
    $limit = getDocumentationWriteRateLimit();
    $stmt = $db->prepare(
        "SELECT write_count FROM documentation_write_limits
         WHERE idir = :idir AND bucket_hour = :hour"
    );
    $stmt->execute([':idir' => $idir, ':hour' => documentationCurrentBucketHour()]);
    $used = (int)($stmt->fetchColumn() ?: 0);

    return [
        'ok' => $used < $limit,
        'limit' => $limit,
        'used' => $used,
        'remaining' => max(0, $limit - $used),
    ];
}

function incrementDocumentationRateLimit(PDO $db, string $idir): void
{
    pruneDocumentationRateLimits($db);

    $stmt = $db->prepare(
        "INSERT INTO documentation_write_limits (idir, bucket_hour, write_count)
         VALUES (:idir, :hour, 1)
         ON CONFLICT(idir, bucket_hour)
         DO UPDATE SET write_count = write_count + 1"
    );
    $stmt->execute([':idir' => $idir, ':hour' => documentationCurrentBucketHour()]);
}

function pruneDocumentationRateLimits(PDO $db): void
{
    $cutoff = gmdate('Y-m-d H', time() - DOC_WRITE_RATE_LIMIT_PRUNE_DAYS * 86400);
    $stmt = $db->prepare("DELETE FROM documentation_write_limits WHERE bucket_hour < :cutoff");
    $stmt->execute([':cutoff' => $cutoff]);
}

/* -------------------------------------------------------------------- */
/* Local row refresh                                                    */
/* -------------------------------------------------------------------- */

/**
 * Update the `github_docs` row to reflect a successful write. The existing
 * audit trigger on `github_docs` fires automatically. If no row exists yet
 * (a freshly-created page that the cron sync has not seen), insert one.
 */
/**
 * Read the cached github_docs row for a path.
 *
 * @return array|null Row as associative array, or null if not present.
 */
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
 * Fetch a doc fresh from GitHub and refresh the local row if upstream
 * differs from the cached body. Used by the edit-form GET so the editor
 * is always populated with the latest upstream content and embeds the
 * fresh SHA in its hidden field.
 *
 * @return array Same envelope as `githubGetFileFresh`. On success, adds
 *               `cached_differs` (bool) — true if we just refreshed the
 *               local row because upstream had changed.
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
        refreshDocumentationRow($db, $path, $fresh['data']['content'], $fresh['data']['sha']);
    }

    $fresh['cached_differs'] = $cachedDiffers;
    return $fresh;
}

function refreshDocumentationRow(PDO $db, string $path, string $content, string $sha): void
{
    $segments = explode('/', $path);
    $filename = array_pop($segments);
    $directory = implode('/', $segments);
    $title = extractDocumentationTitle($content, $filename);
    $size = strlen($content);
    $now = date('Y-m-d H:i:s');

    $stmt = $db->prepare(
        "INSERT INTO github_docs (path, name, directory, title, content, sha, size, synced_at)
         VALUES (:path, :name, :dir, :title, :content, :sha, :size, :now)
         ON CONFLICT(path) DO UPDATE SET
            name = excluded.name,
            directory = excluded.directory,
            title = excluded.title,
            content = excluded.content,
            sha = excluded.sha,
            size = excluded.size,
            synced_at = excluded.synced_at"
    );
    $stmt->execute([
        ':path' => $path,
        ':name' => $filename,
        ':dir' => $directory,
        ':title' => $title,
        ':content' => $content,
        ':sha' => $sha,
        ':size' => $size,
        ':now' => $now,
    ]);
}

function removeDocumentationRow(PDO $db, string $path): void
{
    $stmt = $db->prepare("DELETE FROM github_docs WHERE path = :path");
    $stmt->execute([':path' => $path]);
}

function extractDocumentationTitle(string $content, string $fallback): string
{
    if (preg_match('/^\s*#\s+(.+?)\s*$/m', $content, $m)) {
        return trim($m[1]);
    }
    return $fallback;
}

/* -------------------------------------------------------------------- */
/* Save / create / delete                                               */
/* -------------------------------------------------------------------- */

/**
 * Update an existing documentation page. Caller must supply the SHA from a
 * prior `githubGetFileFresh` call so we can detect upstream conflicts.
 *
 * @return array Success: ['ok' => true, 'sha' => string, 'commit_sha' => string, 'html_url' => string]
 *               Failure: ['ok' => false, 'error' => string, ...]
 *               Conflict: ['ok' => false, 'error' => 'conflict',
 *                          'upstream' => ['content' => string, 'sha' => string],
 *                          'attempted' => ['content' => string, 'sha' => string]]
 */
function saveDocumentationPage(
    PDO $db,
    string $path,
    string $content,
    string $expectedSha,
    array $user
): array {
    $pre = preflightDocumentationWrite($db, $path, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    if ($expectedSha === '') {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'expectedSha is required for updates.'];
    }

    $repo = getDocumentationWriteRepo();
    $message = composeDocumentationCommitMessage('update', $path, $user);
    $author = githubResolveCommitAuthor($db, (string)($user['idir'] ?? ''));

    $result = githubWriteFile(DOC_WRITE_REPO_OWNER, $repo, $path, $content, $message, $expectedSha, DOC_WRITE_BRANCH, $author);

    if (!$result['ok'] && ($result['error'] ?? '') === 'conflict') {
        $fresh = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $path, DOC_WRITE_BRANCH);
        return [
            'ok' => false,
            'error' => 'conflict',
            'message' => 'The page changed upstream after you started editing.',
            'upstream' => $fresh['ok'] ? [
                'content' => $fresh['data']['content'],
                'sha' => $fresh['data']['sha'],
            ] : null,
            'attempted' => ['content' => $content, 'sha' => $expectedSha],
        ];
    }

    if (!$result['ok']) {
        return $result;
    }

    refreshDocumentationRow($db, $path, $content, (string)$result['data']['sha']);
    incrementDocumentationRateLimit($db, $user['idir']);

    // Notify the page owner of an in-app edit (no-op if unowned or self-edit).
    notifyDocumentationOwnerOfUpdate($db, $path, (string)($user['idir'] ?? ''));

    return [
        'ok' => true,
        'sha' => (string)$result['data']['sha'],
        'commit_sha' => (string)$result['data']['commit_sha'],
        'html_url' => (string)$result['data']['html_url'],
    ];
}

function createDocumentationPage(PDO $db, string $path, string $content, array $user): array
{
    $pre = preflightDocumentationWrite($db, $path, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    $repo = getDocumentationWriteRepo();

    $existing = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $path, DOC_WRITE_BRANCH);
    if ($existing['ok']) {
        return ['ok' => false, 'error' => 'already_exists', 'message' => 'A page already exists at that path.'];
    }
    if (!$existing['ok'] && ($existing['error'] ?? '') !== 'not_found') {
        return $existing;
    }

    $message = composeDocumentationCommitMessage('create', $path, $user);
    $author = githubResolveCommitAuthor($db, (string)($user['idir'] ?? ''));
    $result = githubWriteFile(DOC_WRITE_REPO_OWNER, $repo, $path, $content, $message, null, DOC_WRITE_BRANCH, $author);

    if (!$result['ok']) {
        return $result;
    }

    refreshDocumentationRow($db, $path, $content, (string)$result['data']['sha']);
    incrementDocumentationRateLimit($db, $user['idir']);

    return [
        'ok' => true,
        'sha' => (string)$result['data']['sha'],
        'commit_sha' => (string)$result['data']['commit_sha'],
        'html_url' => (string)$result['data']['html_url'],
    ];
}

function deleteDocumentationPage(PDO $db, string $path, string $expectedSha, array $user): array
{
    $pre = preflightDocumentationWrite($db, $path, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    if ($expectedSha === '') {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'expectedSha is required for deletes.'];
    }

    $repo = getDocumentationWriteRepo();
    $message = composeDocumentationCommitMessage('delete', $path, $user);
    $author = githubResolveCommitAuthor($db, (string)($user['idir'] ?? ''));

    $result = githubDeleteFile(DOC_WRITE_REPO_OWNER, $repo, $path, $message, $expectedSha, DOC_WRITE_BRANCH, $author);

    if (!$result['ok']) {
        return $result;
    }

    removeDocumentationRow($db, $path);
    incrementDocumentationRateLimit($db, $user['idir']);

    return [
        'ok' => true,
        'commit_sha' => (string)$result['data']['commit_sha'],
    ];
}

/**
 * Move or rename a documentation page. GitHub records this as a create at
 * the new path plus a delete at the old path; the local mirror gets the
 * same insert+delete pair, so the audit trail mirrors GitHub's two events.
 *
 * @return array Success: ['ok'=>true,'sha'=>string,'commit_sha'=>string,'old_path'=>string,'new_path'=>string]
 *               Failure: structured envelope including 'partial_rename'
 *               when the new file was created but the old delete failed.
 */
function renameDocumentationPage(
    PDO $db,
    string $oldPath,
    string $newPath,
    string $expectedOldSha,
    array $user,
    string $action = 'rename'
): array {
    // Preflight on the OLD path (write enabled, role, valid path, rate limit).
    $pre = preflightDocumentationWrite($db, $oldPath, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    if ($oldPath === $newPath) {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'New path is the same as old path.'];
    }

    if ($expectedOldSha === '') {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'expectedSha is required.'];
    }

    // Validate the new path independently of the old.
    $newValidation = validateDocumentationPath($newPath);
    if (!$newValidation['ok']) {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => $newValidation['error']];
    }

    $repo = getDocumentationWriteRepo();

    // Collision check on the new path.
    $existing = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $newPath, DOC_WRITE_BRANCH);
    if ($existing['ok']) {
        return ['ok' => false, 'error' => 'already_exists', 'message' => 'A page already exists at the new path.'];
    }
    if (($existing['error'] ?? '') !== 'not_found') {
        return $existing;
    }

    $message = composeDocumentationCommitMessage($action, $oldPath . ' -> ' . $newPath, $user);
    $author = githubResolveCommitAuthor($db, (string)($user['idir'] ?? ''));

    $result = githubRenameFile(
        DOC_WRITE_REPO_OWNER,
        $repo,
        $oldPath,
        $newPath,
        $message,
        $expectedOldSha,
        DOC_WRITE_BRANCH,
        $author
    );

    if (!$result['ok']) {
        return $result;
    }

    // Local mirror: insert at new path with the existing content, delete at
    // old path. The audit + FTS triggers fire for both rows automatically.
    $oldRow = getDocumentationRow($db, $oldPath);
    $content = (string)($oldRow['content'] ?? '');
    refreshDocumentationRow($db, $newPath, $content, (string)$result['data']['sha']);
    removeDocumentationRow($db, $oldPath);
    // Carry bookmarks, function links, and ownership across so they don't go stale.
    renameDocumentationBookmarks($db, $oldPath, $newPath);
    renameFunctionDocumentation($db, $oldPath, $newPath);
    renameDocumentationOwner($db, $oldPath, $newPath);
    incrementDocumentationRateLimit($db, $user['idir']);

    // Rewrite inbound links in other pages so a rename never leaves them stale.
    $repoint = repointDocumentationInboundLinks($db, $oldPath, $newPath, $user);

    return [
        'ok' => true,
        'sha' => (string)$result['data']['sha'],
        'commit_sha' => (string)$result['data']['commit_sha'],
        'old_path' => $oldPath,
        'new_path' => $newPath,
        'repointed' => $repoint['repointed'],
        'repoint_failed' => $repoint['failed'],
    ];
}

/* -------------------------------------------------------------------- */
/* Archive / restore                                                    */
/* -------------------------------------------------------------------- */

/**
 * True when a doc path lives under the archive folder (docs/archive/…).
 */
function isArchivedDocPath(string $path): bool
{
    return str_starts_with($path, DOC_ARCHIVE_PREFIX);
}

/**
 * Map an active doc path to its archived location, preserving the sub-path
 * under docs/ (docs/guides/foo.md -> docs/archive/guides/foo.md). Returns ''
 * when the path is not a docs/ path or is already archived.
 */
function archiveDestinationPath(string $path): string
{
    if (!str_starts_with($path, 'docs/') || isArchivedDocPath($path)) {
        return '';
    }
    return DOC_ARCHIVE_PREFIX . substr($path, strlen('docs/'));
}

/**
 * Inverse of archiveDestinationPath: strip the archive prefix so the doc
 * returns to its original location (docs/archive/guides/foo.md ->
 * docs/guides/foo.md). Returns '' when the path is not archived.
 */
function restoreDestinationPath(string $path): string
{
    if (!isArchivedDocPath($path)) {
        return '';
    }
    return 'docs/' . substr($path, strlen(DOC_ARCHIVE_PREFIX));
}

/**
 * Read the current blob SHA for a doc path from GitHub. Archive/restore use
 * this so the caller need not carry a SHA through the form — the move is a
 * whole-file relocation, not a content merge, so a fresh SHA is fine.
 *
 * @return string|null SHA, or null if the file is missing / unreachable.
 */
function currentDocumentationSha(string $path): ?string
{
    $fresh = githubGetFileFresh(DOC_WRITE_REPO_OWNER, getDocumentationWriteRepo(), $path, DOC_WRITE_BRANCH);
    if (!$fresh['ok']) {
        return null;
    }
    $sha = (string)($fresh['data']['sha'] ?? '');
    return $sha !== '' ? $sha : null;
}

/**
 * Archive a documentation page by moving it under docs/archive/, preserving
 * its sub-path. Reuses the move machinery; the SHA is fetched here.
 *
 * @param array<string, mixed> $user
 * @return array<string, mixed> Same envelope as renameDocumentationPage, plus
 *               archive-specific errors: 'already_archived'.
 */
function archiveDocumentationPage(PDO $db, string $path, array $user): array
{
    $pre = preflightDocumentationWrite($db, $path, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    if (isArchivedDocPath($path)) {
        return ['ok' => false, 'error' => 'already_archived', 'message' => 'This page is already archived.'];
    }

    $dest = archiveDestinationPath($path);
    if ($dest === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'This page cannot be archived.'];
    }

    $sha = currentDocumentationSha($path);
    if ($sha === null) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'The page no longer exists on GitHub.'];
    }

    return renameDocumentationPage($db, $path, $dest, $sha, $user, 'archive');
}

/**
 * Restore an archived page back to its original location by stripping the
 * docs/archive/ prefix. Inverse of archiveDocumentationPage.
 *
 * @param array<string, mixed> $user
 * @return array<string, mixed> Same envelope as renameDocumentationPage, plus
 *               restore-specific errors: 'not_archived'.
 */
function restoreDocumentationPage(PDO $db, string $path, array $user): array
{
    $pre = preflightDocumentationWrite($db, $path, $user);
    if (!$pre['ok']) {
        return $pre;
    }

    if (!isArchivedDocPath($path)) {
        return ['ok' => false, 'error' => 'not_archived', 'message' => 'This page is not in the archive.'];
    }

    $dest = restoreDestinationPath($path);
    if ($dest === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'This page cannot be restored.'];
    }

    $sha = currentDocumentationSha($path);
    if ($sha === null) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'The page no longer exists on GitHub.'];
    }

    return renameDocumentationPage($db, $path, $dest, $sha, $user, 'restore');
}

/**
 * Shared up-front checks: write enabled, role, path valid, rate limit.
 *
 * @return array ['ok' => bool, 'error' => string|null, 'message' => string|null]
 */
function preflightDocumentationWrite(PDO $db, string $path, array $user): array
{
    if (!isDocumentationWriteEnabled()) {
        return ['ok' => false, 'error' => 'disabled', 'message' => 'Documentation writes are disabled in settings.'];
    }

    $roleLevel = (int)($user['role_level'] ?? -1);
    if ($roleLevel < 1) {
        return ['ok' => false, 'error' => 'forbidden', 'message' => 'Documentation writes require admin privileges.'];
    }

    $idir = trim((string)($user['idir'] ?? ''));
    if ($idir === '') {
        return ['ok' => false, 'error' => 'invalid_argument', 'message' => 'User IDIR is required.'];
    }

    $pathValidation = validateDocumentationPath($path);
    if (!$pathValidation['ok']) {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => $pathValidation['error']];
    }

    $limit = checkDocumentationRateLimit($db, $idir);
    if (!$limit['ok']) {
        return [
            'ok' => false,
            'error' => 'rate_limited',
            'message' => 'Hourly documentation write limit reached (' . $limit['limit'] . '/hour).',
            'limit' => $limit['limit'],
            'used' => $limit['used'],
        ];
    }

    return ['ok' => true, 'error' => null, 'message' => null];
}

/**
 * Turn standalone screenshot images in rendered doc HTML into thumbnail cards
 * with a native <dialog> lightbox.
 *
 * Only images whose source lives under a screenshots/ path are transformed;
 * diagrams, inline icons, and other images are left untouched. Each standalone
 * screenshot paragraph (`<p><img ...></p>`, which is how Parsedown renders an
 * image on its own line) becomes a centered <figure> card: a ~300px thumbnail
 * that is itself a link to the full-size image (so it works with no JavaScript)
 * and a sibling <dialog> holding the full image. The doc page's small
 * enhancement script opens the dialog on click; without it, the link still
 * shows the screenshot.
 *
 * The wrapping <p> is consumed because a <figure> may not live inside a <p>.
 * Pure string transform — no DB, unit-tested in DocumentationServiceTest.
 */
function wrapDocScreenshots(string $html): string
{
    $n = 0;
    $result = preg_replace_callback(
        '#<p>\s*<img\b([^>]*?)/?>\s*</p>#',
        function (array $m) use (&$n): string {
            $attrs = $m[1];
            if (!preg_match('/\bsrc="([^"]*)"/', $attrs, $srcMatch)) {
                return $m[0];
            }
            $src = $srcMatch[1];
            // Only screenshots get the thumbnail/lightbox treatment. The proxy
            // URL keeps "screenshots" intact (it survives urlencode), and a raw
            // relative path contains it too.
            if (strpos($src, 'screenshots') === false) {
                return $m[0];
            }
            $alt = '';
            if (preg_match('/\balt="([^"]*)"/', $attrs, $altMatch)) {
                $alt = $altMatch[1];
            }
            // $src and $alt are already attribute-escaped by Parsedown; reuse
            // them verbatim in both attribute and text contexts.
            $n++;
            $id = 'doc-shot-' . $n;

            $caption = $alt !== ''
                ? '<figcaption class="doc-shot__caption">' . $alt . '</figcaption>'
                : '';

            return '<figure class="doc-shot">'
                . '<a class="doc-shot__thumb" href="' . $src . '" data-doc-shot="' . $id . '"'
                . ' aria-label="Enlarge screenshot: ' . $alt . '">'
                . '<img class="doc-shot__img" src="' . $src . '" alt="' . $alt . '" loading="lazy">'
                . '<span class="doc-shot__zoom" aria-hidden="true"><i class="bi bi-arrows-fullscreen"></i></span>'
                . '</a>'
                . $caption
                . '<dialog id="' . $id . '" class="doc-lightbox">'
                . '<form method="dialog" class="doc-lightbox__bar">'
                . '<button class="doc-lightbox__close" aria-label="Close">&times;</button>'
                . '</form>'
                . '<img class="doc-lightbox__img" src="' . $src . '" alt="' . $alt . '">'
                . '</dialog>'
                . '</figure>';
        },
        $html
    );

    return $result ?? $html;
}

/**
 * Resolve a relative markdown link from a source doc's directory to a normalized
 * repo path (collapsing `.`/`..`). A leading slash is treated as repo-root.
 */
function documentationResolveRelativePath(string $dir, string $rel): string
{
    $rel = str_replace('\\', '/', trim($rel));
    if ($rel === '') {
        return '';
    }
    $combined = ($rel[0] === '/') ? ltrim($rel, '/') : $dir . '/' . $rel;
    $stack = [];
    foreach (explode('/', $combined) as $seg) {
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($stack);
            continue;
        }
        $stack[] = $seg;
    }
    return implode('/', $stack);
}

/**
 * Find documentation pages whose content contains a relative markdown link that
 * resolves to $targetPath — used to warn when a page is archived (its inbound
 * links would otherwise go stale). Scans github_docs.content, which stores the
 * raw markdown (link rewriting happens only at render time).
 *
 * @return list<array{path:string,title:string}>
 */
function findDocumentationInboundLinks(PDO $db, string $targetPath): array
{
    $targetPath = trim($targetPath);
    if ($targetPath === '') {
        return [];
    }
    $rows = $db->query('SELECT path, title, content FROM github_docs')->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $row) {
        $sourcePath = (string)$row['path'];
        $content = (string)($row['content'] ?? '');
        if ($sourcePath === $targetPath || $content === '') {
            continue;
        }
        if (!preg_match_all('/\[[^\]]*\]\(([^)\s]+)\)/', $content, $matches)) {
            continue;
        }
        $dir = dirname($sourcePath);
        foreach ($matches[1] as $rawLink) {
            $link = explode('#', $rawLink, 2)[0];
            if ($link === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $link) === 1
                || str_starts_with($link, 'mailto:') || !preg_match('/\.md$/i', $link)) {
                continue;
            }
            if (documentationResolveRelativePath($dir, $link) === $targetPath) {
                $out[] = ['path' => $sourcePath, 'title' => (string)($row['title'] ?? $sourcePath)];
                break;
            }
        }
    }
    usort($out, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']));
    return $out;
}

/**
 * Compute a relative link path from a source doc's directory to a target file.
 * Inverse of documentationResolveRelativePath(): "docs/guides" + target
 * "docs/reference/x.md" -> "../reference/x.md".
 */
function documentationRelativePath(string $fromDir, string $toPath): string
{
    $keep = static fn (string $s): bool => $s !== '' && $s !== '.';
    $from = array_values(array_filter(explode('/', trim($fromDir, '/')), $keep));
    $to = array_values(array_filter(explode('/', trim($toPath, '/')), $keep));

    // Common leading segments, never consuming the target's filename (last segment).
    $common = 0;
    $max = min(count($from), max(0, count($to) - 1));
    while ($common < $max && $from[$common] === $to[$common]) {
        $common++;
    }
    $ups = count($from) - $common;
    $down = array_slice($to, $common);
    $parts = array_merge(array_fill(0, $ups, '..'), $down);
    return $parts === [] ? '.' : implode('/', $parts);
}

/**
 * Rewrite every markdown link in $content whose target resolves (relative to
 * $sourceDir) to $oldTarget so it points at $newTarget instead, preserving the
 * relative form and any #anchor. External URLs and non-doc links are left alone.
 *
 * @return array{content:string,changed:bool}
 */
function repointDocumentationLinks(string $content, string $sourceDir, string $oldTarget, string $newTarget): array
{
    $changed = false;
    $result = preg_replace_callback(
        '/(\[[^\]]*\]\()([^)\s]+)(\))/',
        static function (array $m) use ($sourceDir, $oldTarget, $newTarget, &$changed): string {
            [$rawPath, $anchor] = array_pad(explode('#', $m[2], 2), 2, null);
            $link = (string)$rawPath;
            if ($link === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $link) === 1
                || str_starts_with($link, 'mailto:')) {
                return $m[0];
            }
            if (documentationResolveRelativePath($sourceDir, $link) !== $oldTarget) {
                return $m[0];
            }
            $changed = true;
            $suffix = $anchor !== null ? '#' . $anchor : '';
            return $m[1] . documentationRelativePath($sourceDir, $newTarget) . $suffix . $m[3];
        },
        $content
    ) ?? $content;

    return ['content' => $result, 'changed' => $changed];
}

/**
 * After a page moves from $oldPath to $newPath, rewrite the inbound links in
 * every other page to point at the new path and commit each. Fetches each doc
 * fresh (never overwrites with a stale mirror), respects the per-user write
 * rate limit, and commits one file per page.
 *
 * @param array<string,mixed> $user
 * @return array{repointed:list<string>,failed:list<array{path:string,reason:string}>}
 */
function repointDocumentationInboundLinks(PDO $db, string $oldPath, string $newPath, array $user): array
{
    $repointed = [];
    $failed = [];
    $inbound = findDocumentationInboundLinks($db, $oldPath);
    if ($inbound === []) {
        return ['repointed' => $repointed, 'failed' => $failed];
    }

    $owner = (string)($user['idir'] ?? '');
    $repo = getDocumentationWriteRepo();
    $author = githubResolveCommitAuthor($db, $owner);

    foreach ($inbound as $doc) {
        $docPath = $doc['path'];

        if (!checkDocumentationRateLimit($db, $owner)['ok']) {
            $failed[] = ['path' => $docPath, 'reason' => 'rate_limited'];
            continue;
        }

        $fresh = githubGetFileFresh(DOC_WRITE_REPO_OWNER, $repo, $docPath, DOC_WRITE_BRANCH);
        if (!$fresh['ok']) {
            $failed[] = ['path' => $docPath, 'reason' => (string)($fresh['error'] ?? 'fetch_failed')];
            continue;
        }

        $rewrite = repointDocumentationLinks(
            (string)$fresh['data']['content'],
            dirname($docPath),
            $oldPath,
            $newPath
        );
        if (!$rewrite['changed']) {
            continue;
        }

        $written = githubWriteFile(
            DOC_WRITE_REPO_OWNER,
            $repo,
            $docPath,
            $rewrite['content'],
            composeDocumentationCommitMessage('repoint', $docPath, $user),
            (string)$fresh['data']['sha'],
            DOC_WRITE_BRANCH,
            $author
        );
        if (!$written['ok']) {
            $failed[] = ['path' => $docPath, 'reason' => (string)($written['error'] ?? 'write_failed')];
            continue;
        }

        refreshDocumentationRow($db, $docPath, $rewrite['content'], (string)$written['data']['sha']);
        incrementDocumentationRateLimit($db, $owner);
        $repointed[] = $docPath;
    }

    return ['repointed' => $repointed, 'failed' => $failed];
}
