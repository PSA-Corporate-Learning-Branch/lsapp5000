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
require_once __DIR__ . '/logger.php';

/** Basenames never worth committing. */
const COURSE_CONVERT_JUNK_NAMES = ['.DS_Store', 'Thumbs.db', 'desktop.ini'];

/**
 * Run a DB write, retrying on SQLite "database is locked" (SQLITE_BUSY) with
 * capped exponential backoff. Does NOT rely on busy_timeout (which is not
 * honoured in this PDO/SQLite-on-Windows build): the once-a-minute scheduler
 * tasks burst-write to the single WAL writer, so we keep retrying for a real
 * wall-clock window (~50s by default) rather than dropping a completed
 * conversion's courses link or job-status write.
 *
 * @template T
 * @param callable():T $fn
 * @return T
 */
function courseConvertWriteWithRetry(callable $fn, int $tries = 30, int $baseMs = 100, int $maxMs = 2000)
{
    for ($attempt = 0;; $attempt++) {
        try {
            return $fn();
        } catch (\PDOException $e) {
            $locked = stripos($e->getMessage(), 'locked') !== false;
            if (!$locked || $attempt >= $tries - 1) {
                throw $e;
            }
            // 100ms, 200, 400, 800, 1600, then capped at $maxMs.
            $delayMs = min($maxMs, $baseMs * (2 ** min($attempt, 10)));
            usleep($delayMs * 1000);
        }
    }
}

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
 * Diagnose how a course's legacy folder resolves to an on-disk directory under
 * the source's scan root. This is the single source of truth for path
 * resolution; `courseConvertResolveFolder()` is a thin wrapper over it.
 *
 * Returns an array that always carries a `status` so callers (and the CLI
 * diagnostic) can tell apart the distinct failure modes that all otherwise
 * look like "folder not found" — most importantly, a content source that is
 * not defined at all on this server (e.g. a prod `config.local.php` that
 * overrides CONTENT_INVENTORY_SOURCES with only the 'learning' entry, silently
 * dropping 'public') versus one that is defined but has no scan_root, versus a
 * configured root where the specific folder simply isn't present.
 *
 * @return array{
 *   source:string, folder:string, scan_root:string, candidate:string,
 *   path:?string, status:string, message:string
 * }
 *   status is one of: ok, invalid_folder, unknown_source,
 *   scan_root_not_configured, scan_root_unreadable, folder_missing,
 *   folder_escapes_root. `path` is the absolute dir only when status === 'ok'.
 */
function courseConvertDiagnoseFolder(string $source, string $folder, ?string $scanRootOverride = null): array
{
    $out = [
        'source' => $source,
        'folder' => $folder,
        'scan_root' => '',
        'candidate' => '',
        'path' => null,
        'status' => 'ok',
        'message' => 'OK',
    ];

    if ($folder === '' || str_contains($folder, '..')) {
        $out['status'] = 'invalid_folder';
        $out['message'] = 'The legacy content folder is empty or contains an illegal "..".';
        return $out;
    }

    $scanRoot = $scanRootOverride;
    if ($scanRoot === null || $scanRoot === '') {
        $cfg = getContentInventorySource($source);
        if ($cfg === null) {
            $out['status'] = 'unknown_source';
            $out['message'] = "Content source \"{$source}\" is not defined in CONTENT_INVENTORY_SOURCES on this server. "
                . "If config.local.php overrides that constant, make sure it lists every source (the override replaces the whole array — it does not merge).";
            return $out;
        }
        $scanRoot = (string)($cfg['scan_root'] ?? '');
    }
    $out['scan_root'] = $scanRoot;
    if ($scanRoot === '') {
        $out['status'] = 'scan_root_not_configured';
        $out['message'] = "Content source \"{$source}\" has no scan_root configured on this server.";
        return $out;
    }

    $realScan = realpath($scanRoot);
    if ($realScan === false) {
        $out['status'] = 'scan_root_unreadable';
        $out['message'] = "The configured scan_root for \"{$source}\" does not exist or is not readable by this process: {$scanRoot}";
        return $out;
    }

    $candidate = rtrim($scanRoot, '/\\') . DIRECTORY_SEPARATOR . ltrim(str_replace('\\', '/', $folder), '/');
    $out['candidate'] = $candidate;
    $real = realpath($candidate);
    if ($real === false || !is_dir($real)) {
        $out['status'] = 'folder_missing';
        $out['message'] = "The folder \"{$folder}\" was not found under the \"{$source}\" scan root ({$scanRoot}).";
        return $out;
    }
    // Must stay inside the scan root.
    if (strncmp($real, $realScan, strlen($realScan)) !== 0) {
        $out['status'] = 'folder_escapes_root';
        $out['message'] = "The resolved folder \"{$folder}\" escapes the \"{$source}\" scan root.";
        return $out;
    }

    $out['path'] = $real;
    return $out;
}

/**
 * Resolve a course's legacy folder to a real on-disk directory under the
 * source's scan root, guarding against path traversal. Returns the absolute
 * path, or null if the source isn't configured / the folder is missing /
 * escapes the scan root. See `courseConvertDiagnoseFolder()` for the reason.
 */
function courseConvertResolveFolder(string $source, string $folder, ?string $scanRootOverride = null): ?string
{
    return courseConvertDiagnoseFolder($source, $folder, $scanRootOverride)['path'];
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
 * Reads use $db. The final course-link UPDATE uses $writeDb when supplied — the
 * worker passes its fresh finalize connection so that write runs on a connection
 * that has done no prior reads and so can't carry a stale WAL read snapshot (the
 * push already succeeded by then). Defaults to $db for direct callers/tests.
 *
 * @param array{scan_root?:string,max_files?:int,max_total_bytes?:int,max_file_bytes?:int,remote_url?:string,repo_html_url?:string,git_binary?:string} $opts
 * @param array{name: string, email: string}|null $author Commit author for the
 *        import commit (the requesting human, resolved by the worker from the
 *        job's requested_by); null = the LSApp service identity.
 * @return array{message: string, type: string, repo_url?: string}
 */
function convertLegacyFolderToRepo(PDO $db, string $courseId, string $repoName, ?string $description, array $opts = [], ?PDO $writeDb = null, ?array $author = null): array
{
    $repoName = trim($repoName);
    if (!courseConvertValidRepoName($repoName)) {
        return ['message' => 'Repository name may only contain letters, numbers, dots, dashes, and underscores.', 'type' => 'danger'];
    }

    $stmt = $db->prepare("SELECT course_name, legacy_content_folder, legacy_content_source, repository_url FROM courses WHERE course_id = ?");
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    // Release the read cursor before the long git push + the course-link UPDATE.
    // An open cursor pins the WAL read snapshot; a concurrent write during the
    // push would then make the UPDATE fail with an un-retryable
    // SQLITE_BUSY_SNAPSHOT ("database is locked"). See course_repo_scaffold_service.
    $stmt->closeCursor();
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

    $diag = courseConvertDiagnoseFolder($source, $folder, $opts['scan_root'] ?? null);
    if ($diag['path'] === null) {
        app_log('warning', 'Course repo conversion: legacy content folder not resolvable', [
            'course_id' => $courseId,
            'source' => $source,
            'folder' => $folder,
            'status' => $diag['status'],
            'scan_root' => $diag['scan_root'],
            'candidate' => $diag['candidate'],
        ]);
        return ['message' => $diag['message'], 'type' => 'danger'];
    }
    $folderPath = $diag['path'];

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

    $courseName = trim((string)($row['course_name'] ?? '')) ?: $courseId;
    $commitMessage = "Import legacy content folder for {$courseName}";
    $count = count($files);

    // Determine the push target + the URL to record on the course. Tests inject
    // 'remote_url' (a local bare repo) to exercise the git plumbing without
    // touching GitHub; production creates the repo via the API and pushes over
    // HTTPS with a token-bearing remote.
    if (!empty($opts['remote_url'])) {
        $remoteUrl = (string)$opts['remote_url'];
        $repoUrl = (string)($opts['repo_html_url'] ?? '');
    } else {
        $config = getGitHubConfig();
        if ($config === null) {
            return ['message' => 'GitHub API is not configured. Add a token in Settings first.', 'type' => 'danger'];
        }
        $org = $config['org'];

        if (githubRepoExists($org, $repoName)) {
            return ['message' => "A repository named “{$repoName}” already exists in {$org}. Choose a different name.", 'type' => 'danger'];
        }

        // Create an EMPTY repo (no auto-init) so the first push lands cleanly on
        // the default branch.
        $created = githubCreateOrgRepo($org, $repoName, $description, true, false);
        if (!$created['ok']) {
            return ['message' => 'Could not create the GitHub repository: ' . $created['message'], 'type' => 'danger'];
        }
        $repoUrl = $created['data']['html_url'];
        $remoteUrl = courseConvertRemoteUrl($repoUrl, $config['token']);
    }

    // Push the folder as a single commit via git — native packing, no per-file
    // round trips and no PHP memory blow-up from base64-ing large binaries.
    $push = courseConvertGitPush($folderPath, $remoteUrl, 'main', $commitMessage, [
        'git_binary' => $opts['git_binary'] ?? COURSES_CONVERT_GIT_BINARY,
        'author' => $author,
    ]);
    if (!$push['ok']) {
        return courseConvertPartialFailure($repoUrl, 'the git push failed: ' . $push['message']);
    }

    // The push already succeeded — don't lose the link to a transient lock. Run on
    // $writeDb (the worker's fresh connection) so a stale read snapshot on the
    // shared connection can't make this fail with an un-retryable
    // SQLITE_BUSY_SNAPSHOT.
    $linkDb = $writeDb ?? $db;
    courseConvertWriteWithRetry(function () use ($linkDb, $repoUrl, $courseId) {
        $upd = $linkDb->prepare("UPDATE courses SET repository_url = ? WHERE course_id = ?");
        $upd->execute([$repoUrl, $courseId]);
    });

    $shown = $repoUrl !== '' ? $repoUrl : $repoName;
    return [
        'message' => "Created {$shown} with {$count} " . ($count === 1 ? 'file' : 'files') . " from “{$folder}”.",
        'type' => 'success',
        'repo_url' => $repoUrl,
    ];
}

/**
 * Build an HTTPS push URL carrying the token, from a repo's html_url.
 * e.g. https://github.com/org/repo  ->  https://x-access-token:TOKEN@github.com/org/repo.git
 */
function courseConvertRemoteUrl(string $htmlUrl, string $token): string
{
    $url = rtrim(trim($htmlUrl), '/');
    if (!str_ends_with($url, '.git')) {
        $url .= '.git';
    }
    // Insert the token userinfo right after the scheme.
    if (preg_match('#^(https?://)(.*)$#i', $url, $m)) {
        return $m[1] . 'x-access-token:' . $token . '@' . $m[2];
    }
    return $url;
}

/**
 * Package a folder into a single commit and push it to $remoteUrl on $branch,
 * using a throwaway git dir whose work-tree is the folder (so nothing is written
 * into the source folder). Junk files are excluded. Returns the pushed commit
 * SHA on success. Any token in $remoteUrl is redacted from returned messages.
 *
 * @param array{git_binary?:string,author?:array{name:string,email:string}|null} $opts
 *        'author' credits the commit to the requesting human; the committer
 *        stays the LSApp service identity either way.
 * @return array{ok:bool,message:string,ref?:string}
 */
function courseConvertGitPush(string $folderPath, string $remoteUrl, string $branch, string $commitMessage, array $opts = []): array
{
    $git = (string)($opts['git_binary'] ?? COURSES_CONVERT_GIT_BINARY);

    $gitDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lsapp-convert-' . bin2hex(random_bytes(6));
    if (!@mkdir($gitDir, 0700, true) && !is_dir($gitDir)) {
        return ['ok' => false, 'message' => 'could not create a temporary git directory'];
    }

    $base = ['--git-dir=' . $gitDir, '--work-tree=' . $folderPath];
    $redact = fn (string $s): string => preg_replace('#://[^/@\s]+@#', '://***@', $s);

    try {
        $init = courseConvertRunGit($git, ['--git-dir=' . $gitDir, 'init', '-q']);
        if ($init['code'] !== 0) {
            return ['ok' => false, 'message' => 'git init: ' . $redact($init['err'] ?: $init['out'] ?: ('exit ' . $init['code']))];
        }

        // Exclude OS junk and any nested .git from `add -A`.
        @file_put_contents($gitDir . '/info/exclude', ".git\n.DS_Store\nThumbs.db\ndesktop.ini\n", FILE_APPEND);

        $commitArgs = array_merge($base, ['-c', 'user.email=' . GITHUB_COMMIT_FALLBACK_EMAIL, '-c', 'user.name=LSApp', 'commit', '-q', '-m', $commitMessage]);
        $author = $opts['author'] ?? null;
        if (is_array($author) && trim($author['name']) !== '' && trim($author['email']) !== '') {
            $commitArgs[] = '--author=' . $author['name'] . ' <' . $author['email'] . '>';
        }

        $steps = [
            ['args' => array_merge($base, ['-c', 'core.autocrlf=false', 'add', '-A']), 'label' => 'git add'],
            ['args' => $commitArgs, 'label' => 'git commit'],
            ['args' => array_merge($base, ['branch', '-M', $branch]), 'label' => 'git branch'],
            ['args' => array_merge($base, ['remote', 'add', 'origin', $remoteUrl]), 'label' => 'git remote'],
            ['args' => array_merge($base, ['push', '-q', 'origin', $branch]), 'label' => 'git push'],
        ];
        foreach ($steps as $step) {
            $r = courseConvertRunGit($git, $step['args']);
            if ($r['code'] !== 0) {
                return ['ok' => false, 'message' => $step['label'] . ': ' . $redact($r['err'] ?: $r['out'] ?: ('exit ' . $r['code']))];
            }
        }

        $rev = courseConvertRunGit($git, ['--git-dir=' . $gitDir, 'rev-parse', 'HEAD']);
        $sha = $rev['code'] === 0 ? substr(trim($rev['out']), 0, 40) : '';

        return ['ok' => true, 'message' => 'pushed', 'ref' => $sha];
    } finally {
        courseConvertRrmdir($gitDir);
    }
}

/** Recursively remove a directory (best-effort). */
function courseConvertRrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/**
 * Run a git subcommand with no shell (array form, so paths with spaces and the
 * token URL are passed verbatim). Returns exit code, stdout, stderr.
 *
 * @param array<int,string> $args
 * @return array{code:int,out:string,err:string}
 */
function courseConvertRunGit(string $gitBinary, array $args): array
{
    $cmd = array_merge([$gitBinary], $args);
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return ['code' => -1, 'out' => '', 'err' => 'could not start git (is it installed / on PATH?)'];
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'out' => (string)$out, 'err' => (string)$err];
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

    // Pre-validation. Split by whether the failure is something the web tier can
    // judge reliably. Config/data problems (bad name, unknown/unconfigured
    // source, path traversal) are process-independent — fail fast here. But
    // filesystem *reachability* (scan_root_unreadable / folder_missing) is NOT
    // reliable from the web request: the public (NonSSO) content lives in a
    // different app pool, and the IIS identity serving this page often can't
    // traverse it even though the scheduler-run worker — same identity as the
    // content scanner, which demonstrably reads that tree — can. So for those we
    // queue the job anyway and let the worker be the authority on the folder.
    $source = (string)($row['legacy_content_source'] ?? 'learning');
    $diag = courseConvertDiagnoseFolder($source, $folder, $opts['scan_root'] ?? null);

    $hardFail = in_array(
        $diag['status'],
        ['invalid_folder', 'unknown_source', 'scan_root_not_configured', 'folder_escapes_root'],
        true
    );
    if ($hardFail) {
        app_log('warning', 'Course repo conversion (enqueue): rejected', [
            'course_id' => $courseId,
            'source' => $source,
            'folder' => $folder,
            'status' => $diag['status'],
            'scan_root' => $diag['scan_root'],
            'candidate' => $diag['candidate'],
        ]);
        return ['message' => $diag['message'], 'type' => 'danger'];
    }

    // When the folder resolves here, do the full fast pre-flight (count/size/empty
    // checks) so obvious problems surface immediately and we can show an estimate.
    $estimate = null;
    if ($diag['status'] === 'ok' && $diag['path'] !== null) {
        $collected = courseConvertCollectFiles(
            $diag['path'],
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
        $estimate = $collected['files'];
    } else {
        // Deferred: the web tier can't reach the folder; the worker will resolve it.
        app_log('info', 'Course repo conversion (enqueue): folder not reachable from web tier; deferring resolution to worker', [
            'course_id' => $courseId,
            'source' => $source,
            'folder' => $folder,
            'status' => $diag['status'],
            'scan_root' => $diag['scan_root'],
            'candidate' => $diag['candidate'],
        ]);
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

    if ($estimate === null) {
        return [
            'message' => "Queued “{$repoName}” for conversion. This server can't read the content folder directly, so the background worker will package it — you'll get an email when it's done.",
            'type' => 'success',
        ];
    }

    $count = count($estimate);
    $totalBytes = array_sum(array_column($estimate, 'size'));
    $sizeLabel = courseConvertFormatBytes($totalBytes);
    // Rough "how big a deal is this" so the requestor knows whether to wait or
    // check back later. The work runs in the background regardless.
    $big = $totalBytes > 50 * 1024 * 1024 || $count > 300;
    $expectation = $big
        ? "This is a large course, so it'll take a while — you'll get an email when it's done."
        : "This is a small course and should be done shortly — you'll get an email when it's done.";

    return [
        'message' => "Queued “{$repoName}” for conversion ({$count} files, {$sizeLabel}). {$expectation}",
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
        // closeCursor() each SELECT before commit: a stepped-but-unreset cursor can
        // pin this connection's WAL read snapshot, and on the prod Windows build that
        // stale snapshot survives past commit and makes a later write on $db fail
        // with an un-retryable SQLITE_BUSY_SNAPSHOT.
        $sel = $db->query(
            "SELECT * FROM course_repo_conversion_jobs WHERE status = 'pending' ORDER BY id LIMIT 1"
        );
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        $sel->closeCursor();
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
        $reload->closeCursor();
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
 * @param array{scan_root?:string,max_files?:int,max_total_bytes?:int,max_file_bytes?:int,remote_url?:string,repo_html_url?:string,git_binary?:string,stale_minutes?:int,finalize_db_factory?:callable():\PDO} $opts
 * @return array{done:int,error:int,healed:int,errors:array<int,string>}
 */
function processCourseRepoConversions(PDO $db, int $limit = 5, array $opts = []): array
{
    $stats = ['done' => 0, 'error' => 0, 'healed' => 0, 'errors' => []];

    // CLI worker: packaging + git push + finalize of a large course can run long.
    // On Windows, max_execution_time counts WALL-CLOCK (including the git
    // subprocess), so a finite CLI limit kills the worker with an UNCATCHABLE
    // fatal — typically after the push lands but before the course is linked and
    // the job finalized, wedging the job 'running' and leaving the repo orphaned.
    // Disable the limit for the worker run. (CLI-only so a web include is never
    // affected; in practice only the scheduler/tests call this.)
    if (PHP_SAPI === 'cli') {
        set_time_limit(0);
    }

    // The audited courses UPDATE (plus its audit_log write) and the job-status
    // writes contend with the once-a-minute scheduler tasks. Wait out brief
    // SQLITE_BUSY rather than crashing the worker mid-finalize.
    try {
        $db->exec('PRAGMA busy_timeout = 30000');
    } catch (\Throwable $e) {
        // non-fatal
    }

    // Self-heal: a worker that crashed mid-run (e.g. process killed) leaves a job
    // stuck 'running' forever. Reclaim anything running longer than the timeout so
    // it doesn't wedge the course page or the per-course dup guard.
    $staleMinutes = (int)($opts['stale_minutes'] ?? 30);
    $heal = $db->prepare(
        "UPDATE course_repo_conversion_jobs
            SET status = 'error',
                message = 'Conversion did not finish (the worker crashed or was killed). Delete any partial repo and retry.',
                finished_at = datetime('now', 'localtime')
          WHERE status = 'running'
            AND started_at IS NOT NULL
            AND started_at < datetime('now', 'localtime', ?)"
    );
    $heal->execute(['-' . $staleMinutes . ' minutes']);
    $stats['healed'] = $heal->rowCount();

    // Finalize + notify run on a SEPARATE connection when a factory is supplied
    // (the CLI does). The orchestrator's course-link write can hit a sustained lock
    // and, on this Windows PDO/SQLite build, leave the main connection degraded —
    // enough that a later write on it surfaces as SQLITE_MISUSE ("bad parameter or
    // other API misuse") rather than a retryable lock. A fresh connection for the
    // job-status and notification writes keeps that from swallowing the email.
    $finalizeDb = $db;
    if (!empty($opts['finalize_db_factory'])) {
        try {
            $finalizeDb = ($opts['finalize_db_factory'])();
        } catch (\Throwable $e) {
            $finalizeDb = $db; // a misbehaving factory must not wedge the worker
        }
    }

    for ($i = 0; $i < $limit; $i++) {
        $job = claimNextCourseRepoConversion($db);
        if ($job === null) {
            break;
        }

        try {
            // Credit the repo's commits to the human who requested the job.
            // requested_by was captured at enqueue time; a missing/unresolvable
            // person just means the commits stay on the service identity.
            $requestedBy = trim((string)($job['requested_by'] ?? ''));
            $author = $requestedBy !== '' ? githubResolveCommitAuthor($db, $requestedBy) : null;

            if (($job['job_type'] ?? 'convert') === 'scaffold') {
                // Same queue/claim/finalize/email machinery, different engine:
                // create a new repo from the course model's starter template.
                // The orchestrator has no folder concept, so convert-only $opts
                // (scan_root/remote_url/…) are ignored here.
                require_once __DIR__ . '/course_repo_scaffold_service.php';
                // Pass $finalizeDb as the course-link write connection: it has done
                // no reads, so the link UPDATE can't inherit a stale WAL snapshot
                // from the slow GitHub calls or the claim path on $db.
                $result = createCourseRepoWithScaffold($db, (string)$job['course_id'], $finalizeDb, $author);
            } else {
                $result = convertLegacyFolderToRepo(
                    $db,
                    (string)$job['course_id'],
                    (string)$job['repo_name'],
                    $job['description'] !== null ? (string)$job['description'] : null,
                    $opts,
                    $finalizeDb,
                    $author
                );
            }
        } catch (\Throwable $e) {
            // Never leave a job 'running' on an unexpected error.
            $result = ['message' => 'Repository job failed: ' . $e->getMessage(), 'type' => 'danger'];
        }

        $ok = $result['type'] === 'success';

        // Finalize must not crash the worker (and leave the job 'running') on a
        // transient lock — the convert step above may already have linked the
        // course. The stale-running self-heal is the backstop.
        try {
            courseConvertWriteWithRetry(function () use ($finalizeDb, $ok, $result, $job) {
                $fin = $finalizeDb->prepare(
                    "UPDATE course_repo_conversion_jobs SET status = ?, message = ?, repo_url = ?, finished_at = datetime('now', 'localtime') WHERE id = ?"
                );
                $fin->execute([
                    $ok ? 'done' : 'error',
                    (string)$result['message'],
                    $result['repo_url'] ?? null,
                    $job['id'],
                ]);
            });
        } catch (\Throwable $e) {
            $stats['errors'][] = 'Job ' . $job['id'] . ' finished (' . ($ok ? 'done' : 'error') . ') but its status could not be recorded: ' . $e->getMessage();
        }

        if ($ok) {
            $stats['done']++;
        } else {
            $stats['error']++;
            $stats['errors'][] = (string)$result['message'];
        }

        // Email is best-effort — never let a notification failure crash the run.
        try {
            notifyCourseRepoConversion($finalizeDb, $job, $result);
        } catch (\Throwable $e) {
            $stats['errors'][] = 'Notification failed for job ' . $job['id'] . ': ' . $e->getMessage();
        }
    }

    return $stats;
}

/**
 * Email the requestor when their repo job finishes (success or failure).
 * No-op when the job has no requestor or the requestor has no active email.
 * Routes through the templated email queue — the convert pair
 * (course.repo.converted / course.repo.conversion_failed) or the scaffold pair
 * (course.repo.scaffolded / course.repo.scaffold_failed) per the job_type — so
 * nothing is sent inline.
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
        'course_url' => absoluteUrl(APP_BASE_PATH . '/course.php?id=' . urlencode($courseId)),
        'submitter_email' => $email,
        'error_message' => $ok ? '' : (string)($result['message'] ?? ''),
    ];

    if (($job['job_type'] ?? 'convert') === 'scaffold') {
        $event = $ok ? 'course.repo.scaffolded' : 'course.repo.scaffold_failed';
    } else {
        $event = $ok ? 'course.repo.converted' : 'course.repo.conversion_failed';
    }
    triggerEmailEvent($event, $context, [], $db);
}

/**
 * The most recent *conversion* job for a course (for status display), or null.
 * Scoped to job_type='convert' so scaffold jobs sharing this table don't surface
 * in the folder→repo conversion panel (use latestCourseRepoScaffold() for those).
 *
 * @return array<string,mixed>|null
 */
function latestCourseRepoConversion(PDO $db, string $courseId): ?array
{
    $stmt = $db->prepare(
        "SELECT * FROM course_repo_conversion_jobs WHERE course_id = ? AND job_type = 'convert' ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$courseId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}
