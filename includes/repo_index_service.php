<?php

/**
 * GitHub Repo Index Service (#307 Phase 3 — Git plane)
 *
 * Indexes the content and outbound links of every repository in the
 * configured GitHub org into the main database (github_repos, repo_files,
 * repo_files_fts, repo_links, repo_index_runs). The Git-plane twin of the
 * filesystem content index (includes/content_index_service.php), and it
 * deliberately reuses that engine's extraction layer verbatim —
 * contentIndexExtractLinks / contentIndexClassifyBytes /
 * contentIndexNormalizeTarget — so byte offsets and normalized targets mean
 * exactly the same thing on both planes (the Phase 4 unified search and the
 * Phase 5 fixer depend on that).
 *
 * Shape mirrors the content index engine:
 *   - Inventory first: the org's repos are enumerated (paginated lister)
 *     into github_repos; repos that vanish from a FULL successful listing
 *     are deleted (cascades clean their index rows).
 *   - Derived worklist, no crawl-state table: a repo needs indexing when
 *     pushed_at differs from the copy stored at its last index
 *     (indexed_pushed_at) — equality against a copied value, timezone-proof.
 *   - One zipball per repo, read entry-by-entry via ZipArchive (never
 *     extracted to disk), with an explicit zipball size cap — the download
 *     helper has none of its own.
 *   - Per-repo committed transactions: the repo is the resume unit.
 *   - Budgeted invocations under the unified scheduler; the rate-limit
 *     governor (githubRateLimitDelaySeconds) can stop a run early.
 *
 * Within-repo link resolution is deliberately IIS-shaped (case-insensitive,
 *  default documents): the deployed artifact of these repos is served by IIS
 * via the course-publish junctions, so "broken" means broken as served.
 * Absolute URLs are recorded as external — cross-plane resolution is the
 * Phase 4+ unified layer's job, via the shared normalized_target.
 *
 * All functions are prefixed `repoIndex*`; they never echo or exit.
 */

require_once __DIR__ . '/content_index_service.php';
require_once __DIR__ . '/github_client.php';

/** Zipball larger than this is not indexed (bytes). */
const REPO_INDEX_MAX_ZIP_BYTES = 262144000;

/** GitHub topic that opts a repo into content indexing (lowercase). */
const REPO_INDEX_DEFAULT_TOPIC = 'lsapp-index';

/**
 * Fill config defaults.
 *
 * @param array<string,mixed> $config
 * @return array<string,mixed>
 */
function repoIndexNormalizeConfig(array $config): array
{
    $now = $config['now'] ?? new DateTimeImmutable('now');
    if (!$now instanceof DateTimeImmutable) {
        $now = new DateTimeImmutable((string)$now);
    }

    $jsMode = in_array($config['js_mode'] ?? '', ['links_only', 'full', 'skip'], true)
        ? $config['js_mode'] : 'links_only';

    $extensions = [];
    foreach ((array)($config['extensions'] ?? CONTENT_INDEX_DEFAULT_EXTENSIONS) as $ext) {
        $ext = strtolower(trim((string)$ext));
        if ($ext === '' || $ext === '.') {
            continue;
        }
        $extensions[] = str_starts_with($ext, '.') ? $ext : '.' . $ext;
    }
    if ($jsMode === 'skip') {
        $extensions = array_values(array_diff($extensions, ['.js']));
    }

    return [
        // Content-indexing scope. 'course+topic' (default): only repos a
        // course references (courses.repository_url) or repos tagged with
        // the index topic are downloaded — the org holds many repos with no
        // course content. 'all' indexes every non-archived repo.
        'scope'           => ($config['scope'] ?? '') === 'all' ? 'all' : 'course+topic',
        'topic'           => strtolower(trim((string)($config['topic'] ?? REPO_INDEX_DEFAULT_TOPIC))),
        'extensions'      => array_values(array_unique($extensions)),
        'js_mode'         => $jsMode,
        'max_size'        => isset($config['max_size']) ? max(1024, (int)$config['max_size']) : CONTENT_INDEX_DEFAULT_MAX_SIZE,
        'max_zip_bytes'   => isset($config['max_zip_bytes']) ? max(1024, (int)$config['max_zip_bytes']) : REPO_INDEX_MAX_ZIP_BYTES,
        'batch'           => isset($config['batch']) ? max(1, (int)$config['batch']) : 10,
        'max_seconds'     => isset($config['max_seconds']) ? max(1, (int)$config['max_seconds']) : 40,
        'enumerate_hours' => isset($config['enumerate_hours']) ? max(1, (int)$config['enumerate_hours']) : 24,
        'enumerate'       => !empty($config['enumerate']),
        'full'            => !empty($config['full']),
        'dry_run'         => !empty($config['dry_run']),
        'only_repo'       => isset($config['only_repo']) ? (string)$config['only_repo'] : null,
        'now'             => $now,
        'logger'          => is_callable($config['logger'] ?? null) ? $config['logger'] : null,
        // Injectable for tests: lister() returns the org repo list (or null),
        // fetcher($owner, $name, $destZipPath) downloads a zipball.
        'lister'          => is_callable($config['lister'] ?? null) ? $config['lister'] : 'githubListOrgRepos',
        'fetcher'         => is_callable($config['fetcher'] ?? null) ? $config['fetcher'] : 'githubDownloadRepoZipToFile',
    ];
}

/**
 * Refresh the github_repos inventory from a FULL org listing. Repos missing
 * from the listing are deleted (their index rows cascade away); a failed or
 * partial listing changes nothing.
 *
 * @param array<string,mixed> $config normalized config
 * @return array{ok:bool, seen:int, added:int, removed:int}
 */
function repoIndexSyncInventory(PDO $db, array $config): array
{
    $repos = ($config['lister'])();
    if (!is_array($repos)) {
        return ['ok' => false, 'seen' => 0, 'added' => 0, 'removed' => 0];
    }

    $nowStr = $config['now']->format('Y-m-d H:i:s');
    $upsert = $db->prepare(
        'INSERT INTO github_repos (full_name, name, default_branch, visibility, archived, size_kb, pushed_at, topics, enumerated_at)
         VALUES (:full_name, :name, :default_branch, :visibility, :archived, :size_kb, :pushed_at, :topics, :enumerated_at)
         ON CONFLICT(full_name) DO UPDATE SET
             name = excluded.name,
             default_branch = excluded.default_branch,
             visibility = excluded.visibility,
             archived = excluded.archived,
             size_kb = excluded.size_kb,
             pushed_at = excluded.pushed_at,
             topics = excluded.topics,
             enumerated_at = excluded.enumerated_at'
    );

    $before = (int)$db->query('SELECT COUNT(*) FROM github_repos')->fetchColumn();
    $seen = [];

    $db->beginTransaction();
    try {
        foreach ($repos as $repo) {
            if (!is_array($repo) || ($repo['full_name'] ?? '') === '') {
                continue;
            }
            $fullName = (string)$repo['full_name'];
            $seen[$fullName] = true;
            // Token form ',a,b,' so one topic matches exactly via LIKE '%,x,%'.
            $topics = array_filter(array_map(
                static fn ($t): string => strtolower(trim((string)$t)),
                (array)($repo['topics'] ?? [])
            ));
            $upsert->execute([
                ':full_name'      => $fullName,
                ':name'           => (string)($repo['name'] ?? $fullName),
                ':default_branch' => isset($repo['default_branch']) ? (string)$repo['default_branch'] : null,
                ':visibility'     => isset($repo['visibility']) ? (string)$repo['visibility'] : null,
                ':archived'       => !empty($repo['archived']) ? 1 : 0,
                ':size_kb'        => (int)($repo['size'] ?? 0),
                ':pushed_at'      => isset($repo['pushed_at']) ? (string)$repo['pushed_at'] : null,
                ':topics'         => $topics === [] ? '' : ',' . implode(',', $topics) . ',',
                ':enumerated_at'  => $nowStr,
            ]);
        }

        // Remove repos no longer in the org — safe because a partial listing
        // never reaches this point (the lister returns null on any failure).
        $removed = 0;
        $stmt = $db->query('SELECT id, full_name FROM github_repos');
        $delete = $db->prepare('DELETE FROM github_repos WHERE id = ?');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            if (!isset($seen[$row['full_name']])) {
                $delete->execute([(int)$row['id']]);
                $removed++;
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    $after = (int)$db->query('SELECT COUNT(*) FROM github_repos')->fetchColumn();
    return ['ok' => true, 'seen' => count($seen), 'added' => max(0, $after - ($before - $removed)), 'removed' => $removed];
}

/**
 * Repos referenced by a course (courses.repository_url), as lowercased
 * owner/name values — one half of the content-indexing scope.
 *
 * @return list<string>
 */
function repoIndexCourseRepoNames(PDO $db): array
{
    $names = [];
    $stmt = $db->query("SELECT repository_url FROM courses WHERE repository_url IS NOT NULL AND repository_url != ''");
    while (($url = $stmt->fetchColumn()) !== false) {
        if (preg_match('#github\.com/([^/\s]+)/([^/\s?\#]+)#i', (string)$url, $m)) {
            $repo = (string)preg_replace('/\.git$/i', '', $m[2]);
            $names[strtolower($m[1] . '/' . $repo)] = true;
        }
    }
    return array_keys($names);
}

/**
 * Repos due for (re)indexing: in scope, never indexed or pushed since their
 * last index (pushed_at differs from the stored copy), never-indexed first.
 *
 * @param array<string,mixed> $config normalized config
 * @return list<array<string,mixed>>
 */
function repoIndexWorklist(PDO $db, array $config, int $limit, ?string $runStartedAt = null): array
{
    [$where, $params] = repoIndexWorklistWhere($config, $runStartedAt, repoIndexCourseRepoNames($db));
    $stmt = $db->prepare(
        "SELECT * FROM github_repos WHERE $where
         ORDER BY (indexed_at IS NULL) DESC, pushed_at DESC, id
         LIMIT " . max(1, $limit)
    );
    $stmt->execute($params);
    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = $row;
    }
    return $rows;
}

/**
 * Count of repos due for (re)indexing.
 *
 * @param array<string,mixed> $config normalized config
 */
function repoIndexWorklistCount(PDO $db, array $config, ?string $runStartedAt = null): int
{
    [$where, $params] = repoIndexWorklistWhere($config, $runStartedAt, repoIndexCourseRepoNames($db));
    $stmt = $db->prepare("SELECT COUNT(*) FROM github_repos WHERE $where");
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Shared worklist predicate. An explicit --repo bypasses the scope filter
 * (deliberate operator intent); otherwise 'course+topic' scope restricts
 * content indexing to course-attached or topic-tagged repos.
 *
 * @param array<string,mixed> $config      normalized config
 * @param list<string>        $courseRepos lowercased course-attached full_names
 * @return array{0:string, 1:array<string,mixed>}
 */
function repoIndexWorklistWhere(array $config, ?string $runStartedAt, array $courseRepos = []): array
{
    $params = [];
    $where = 'exclude_from_index = 0 AND archived = 0';

    if ($config['only_repo'] !== null) {
        $where .= ' AND full_name = :only';
        $params[':only'] = $config['only_repo'];
    } elseif ($config['scope'] === 'course+topic') {
        $scopeClauses = [];
        foreach ($courseRepos as $i => $name) {
            $key = ":scope$i";
            $scopeClauses[] = $key;
            $params[$key] = $name;
        }
        $inClause = $scopeClauses !== [] ? 'lower(full_name) IN (' . implode(', ', $scopeClauses) . ')' : null;
        $topicClause = null;
        if ($config['topic'] !== '') {
            $topicClause = 'topics LIKE :topic_token';
            $params[':topic_token'] = '%,' . $config['topic'] . ',%';
        }
        $scope = array_values(array_filter([$inClause, $topicClause]));
        // Nothing qualifies when no course references a repo and no topic is
        // configured — an empty worklist, not an accidental index-everything.
        $where .= ' AND (' . ($scope === [] ? '0' : implode(' OR ', $scope)) . ')';
    }

    if ($config['full']) {
        $params[':run_started'] = $runStartedAt ?? $config['now']->format('Y-m-d H:i:s');
        $where .= ' AND (indexed_at IS NULL OR indexed_at < :run_started)';
    } else {
        $where .= ' AND (indexed_pushed_at IS NULL OR pushed_at IS NOT indexed_pushed_at)';
    }
    return [$where, $params];
}

/**
 * Resolve a link target against the set of paths in the repo. Pure —
 * no database. Absolute URLs (any scheme/host) are external on this plane;
 * root-relative and document-relative paths resolve against the repo tree
 * with IIS semantics (case-insensitive, default documents) because that is
 * how the published artifact is actually served.
 *
 * @param array<string,string> $pathSetLower lowercased path => canonical path
 * @return array{is_external:int, is_broken:?int}
 */
function repoIndexResolveTarget(string $target, string $fromPath, array $pathSetLower): array
{
    $external = ['is_external' => 1, 'is_broken' => null];

    $t = contentIndexNormalizeTarget($target);
    $queryPos = strpos($t, '?');
    if ($queryPos !== false) {
        $t = substr($t, 0, $queryPos);
    }
    $t = rawurldecode($t);

    if ($t === '') {
        return ['is_external' => 0, 'is_broken' => 0]; // query/fragment-only self reference
    }
    if (preg_match('#^(?:[a-zA-Z][a-zA-Z0-9+.-]*:)?//#', $t) || preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $t)) {
        return $external; // absolute URL or non-http scheme — another plane's problem
    }

    if (str_starts_with($t, '/')) {
        $candidate = contentIndexCollapsePath(ltrim($t, '/'));
    } else {
        $dir = str_contains($fromPath, '/') ? substr($fromPath, 0, (int)strrpos($fromPath, '/')) : '';
        $candidate = contentIndexCollapsePath(($dir === '' ? '' : $dir . '/') . $t);
    }
    if ($candidate === null) {
        return $external; // .. escaped the repo root
    }

    $isDirTarget = $candidate === '' || str_ends_with($candidate, '/');
    $rel = trim($candidate, '/');
    $candidates = [];
    if (!$isDirTarget && $rel !== '') {
        $candidates[] = $rel;
    }
    foreach (CONTENT_INDEX_DEFAULT_DOCS as $doc) {
        $candidates[] = $rel === '' ? $doc : $rel . '/' . $doc;
    }
    foreach ($candidates as $c) {
        if (isset($pathSetLower[strtolower($c)])) {
            return ['is_external' => 0, 'is_broken' => 0];
        }
    }
    return ['is_external' => 0, 'is_broken' => 1];
}

/**
 * Index one repo from one zipball: read candidate entries in memory, store
 * content + links, prune files that left the repo, advance the cursor.
 * One committed transaction — the repo is the resume unit.
 *
 * @param array<string,mixed> $repo   github_repos row
 * @param array<string,mixed> $config normalized config
 * @return array{status:string, files:int, links:int, error:?string}
 */
function repoIndexIndexRepo(PDO $db, array $repo, array $config, ?int $runId = null): array
{
    $result = ['status' => 'failed', 'files' => 0, 'links' => 0, 'error' => null];
    $nowStr = $config['now']->format('Y-m-d H:i:s');
    $repoId = (int)$repo['id'];
    $fullName = (string)$repo['full_name'];
    $slash = strpos($fullName, '/');
    $owner = $slash === false ? $fullName : substr($fullName, 0, $slash);
    $name = $slash === false ? $fullName : substr($fullName, $slash + 1);

    $recordFailure = static function (PDO $db, int $repoId, array $repo, string $error, string $nowStr): void {
        // Advance the cursor so a permanently-broken repo is not retried
        // every invocation; the next push retries it naturally. The error
        // stays visible on the inventory row.
        $db->prepare('UPDATE github_repos SET index_error = ?, indexed_pushed_at = ?, indexed_at = ? WHERE id = ?')
           ->execute([$error, $repo['pushed_at'], $nowStr, $repoId]);
    };

    $zipPath = tempnam(sys_get_temp_dir(), 'repo-index-');
    if ($zipPath === false) {
        $result['error'] = 'could not create temp file';
        return $result;
    }

    try {
        if (!($config['fetcher'])($owner, $name, $zipPath)) {
            $result['error'] = 'zipball download failed';
            $recordFailure($db, $repoId, $repo, $result['error'], $nowStr);
            return $result;
        }
        $zipSize = (int)@filesize($zipPath);
        if ($zipSize > $config['max_zip_bytes']) {
            $result['error'] = sprintf('zipball too large (%d bytes > %d cap)', $zipSize, $config['max_zip_bytes']);
            $recordFailure($db, $repoId, $repo, $result['error'], $nowStr);
            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            $result['error'] = 'zipball unreadable';
            $recordFailure($db, $repoId, $repo, $result['error'], $nowStr);
            return $result;
        }

        // Zip entries are prefixed "{owner}-{repo}-{shortsha}/"; the suffix is
        // the ref that was actually archived.
        $prefix = '';
        $indexedRef = null;
        if ($zip->numFiles > 0) {
            $first = (string)$zip->getNameIndex(0);
            $slashPos = strpos($first, '/');
            if ($slashPos !== false) {
                $prefix = substr($first, 0, $slashPos + 1);
                $marker = $owner . '-' . $name . '-';
                $bare = rtrim($prefix, '/');
                if (str_starts_with($bare, $marker)) {
                    $indexedRef = substr($bare, strlen($marker));
                }
            }
        }

        // First pass: every file path (for link resolution), and the
        // candidate entries worth indexing.
        $pathSetLower = [];
        $candidates = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entryName = (string)$zip->getNameIndex($i);
            if ($prefix !== '' && str_starts_with($entryName, $prefix)) {
                $path = substr($entryName, strlen($prefix));
            } else {
                $path = $entryName;
            }
            if ($path === '' || str_ends_with($path, '/')) {
                continue;
            }
            $pathSetLower[strtolower($path)] = $path;

            $stat = $zip->statIndex($i);
            $size = is_array($stat) ? (int)$stat['size'] : 0;
            $dot = strrpos($path, '.');
            $ext = $dot === false ? '' : strtolower(substr($path, $dot));
            if ($size <= $config['max_size'] && in_array($ext, $config['extensions'], true)) {
                $candidates[] = ['index' => $i, 'path' => $path, 'extension' => $ext, 'size' => $size];
            }
        }

        $db->beginTransaction();
        try {
            // Existing rows: prune files that left the repo, skip unchanged ones.
            $existing = [];
            $stmt = $db->prepare('SELECT id, path, content_hash FROM repo_files WHERE repo_id = ?');
            $stmt->execute([$repoId]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $existing[$row['path']] = ['id' => (int)$row['id'], 'hash' => (string)$row['content_hash']];
            }
            $candidatePaths = array_column($candidates, 'path');
            $keep = array_flip($candidatePaths);
            $deleteFile = $db->prepare('DELETE FROM repo_files WHERE id = ?');
            foreach ($existing as $path => $info) {
                if (!isset($keep[$path])) {
                    $deleteFile->execute([$info['id']]);
                    unset($existing[$path]);
                }
            }

            $upsertFile = $db->prepare(
                'INSERT INTO repo_files (repo_id, path, name, extension, size_bytes, content, content_hash, encoding, indexed_at)
                 VALUES (:repo_id, :path, :name, :extension, :size_bytes, :content, :hash, :encoding, :indexed_at)
                 ON CONFLICT(repo_id, path) DO UPDATE SET
                     name = excluded.name,
                     extension = excluded.extension,
                     size_bytes = excluded.size_bytes,
                     content = excluded.content,
                     content_hash = excluded.content_hash,
                     encoding = excluded.encoding,
                     indexed_at = excluded.indexed_at'
            );
            $deleteLinks = $db->prepare('DELETE FROM repo_links WHERE repo_file_id = ?');
            $insertLink = $db->prepare(
                'INSERT INTO repo_links (repo_id, repo_file_id, path, raw_target, normalized_target, link_type, context, is_external, is_broken, byte_offset, line_number, extracted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $fileIdByPath = $db->prepare('SELECT id FROM repo_files WHERE repo_id = ? AND path = ?');

            foreach ($candidates as $candidate) {
                $raw = $zip->getFromIndex($candidate['index']);
                if ($raw === false) {
                    continue;
                }
                $classified = contentIndexClassifyBytes($raw);
                if (isset($existing[$candidate['path']]) && $existing[$candidate['path']]['hash'] === $classified['hash'] && !$config['full']) {
                    continue; // byte-identical since last index
                }

                $isBinary = $classified['status'] === 'binary';
                $isHtmlFamily = in_array($candidate['extension'], ['.html', '.htm', '.xml'], true);
                $extractError = null;
                $links = $isBinary ? [] : contentIndexExtractLinks($raw, $candidate['extension'], $extractError);
                if (count($links) > CONTENT_INDEX_MAX_LINKS_PER_FILE) {
                    $links = array_slice($links, 0, CONTENT_INDEX_MAX_LINKS_PER_FILE);
                }
                $storeContent = !$isBinary
                    && !($candidate['extension'] === '.js' && $config['js_mode'] === 'links_only');
                $content = $storeContent ? $classified['text'] : '';

                $baseName = str_contains($candidate['path'], '/')
                    ? substr($candidate['path'], (int)strrpos($candidate['path'], '/') + 1)
                    : $candidate['path'];
                $upsertFile->execute([
                    ':repo_id' => $repoId, ':path' => $candidate['path'], ':name' => $baseName,
                    ':extension' => $candidate['extension'], ':size_bytes' => strlen($raw),
                    ':content' => $content, ':hash' => $classified['hash'],
                    ':encoding' => $isBinary ? 'binary' : $classified['encoding'],
                    ':indexed_at' => $nowStr,
                ]);
                $fileIdByPath->execute([$repoId, $candidate['path']]);
                $repoFileId = (int)$fileIdByPath->fetchColumn();

                $deleteLinks->execute([$repoFileId]);
                foreach ($links as $link) {
                    if (contentIndexShouldSkipTarget($link['raw_target'])) {
                        continue;
                    }
                    $decoded = $isHtmlFamily
                        ? html_entity_decode($link['raw_target'], ENT_QUOTES | ENT_HTML5)
                        : $link['raw_target'];
                    $normalized = contentIndexNormalizeTarget($decoded);
                    $resolved = repoIndexResolveTarget($normalized, $candidate['path'], $pathSetLower);
                    // JS/JSON string literals are hints, not authored
                    // assertions: unresolved ones are unverifiable (NULL),
                    // never broken — same semantics as the filesystem plane.
                    if ($resolved['is_broken'] === 1 && $link['context'] === 'js.string') {
                        $resolved['is_broken'] = null;
                    }
                    $insertLink->execute([
                        $repoId, $repoFileId, $candidate['path'],
                        $link['raw_target'], $normalized, $link['link_type'], $link['context'],
                        $resolved['is_external'], $resolved['is_broken'],
                        $link['byte_offset'], $link['line_number'], $nowStr,
                    ]);
                    $result['links']++;
                }
                $result['files']++;
            }

            // Re-verify every retained internal link against the CURRENT path
            // set: files added or removed by this index can flip resolution
            // for links living in byte-identical files the hash-skip left
            // untouched above.
            $reverify = $db->prepare('SELECT id, path, context, normalized_target, is_broken FROM repo_links WHERE repo_id = ? AND is_external = 0');
            $reverify->execute([$repoId]);
            $flip = $db->prepare('UPDATE repo_links SET is_broken = ? WHERE id = ?');
            while ($linkRow = $reverify->fetch(PDO::FETCH_ASSOC)) {
                $res = repoIndexResolveTarget((string)$linkRow['normalized_target'], (string)$linkRow['path'], $pathSetLower);
                if ($res['is_broken'] === 1 && $linkRow['context'] === 'js.string') {
                    $res['is_broken'] = null; // hints stay unverifiable on re-check too
                }
                if ($res['is_external'] === 0 && (int)$linkRow['is_broken'] !== (int)$res['is_broken']) {
                    $flip->execute([$res['is_broken'], (int)$linkRow['id']]);
                }
            }

            $db->prepare(
                'UPDATE github_repos SET indexed_ref = ?, indexed_pushed_at = ?, indexed_at = ?, index_error = NULL WHERE id = ?'
            )->execute([$indexedRef, $repo['pushed_at'], $nowStr, $repoId]);

            $db->commit();
            $result['status'] = 'indexed';
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            $result['error'] = $e->getMessage();
            $recordFailure($db, $repoId, $repo, 'index error: ' . $e->getMessage(), $nowStr);
        } finally {
            $zip->close();
        }
    } finally {
        @unlink($zipPath);
    }

    return $result;
}

/**
 * Run one budgeted indexing invocation: refresh the inventory when due,
 * then index worklist repos until the batch/time budget runs out.
 *
 * @param array<string,mixed> $config raw config (see repoIndexNormalizeConfig)
 * @return array<string,mixed>
 */
function repoIndexRunOnce(PDO $db, array $config): array
{
    $config = repoIndexNormalizeConfig($config);
    $nowStr = $config['now']->format('Y-m-d H:i:s');

    $inventoryCount = (int)$db->query('SELECT COUNT(*) FROM github_repos')->fetchColumn();
    $newestEnumeration = $db->query('SELECT MAX(enumerated_at) FROM github_repos')->fetchColumn();
    $enumerationDue = $config['enumerate']
        || $inventoryCount === 0
        || $newestEnumeration === null
        || $newestEnumeration === false
        || (string)$newestEnumeration < $config['now']->modify('-' . $config['enumerate_hours'] . ' hours')->format('Y-m-d H:i:s');

    if ($config['dry_run']) {
        $remaining = $inventoryCount > 0 ? repoIndexWorklistCount($db, $config, $nowStr) : 0;
        return [
            'action'  => 'dry_run',
            'message' => sprintf(
                '%d repo(s) in inventory%s; %d due for indexing (no changes written).',
                $inventoryCount,
                $enumerationDue ? ' (enumeration due)' : '',
                $remaining
            ),
        ];
    }

    $db->prepare('INSERT INTO repo_index_runs (run_type, started_at, status) VALUES (?, ?, ?)')
       ->execute([$config['full'] ? 'full' : 'incremental', $nowStr, 'running']);
    $runId = (int)$db->lastInsertId();

    $stats = ['enumerated' => 0, 'indexed' => 0, 'failed' => 0, 'files' => 0, 'links' => 0];
    $errorNote = null;

    if ($enumerationDue) {
        $sync = repoIndexSyncInventory($db, $config);
        if ($sync['ok']) {
            $stats['enumerated'] = $sync['seen'];
            if ($config['logger'] !== null && ($sync['removed'] > 0 || $sync['added'] > 0)) {
                ($config['logger'])(sprintf("  inventory: %d repo(s), +%d new, -%d removed\n", $sync['seen'], $sync['added'], $sync['removed']));
            }
        } else {
            $errorNote = 'enumeration failed; using existing inventory';
            if ($config['logger'] !== null) {
                ($config['logger'])("  WARNING: org enumeration failed; continuing with the existing inventory\n");
            }
        }
    }

    $deadline = microtime(true) + $config['max_seconds'];
    $attempted = [];

    while (count($attempted) < $config['batch'] && microtime(true) < $deadline) {
        $chunk = repoIndexWorklist($db, $config, $config['batch'] + count($attempted), $nowStr);
        $chunk = array_values(array_filter($chunk, static fn (array $r): bool => !isset($attempted[$r['id']])));
        if ($chunk === []) {
            break;
        }
        foreach ($chunk as $repo) {
            if (count($attempted) >= $config['batch'] || microtime(true) >= $deadline) {
                break;
            }
            $attempted[$repo['id']] = true;
            $r = repoIndexIndexRepo($db, $repo, $config, $runId);
            if ($r['status'] === 'indexed') {
                $stats['indexed']++;
            } else {
                $stats['failed']++;
            }
            $stats['files'] += $r['files'];
            $stats['links'] += $r['links'];
            if ($config['logger'] !== null) {
                ($config['logger'])(sprintf(
                    "  %s: %s (%d files, %d links)%s\n",
                    $r['status'],
                    $repo['full_name'],
                    $r['files'],
                    $r['links'],
                    $r['error'] !== null ? ' — ' . $r['error'] : ''
                ));
            }
        }
    }

    $remaining = repoIndexWorklistCount($db, $config, $nowStr);
    $db->prepare(
        "UPDATE repo_index_runs
         SET completed_at = ?, status = 'completed', repos_enumerated = ?, repos_indexed = ?, repos_failed = ?,
             files_indexed = ?, links_extracted = ?, worklist_remaining = ?, error_message = ?
         WHERE id = ?"
    )->execute([
        date('Y-m-d H:i:s'), $stats['enumerated'], $stats['indexed'], $stats['failed'],
        $stats['files'], $stats['links'], $remaining, $errorNote, $runId,
    ]);

    return [
        'action'    => 'completed',
        'run_id'    => $runId,
        'stats'     => $stats,
        'remaining' => $remaining,
        'message'   => $remaining > 0
            ? sprintf('Budget reached; %d repo(s) remaining for the next invocation.', $remaining)
            : null,
    ];
}
