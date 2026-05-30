<?php

/**
 * Convert a course's legacy content folder into a new GitHub repo.
 *
 * When a course has a `legacy_content_folder` on disk but no `repository_url`,
 * an admin can package that folder into a brand-new GitHub repo. The folder is
 * walked file-by-file and pushed via the Git Data API (create repo -> blob ->
 * tree -> commit -> ref), then the new repo URL is written back onto the course
 * so the existing course-site publish/sync flow can take over.
 *
 * The work runs synchronously in the web request, so size/count caps (see
 * COURSES_CONVERT_* in config.php) keep it bounded; oversized folders are
 * rejected with a message asking the admin to handle the repo manually.
 *
 * No shell git — pure PHP + curl, matching course_publish_service.php. If the
 * push fails after the repo is created, the repo is left in place and its URL
 * surfaced so an admin can retry or delete it (deletion needs a broader token
 * scope we deliberately don't rely on).
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/github_client.php';

/** Basenames never worth committing. */
const COURSE_CONVERT_JUNK_NAMES = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];

/**
 * Validate a proposed repo name: a single safe path segment, same rules as the
 * publish slug. Returns true when usable as both a repo name and a folder slug.
 */
function courseConvertValidRepoName(string $name): bool
{
    if ($name === '' || $name === '.' || $name === '..') {
        return false;
    }
    return (bool)preg_match('/^[A-Za-z0-9._-]+$/', $name);
}

/**
 * Resolve a course's legacy folder to a real on-disk directory under the
 * source's scan root, guarding against path traversal. Returns the absolute
 * path, or null if the source isn't configured / the folder is missing /
 * escapes the scan root.
 */
function courseConvertResolveFolder(string $source, string $folder, ?string $scanRootOverride = null): ?string
{
    if ($folder === '' || str_contains($folder, '..')) {
        return null;
    }

    $scanRoot = $scanRootOverride;
    if ($scanRoot === null || $scanRoot === '') {
        $cfg = getContentInventorySource($source);
        $scanRoot = $cfg['scan_root'] ?? '';
    }
    if ($scanRoot === '') {
        return null;
    }

    $realScan = realpath($scanRoot);
    if ($realScan === false) {
        return null;
    }

    $candidate = rtrim($scanRoot, '/\\') . DIRECTORY_SEPARATOR . ltrim(str_replace('\\', '/', $folder), '/');
    $real = realpath($candidate);
    if ($real === false || !is_dir($real)) {
        return null;
    }
    // Must stay inside the scan root.
    if (strncmp($real, $realScan, strlen($realScan)) !== 0) {
        return null;
    }
    return $real;
}

/**
 * Walk a folder recursively and collect committable files, applying the junk
 * filter and the size/count caps.
 *
 * @return array{files: array<int,array{rel:string,abs:string,size:int}>}|array{error: string}
 */
function courseConvertCollectFiles(string $rootDir, int $maxFiles, int $maxTotalBytes, int $maxFileBytes): array
{
    $rootReal = realpath($rootDir);
    if ($rootReal === false) {
        return ['error' => 'The content folder could not be read.'];
    }

    $files = [];
    $total = 0;
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootReal, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iter as $item) {
        if ($item->isDir()) {
            continue;
        }
        $abs = $item->getPathname();
        $rel = str_replace('\\', '/', substr($abs, strlen($rootReal) + 1));

        // Skip git internals and OS junk.
        $segments = explode('/', $rel);
        if (in_array('.git', $segments, true)) {
            continue;
        }
        if (in_array($item->getFilename(), COURSE_CONVERT_JUNK_NAMES, true)) {
            continue;
        }

        $size = $item->getSize();
        if ($size > $maxFileBytes) {
            return ['error' => sprintf(
                '“%s” is %s, over the %s per-file limit. Trim the folder or create the repo manually.',
                $rel,
                courseConvertFormatBytes($size),
                courseConvertFormatBytes($maxFileBytes)
            )];
        }
        $total += $size;
        $files[] = ['rel' => $rel, 'abs' => $abs, 'size' => $size];

        if (count($files) > $maxFiles) {
            return ['error' => sprintf(
                'The folder has more than %d files, over the limit for in-app conversion. Create the repo manually.',
                $maxFiles
            )];
        }
        if ($total > $maxTotalBytes) {
            return ['error' => sprintf(
                'The folder is larger than %s, over the limit for in-app conversion. Create the repo manually.',
                courseConvertFormatBytes($maxTotalBytes)
            )];
        }
    }

    usort($files, fn ($a, $b) => strcmp($a['rel'], $b['rel']));
    return ['files' => $files];
}

/** Human-readable byte size. */
function courseConvertFormatBytes(int $bytes): string
{
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $n = (float)$bytes;
    while ($n >= 1024 && $i < count($units) - 1) {
        $n /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)$bytes : number_format($n, 1)) . ' ' . $units[$i];
}

/**
 * Convert a course's legacy content folder into a new GitHub repo.
 *
 * @param array{scan_root?:string,max_files?:int,max_total_bytes?:int,max_file_bytes?:int} $opts
 * @return array{message: string, type: string, repo_url?: string}
 */
function convertLegacyFolderToRepo(PDO $db, string $courseId, string $repoName, ?string $description, array $opts = []): array
{
    $repoName = trim($repoName);
    if (!courseConvertValidRepoName($repoName)) {
        return ['message' => 'Repository name may only contain letters, numbers, dots, dashes, and underscores.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("SELECT course_name, legacy_content_folder, legacy_content_source, repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }
    if (trim((string)($row['repository_url'] ?? '')) !== '') {
        return ['message' => 'This course already has a repository URL.', 'type' => 'danger'];
    }

    $folder = trim((string)($row['legacy_content_folder'] ?? ''));
    if ($folder === '') {
        return ['message' => 'This course has no legacy content folder to convert.', 'type' => 'danger'];
    }
    $source = (string)($row['legacy_content_source'] ?? 'learning');

    $folderPath = courseConvertResolveFolder($source, $folder, $opts['scan_root'] ?? null);
    if ($folderPath === null) {
        return ['message' => 'The content folder could not be found on this server (the content source may not be configured here).', 'type' => 'danger'];
    }

    $collected = courseConvertCollectFiles(
        $folderPath,
        (int)($opts['max_files'] ?? COURSES_CONVERT_MAX_FILES),
        (int)($opts['max_total_bytes'] ?? COURSES_CONVERT_MAX_TOTAL_BYTES),
        (int)($opts['max_file_bytes'] ?? COURSES_CONVERT_MAX_FILE_BYTES)
    );
    if (isset($collected['error'])) {
        return ['message' => $collected['error'], 'type' => 'danger'];
    }
    $files = $collected['files'];
    if ($files === []) {
        return ['message' => 'The content folder is empty — nothing to convert.', 'type' => 'danger'];
    }

    $config = getGitHubConfig();
    if ($config === null) {
        return ['message' => 'GitHub API is not configured. Add a token in Settings first.', 'type' => 'danger'];
    }
    $org = $config['org'];

    if (githubRepoExists($org, $repoName)) {
        return ['message' => "A repository named “{$repoName}” already exists in {$org}. Choose a different name.", 'type' => 'danger'];
    }

    // auto_init: true gives the repo a base commit. The Git Data API (blobs,
    // trees, commits) refuses to operate on a truly empty repo ("Git Repository
    // is empty"), so we seed it, then force the default branch onto a clean root
    // commit of just the folder contents (the seeded README is left behind in an
    // unreferenced commit, garbage-collected by GitHub).
    $created = githubCreateOrgRepo($org, $repoName, $description, true, true);
    if (!$created['ok']) {
        return ['message' => 'Could not create the GitHub repository: ' . $created['message'], 'type' => 'danger'];
    }
    $owner = $created['data']['owner'] !== '' ? $created['data']['owner'] : $org;
    $repoUrl = $created['data']['html_url'];
    $defaultBranch = $created['data']['default_branch'] !== '' ? $created['data']['default_branch'] : 'main';

    // Build the commit from blobs -> tree -> commit -> ref. If anything fails
    // now, the repo exists but isn't populated — surface its URL so an admin can
    // retry or delete it.
    $tree = [];
    foreach ($files as $file) {
        $bytes = @file_get_contents($file['abs']);
        if ($bytes === false) {
            return courseConvertPartialFailure($repoUrl, "could not read “{$file['rel']}”");
        }
        $blob = githubCreateBlob($owner, $repoName, base64_encode($bytes));
        if (!$blob['ok']) {
            return courseConvertPartialFailure($repoUrl, "uploading “{$file['rel']}” failed: " . $blob['message']);
        }
        $tree[] = ['path' => $file['rel'], 'mode' => '100644', 'type' => 'blob', 'sha' => $blob['data']['sha']];
    }

    $treeResult = githubCreateTree($owner, $repoName, $tree);
    if (!$treeResult['ok']) {
        return courseConvertPartialFailure($repoUrl, 'building the file tree failed: ' . $treeResult['message']);
    }

    $courseName = trim((string)($row['course_name'] ?? '')) ?: $courseId;
    $commitMessage = "Import legacy content folder “{$folder}” for {$courseName}";
    $commit = githubCreateCommit($owner, $repoName, $commitMessage, $treeResult['data']['sha'], []);
    if (!$commit['ok']) {
        return courseConvertPartialFailure($repoUrl, 'creating the commit failed: ' . $commit['message']);
    }

    $ref = githubUpdateRef($owner, $repoName, 'refs/heads/' . $defaultBranch, $commit['data']['sha'], true);
    if (!$ref['ok']) {
        return courseConvertPartialFailure($repoUrl, 'setting the default branch failed: ' . $ref['message']);
    }

    $upd = $db->prepare("UPDATE courses SET repository_url = ? WHERE course_id = ?");
    $upd->execute([$repoUrl, $courseId]);

    $count = count($files);
    return [
        'message' => "Created {$repoUrl} with {$count} " . ($count === 1 ? 'file' : 'files') . " from “{$folder}”.",
        'type' => 'success',
        'repo_url' => $repoUrl,
    ];
}

/**
 * Build a failure message for when the repo was created but the push didn't
 * complete. The course's repository_url is intentionally NOT set, so the admin
 * can retry once the underlying issue is fixed (or delete the empty repo).
 *
 * @return array{message: string, type: string}
 */
function courseConvertPartialFailure(string $repoUrl, string $detail): array
{
    return [
        'message' => "The repository {$repoUrl} was created but {$detail}. The course was not linked — retry, or delete the repo and try again.",
        'type' => 'danger',
    ];
}

/* ------------------------------------------------------------------ */
/* Async job queue.                                                    */
/*                                                                     */
/* Packaging a real course folder (hundreds–thousands of files) is far */
/* too slow to run inside a web request, so the course page enqueues a  */
/* job and the scheduler-run worker calls convertLegacyFolderToRepo()   */
/* with no time limit. Jobs live in course_repo_conversion_jobs.        */
/* ------------------------------------------------------------------ */

/**
 * Queue a folder→repo conversion. Validates locally (instant feedback) and
 * inserts a 'pending' job; the heavy upload happens later in the worker.
 *
 * @param array{scan_root?:string,max_files?:int,max_total_bytes?:int,max_file_bytes?:int} $opts
 * @return array{message: string, type: string}
 */
function enqueueCourseRepoConversion(
    PDO $db,
    string $courseId,
    string $repoName,
    ?string $description,
    ?string $requestedBy = null,
    array $opts = []
): array {
    $repoName = trim($repoName);
    if (!courseConvertValidRepoName($repoName)) {
        return ['message' => 'Repository name may only contain letters, numbers, dots, dashes, and underscores.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("SELECT legacy_content_folder, legacy_content_source, repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return ['message' => 'Course not found.', 'type' => 'danger'];
    }
    if (trim((string)($row['repository_url'] ?? '')) !== '') {
        return ['message' => 'This course already has a repository URL.', 'type' => 'danger'];
    }
    $folder = trim((string)($row['legacy_content_folder'] ?? ''));
    if ($folder === '') {
        return ['message' => 'This course has no legacy content folder to convert.', 'type' => 'danger'];
    }

    // One conversion at a time per course.
    $existing = $db->prepare("SELECT COUNT(*) FROM course_repo_conversion_jobs WHERE course_id = ? AND status IN ('pending', 'running')");
    $existing->execute([$courseId]);
    if ((int)$existing->fetchColumn() > 0) {
        return ['message' => 'A conversion for this course is already queued or running.', 'type' => 'warning'];
    }

    // Fast local pre-validation so obvious problems (missing folder, too big,
    // empty) surface immediately instead of failing in the worker a minute later.
    $folderPath = courseConvertResolveFolder((string)($row['legacy_content_source'] ?? 'learning'), $folder, $opts['scan_root'] ?? null);
    if ($folderPath === null) {
        return ['message' => 'The content folder could not be found on this server (the content source may not be configured here).', 'type' => 'danger'];
    }
    $collected = courseConvertCollectFiles(
        $folderPath,
        (int)($opts['max_files'] ?? COURSES_CONVERT_MAX_FILES),
        (int)($opts['max_total_bytes'] ?? COURSES_CONVERT_MAX_TOTAL_BYTES),
        (int)($opts['max_file_bytes'] ?? COURSES_CONVERT_MAX_FILE_BYTES)
    );
    if (isset($collected['error'])) {
        return ['message' => $collected['error'], 'type' => 'danger'];
    }
    if ($collected['files'] === []) {
        return ['message' => 'The content folder is empty — nothing to convert.', 'type' => 'danger'];
    }

    $ins = $db->prepare(
        "INSERT INTO course_repo_conversion_jobs (course_id, repo_name, description, requested_by) VALUES (?, ?, ?, ?)"
    );
    $ins->execute([
        $courseId,
        $repoName,
        ($description !== null && $description !== '') ? $description : null,
        $requestedBy,
    ]);

    $count = count($collected['files']);
    return [
        'message' => "Queued “{$repoName}” for conversion ({$count} files). The repository link will appear here once the background job finishes — reload to check.",
        'type' => 'success',
    ];
}

/**
 * Atomically claim the oldest pending job, marking it 'running'. Returns the job
 * row or null when the queue is empty.
 *
 * @return array<string,mixed>|null
 */
function claimNextCourseRepoConversion(PDO $db): ?array
{
    try {
        $db->beginTransaction();
        $row = $db->query(
            "SELECT * FROM course_repo_conversion_jobs WHERE status = 'pending' ORDER BY id LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            $db->commit();
            return null;
        }
        $upd = $db->prepare(
            "UPDATE course_repo_conversion_jobs SET status = 'running', started_at = datetime('now', 'localtime') WHERE id = ? AND status = 'pending'"
        );
        $upd->execute([$row['id']]);
        if ($upd->rowCount() === 0) {
            $db->commit();
            return null;
        }
        $reload = $db->prepare("SELECT * FROM course_repo_conversion_jobs WHERE id = ?");
        $reload->execute([$row['id']]);
        $fresh = $reload->fetch(PDO::FETCH_ASSOC);
        $db->commit();
        return $fresh === false ? null : $fresh;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return null;
    }
}

/**
 * Process up to $limit pending conversions. Each runs convertLegacyFolderToRepo
 * with no time limit (worker context) and is marked done/error.
 *
 * @param array{scan_root?:string,max_files?:int,max_total_bytes?:int,max_file_bytes?:int} $opts
 * @return array{done:int,error:int,errors:array<int,string>}
 */
function processCourseRepoConversions(PDO $db, int $limit = 5, array $opts = []): array
{
    $stats = ['done' => 0, 'error' => 0, 'errors' => []];

    for ($i = 0; $i < $limit; $i++) {
        $job = claimNextCourseRepoConversion($db);
        if ($job === null) {
            break;
        }

        $result = convertLegacyFolderToRepo(
            $db,
            (string)$job['course_id'],
            (string)$job['repo_name'],
            $job['description'] !== null ? (string)$job['description'] : null,
            $opts
        );

        $ok = ($result['type'] ?? '') === 'success';
        $fin = $db->prepare(
            "UPDATE course_repo_conversion_jobs SET status = ?, message = ?, repo_url = ?, finished_at = datetime('now', 'localtime') WHERE id = ?"
        );
        $fin->execute([
            $ok ? 'done' : 'error',
            (string)($result['message'] ?? ''),
            $result['repo_url'] ?? null,
            $job['id'],
        ]);

        if ($ok) {
            $stats['done']++;
        } else {
            $stats['error']++;
            $stats['errors'][] = (string)($result['message'] ?? 'Unknown error');
        }

        notifyCourseRepoConversion($db, $job, $result);
    }

    return $stats;
}

/**
 * Email the requestor when their conversion finishes (success or failure).
 * No-op when the job has no requestor or the requestor has no active email.
 * Routes through the templated email queue (course.repo.converted /
 * course.repo.conversion_failed), so nothing is sent inline.
 *
 * @param array<string,mixed> $job
 * @param array{message:string,type:string,repo_url?:string} $result
 */
function notifyCourseRepoConversion(PDO $db, array $job, array $result): void
{
    $idir = trim((string)($job['requested_by'] ?? ''));
    if ($idir === '') {
        return;
    }

    $stmt = $db->prepare("SELECT email FROM people WHERE idir = ? AND status = 'Active'");
    $stmt->execute([$idir]);
    $email = trim((string)($stmt->fetchColumn() ?: ''));
    if ($email === '') {
        return;
    }

    require_once __DIR__ . '/email_service.php';

    $courseId = (string)($job['course_id'] ?? '');
    $cstmt = $db->prepare("SELECT course_name FROM courses WHERE course_id = ?");
    $cstmt->execute([$courseId]);
    $courseName = (string)($cstmt->fetchColumn() ?: $courseId);

    $ok = ($result['type'] ?? '') === 'success';
    $context = [
        'course_name' => $courseName,
        'course_id' => $courseId,
        'repo_name' => (string)($job['repo_name'] ?? ''),
        'repo_url' => (string)($result['repo_url'] ?? ($job['repo_url'] ?? '')),
        'course_url' => APP_BASE_PATH . '/course.php?id=' . urlencode($courseId),
        'submitter_email' => $email,
        'error_message' => $ok ? '' : (string)($result['message'] ?? ''),
    ];

    triggerEmailEvent($ok ? 'course.repo.converted' : 'course.repo.conversion_failed', $context, [], $db);
}

/**
 * The most recent conversion job for a course (for status display), or null.
 *
 * @return array<string,mixed>|null
 */
function latestCourseRepoConversion(PDO $db, string $courseId): ?array
{
    $stmt = $db->prepare(
        "SELECT * FROM course_repo_conversion_jobs WHERE course_id = ? ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}
