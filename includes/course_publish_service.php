<?php

/**
 * Course Repo Publisher
 *
 * Deploys a course's GitHub repo contents into a data folder below web root,
 * under <COURSES_PUBLISH_DIR>{private,public}/<repo-slug>/. The two web hosts
 * (gww = private, learn = public) serve these via symlinks; content is never
 * cloned into a web-served folder directly.
 *
 * Pulls the repo via the GitHub archive (zipball) API — reusing the encrypted
 * token + curl plumbing in github_client.php — and extracts it in PHP. No
 * shell git. A course publishes to exactly one side at a time; switching sides
 * moves the content and removes the old folder.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/github_client.php';

const COURSE_PUBLISH_TARGETS = ['private', 'public'];

/**
 * Run a DB write, retrying on SQLite "database is locked" (SQLITE_BUSY) with
 * capped exponential backoff. Publishing runs in a web request that contends
 * with the once-a-minute scheduler's burst writes for the single SQLite writer,
 * and busy_timeout is not honoured in this PDO/SQLite-on-Windows build — so a
 * lone UPDATE fails instantly under contention unless we retry it ourselves.
 * Mirrors courseConvertWriteWithRetry() in course_repo_convert_service.php.
 *
 * @template T
 * @param callable():T $fn
 * @return T
 */
function coursePublishRetryWrite(callable $fn, int $tries = 20, int $baseMs = 100, int $maxMs = 2000): mixed
{
    $attempt = 0;
    while (true) {
        $attempt++;
        try {
            return $fn();
        } catch (PDOException $e) {
            $isLock = stripos($e->getMessage(), 'database is locked') !== false
                || stripos($e->getMessage(), 'disk i/o error') !== false;
            if (!$isLock || $attempt >= $tries) {
                throw $e;
            }
            $delayMs = (int)min($maxMs, $baseMs * (2 ** ($attempt - 1)));
            usleep($delayMs * 1000);
        }
    }
}

/**
 * The GitHub owner (org/user) a course repo must belong to before its contents
 * may be deployed to a web-served course-site directory.
 *
 * Publishing extracts arbitrary repo files — including executable `.php` — into
 * a PHP-enabled host, so the repo's *code author* is a trust boundary: a repo
 * controlled by anyone outside the org would be arbitrary code running under the
 * app/site identity (RCE). Reuses the same `github_org` setting (and default) as
 * getGitHubConfig() so the allowed owner tracks the configured org.
 */
function courseRepoTrustedOwner(): string
{
    return getAppSetting('github_org') ?: 'PSA-Corporate-Learning-Branch';
}

/**
 * True only when the repository URL's owner is the trusted org (case-insensitive).
 * The publish path calls this before downloading/extracting so course sites can
 * only ever be built from repos the org controls.
 */
function courseRepoOwnerAllowed(string $repositoryUrl): bool
{
    $parsed = parseGitHubRepoUrl($repositoryUrl);
    if ($parsed === null) {
        return false;
    }
    return strcasecmp(trim($parsed['owner']), courseRepoTrustedOwner()) === 0;
}

/**
 * Derive the published folder name from a course's repository URL.
 * The repo name must be a single safe path segment.
 */
function coursePublishSlug(string $repositoryUrl): ?string
{
    $parsed = parseGitHubRepoUrl($repositoryUrl);
    if ($parsed === null) {
        return null;
    }
    $repo = $parsed['repo'];
    if ($repo === '' || $repo === '.' || $repo === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $repo)) {
        return null;
    }
    return $repo;
}

/**
 * Normalise the publish base dir (COURSES_PUBLISH_DIR or a test override) to
 * end with a single trailing separator.
 */
function coursePublishBaseDir(?string $override): string
{
    $dir = $override ?? COURSES_PUBLISH_DIR;
    return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR;
}

/**
 * Publish a course's repo to the given side ('private' or 'public').
 *
 * @return array{message: string, type: string}
 */
function publishCourseRepo(PDO $db, string $courseId, string $target, ?string $baseDirOverride = null): array
{
    if (!in_array($target, COURSE_PUBLISH_TARGETS, true)) {
        return ['message' => 'Invalid publish target.', 'type' => 'danger'];
    }

    // Downloading and extracting a course repo can take a while for large repos;
    // the default 30s web limit is too tight. Best-effort raise (ignored if the
    // host forbids it).
    @set_time_limit(300);

    $stmt = $db->prepare("SELECT repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // Release the read snapshot before the slow download/extract below. In WAL an
    // open SELECT cursor pins a snapshot for the whole request; if another
    // connection (the scheduler) writes meanwhile, the later UPDATE on this same
    // connection can never upgrade the stale snapshot and fails SQLITE_BUSY
    // permanently — retrying alone would just spin until the time limit.
    $stmt->closeCursor();
    if ($row === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }

    $repoUrl = trim((string)($row['repository_url'] ?? ''));
    if ($repoUrl === '') {
        return ['message' => 'This course has no repository URL set.', 'type' => 'danger'];
    }

    $slug = coursePublishSlug($repoUrl);
    $parsed = parseGitHubRepoUrl($repoUrl);
    if ($slug === null || $parsed === null) {
        return ['message' => 'Could not parse a GitHub repository from the URL.', 'type' => 'danger'];
    }

    // Only deploy repos owned by the trusted org. Extraction writes arbitrary
    // repo files (including executable .php) into a web-served, PHP-enabled
    // directory, so a repo from any other owner would be arbitrary-code
    // deployment (RCE). Refuse before touching the network.
    if (!courseRepoOwnerAllowed($repoUrl)) {
        return [
            'message' => 'Only repositories under the “' . courseRepoTrustedOwner()
                . '” GitHub organization can be published as a course site.',
            'type' => 'danger',
        ];
    }

    $baseDir = coursePublishBaseDir($baseDirOverride);
    $targetRoot = $baseDir . $target . DIRECTORY_SEPARATOR;
    if (!is_dir($targetRoot) && !@mkdir($targetRoot, 0755, true) && !is_dir($targetRoot)) {
        return ['message' => 'Publish directory could not be created.', 'type' => 'danger'];
    }

    // Stream the archive straight to disk — a converted legacy-content repo can be
    // hundreds of MB and would otherwise blow the web request's memory_limit.
    $zipPath = tempnam(sys_get_temp_dir(), 'lsapp-repo-') . '.zip';
    if (!githubDownloadRepoZipToFile($parsed['owner'], $parsed['repo'], $zipPath)) {
        @unlink($zipPath);
        return ['message' => 'Could not download the repository archive from GitHub.', 'type' => 'danger'];
    }

    $stageDir = $targetRoot . '.stage-' . $slug . '-' . bin2hex(random_bytes(4)) . DIRECTORY_SEPARATOR;
    $extract = extractRepoZip($zipPath, $stageDir);
    @unlink($zipPath);

    if ($extract === null) {
        courseRrmdir($stageDir);
        return ['message' => 'The repository archive could not be extracted.', 'type' => 'danger'];
    }

    $finalDir = $targetRoot . $slug;
    $oldDir = null;
    if (is_dir($finalDir)) {
        $oldDir = $finalDir . '.old-' . bin2hex(random_bytes(4));
        if (!@rename($finalDir, $oldDir)) {
            courseRrmdir($stageDir);
            return ['message' => 'Could not replace the existing published content.', 'type' => 'danger'];
        }
    }
    if (!@rename(rtrim($stageDir, '/\\'), $finalDir)) {
        if ($oldDir !== null) {
            @rename($oldDir, $finalDir);
        }
        courseRrmdir($stageDir);
        return ['message' => 'Could not move the published content into place.', 'type' => 'danger'];
    }
    if ($oldDir !== null) {
        courseRrmdir($oldDir);
    }

    // One-or-the-other: clear the opposite side.
    $other = $target === 'private' ? 'public' : 'private';
    removeCoursePublishDir($baseDir, $other, $slug);

    $ref = courseRefFromTopDir($extract['top_dir'] ?? null, $parsed['repo']);
    coursePublishRetryWrite(function () use ($db, $target, $ref, $courseId) {
        $upd = $db->prepare("UPDATE courses SET repo_publish_target = ?, repo_published_at = datetime('now', 'localtime'), repo_published_ref = ? WHERE course_id = ?");
        $upd->execute([$target, $ref, $courseId]);
    });

    $label = $target === 'private' ? 'IDIR-protected' : 'public';
    return ['message' => "Synced “{$slug}” to the {$label} course site.", 'type' => 'success'];
}

/**
 * Remove a course's published content from both sides and clear publish state.
 *
 * @return array{message: string, type: string}
 */
function unpublishCourseRepo(PDO $db, string $courseId, ?string $baseDirOverride = null): array
{
    $stmt = $db->prepare("SELECT repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // Drop the read snapshot before the folder removal + UPDATE (see publishCourseRepo).
    $stmt->closeCursor();
    if ($row === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }

    $slug = coursePublishSlug((string)($row['repository_url'] ?? ''));
    if ($slug !== null) {
        $baseDir = coursePublishBaseDir($baseDirOverride);
        foreach (COURSE_PUBLISH_TARGETS as $target) {
            removeCoursePublishDir($baseDir, $target, $slug);
        }
    }

    coursePublishRetryWrite(function () use ($db, $courseId) {
        $upd = $db->prepare("UPDATE courses SET repo_publish_target = NULL, repo_published_at = NULL, repo_published_ref = NULL WHERE course_id = ?");
        $upd->execute([$courseId]);
    });

    return ['message' => 'Course site unpublished.', 'type' => 'success'];
}

/**
 * Move one side's published folder for a slug to the other side. The two side
 * directories are siblings under the publish base, so this is a same-volume
 * rename — no re-download. Any stale copy already at the destination is
 * replaced. Guarded like removeCoursePublishDir() so it can never touch
 * anything outside the publish base directory.
 *
 * @return bool True when the folder was moved to the destination; false when
 *              the move was refused, there was nothing to move, or it failed.
 */
function moveCoursePublishDir(string $baseDir, string $fromTarget, string $toTarget, string $slug): bool
{
    if (!in_array($fromTarget, COURSE_PUBLISH_TARGETS, true)
        || !in_array($toTarget, COURSE_PUBLISH_TARGETS, true)
        || $fromTarget === $toTarget) {
        return false;
    }
    if ($slug === '' || $slug === '.' || $slug === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
        return false;
    }
    $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
    $srcDir = $baseDir . $fromTarget . DIRECTORY_SEPARATOR . $slug;
    if (!is_dir($srcDir)) {
        return false;
    }
    $real = realpath($srcDir);
    $realBase = realpath($baseDir);
    if ($real === false || $realBase === false || strncmp($real, $realBase, strlen($realBase)) !== 0) {
        return false;
    }

    $destRoot = $baseDir . $toTarget . DIRECTORY_SEPARATOR;
    if (!is_dir($destRoot) && !@mkdir($destRoot, 0755, true) && !is_dir($destRoot)) {
        return false;
    }
    $destDir = $destRoot . $slug;
    if (is_dir($destDir)) {
        courseRrmdir($destDir);
    }
    return @rename($srcDir, $destDir);
}

/**
 * Reconcile the deployed course-site folders after a save changed a course's
 * repository URL and/or publish target (the "Publish course site" dropdown on
 * the course edit form). Keeps the content in step with the recorded state so
 * a transition never strands an orphan copy:
 *
 *  - side switch (private ↔ public): the deployed folder is moved across —
 *    same content, no re-download — and the sync state is kept;
 *  - target cleared ("Not published"): the folder is removed from both sides
 *    and the sync state cleared, same as the Unpublish button;
 *  - repository URL changed or cleared: the old slug's folders are removed
 *    from both sides and the sync state cleared (the new repo needs a fresh
 *    Sync).
 *
 * Filesystem work is best-effort and guarded; the courses row is only updated
 * when the recorded sync state no longer matches what is on disk.
 */
function reconcileCoursePublishTransition(PDO $db, string $courseId, ?string $oldRepoUrl, ?string $oldTarget, ?string $newRepoUrl, ?string $newTarget, ?string $baseDirOverride = null): void
{
    $oldTarget = in_array($oldTarget, COURSE_PUBLISH_TARGETS, true) ? $oldTarget : null;
    $newTarget = in_array($newTarget, COURSE_PUBLISH_TARGETS, true) ? $newTarget : null;
    $oldSlug = coursePublishSlug((string)$oldRepoUrl);
    $newSlug = coursePublishSlug((string)$newRepoUrl);
    $baseDir = coursePublishBaseDir($baseDirOverride);

    $clearSyncState = false;

    if ($oldSlug !== null && $oldSlug !== $newSlug) {
        // Repo changed or cleared — whatever is deployed belongs to the old repo.
        foreach (COURSE_PUBLISH_TARGETS as $side) {
            removeCoursePublishDir($baseDir, $side, $oldSlug);
        }
        $clearSyncState = true;
    } elseif ($newSlug !== null && $oldTarget !== $newTarget) {
        if ($newTarget === null) {
            // "Not published" — same cleanup as the Unpublish button.
            foreach (COURSE_PUBLISH_TARGETS as $side) {
                removeCoursePublishDir($baseDir, $side, $newSlug);
            }
            $clearSyncState = true;
        } elseif ($oldTarget !== null) {
            moveCoursePublishDir($baseDir, $oldTarget, $newTarget, $newSlug);
            if (!is_dir($baseDir . $newTarget . DIRECTORY_SEPARATOR . $newSlug)) {
                // Move failed or nothing was deployed — make sure no copy
                // lingers on the old side, and require a fresh Sync.
                removeCoursePublishDir($baseDir, $oldTarget, $newSlug);
                $clearSyncState = true;
            }
        }
        // Target newly set (was "Not published"): nothing deployed yet; the
        // admin syncs from the course page as before.
    }

    if ($clearSyncState) {
        coursePublishRetryWrite(function () use ($db, $courseId) {
            $upd = $db->prepare("UPDATE courses SET repo_published_at = NULL, repo_published_ref = NULL WHERE course_id = ?");
            $upd->execute([$courseId]);
        });
    }
}

/**
 * Set a course's repo_publish_target inline (the "Course site" switch on course.php)
 * and reconcile the deployed folders exactly as the course editor does: a side switch
 * (private ↔ public) moves the folder, "Not published" removes it. Does NOT download —
 * the admin deploys/refreshes with the Sync repo button. $target is '' (Not published),
 * 'private' or 'public'.
 *
 * @return array{message: string, type: string}
 */
function setCoursePublishTarget(PDO $db, string $courseId, string $target, ?string $baseDirOverride = null): array
{
    $newTarget = in_array($target, COURSE_PUBLISH_TARGETS, true) ? $target : null;

    $stmt = $db->prepare("SELECT repository_url, repo_publish_target FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }
    $repoUrl = trim((string)($row['repository_url'] ?? ''));
    if ($repoUrl === '') {
        return ['message' => 'This course has no repository URL to publish.', 'type' => 'danger'];
    }
    $oldTarget = in_array($row['repo_publish_target'] ?? null, COURSE_PUBLISH_TARGETS, true)
        ? (string)$row['repo_publish_target']
        : null;
    if ($oldTarget === $newTarget) {
        return ['message' => 'Course site setting unchanged.', 'type' => 'info'];
    }

    coursePublishRetryWrite(function () use ($db, $courseId, $newTarget): void {
        $upd = $db->prepare("UPDATE courses SET repo_publish_target = :t WHERE course_id = :id");
        $upd->execute([':t' => $newTarget, ':id' => $courseId]);
    });
    reconcileCoursePublishTransition($db, $courseId, $repoUrl, $oldTarget, $repoUrl, $newTarget, $baseDirOverride);

    if ($newTarget === null) {
        return ['message' => 'Course site unpublished.', 'type' => 'success'];
    }
    $label = $newTarget === 'private' ? 'Private (IDIR-protected)' : 'Public';
    return ['message' => "Course site set to {$label}. Use Sync repo to deploy the latest.", 'type' => 'success'];
}

/**
 * Remove one side's published folder for a slug. Guarded so it can never delete
 * anything outside the publish base directory.
 */
function removeCoursePublishDir(string $baseDir, string $target, string $slug): void
{
    if (!in_array($target, COURSE_PUBLISH_TARGETS, true)) {
        return;
    }
    if ($slug === '' || $slug === '.' || $slug === '..' || !preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
        return;
    }
    $baseDir = rtrim($baseDir, '/\\') . DIRECTORY_SEPARATOR;
    $dir = $baseDir . $target . DIRECTORY_SEPARATOR . $slug;
    if (!is_dir($dir)) {
        return;
    }
    $real = realpath($dir);
    $realBase = realpath($baseDir);
    if ($real === false || $realBase === false || strncmp($real, $realBase, strlen($realBase)) !== 0) {
        return;
    }
    courseRrmdir($dir);
}

/**
 * Extract a GitHub repo zip into $destDir, stripping the single top-level
 * "{owner}-{repo}-{sha}/" directory GitHub wraps everything in. Entries that
 * would escape $destDir (path traversal) are skipped.
 *
 * @return array{top_dir: string|null}|null Null if the zip can't be opened.
 */
function extractRepoZip(string $zipPath, string $destDir): ?array
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return null;
    }

    $destDir = rtrim($destDir, '/\\') . DIRECTORY_SEPARATOR;
    if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
        $zip->close();
        return null;
    }
    $realBase = realpath($destDir);
    $topDir = null;

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || $name === '') {
            continue;
        }
        $name = str_replace('\\', '/', $name);
        $slashPos = strpos($name, '/');
        if ($slashPos === false) {
            // top-level entry with no slash — the wrapper dir itself; record it
            $topDir = $topDir ?? $name;
            continue;
        }
        if ($topDir === null) {
            $topDir = substr($name, 0, $slashPos);
        }
        $rel = substr($name, $slashPos + 1);
        if ($rel === '' || str_ends_with($rel, '/')) {
            continue; // directory entry
        }
        // Path traversal guard: reject any ".." segment.
        if ($rel === '..' || str_contains($rel, '../') || str_starts_with($rel, '/')) {
            continue;
        }

        $targetPath = $destDir . $rel;
        $parent = dirname($targetPath);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            continue;
        }
        $realParent = realpath($parent);
        if ($realParent === false || strncmp($realParent, $realBase, strlen($realBase)) !== 0) {
            continue;
        }

        $stream = $zip->getStream($name);
        if ($stream === false) {
            continue;
        }
        // Chunk-stream the entry to disk so a single large file (video, SCORM
        // package) never has to fit in memory all at once.
        $out = @fopen($targetPath, 'wb');
        if ($out !== false) {
            stream_copy_to_stream($stream, $out);
            fclose($out);
        }
        fclose($stream);
    }

    $zip->close();
    return ['top_dir' => $topDir];
}

/**
 * Derive a short ref (the trailing sha segment) from GitHub's wrapper dir name
 * "{owner}-{repo}-{sha}". Falls back to the whole top dir if it can't be split.
 */
function courseRefFromTopDir(?string $topDir, string $repo): ?string
{
    if ($topDir === null || $topDir === '') {
        return null;
    }
    $pos = strrpos($topDir, '-');
    if ($pos !== false && $pos < strlen($topDir) - 1) {
        return substr($topDir, $pos + 1);
    }
    return $topDir;
}

/**
 * Recursively remove a directory. Best-effort; ignores failures on individual
 * entries (e.g. already-removed files).
 */
function courseRrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}
