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
