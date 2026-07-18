<?php

/**
 * Content Inventory Service
 *
 * Duplicate detection and shared formatting for the content-inventory sub-app.
 *
 * Duplicates are keyed by (source, name, size_bytes): two files that share a
 * filename AND an exact byte size are treated as identical content. The inventory
 * stores no content hash, so name+size is the strongest signal available — and it
 * is reliable for the boilerplate that dominates the /Learning tree (Adobe Captivate
 * and reveal.js output: captivate.css, img_trans.gif, slides.min.js, bootstrapper.min.js,
 * ...), each of which is copied verbatim into every published course folder.
 *
 * "Wasted" space for a group of N identical copies is (N - 1) * size_bytes — the
 * bytes reclaimable if all but one copy were removed.
 */

if (!function_exists('formatSizeHuman')) {
    /**
     * Format a byte count as a human-readable size (e.g., "1.5 MB").
     */
    function formatSizeHuman(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 1) . ' GB';
        }
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }
}

/**
 * Sortable column-header link for content-inventory tables. First click sorts by
 * the column in its natural direction (names A→Z, numeric/date columns
 * biggest/newest first), clicking the active column reverses it, and the active
 * column shows a direction chevron. Carries the rest of the current query string
 * and jumps back to the table via the anchor fragment.
 *
 * @param string $label      visible column label
 * @param string $col        sort key this header selects
 * @param string $current    currently active sort key
 * @param string $currentDir currently active direction ('asc' | 'desc')
 * @param string $sortParam  GET parameter carrying the sort key
 * @param string $dirParam   GET parameter carrying the direction
 * @param string $anchor     id of the table's card, for the jump-back fragment
 * @param string $naturalDir direction a first click on this column uses
 */
function contentSortHeaderLink(
    string $label,
    string $col,
    string $current,
    string $currentDir,
    string $sortParam,
    string $dirParam,
    string $anchor,
    string $naturalDir = 'asc'
): string {
    $params = $_GET;
    $params[$sortParam] = $col;
    $params[$dirParam] = $current === $col
        ? ($currentDir === 'asc' ? 'desc' : 'asc')
        : $naturalDir;
    $icon = '';
    if ($current === $col) {
        $icon = $currentDir === 'asc'
            ? ' <i class="bi bi-chevron-up small" aria-hidden="true"></i>'
            : ' <i class="bi bi-chevron-down small" aria-hidden="true"></i>';
    }
    return '<a href="?' . htmlspecialchars(http_build_query($params)) . '#' . htmlspecialchars($anchor) . '" class="text-decoration-none text-reset">'
        . htmlspecialchars($label) . $icon . '</a>';
}

if (!function_exists('fileToUrl')) {
    /**
     * Convert a stored full filesystem path to its public/live URL by swapping the
     * scan-root prefix for the source's base URL. Returns '#' when the path does not
     * sit under the scan root (e.g., scan root not configured in dev).
     */
    function fileToUrl(string $fullPath, string $scanRoot, string $baseUrl): string
    {
        $normalized = str_replace('\\', '/', $fullPath);
        $normalizedRoot = rtrim(str_replace('\\', '/', $scanRoot), '/') . '/';
        if ($scanRoot !== '' && stripos($normalized, $normalizedRoot) === 0) {
            $relative = substr($normalized, strlen($normalizedRoot));
            return rtrim($baseUrl, '/') . '/' . $relative;
        }
        return '#';
    }
}

/**
 * Convert a stored full directory path to a forward-slash relative path that begins at the
 * root folder, e.g. ("E:\\..\\Learning\\fin\\courses\\excel", "fin") => "fin/courses/excel".
 * Matches on the exact root-folder path segment, so a sibling like "finance" can't confuse it.
 */
function directoryToRelPath(string $directory, string $rootFolder): string
{
    $segments = explode('/', str_replace('\\', '/', $directory));
    // Prefer the exact-cased segment: the scan root's own path can contain a
    // same-named segment in different casing (e.g. "...\Learning" holding a
    // "learning" root folder), and the DB's root_folder casing comes from the same
    // filesystem walk as the directory string. Fall back to the first
    // case-insensitive match, keeping the directory's own casing in the result.
    $idx = array_search($rootFolder, $segments, true);
    if ($idx === false) {
        foreach ($segments as $i => $seg) {
            if (strcasecmp($seg, $rootFolder) === 0) {
                $idx = $i;
                break;
            }
        }
    }
    if ($idx === false) {
        return $rootFolder;
    }
    return implode('/', array_slice($segments, (int) $idx));
}

/**
 * Recursive folder listing for the content inventory. Given a forward-slash relative path
 * (e.g. "fin/courses/excel") it returns that folder's IMMEDIATE subfolders (each sized over
 * its whole subtree) and only the files that live DIRECTLY in it — never descendant files
 * merged into one flat list. Returns null when the folder has no files (does not exist).
 *
 * Sort options (each whitelisted; anything else falls back to the default,
 * size/biggest-first):
 *   subdir_sort: 'size' | 'name' | 'files',  subdir_dir: 'asc' | 'desc'
 *   file_sort:   'size' | 'name' | 'modified',  file_dir: 'asc' | 'desc'
 * When only a sort key is given, 'name' defaults ascending and the numeric/date
 * keys descending. Non-size file sorts still return at most 200 rows — the first
 * 200 in that order, not the 200 largest.
 *
 * @param PDO    $db
 * @param string $relPath forward-slash path beginning at the root folder
 * @param string $source  optional content source ('' = any)
 * @param array{subdir_sort?: string, subdir_dir?: string, file_sort?: string, file_dir?: string} $opts
 * @return array{
 *     rel_path: string, root_folder: string, segments: list<string>, current_dir: string,
 *     sep: string, subdirs: list<array{name: string, file_count: int, total_size_bytes: int}>,
 *     direct_files: list<array<string,mixed>>, direct_total: int, total_files: int, total_bytes: int
 * }|null
 */
function folderListing(PDO $db, string $relPath, string $source = '', array $opts = []): ?array
{
    $relPath = trim(str_replace('\\', '/', $relPath), '/');
    if ($relPath === '') {
        return null;
    }
    // A stored link can carry stale leading segments from an older scan layout
    // (e.g. "Learning/learning/x" written when the scan root sat one level higher):
    // drop leading segments until the path resolves.
    $segments = explode('/', $relPath);
    while ($segments !== []) {
        $listing = folderListingResolve($db, $segments, $source, $opts);
        if ($listing !== null) {
            return $listing;
        }
        array_shift($segments);
    }
    return null;
}

/**
 * Resolve one candidate segment list against the DB. See folderListing() for the
 * returned shape.
 *
 * @param PDO          $db
 * @param list<string> $segments non-empty; first segment is the root folder
 * @param string       $source   optional content source ('' = any)
 * @param array{subdir_sort?: string, subdir_dir?: string, file_sort?: string, file_dir?: string} $opts see folderListing()
 * @return array<string,mixed>|null
 */
function folderListingResolve(PDO $db, array $segments, string $source, array $opts = []): ?array
{
    // Whitelisted sort clauses (the strings are interpolated into SQL, so only
    // these exact values may pass). Secondary name key keeps equal rows stable.
    $subSort = in_array($opts['subdir_sort'] ?? '', ['name', 'files', 'size'], true) ? $opts['subdir_sort'] : 'size';
    $subDir  = strtoupper(in_array($opts['subdir_dir'] ?? '', ['asc', 'desc'], true) ? $opts['subdir_dir'] : ($subSort === 'name' ? 'asc' : 'desc'));
    $subdirOrderBy = match ($subSort) {
        'name'  => "subfolder COLLATE NOCASE $subDir",
        'files' => "file_count $subDir, subfolder COLLATE NOCASE ASC",
        default => "total_size_bytes $subDir, subfolder COLLATE NOCASE ASC",
    };
    $fileSort = in_array($opts['file_sort'] ?? '', ['name', 'modified', 'size'], true) ? $opts['file_sort'] : 'size';
    $fileDir  = strtoupper(in_array($opts['file_dir'] ?? '', ['asc', 'desc'], true) ? $opts['file_dir'] : ($fileSort === 'name' ? 'asc' : 'desc'));
    $fileOrderBy = match ($fileSort) {
        'name'     => "name COLLATE NOCASE $fileDir",
        'modified' => "modified_at $fileDir, name COLLATE NOCASE ASC",
        default    => "size_bytes $fileDir, name COLLATE NOCASE ASC",
    };

    $rootFolder = $segments[0];
    $sourceCond = $source !== '' ? ' AND source = :source' : '';

    // Sample a directory to derive the full native path + canonical casing. The underlying
    // filesystem is case-insensitive, so match the root folder case-insensitively and adopt the
    // DB's casing for the (indexed) exact-match queries below.
    $sampleStmt = $db->prepare("SELECT root_folder, directory FROM files WHERE lower(root_folder) = :rootl$sourceCond LIMIT 1");
    $sampleStmt->bindValue(':rootl', strtolower($rootFolder));
    if ($source !== '') {
        $sampleStmt->bindValue(':source', $source);
    }
    $sampleStmt->execute();
    $sampleRow = $sampleStmt->fetch();
    if ($sampleRow === false) {
        return null;
    }
    $rootFolder = (string) $sampleRow['root_folder'];
    $sample = (string) $sampleRow['directory'];

    $sep = str_contains($sample, '\\') ? '\\' : '/';
    $deeper = array_slice($segments, 1);

    // Candidate cut points: whole-segment occurrences of the root folder in the sample
    // directory, shallowest first. Exact casing is tried first — $rootFolder was just
    // adopted from the DB row, whose casing comes from the same filesystem walk as the
    // directory string — because a case-insensitive cut can land on a scan-root segment
    // that shares the name (e.g. "...\Learning" holding a "learning" root folder).
    // Case-insensitive occurrences are the legacy fallback for rows whose casing drifted.
    $marker = $sep . $rootFolder;
    $markerLen = strlen($marker);
    $positions = [];
    foreach (['strpos', 'stripos'] as $find) {
        $offset = 0;
        while (($pos = $find($sample, $marker, $offset)) !== false) {
            $end = $pos + $markerLen;
            // Whole path segment only: the match must end at a separator or the string end.
            if ($end === strlen($sample) || $sample[$end] === $sep) {
                $positions[] = $pos;
            }
            $offset = $pos + 1;
        }
        if ($positions !== []) {
            break;
        }
    }

    // Validate each candidate against the DB (case-insensitively, so a
    // legacy_content_folder typed with different casing still resolves); the first
    // whose directory exists wins, and its DB row supplies the canonical casing.
    $canonStmt = $db->prepare(
        "SELECT directory FROM files
         WHERE root_folder = :root AND (lower(directory) = :curl OR lower(substr(directory, 1, :plen)) = :curwsl)$sourceCond
         LIMIT 1"
    );
    $currentDir = null;
    $rootSegPos = 0;
    foreach ($positions as $pos) {
        $tryDir = substr($sample, 0, $pos + $markerLen) . ($deeper !== [] ? $sep . implode($sep, $deeper) : '');
        $tryWithSep = $tryDir . $sep;
        $canonStmt->bindValue(':root', $rootFolder);
        $canonStmt->bindValue(':curl', strtolower($tryDir));
        $canonStmt->bindValue(':plen', strlen($tryWithSep), PDO::PARAM_INT);
        $canonStmt->bindValue(':curwsl', strtolower($tryWithSep));
        if ($source !== '') {
            $canonStmt->bindValue(':source', $source);
        }
        $canonStmt->execute();
        $canon = $canonStmt->fetchColumn();
        if ($canon !== false) {
            $currentDir = substr((string) $canon, 0, strlen($tryDir));
            $rootSegPos = $pos + strlen($sep);
            break;
        }
    }
    if ($currentDir === null) {
        return null;
    }
    $curWithSep = $currentDir . $sep;
    $plen = strlen($curWithSep);

    // Re-derive the relative path/segments from the canonical directory so breadcrumbs and
    // links show the real DB casing — and never a stale inbound prefix — regardless of what
    // the inbound path looked like.
    $relPath = str_replace($sep, '/', substr($currentDir, $rootSegPos));
    $segments = explode('/', $relPath);

    // Totals for this folder AND everything below it.
    $totalsStmt = $db->prepare(
        "SELECT COUNT(*) AS files, COALESCE(SUM(size_bytes), 0) AS bytes
         FROM files
         WHERE root_folder = :root AND (directory = :cur OR substr(directory, 1, :plen) = :curws)$sourceCond"
    );
    $totalsStmt->bindValue(':root', $rootFolder);
    $totalsStmt->bindValue(':cur', $currentDir);
    $totalsStmt->bindValue(':plen', $plen, PDO::PARAM_INT);
    $totalsStmt->bindValue(':curws', $curWithSep);
    if ($source !== '') {
        $totalsStmt->bindValue(':source', $source);
    }
    $totalsStmt->execute();
    $totals = $totalsStmt->fetch();
    if ((int) $totals['files'] === 0) {
        return null;
    }

    // Immediate subfolders — the first path segment below currentDir, summed over the subtree.
    // substr-prefix equality (not LIKE) so '_' in folder names isn't treated as a wildcard.
    // NB: alias must NOT be "name" — that collides with the files.name column and SQLite would
    // GROUP BY the filename instead of the subfolder.
    $subStmt = $db->prepare(
        "SELECT
            CASE
                WHEN instr(substr(directory, :start), :sepc) > 0
                THEN substr(directory, :start, instr(substr(directory, :start), :sepc) - 1)
                ELSE substr(directory, :start)
            END AS subfolder,
            COUNT(*) AS file_count,
            SUM(size_bytes) AS total_size_bytes
         FROM files
         WHERE root_folder = :root AND substr(directory, 1, :plen) = :curws$sourceCond
         GROUP BY subfolder
         HAVING subfolder != ''
         ORDER BY $subdirOrderBy"
    );
    $subStmt->bindValue(':start', $plen + 1, PDO::PARAM_INT);
    $subStmt->bindValue(':sepc', $sep);
    $subStmt->bindValue(':root', $rootFolder);
    $subStmt->bindValue(':plen', $plen, PDO::PARAM_INT);
    $subStmt->bindValue(':curws', $curWithSep);
    if ($source !== '') {
        $subStmt->bindValue(':source', $source);
    }
    $subStmt->execute();
    $subdirs = array_map(static fn (array $row): array => [
        'name' => (string) $row['subfolder'],
        'file_count' => (int) $row['file_count'],
        'total_size_bytes' => (int) $row['total_size_bytes'],
    ], $subStmt->fetchAll());

    // Files that live DIRECTLY in this folder (biggest first by default).
    $filesStmt = $db->prepare(
        "SELECT * FROM files
         WHERE root_folder = :root AND directory = :cur$sourceCond
         ORDER BY $fileOrderBy
         LIMIT 200"
    );
    $filesStmt->bindValue(':root', $rootFolder);
    $filesStmt->bindValue(':cur', $currentDir);
    if ($source !== '') {
        $filesStmt->bindValue(':source', $source);
    }
    $filesStmt->execute();
    $directFiles = $filesStmt->fetchAll();

    // True count of files directly in this folder (the list above is capped at 200).
    $directCountStmt = $db->prepare("SELECT COUNT(*) FROM files WHERE root_folder = :root AND directory = :cur$sourceCond");
    $directCountStmt->bindValue(':root', $rootFolder);
    $directCountStmt->bindValue(':cur', $currentDir);
    if ($source !== '') {
        $directCountStmt->bindValue(':source', $source);
    }
    $directCountStmt->execute();
    $directTotal = (int) $directCountStmt->fetchColumn();

    return [
        'rel_path' => $relPath,
        'root_folder' => $rootFolder,
        'segments' => $segments,
        'current_dir' => $currentDir,
        'sep' => $sep,
        'subdirs' => $subdirs,
        'direct_files' => $directFiles,
        'direct_total' => $directTotal,
        'total_files' => (int) $totals['files'],
        'total_bytes' => (int) $totals['bytes'],
    ];
}

/**
 * Stable map key for a duplicate group, used by duplicateCountsForFiles() and its
 * callers to look up a file's copy count without re-deriving the composite key.
 */
function duplicateGroupKey(string $name, int $sizeBytes, string $source): string
{
    return $name . "\0" . $sizeBytes . "\0" . $source;
}

/**
 * Find groups of duplicate files (identical source + name + size_bytes), ordered so
 * the biggest space wins surface first.
 *
 * @param PDO                 $db
 * @param array<string,mixed> $opts {
 *     source?: string,       // restrict to one content source ('' = all sources)
 *     root_folder?: string,  // restrict the duplicate scope to within one root folder
 *     extension?: string,    // restrict to one extension (e.g., '.css')
 *     min_copies?: int,      // minimum copies to qualify as a duplicate group (default 2)
 *     sort?: string,         // 'wasted_desc' (default) | 'copies_desc' | 'size_desc' | 'name_asc'
 *     limit?: int,           // page size (default 50)
 *     offset?: int           // page offset (default 0)
 * }
 * @return array{
 *     groups: list<array<string,mixed>>,
 *     total_groups: int,
 *     total_wasted_bytes: int
 * }
 */
function findDuplicateGroups(PDO $db, array $opts = []): array
{
    $source     = trim((string)($opts['source'] ?? ''));
    $rootFolder = trim((string)($opts['root_folder'] ?? ''));
    $extension  = trim((string)($opts['extension'] ?? ''));
    $minCopies  = max(2, (int)($opts['min_copies'] ?? 2));
    $sort       = (string)($opts['sort'] ?? 'wasted_desc');
    $limit      = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 50;
    $offset     = max(0, (int)($opts['offset'] ?? 0));

    $where  = [];
    $params = [];
    // Exclude already-trashed copies (queue_status='completed'). Trashed rows linger in the
    // table until purge (~30 days) but no longer occupy the live tree, so counting them would
    // overstate copies and reclaimable space. Flagged-but-not-yet-trashed copies (pending/
    // approved) still exist on disk and are kept.
    $where[] = "(queue_status IS NULL OR queue_status != 'completed')";
    if ($source !== '') {
        $where[] = 'source = :source';
        $params[':source'] = $source;
    }
    if ($rootFolder !== '') {
        $where[] = 'root_folder = :folder';
        $params[':folder'] = $rootFolder;
    }
    if ($extension !== '') {
        $where[] = 'extension = :ext';
        $params[':ext'] = $extension;
    }
    $whereSql = 'WHERE ' . implode(' AND ', $where); // $where always holds the live-only clause

    $orderBy = match ($sort) {
        'copies_desc' => 'copies DESC, wasted_bytes DESC',
        'size_desc'   => 'size_bytes DESC, copies DESC',
        'name_asc'    => 'name ASC, size_bytes DESC',
        default       => 'wasted_bytes DESC, copies DESC',
    };

    // Totals across the whole filtered set (independent of the current page).
    $totalsStmt = $db->prepare(
        "SELECT COUNT(*) AS total_groups, COALESCE(SUM(wasted), 0) AS total_wasted
         FROM (
             SELECT (COUNT(*) - 1) * size_bytes AS wasted
             FROM files
             $whereSql
             GROUP BY source, name, size_bytes
             HAVING COUNT(*) >= :min_copies
         )"
    );
    foreach ($params as $k => $v) {
        $totalsStmt->bindValue($k, $v);
    }
    $totalsStmt->bindValue(':min_copies', $minCopies, PDO::PARAM_INT);
    $totalsStmt->execute();
    $totals = $totalsStmt->fetch() ?: ['total_groups' => 0, 'total_wasted' => 0];

    $stmt = $db->prepare(
        "SELECT
            source,
            name,
            MIN(extension) AS extension,
            size_bytes,
            COUNT(*) AS copies,
            COUNT(DISTINCT directory) AS folder_count,
            (COUNT(*) - 1) * size_bytes AS wasted_bytes,
            COUNT(*) * size_bytes AS total_bytes
         FROM files
         $whereSql
         GROUP BY source, name, size_bytes
         HAVING COUNT(*) >= :min_copies
         ORDER BY $orderBy
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':min_copies', $minCopies, PDO::PARAM_INT);
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    return [
        'groups'             => $stmt->fetchAll(),
        'total_groups'       => (int)($totals['total_groups'] ?? 0),
        'total_wasted_bytes' => (int)($totals['total_wasted'] ?? 0),
    ];
}

/**
 * Given a page of file rows, return a map of duplicate-group key => copy count for
 * those rows that have more than one copy. Rows with a single copy are omitted, so a
 * caller can treat "absent from the map" as "unique" (no badge).
 *
 * Copy counts are global within each file's own source (a file's badge reflects how
 * many copies of it exist across the whole inventory, not just the current view).
 *
 * @param PDO                                 $db
 * @param list<array<string,mixed>>           $files Rows with at least name, size_bytes, source
 * @return array<string,int>                  duplicateGroupKey() => copies (>= 2)
 */
function duplicateCountsForFiles(PDO $db, array $files): array
{
    if ($files === []) {
        return [];
    }

    // Collect the distinct filenames on this page; the GROUP BY narrows to exact
    // (source, name, size_bytes) matches, so filtering on name alone is sufficient.
    $names = [];
    foreach ($files as $f) {
        $n = (string)($f['name'] ?? '');
        if ($n !== '') {
            $names[$n] = true;
        }
    }
    if ($names === []) {
        return [];
    }
    $names = array_keys($names);

    $placeholders = implode(',', array_fill(0, count($names), '?'));
    $stmt = $db->prepare(
        "SELECT name, size_bytes, source, COUNT(*) AS copies
         FROM files
         WHERE name IN ($placeholders)
           AND (queue_status IS NULL OR queue_status != 'completed')
         GROUP BY source, name, size_bytes
         HAVING COUNT(*) > 1"
    );
    $stmt->execute($names);

    $map = [];
    while ($row = $stmt->fetch()) {
        $key = duplicateGroupKey((string)$row['name'], (int)$row['size_bytes'], (string)$row['source']);
        $map[$key] = (int)$row['copies'];
    }
    return $map;
}

/**
 * List every copy in a single duplicate group (all files sharing name + size + source).
 *
 * @param PDO                 $db
 * @param string              $name
 * @param int                 $sizeBytes
 * @param string              $source
 * @param array<string,mixed> $opts {
 *     root_folder?: string,  // restrict to copies within one root folder (matches the report scope)
 *     limit?: int,           // default 200
 *     offset?: int           // default 0
 * }
 * @return array{ files: list<array<string,mixed>>, total: int }
 */
function duplicateLocations(PDO $db, string $name, int $sizeBytes, string $source, array $opts = []): array
{
    $rootFolder = trim((string)($opts['root_folder'] ?? ''));
    $limit      = isset($opts['limit']) ? max(1, (int)$opts['limit']) : 200;
    $offset     = max(0, (int)($opts['offset'] ?? 0));

    $where  = "name = :name AND size_bytes = :size AND source = :source AND (queue_status IS NULL OR queue_status != 'completed')";
    $params = [':name' => $name, ':size' => $sizeBytes, ':source' => $source];
    if ($rootFolder !== '') {
        $where .= ' AND root_folder = :folder';
        $params[':folder'] = $rootFolder;
    }

    $countStmt = $db->prepare("SELECT COUNT(*) FROM files WHERE $where");
    foreach ($params as $k => $v) {
        $countStmt->bindValue($k, $v, $k === ':size' ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT id, full_path, directory, name, extension, size_bytes, modified_at, root_folder, queue_status, source
         FROM files
         WHERE $where
         ORDER BY directory ASC, full_path ASC
         LIMIT :limit OFFSET :offset"
    );
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v, $k === ':size' ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $stmt->execute();

    return ['files' => $stmt->fetchAll(), 'total' => $total];
}

if (!function_exists('contentScanChangeSummary')) {
    /**
     * Aggregate a run's change-log rows (scan_changes) into per-type counts and
     * the most-affected root folders. Feeds the scan-changes report header and
     * the notification email (#282).
     *
     * @return array{added:int, updated:int, removed:int, total:int, top_folders:list<array{root_folder:string, changes:int}>}
     */
    function contentScanChangeSummary(PDO $db, int $runId): array
    {
        $summary = ['added' => 0, 'updated' => 0, 'removed' => 0, 'total' => 0, 'top_folders' => []];

        $stmt = $db->prepare("SELECT change_type, COUNT(*) AS n FROM scan_changes WHERE run_id = ? GROUP BY change_type");
        $stmt->execute([$runId]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $type = (string)$row['change_type'];
            if (array_key_exists($type, $summary)) {
                $summary[$type] = (int)$row['n'];
                $summary['total'] += (int)$row['n'];
            }
        }

        $top = $db->prepare(
            "SELECT COALESCE(NULLIF(root_folder, ''), '(root files)') AS root_folder, COUNT(*) AS changes
             FROM scan_changes WHERE run_id = ?
             GROUP BY COALESCE(NULLIF(root_folder, ''), '(root files)')
             ORDER BY changes DESC, root_folder ASC
             LIMIT 10"
        );
        $top->execute([$runId]);
        foreach ($top->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $summary['top_folders'][] = ['root_folder' => (string)$row['root_folder'], 'changes' => (int)$row['changes']];
        }

        return $summary;
    }
}

if (!function_exists('contentScanNotifyChanges')) {
    /**
     * Queue the scan-changes summary email for a completed run via the standard
     * `content.scan_changes` template (recipient: the File System Audits function
     * group). Called by the scan CLI when a run completes; a run with no changes
     * sends nothing, and a dormant/unwired template skips silently — the scan
     * itself must never fail because of notification plumbing.
     *
     * @param PDO    $contentDb   content_inventory.db (scan_runs + scan_changes)
     * @param PDO    $mainDb      main app DB (email templates/queue/log, functions)
     * @param string $sourceLabel display label from CONTENT_INVENTORY_SOURCES
     * @return array{status:string, summary?:array<string,mixed>, results?:array<int,array<string,mixed>>}
     */
    function contentScanNotifyChanges(PDO $contentDb, PDO $mainDb, int $runId, string $sourceLabel): array
    {
        $stmt = $contentDb->prepare("SELECT * FROM scan_runs WHERE id = ?");
        $stmt->execute([$runId]);
        $run = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$run) {
            return ['status' => 'not_found'];
        }

        $summary = contentScanChangeSummary($contentDb, $runId);
        if ($summary['total'] === 0) {
            return ['status' => 'no_changes', 'summary' => $summary];
        }

        if (!function_exists('triggerEmailEvent')) {
            require_once __DIR__ . '/email_service.php';
        }

        $folderItems = [];
        $folderLines = [];
        foreach ($summary['top_folders'] as $folder) {
            $folderItems[] = '<li><strong>' . htmlspecialchars($folder['root_folder']) . '</strong> — '
                . number_format($folder['changes']) . ' change(s)</li>';
            $folderLines[] = '  - ' . $folder['root_folder'] . ': ' . number_format($folder['changes']) . ' change(s)';
        }
        $foldersHtml = $folderItems === [] ? '' : '<p>Most affected folders:</p><ul>' . implode('', $folderItems) . '</ul>';
        $foldersText = $folderLines === [] ? '' : "Most affected folders:\n" . implode("\n", $folderLines) . "\n";

        $origin = function_exists('appOrigin') ? appOrigin() : '';
        $basePath = defined('APP_BASE_PATH') ? APP_BASE_PATH : '';
        $context = [
            'source'           => (string)$run['source'],
            'source_label'     => $sourceLabel,
            'run_date'         => substr((string)$run['started_at'], 0, 10),
            'added_count'      => number_format($summary['added']),
            'updated_count'    => number_format($summary['updated']),
            'removed_count'    => number_format($summary['removed']),
            'total_count'      => number_format($summary['total']),
            'top_folders_html' => $foldersHtml,
            'top_folders_text' => $foldersText,
            'report_url'       => $origin . $basePath . '/content-inventory/scan-changes.php?run=' . $runId,
        ];

        $results = triggerEmailEvent('content.scan_changes', $context, [], $mainDb);
        $queued = 0;
        foreach ($results as $result) {
            $queued += (int)($result['queued'] ?? 0);
        }

        return ['status' => $queued > 0 ? 'queued' : 'skipped', 'summary' => $summary, 'results' => $results];
    }
}

if (!function_exists('contentScanNotifyPendingRuns')) {
    /**
     * Notify-and-stamp sweep over completed-but-unnotified scan runs. Runs can
     * be completed by EITHER driver — the in-repo scan tool or the standalone
     * scanner (which has no access to includes/ and therefore cannot email) —
     * so notification is decoupled from the completing process: the in-repo
     * tool calls this every invocation and picks up whatever finished.
     *
     * Every unnotified completed run is stamped notified_at exactly once. An
     * email is queued only for runs completed within the freshness window that
     * actually recorded changes; runs older than the window are stamped without
     * email (stale news), and pre-feature runs have no scan_changes rows so they
     * resolve as no_changes — no first-deploy backlog spam.
     *
     * @param array<string,string> $labels source key => display label (falls back to the key)
     * @return array<int, array{run_id:int, source:string, status:string}>
     */
    function contentScanNotifyPendingRuns(PDO $contentDb, PDO $mainDb, array $labels = [], ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now');
        $windowStart = $now->modify('-48 hours')->format('Y-m-d H:i:s');
        $nowStr = $now->format('Y-m-d H:i:s');

        $pending = $contentDb->query(
            "SELECT id, source, completed_at FROM scan_runs
             WHERE status = 'completed' AND notified_at IS NULL
             ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);

        $stamp = $contentDb->prepare("UPDATE scan_runs SET notified_at = ? WHERE id = ? AND notified_at IS NULL");
        $outcomes = [];
        foreach ($pending as $run) {
            $runId = (int)$run['id'];
            $source = (string)$run['source'];
            if ((string)$run['completed_at'] >= $windowStart) {
                $result = contentScanNotifyChanges($contentDb, $mainDb, $runId, $labels[$source] ?? $source);
                $status = (string)$result['status'];
            } else {
                $status = 'expired';
            }
            $stamp->execute([$nowStr, $runId]);
            $outcomes[] = ['run_id' => $runId, 'source' => $source, 'status' => $status];
        }

        return $outcomes;
    }
}
