<?php

/**
 * Content Index Service
 *
 * Full-text content indexing and link extraction for the content inventory
 * (see content-inventory/). Companion to the scanner engine in
 * includes/content_scan_service.php: the scanner owns file METADATA (stat-only,
 * deliberately untouched by this engine); this engine reads the files the
 * scanner has already inventoried and stores their text content, an FTS5
 * search index, and every outbound link with its exact byte offset.
 *
 * Design decisions (2026-07-16 implementation plan, issue #307):
 *
 *   - NO scanner or `files`-table changes. The worklist is derived with a
 *     LEFT JOIN against file_contents; the change test is string equality of
 *     files.modified_at against a stored copy (mtime_at_index) — timezone-proof
 *     — and the SHA-256 of the raw bytes is the authoritative change check.
 *   - The FTS table uses external content with the courses_fts
 *     'delete'-command trigger form, and `name` is denormalized onto
 *     file_contents (every FTS column must exist on the content table).
 *   - Link extraction is regex-based with PREG_OFFSET_CAPTURE: PCRE offsets
 *     are BYTE offsets into the raw file bytes, which a future byte-surgical
 *     link fixer depends on. Extraction therefore runs on the RAW bytes (all
 *     supported encodings are ASCII-safe for URLs); only the stored/FTS copy
 *     is converted to UTF-8.
 *   - JS is links-only by default (js_mode): links are extracted and stored,
 *     but the source text is not stored or FTS-indexed — 74% of indexable
 *     bytes are vendored course-player runtime nobody searches.
 *   - Every processed file gets a file_contents row, even binary/unreadable
 *     ones (content '', encoding records the classification), so the worklist
 *     never re-selects a file until its mtime changes again.
 *
 * All functions are prefixed `contentIndex*`. They never echo or exit; the CLI
 * dispatcher (tools/content-index.php) owns I/O. The engine is resumable by
 * construction: each file is one idempotent, individually-committed unit, so a
 * killed invocation loses at most the file it was in.
 */

/** Default candidate extensions (Tier-1 text types; leading dot, lowercase). */
const CONTENT_INDEX_DEFAULT_EXTENSIONS = ['.html', '.htm', '.css', '.xml', '.json', '.txt', '.csv', '.js', '.md', '.markdown'];

/** Files larger than this are not indexed (bytes). */
const CONTENT_INDEX_DEFAULT_MAX_SIZE = 10485760;

/** Hard cap on links stored per file (a generated file can carry absurd counts). */
const CONTENT_INDEX_MAX_LINKS_PER_FILE = 5000;

/** Targets longer than this are ignored (generated junk, inline payloads). */
const CONTENT_INDEX_MAX_TARGET_LENGTH = 2048;

/**
 * Path-normalizing SQL expression used by both the lookup index and the lookup
 * query — they must be textually identical for SQLite to use the index.
 * Stored full_path values can mix separators (config roots use forward
 * slashes, the Windows filesystem walk appends backslashes), so lookups
 * compare on the slash-normalized, lowercased form.
 */
const CONTENT_INDEX_PATH_NORM_EXPR = "lower(replace(full_path, '\\', '/'))";

/** Default documents tried when a link resolves to a directory (IIS conventions). */
const CONTENT_INDEX_DEFAULT_DOCS = ['index.html', 'index.htm', 'default.htm', 'default.html', 'default.asp', 'default.aspx'];

/** HTML attributes whose values are treated as link targets. */
const CONTENT_INDEX_HTML_LINK_ATTRIBUTES = ['href', 'src', 'srcset', 'action', 'formaction', 'poster', 'data', 'background', 'cite', 'longdesc'];

/**
 * Ensure the engine-owned schema exists. Idempotent and cheap; mirrors the
 * scanner's contentScanEnsureSchema self-heal pattern. No changes to `files`
 * or any scanner-owned table — only new tables, triggers, and indexes.
 */
function contentIndexEnsureSchema(PDO $db): void
{
    $db->exec('PRAGMA busy_timeout = 30000');

    // Content store. name is deliberately denormalized from files.name:
    // external-content FTS5 requires every FTS column to exist on the content
    // table (a JOIN in the trigger breaks snippet() and 'rebuild'). Safe
    // because a rename surfaces as a new files row (full_path is the key).
    $db->exec("CREATE TABLE IF NOT EXISTS file_contents (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id INTEGER NOT NULL UNIQUE REFERENCES files(id) ON DELETE CASCADE,
        name TEXT NOT NULL,
        content TEXT NOT NULL DEFAULT '',
        content_hash TEXT NOT NULL DEFAULT '',
        content_size INTEGER NOT NULL DEFAULT 0,
        encoding TEXT,
        mtime_at_index TEXT,
        indexed_at TEXT NOT NULL
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_contents_hash ON file_contents(content_hash)');

    $db->exec("CREATE VIRTUAL TABLE IF NOT EXISTS file_contents_fts USING fts5(
        file_id UNINDEXED,
        name,
        content,
        content='file_contents',
        content_rowid='id',
        tokenize='porter unicode61'
    )");

    // FTS sync triggers in the courses_fts 'delete'-command form — the ONLY
    // correct form for an external-content table (plain DELETEs silently
    // corrupt the index). The update trigger fires only for name/content so
    // the frequent mtime_at_index touch causes zero FTS churn.
    $db->exec("CREATE TRIGGER IF NOT EXISTS file_contents_fts_insert AFTER INSERT ON file_contents BEGIN
        INSERT INTO file_contents_fts(rowid, file_id, name, content)
        VALUES (new.id, new.file_id, new.name, new.content);
    END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS file_contents_fts_update AFTER UPDATE OF name, content ON file_contents BEGIN
        INSERT INTO file_contents_fts(file_contents_fts, rowid, file_id, name, content)
        VALUES ('delete', old.id, old.file_id, old.name, old.content);
        INSERT INTO file_contents_fts(rowid, file_id, name, content)
        VALUES (new.id, new.file_id, new.name, new.content);
    END");
    $db->exec("CREATE TRIGGER IF NOT EXISTS file_contents_fts_delete AFTER DELETE ON file_contents BEGIN
        INSERT INTO file_contents_fts(file_contents_fts, rowid, file_id, name, content)
        VALUES ('delete', old.id, old.file_id, old.name, old.content);
    END");

    $db->exec("CREATE TABLE IF NOT EXISTS file_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source_file_id INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE,
        raw_target TEXT NOT NULL,
        normalized_target TEXT NOT NULL,
        target_file_id INTEGER REFERENCES files(id) ON DELETE SET NULL,
        link_type TEXT NOT NULL,
        context TEXT,
        is_external INTEGER NOT NULL DEFAULT 0,
        is_broken INTEGER,
        byte_offset INTEGER,
        line_number INTEGER,
        extracted_at TEXT NOT NULL,
        resolved_source TEXT,
        resolved_path TEXT
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_source ON file_links(source_file_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_target ON file_links(target_file_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_normalized ON file_links(normalized_target)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_broken ON file_links(is_broken) WHERE is_broken = 1');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_external ON file_links(is_external) WHERE is_external = 1');

    // resolved_source/resolved_path: the CANONICAL identity of an internal
    // link's target (source key + lowercased source-relative path), stored
    // even when the target does not exist. This is the pivot that lets the
    // URL lookup answer "who links to this DEAD location?" and lets the
    // broken reports group spelling variants of one target. Guarded ALTERs
    // for tables created before the columns existed.
    $linkCols = array_column($db->query('PRAGMA table_info(file_links)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($linkCols && !in_array('resolved_source', $linkCols, true)) {
        $db->exec('ALTER TABLE file_links ADD COLUMN resolved_source TEXT');
    }
    if ($linkCols && !in_array('resolved_path', $linkCols, true)) {
        $db->exec('ALTER TABLE file_links ADD COLUMN resolved_path TEXT');
    }
    $db->exec('CREATE INDEX IF NOT EXISTS idx_file_links_resolved ON file_links(resolved_source, resolved_path)');

    // When the scanner's orphan removal deletes a file that other files link
    // to, the FK sets target_file_id NULL — this trigger re-flags those links
    // broken FIRST (before the row goes), so the broken-link report stays
    // truthful between index passes.
    $db->exec("CREATE TRIGGER IF NOT EXISTS file_links_target_removed BEFORE DELETE ON files BEGIN
        UPDATE file_links SET is_broken = 1 WHERE target_file_id = old.id AND is_external = 0;
    END");

    $db->exec("CREATE TABLE IF NOT EXISTS content_change_log (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        file_id INTEGER NOT NULL REFERENCES files(id) ON DELETE CASCADE,
        previous_hash TEXT NOT NULL,
        new_hash TEXT NOT NULL,
        previous_size INTEGER NOT NULL,
        new_size INTEGER NOT NULL,
        detected_at TEXT NOT NULL,
        index_run_id INTEGER
    )");
    $db->exec('CREATE INDEX IF NOT EXISTS idx_content_change_log_file ON content_change_log(file_id)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_content_change_log_detected ON content_change_log(detected_at)');

    $db->exec("CREATE TABLE IF NOT EXISTS content_index_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source TEXT NOT NULL,
        run_type TEXT NOT NULL DEFAULT 'incremental',
        started_at TEXT NOT NULL,
        completed_at TEXT,
        files_indexed INTEGER NOT NULL DEFAULT 0,
        files_updated INTEGER NOT NULL DEFAULT 0,
        files_unchanged INTEGER NOT NULL DEFAULT 0,
        files_skipped INTEGER NOT NULL DEFAULT 0,
        links_extracted INTEGER NOT NULL DEFAULT 0,
        content_changes INTEGER NOT NULL DEFAULT 0,
        total_content_size INTEGER NOT NULL DEFAULT 0,
        worklist_remaining INTEGER NOT NULL DEFAULT 0,
        status TEXT NOT NULL DEFAULT 'running',
        error_message TEXT
    )");

    // Serves the case-insensitive, separator-agnostic path lookups the link
    // resolver does (an expression index, not a files-table change).
    $db->exec('CREATE INDEX IF NOT EXISTS idx_files_path_norm ON files(' . CONTENT_INDEX_PATH_NORM_EXPR . ')');
}

/**
 * Fill config defaults and validate required keys.
 *
 * @param array<string,mixed> $config
 * @return array<string,mixed>
 */
function contentIndexNormalizeConfig(array $config): array
{
    if (empty($config['source'])) {
        throw new InvalidArgumentException('content index: source is required');
    }
    if (!array_key_exists('scan_root', $config) || $config['scan_root'] === '') {
        throw new InvalidArgumentException('content index: scan_root is required');
    }
    if (empty($config['base_url'])) {
        throw new InvalidArgumentException('content index: base_url is required');
    }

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
    if ($extensions === []) {
        throw new InvalidArgumentException('content index: extension set is empty');
    }

    $source = (string)$config['source'];
    $scanRoot = rtrim((string)$config['scan_root'], '/\\');
    $baseUrl = (string)$config['base_url'];

    // The multi-source registry lets absolute links resolve across sources
    // (a learning page linking to a public URL). Default: just our own.
    $sources = [];
    foreach ((array)($config['sources'] ?? []) as $key => $src) {
        if (!is_array($src) || ($src['scan_root'] ?? '') === '' || ($src['base_url'] ?? '') === '') {
            continue;
        }
        $sources[(string)$key] = [
            'scan_root' => rtrim((string)$src['scan_root'], '/\\'),
            'base_url'  => (string)$src['base_url'],
        ];
    }
    if (!isset($sources[$source])) {
        $sources[$source] = ['scan_root' => $scanRoot, 'base_url' => $baseUrl];
    }

    return [
        'source'      => $source,
        'scan_root'   => $scanRoot,
        'base_url'    => $baseUrl,
        'sources'     => $sources,
        'extensions'  => array_values(array_unique($extensions)),
        'js_mode'     => $jsMode,
        'max_size'    => isset($config['max_size']) ? max(1024, (int)$config['max_size']) : CONTENT_INDEX_DEFAULT_MAX_SIZE,
        'max_seconds' => isset($config['max_seconds']) ? max(1, (int)$config['max_seconds']) : 40,
        'batch'       => isset($config['batch']) ? max(10, (int)$config['batch']) : 100,
        'full'        => !empty($config['full']),
        'dry_run'     => !empty($config['dry_run']),
        'now'         => $now,
        'logger'      => is_callable($config['logger'] ?? null) ? $config['logger'] : null,
    ];
}

/**
 * WHERE clause + bound params shared by the worklist fetch and count.
 *
 * Change test: string comparison of files.modified_at against the stored copy
 * (IS NOT is the null-safe form). A `>` comparison would mix filesystem-local
 * mtimes with UTC clock values and silently skip or redo work across the
 * timezone offset; equality against a copied value is timezone-proof.
 *
 * @param array<string,mixed> $config       normalized config
 * @param array<string,mixed> $params       receives bound parameters
 * @param string|null         $runStartedAt full-reindex cursor (files indexed at/after this are done)
 */
function contentIndexWorklistWhere(array $config, array &$params, ?string $runStartedAt = null): string
{
    $placeholders = [];
    foreach (array_values($config['extensions']) as $i => $ext) {
        $key = ":ext$i";
        $placeholders[] = $key;
        $params[$key] = $ext;
    }
    $params[':source'] = $config['source'];
    $params[':max_size'] = $config['max_size'];

    $where = 'f.source = :source AND f.queue_status IS NULL AND f.size_bytes <= :max_size'
        . ' AND lower(f.extension) IN (' . implode(', ', $placeholders) . ')';

    if ($config['full']) {
        // Full reindex: everything not yet (re)indexed during this run.
        $params[':run_started'] = $runStartedAt ?? $config['now']->format('Y-m-d H:i:s');
        $where .= ' AND (fc.id IS NULL OR fc.indexed_at < :run_started)';
    } else {
        $where .= ' AND (fc.id IS NULL OR f.modified_at IS NOT fc.mtime_at_index)';
    }
    return $where;
}

/**
 * Files currently due for (re)indexing, new files first.
 *
 * @param array<string,mixed> $config normalized config
 * @return list<array{id:int, full_path:string, name:string, extension:string, size_bytes:int, modified_at:?string, source:string}>
 */
function contentIndexWorklist(PDO $db, array $config, int $limit, ?string $runStartedAt = null): array
{
    $params = [];
    $where = contentIndexWorklistWhere($config, $params, $runStartedAt);
    $stmt = $db->prepare(
        "SELECT f.id, f.full_path, f.name, f.extension, f.size_bytes, f.modified_at, f.source
         FROM files f
         LEFT JOIN file_contents fc ON fc.file_id = f.id
         WHERE $where
         ORDER BY (fc.id IS NULL) DESC, f.modified_at DESC, f.id
         LIMIT " . max(1, $limit)
    );
    $stmt->execute($params);

    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'id'          => (int)$row['id'],
            'full_path'   => (string)$row['full_path'],
            'name'        => (string)$row['name'],
            'extension'   => strtolower((string)$row['extension']),
            'size_bytes'  => (int)$row['size_bytes'],
            'modified_at' => $row['modified_at'] !== null ? (string)$row['modified_at'] : null,
            'source'      => (string)$row['source'],
        ];
    }
    return $rows;
}

/**
 * Count of files currently due for (re)indexing.
 *
 * @param array<string,mixed> $config normalized config
 */
function contentIndexWorklistCount(PDO $db, array $config, ?string $runStartedAt = null): int
{
    $params = [];
    $where = contentIndexWorklistWhere($config, $params, $runStartedAt);
    $stmt = $db->prepare("SELECT COUNT(*) FROM files f LEFT JOIN file_contents fc ON fc.file_id = f.id WHERE $where");
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Read a file for indexing: raw bytes, SHA-256 of the raw bytes, and a UTF-8
 * text copy for storage/FTS (encoding-detected, BOM-stripped).
 *
 * Detection order deviates from readImportCsvFile deliberately: Windows-1252
 * is tried BEFORE ISO-8859-1 so the 0x80–0x9F range decodes to the smart
 * quotes/dashes legacy authored content actually contains (ISO-8859-1 accepts
 * every byte, so listing it first would shadow cp1252 forever). Content with
 * NUL bytes is classified binary (this also catches UTF-16, which is rare
 * enough to ignore).
 *
 * @return array{status:string, raw:string, text:string, encoding:?string, hash:string, size:int, error:?string}
 */
function contentIndexReadFile(string $fullPath, int $maxSize): array
{
    $result = ['status' => 'ok', 'raw' => '', 'text' => '', 'encoding' => null, 'hash' => '', 'size' => 0, 'error' => null];

    $size = @filesize($fullPath);
    if ($size !== false && $size > $maxSize) {
        $result['status'] = 'too_large';
        $result['size'] = (int)$size;
        return $result;
    }

    $raw = @file_get_contents($fullPath);
    if ($raw === false) {
        $result['status'] = 'unreadable';
        $result['error'] = error_get_last()['message'] ?? 'read failed';
        return $result;
    }
    $result['size'] = strlen($raw);
    if (strlen($raw) > $maxSize) {
        $result['status'] = 'too_large';
        return $result;
    }

    $classified = contentIndexClassifyBytes($raw);
    $result['raw'] = $raw;
    $result['hash'] = $classified['hash'];
    $result['status'] = $classified['status'];
    $result['text'] = $classified['text'];
    $result['encoding'] = $classified['encoding'];
    return $result;
}

/**
 * Classify raw bytes for indexing: binary detection (NUL byte), encoding
 * detection, UTF-8 conversion, BOM strip, and the authoritative SHA-256 of
 * the raw bytes. Shared by the filesystem reader and the repo-zipball worker
 * (which holds entry bytes in memory, never on disk).
 *
 * @return array{status:string, text:string, encoding:?string, hash:string}
 */
function contentIndexClassifyBytes(string $raw): array
{
    $result = ['status' => 'ok', 'text' => '', 'encoding' => null, 'hash' => hash('sha256', $raw)];

    if (str_contains($raw, "\0")) {
        $result['status'] = 'binary';
        return $result;
    }

    $encoding = mb_detect_encoding($raw, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true);
    if ($encoding === false) {
        $result['status'] = 'binary';
        return $result;
    }

    $text = $encoding === 'UTF-8' ? $raw : mb_convert_encoding($raw, 'UTF-8', $encoding);
    if (str_starts_with($text, "\xEF\xBB\xBF")) {
        $text = substr($text, 3);
    }
    // NOTE: no sanitizeText() here on purpose — the index must reflect the
    // file's actual content, not a normalized copy.
    $result['text'] = $text;
    $result['encoding'] = $encoding;
    return $result;
}

/**
 * Whether a raw link target carries nothing worth storing.
 */
function contentIndexShouldSkipTarget(string $target): bool
{
    $t = trim($target);
    if ($t === '' || $t[0] === '#' || strlen($t) > CONTENT_INDEX_MAX_TARGET_LENGTH) {
        return true;
    }
    if (preg_match('/^([a-zA-Z][a-zA-Z0-9+.-]*):/', $t, $m)) {
        return in_array(strtolower($m[1]), ['javascript', 'data', 'about', 'vbscript'], true);
    }
    return false;
}

/**
 * Normalize a link target into the stable, cross-plane comparison form:
 * trimmed, backslashes to forward slashes, fragment stripped, scheme and host
 * lowercased. Path, query, and their casing are preserved (external servers
 * may be case-sensitive). The Git plane's repo_links.normalized_target must
 * use this same function.
 */
function contentIndexNormalizeTarget(string $target): string
{
    $t = str_replace('\\', '/', trim($target));
    $hashPos = strpos($t, '#');
    if ($hashPos !== false) {
        $t = substr($t, 0, $hashPos);
    }
    if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*:)?//([^/?]*)(.*)$#s', $t, $m)) {
        return strtolower($m[1]) . '//' . strtolower($m[2]) . $m[3];
    }
    if (preg_match('#^([a-zA-Z][a-zA-Z0-9+.-]*):(.*)$#s', $t, $m)) {
        return strtolower($m[1]) . ':' . $m[2];
    }
    return $t;
}

/**
 * preg_match_all with PCRE-failure handling: `false` (JIT stack exhausted,
 * backtrack limit, …) is NOT the same as zero matches — treating it as such
 * would silently store "no links" for a perfectly linked file. On failure the
 * match is retried once with the JIT disabled (the usual culprit on large
 * malformed inputs); a repeat failure surfaces to the caller.
 *
 * @param list<array<array{string, int}>>|null $matches
 * @param-out list<array<array{string, int}>> $matches
 */
function contentIndexPregMatchAll(string $pattern, string $subject, ?array &$matches, ?string &$error): int|false
{
    $matches = [];
    $result = preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
    if ($result !== false) {
        return $result;
    }
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    try {
        $result = preg_match_all($pattern, $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
    } finally {
        ini_set('pcre.jit', $jit === false ? '1' : $jit);
    }
    if ($result === false) {
        $error = 'link extraction failed: ' . preg_last_error_msg();
        $matches = [];
        return false;
    }
    return $result;
}

/**
 * Blank every occurrence of an open/close-delimited range (comments) with
 * spaces, preserving length so byte offsets stay file-accurate. Plain string
 * scanning — immune to the PCRE backtrack/JIT limits a multi-megabyte
 * comment would trip. An unterminated open token blanks to end of input.
 */
function contentIndexBlankRanges(string $raw, string $open, string $close): string
{
    $pos = 0;
    while (($start = strpos($raw, $open, $pos)) !== false) {
        $end = strpos($raw, $close, $start + strlen($open));
        $len = $end === false ? strlen($raw) - $start : $end + strlen($close) - $start;
        $raw = substr_replace($raw, str_repeat(' ', $len), $start, $len);
        $pos = $start + $len;
    }
    return $raw;
}

/**
 * Extract link targets with exact byte offsets from raw file bytes.
 *
 * @param string|null $error receives a message when extraction failed part-way
 *                           (PCRE limits); returned links are then incomplete
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractLinks(string $raw, string $extension, ?string &$error = null): array
{
    $extension = strtolower($extension);
    $found = [];

    switch ($extension) {
        case '.html':
        case '.htm':
            $found = contentIndexExtractHtmlLinks($raw, $error);
            break;
        case '.xml':
            $found = array_merge(contentIndexExtractHtmlLinks($raw, $error), contentIndexExtractBareUrls($raw));
            break;
        case '.css':
            $found = contentIndexExtractCssLinks($raw);
            break;
        case '.js':
        case '.json':
            $found = contentIndexExtractJsLinks($raw, $error);
            break;
        case '.md':
        case '.markdown':
            // Markdown can embed raw HTML too — run both extractors and dedup.
            $found = array_merge(contentIndexExtractMarkdownLinks($raw), contentIndexExtractHtmlLinks($raw, $error));
            break;
        default:
            $found = contentIndexExtractBareUrls($raw);
            break;
    }

    // Dedup exact (offset, target) pairs (e.g. an XML attribute URL matched by
    // both the attribute and bare-URL passes), then order by position.
    $unique = [];
    foreach ($found as $link) {
        $unique[$link['byte_offset'] . '|' . $link['raw_target']] = $link;
    }
    $links = array_values($unique);
    usort($links, static fn (array $a, array $b): int => $a['byte_offset'] <=> $b['byte_offset']);

    $lineIndex = contentIndexBuildLineIndex($raw);
    foreach ($links as $i => $link) {
        $links[$i]['line_number'] = contentIndexLineForOffset($lineIndex, $link['byte_offset']);
    }
    return $links;
}

/**
 * Byte positions of every newline, for offset→line-number conversion.
 *
 * @return list<int>
 */
function contentIndexBuildLineIndex(string $raw): array
{
    $positions = [];
    $pos = -1;
    while (($pos = strpos($raw, "\n", $pos + 1)) !== false) {
        $positions[] = $pos;
    }
    return $positions;
}

/**
 * 1-based line number for a byte offset (binary search over the line index).
 *
 * @param list<int> $lineIndex
 */
function contentIndexLineForOffset(array $lineIndex, int $offset): int
{
    $lo = 0;
    $hi = count($lineIndex);
    while ($lo < $hi) {
        $mid = intdiv($lo + $hi, 2);
        if ($lineIndex[$mid] < $offset) {
            $lo = $mid + 1;
        } else {
            $hi = $mid;
        }
    }
    return $lo + 1;
}

/**
 * HTML/XML: link-bearing attributes (href/src/srcset/action/…, plus data-*
 * lazy-load variants) and meta-refresh redirects. Comment content is blanked
 * (length-preserving, so offsets stay file-accurate) to avoid extracting
 * commented-out markup. The tag pattern uses atomic/possessive quantifiers:
 * the backtracking form blows the PCRE JIT stack on files with a single
 * unpaired quote at ~70 KB, which would otherwise read as "no links".
 *
 * @param string|null $error receives a message when PCRE gave up
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractHtmlLinks(string $raw, ?string &$error = null): array
{
    $subject = contentIndexBlankRanges($raw, '<!--', '-->');

    $links = [];
    if (contentIndexPregMatchAll('/<([a-zA-Z][a-zA-Z0-9:-]*)((?>(?:"[^"]*+"|\'[^\']*+\'|[^>"\']++)*+))>/s', $subject, $tags, $error) === false) {
        return $links;
    }

    foreach ($tags as $tag) {
        $tagName = strtolower($tag[1][0]);
        $attrText = $tag[2][0];
        $attrBase = (int)$tag[2][1];
        if ($attrText === '') {
            continue;
        }

        // name => [value, absolute byte offset of the value]
        $attrs = [];
        if (preg_match_all('/([a-zA-Z][a-zA-Z0-9_.:-]*+)\s*=\s*("([^"]*+)"|\'([^\']*+)\'|([^\s"\'>`]++))/s', $attrText, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $name = strtolower($m[1][0]);
                if (isset($m[5]) && $m[5][1] !== -1) {
                    $attrs[$name] = ['value' => $m[5][0], 'offset' => $attrBase + (int)$m[5][1]];
                } elseif (isset($m[4]) && $m[4][1] !== -1) {
                    $attrs[$name] = ['value' => $m[4][0], 'offset' => $attrBase + (int)$m[4][1]];
                } else {
                    $attrs[$name] = ['value' => $m[3][0], 'offset' => $attrBase + (int)$m[3][1]];
                }
            }
        }

        // <meta http-equiv="refresh" content="5;url=...">
        if ($tagName === 'meta'
            && isset($attrs['http-equiv'], $attrs['content'])
            && strcasecmp(trim($attrs['http-equiv']['value']), 'refresh') === 0
        ) {
            if (preg_match('/url\s*=\s*[\'"]?([^\'";]+)/i', $attrs['content']['value'], $um, PREG_OFFSET_CAPTURE)) {
                // Trim shifts the target's start — move the offset with it so
                // substr(raw, offset, len) === raw_target holds here too.
                $leading = strlen($um[1][0]) - strlen(ltrim($um[1][0]));
                $target = trim($um[1][0]);
                if ($target !== '') {
                    $links[] = [
                        'raw_target'  => $target,
                        'link_type'   => 'refresh',
                        'context'     => 'meta.refresh',
                        'byte_offset' => $attrs['content']['offset'] + (int)$um[1][1] + $leading,
                        'line_number' => 0,
                    ];
                }
            }
            continue;
        }

        foreach ($attrs as $name => $attr) {
            $isLinkAttr = in_array($name, CONTENT_INDEX_HTML_LINK_ATTRIBUTES, true)
                || preg_match('/-(src|href|url)$/', $name) === 1;
            if (!$isLinkAttr || trim($attr['value']) === '') {
                continue;
            }
            if ($name === 'srcset') {
                foreach (contentIndexSplitSrcset($attr['value'], $attr['offset']) as $candidate) {
                    $links[] = [
                        'raw_target'  => $candidate['url'],
                        'link_type'   => 'srcset',
                        'context'     => $tagName . '.srcset',
                        'byte_offset' => $candidate['offset'],
                        'line_number' => 0,
                    ];
                }
                continue;
            }
            $links[] = [
                'raw_target'  => $attr['value'],
                'link_type'   => $name,
                'context'     => $tagName . '.' . $name,
                'byte_offset' => $attr['offset'],
                'line_number' => 0,
            ];
        }
    }
    return $links;
}

/**
 * Split a srcset attribute value into its candidate URLs with exact offsets.
 *
 * @return list<array{url:string, offset:int}>
 */
function contentIndexSplitSrcset(string $value, int $baseOffset): array
{
    $out = [];
    $pos = 0;
    foreach (explode(',', $value) as $part) {
        $leftPad = strlen($part) - strlen(ltrim($part));
        $candidate = trim($part);
        if ($candidate !== '') {
            $pieces = preg_split('/\s+/', $candidate) ?: [];
            if (($pieces[0] ?? '') !== '') {
                $out[] = ['url' => $pieces[0], 'offset' => $baseOffset + $pos + $leftPad];
            }
        }
        $pos += strlen($part) + 1;
    }
    return $out;
}

/**
 * CSS: url(...) references and @import strings. Comments are blanked
 * length-preservingly, as in the HTML extractor.
 *
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractCssLinks(string $raw): array
{
    $subject = contentIndexBlankRanges($raw, '/*', '*/');

    $links = [];
    if (preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)"\'\s]+))\s*\)/i', $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            foreach ([3, 2, 1] as $group) {
                if (isset($m[$group]) && $m[$group][1] !== -1 && $m[$group][0] !== '') {
                    $links[] = [
                        'raw_target'  => $m[$group][0],
                        'link_type'   => 'url',
                        'context'     => 'css.url',
                        'byte_offset' => (int)$m[$group][1],
                        'line_number' => 0,
                    ];
                    break;
                }
            }
        }
    }
    if (preg_match_all('/@import\s+(?:"([^"]+)"|\'([^\']+)\')/i', $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $group = (isset($m[2]) && $m[2][1] !== -1) ? 2 : 1;
            $links[] = [
                'raw_target'  => $m[$group][0],
                'link_type'   => 'import',
                'context'     => 'css.import',
                'byte_offset' => (int)$m[$group][1],
                'line_number' => 0,
            ];
        }
    }
    return $links;
}

/**
 * JS/JSON: quoted string literals that look like URLs or file paths —
 * absolute/protocol-relative URLs, explicitly relative paths (/, ./, ../),
 * or bare paths ending in a known web asset extension. Deliberately
 * conservative: prose strings never match.
 *
 * @param string|null $error receives a message when PCRE gave up
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractJsLinks(string $raw, ?string &$error = null): array
{
    $pattern = '/(["\'])((?:https?:)?\/\/[^"\'\s]+'
        . '|\.{0,2}\/[^"\'\s]+'
        . '|[^"\'\s:*?<>|]+\.(?:html?|css|js|mjs|json|xml|png|jpe?g|gif|svg|webp|ico|pdf|docx?|xlsx?|pptx?|mp3|mp4|webm|woff2?|ttf|eot|txt|csv)(?:[?#][^"\'\s]*)?'
        . ')\1/i';

    $links = [];
    if (contentIndexPregMatchAll($pattern, $raw, $matches, $error) > 0) {
        foreach ($matches as $m) {
            $links[] = [
                'raw_target'  => $m[2][0],
                'link_type'   => 'literal',
                'context'     => 'js.string',
                'byte_offset' => (int)$m[2][1],
                'line_number' => 0,
            ];
        }
    }
    return $links;
}

/**
 * Markdown: inline links/images `[text](target)`, reference definitions
 * `[ref]: target`, and autolinks `<https://…>`. Angle-bracketed inline
 * targets `[x](<a b>)` are supported; link titles after the target are not
 * part of the capture.
 *
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractMarkdownLinks(string $raw): array
{
    $links = [];

    // Inline links and images: [text](target "title") / ![alt](target)
    if (preg_match_all('/!?\[(?:[^\[\]]|\[[^\]]*\])*\]\(\s*(?:<([^<>\n]*)>|([^()\s]+(?:\([^()\s]*\))?))/', $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $group = (isset($m[2]) && $m[2][1] !== -1) ? 2 : 1;
            if (!isset($m[$group]) || $m[$group][1] === -1 || $m[$group][0] === '') {
                continue;
            }
            $links[] = [
                'raw_target'  => $m[$group][0],
                'link_type'   => str_starts_with($m[0][0], '!') ? 'image' : 'link',
                'context'     => 'md.inline',
                'byte_offset' => (int)$m[$group][1],
                'line_number' => 0,
            ];
        }
    }

    // Reference definitions at line start: [ref]: target
    if (preg_match_all('/^[ \t]{0,3}\[[^\]]+\]:[ \t]*(<[^<>\n]*>|\S+)/m', $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $target = $m[1][0];
            $offset = (int)$m[1][1];
            if (str_starts_with($target, '<')) {
                $target = trim($target, '<>');
                $offset++;
            }
            if ($target === '') {
                continue;
            }
            $links[] = [
                'raw_target'  => $target,
                'link_type'   => 'reference',
                'context'     => 'md.reference',
                'byte_offset' => $offset,
                'line_number' => 0,
            ];
        }
    }

    // Autolinks: <https://example.test/x>
    if (preg_match_all('#<(https?://[^<>\s]+)>#i', $raw, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
        foreach ($matches as $m) {
            $links[] = [
                'raw_target'  => $m[1][0],
                'link_type'   => 'autolink',
                'context'     => 'md.autolink',
                'byte_offset' => (int)$m[1][1],
                'line_number' => 0,
            ];
        }
    }

    return $links;
}

/**
 * Plain text/CSV: bare absolute URLs, trailing punctuation trimmed.
 *
 * @return list<array{raw_target:string, link_type:string, context:string, byte_offset:int, line_number:int}>
 */
function contentIndexExtractBareUrls(string $raw): array
{
    $links = [];
    if (preg_match_all('#https?://[^\s"\'<>()\[\]{}]+#i', $raw, $matches, PREG_OFFSET_CAPTURE)) {
        foreach ($matches[0] as $m) {
            $url = rtrim($m[0], '.,;:!?');
            if ($url === '') {
                continue;
            }
            $links[] = [
                'raw_target'  => $url,
                'link_type'   => 'url',
                'context'     => 'text.url',
                'byte_offset' => (int)$m[1],
                'line_number' => 0,
            ];
        }
    }
    return $links;
}

/**
 * Slash-normalized path of a file relative to its scan root, or null when the
 * path does not sit under the root.
 */
function contentIndexRelativeToRoot(string $fullPath, string $scanRoot): ?string
{
    $normalized = str_replace('\\', '/', $fullPath);
    $normalizedRoot = rtrim(str_replace('\\', '/', $scanRoot), '/') . '/';
    if ($normalizedRoot === '/' || stripos($normalized, $normalizedRoot) !== 0) {
        return null;
    }
    return substr($normalized, strlen($normalizedRoot));
}

/**
 * Collapse ./ and ../ segments in a slash-normalized relative path. Returns
 * null when .. escapes above the root. A trailing slash is preserved.
 */
function contentIndexCollapsePath(string $path): ?string
{
    $trailingSlash = str_ends_with($path, '/');
    $segments = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            if ($segments === []) {
                return null;
            }
            array_pop($segments);
            continue;
        }
        $segments[] = $segment;
    }
    return implode('/', $segments) . ($trailingSlash && $segments !== [] ? '/' : '');
}

/**
 * Host (lowercased) and path ('/'-terminated prefix) of a source base_url.
 *
 * @return array{host:string, path:string}
 */
function contentIndexBaseUrlParts(string $baseUrl): array
{
    $host = strtolower((string)(parse_url($baseUrl, PHP_URL_HOST) ?? ''));
    $path = (string)(parse_url($baseUrl, PHP_URL_PATH) ?? '/');
    if ($path === '') {
        $path = '/';
    }
    if (!str_ends_with($path, '/')) {
        $path .= '/';
    }
    return ['host' => $host, 'path' => $path];
}

/**
 * Resolve a (normalized) link target against the inventory.
 *
 * Classification: non-http(s) schemes and foreign hosts are external
 * (is_broken NULL — we do not probe external URLs). Targets under a
 * configured source's base_url, root-relative targets under our own base
 * path, and relative targets resolve to a files row when one exists
 * (case-insensitively — NTFS — and separator-agnostically, with IIS default
 * documents tried for directory links); otherwise they are internal broken.
 * Root-relative targets outside our base path prefix are outside the
 * inventory entirely and count as external.
 *
 * The returned resolved_source/resolved_path carry the target's canonical
 * identity (source key + lowercased source-relative path) for INTERNAL
 * targets — including broken ones; both are null for external targets.
 *
 * @param array<string,mixed> $sourceFile files row (full_path, source; id optional)
 * @param array<string,mixed> $config     normalized config (sources registry)
 * @return array{is_external:int, target_file_id:?int, is_broken:?int, resolved_source:?string, resolved_path:?string}
 */
function contentIndexResolveTarget(PDO $db, array $sourceFile, string $target, array $config): array
{
    $external = ['is_external' => 1, 'target_file_id' => null, 'is_broken' => null, 'resolved_source' => null, 'resolved_path' => null];

    $t = contentIndexNormalizeTarget($target);
    $queryPos = strpos($t, '?');
    if ($queryPos !== false) {
        $t = substr($t, 0, $queryPos);
    }
    $t = rawurldecode($t);

    $ownSource = (string)$sourceFile['source'];
    $sources = $config['sources'];

    // Query-only / fragment-only targets point at the containing document.
    if ($t === '') {
        return ['is_external' => 0, 'target_file_id' => isset($sourceFile['id']) ? (int)$sourceFile['id'] : null, 'is_broken' => 0, 'resolved_source' => null, 'resolved_path' => null];
    }

    // Absolute and protocol-relative URLs: match host + base path per source.
    if (preg_match('#^(?:([a-zA-Z][a-zA-Z0-9+.-]*):)?//([^/]*)(/.*)?$#', $t, $m)) {
        $scheme = strtolower($m[1]);
        if ($scheme !== '' && $scheme !== 'http' && $scheme !== 'https') {
            return $external;
        }
        // Default ports are host-equivalent (https://host:443/ === https://host/).
        $host = strtolower($m[2]);
        $defaultPort = match ($scheme) {
            'http'  => '/:80$/',
            'https' => '/:443$/',
            default => '/:(?:80|443)$/', // protocol-relative
        };
        $host = (string)preg_replace($defaultPort, '', $host);
        $path = $m[3] ?? '/';

        // Own source first, so self-links prefer their own tree.
        $ordered = [$ownSource => $sources[$ownSource] ?? null] + $sources;
        foreach ($ordered as $sourceKey => $src) {
            if ($src === null) {
                continue;
            }
            $base = contentIndexBaseUrlParts($src['base_url']);
            if ($base['host'] === '' || $host !== $base['host']) {
                continue;
            }
            if (stripos($path, $base['path']) === 0) {
                $rel = contentIndexCollapsePath(substr($path, strlen($base['path'])));
                return $rel === null ? $external
                    : contentIndexLookupFile($db, (string)$sourceKey, $src['scan_root'], $rel);
            }
            if (rtrim($path, '/') === rtrim($base['path'], '/')) {
                return contentIndexLookupFile($db, (string)$sourceKey, $src['scan_root'], '');
            }
        }
        return $external;
    }

    // Any other scheme (mailto:, tel:, ftp:, ...) is external.
    if (preg_match('/^[a-zA-Z][a-zA-Z0-9+.-]*:/', $t)) {
        return $external;
    }

    $ownCfg = $sources[$ownSource] ?? ['scan_root' => $config['scan_root'], 'base_url' => $config['base_url']];

    // Root-relative: interpret against our own host's base path.
    if (str_starts_with($t, '/')) {
        $base = contentIndexBaseUrlParts($ownCfg['base_url']);
        if (stripos($t, $base['path']) === 0) {
            $rel = contentIndexCollapsePath(substr($t, strlen($base['path'])));
            return $rel === null ? $external
                : contentIndexLookupFile($db, $ownSource, $ownCfg['scan_root'], $rel);
        }
        if (rtrim($t, '/') === rtrim($base['path'], '/')) {
            return contentIndexLookupFile($db, $ownSource, $ownCfg['scan_root'], '');
        }
        return $external;
    }

    // Document-relative: resolve against the containing file's directory.
    $relSelf = contentIndexRelativeToRoot((string)$sourceFile['full_path'], $ownCfg['scan_root']);
    if ($relSelf === null) {
        return $external;
    }
    $dir = str_contains($relSelf, '/') ? substr($relSelf, 0, (int)strrpos($relSelf, '/')) : '';
    $combined = contentIndexCollapsePath(($dir === '' ? '' : $dir . '/') . $t);
    if ($combined === null) {
        return $external; // .. escaped above the scan root — outside the inventory
    }
    return contentIndexLookupFile($db, $ownSource, $ownCfg['scan_root'], $combined);
}

/**
 * Look up an inventory-relative path (slash-normalized) in `files`,
 * case-insensitively and separator-agnostically, trying IIS default documents
 * for directory targets. Always reports the canonical identity it looked
 * for (resolved_source + lowercased resolved_path) so callers can pivot on
 * it even when nothing was found.
 *
 * @return array{is_external:int, target_file_id:?int, is_broken:?int, resolved_source:?string, resolved_path:?string}
 */
function contentIndexLookupFile(PDO $db, string $sourceKey, string $scanRoot, string $relPath): array
{
    $rootNorm = rtrim(str_replace('\\', '/', $scanRoot), '/');
    $isDirTarget = $relPath === '' || str_ends_with($relPath, '/');
    $rel = trim($relPath, '/');
    $canonical = strtolower($rel);

    $candidates = [];
    if (!$isDirTarget) {
        $candidates[] = $rel;
    }
    foreach (CONTENT_INDEX_DEFAULT_DOCS as $doc) {
        $candidates[] = $rel === '' ? $doc : $rel . '/' . $doc;
    }

    $stmt = $db->prepare(
        'SELECT id FROM files WHERE ' . CONTENT_INDEX_PATH_NORM_EXPR . ' = :path AND source = :source LIMIT 1'
    );
    foreach ($candidates as $candidate) {
        $stmt->execute([
            ':path'   => strtolower($rootNorm . '/' . $candidate),
            ':source' => $sourceKey,
        ]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return ['is_external' => 0, 'target_file_id' => (int)$id, 'is_broken' => 0,
                'resolved_source' => $sourceKey, 'resolved_path' => $canonical];
        }
    }
    return ['is_external' => 0, 'target_file_id' => null, 'is_broken' => 1,
        'resolved_source' => $sourceKey, 'resolved_path' => $canonical];
}

/**
 * Index one file: read, hash-compare, store content + links, log content
 * changes. Runs in its own committed transaction — the file is the resume
 * unit, and re-processing is idempotent.
 *
 * @param array{id:int, full_path:string, name:string, extension:string, size_bytes:int, modified_at:?string, source:string} $file
 * @param array<string,mixed> $config normalized config
 * @return array{status:string, links:int, changed:bool, bytes:int, error:?string}
 */
function contentIndexIndexFile(PDO $db, array $file, array $config, ?int $runId): array
{
    $result = ['status' => 'skipped', 'links' => 0, 'changed' => false, 'bytes' => 0, 'error' => null];
    $nowStr = $config['now']->format('Y-m-d H:i:s');

    $read = contentIndexReadFile($file['full_path'], $config['max_size']);

    $db->beginTransaction();
    try {
        $existingStmt = $db->prepare('SELECT id, content_hash, content_size FROM file_contents WHERE file_id = ?');
        $existingStmt->execute([$file['id']]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        $upsert = $db->prepare(
            'INSERT INTO file_contents (file_id, name, content, content_hash, content_size, encoding, mtime_at_index, indexed_at)
             VALUES (:file_id, :name, :content, :hash, :size, :encoding, :mtime, :indexed_at)
             ON CONFLICT(file_id) DO UPDATE SET
                 name = excluded.name,
                 content = excluded.content,
                 content_hash = excluded.content_hash,
                 content_size = excluded.content_size,
                 encoding = excluded.encoding,
                 mtime_at_index = excluded.mtime_at_index,
                 indexed_at = excluded.indexed_at'
        );

        if ($read['status'] === 'unreadable' || $read['status'] === 'too_large') {
            // Record the classification so the worklist stops re-selecting the
            // file until its mtime changes again. The '' hash is a sentinel;
            // overwriting the last real hash silently would leave an eventual
            // H1→H2 content change with no log rows at all, so the transition
            // INTO the sentinel state is logged as H1→''.
            if ($existing !== null && $existing['content_hash'] !== '') {
                $db->prepare(
                    'INSERT INTO content_change_log (file_id, previous_hash, new_hash, previous_size, new_size, detected_at, index_run_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $file['id'], $existing['content_hash'], '',
                    (int)$existing['content_size'], 0, $nowStr, $runId,
                ]);
                $result['changed'] = true;
            }
            $upsert->execute([
                ':file_id' => $file['id'], ':name' => $file['name'], ':content' => '',
                ':hash' => '', ':size' => 0, ':encoding' => $read['status'],
                ':mtime' => $file['modified_at'], ':indexed_at' => $nowStr,
            ]);
            $db->prepare('DELETE FROM file_links WHERE source_file_id = ?')->execute([$file['id']]);
            $db->commit();
            $result['status'] = 'skipped';
            $result['error'] = $read['error'];
            return $result;
        }

        if ($existing !== null && $existing['content_hash'] === $read['hash'] && !$config['full']) {
            // mtime changed, bytes identical: refresh the equality cursor only.
            // (No name/content in the SET list — the FTS update trigger stays
            // quiet.) A FULL run must NOT take this shortcut: stored content
            // and links are a function of (bytes, config, extractor code), not
            // bytes alone — --full is exactly how a js_mode change or an
            // extractor fix reaches byte-identical files.
            $db->prepare('UPDATE file_contents SET mtime_at_index = ?, indexed_at = ? WHERE file_id = ?')
               ->execute([$file['modified_at'], $nowStr, $file['id']]);
            $db->commit();
            $result['status'] = 'unchanged';
            return $result;
        }

        $isBinary = $read['status'] === 'binary';
        $isHtmlFamily = in_array($file['extension'], ['.html', '.htm', '.xml'], true);
        // Extraction runs on the RAW bytes — never the converted text — so the
        // stored byte offsets are exact positions in the on-disk file.
        $extractError = null;
        $links = $isBinary ? [] : contentIndexExtractLinks($read['raw'], $file['extension'], $extractError);
        if ($extractError !== null) {
            $result['error'] = $extractError;
        }
        if (count($links) > CONTENT_INDEX_MAX_LINKS_PER_FILE) {
            if ($config['logger'] !== null) {
                ($config['logger'])(sprintf(
                    "  NOTE: %s carries %d links; storing the first %d\n",
                    $file['full_path'],
                    count($links),
                    CONTENT_INDEX_MAX_LINKS_PER_FILE
                ));
            }
            $links = array_slice($links, 0, CONTENT_INDEX_MAX_LINKS_PER_FILE);
        }

        $storeContent = !$isBinary && !($file['extension'] === '.js' && $config['js_mode'] === 'links_only');
        $content = $storeContent ? $read['text'] : '';

        $upsert->execute([
            ':file_id' => $file['id'], ':name' => $file['name'], ':content' => $content,
            ':hash' => $read['hash'], ':size' => strlen($content),
            ':encoding' => $isBinary ? 'binary' : $read['encoding'],
            ':mtime' => $file['modified_at'], ':indexed_at' => $nowStr,
        ]);

        // Log every hash transition, including out of the '' sentinel state
        // (previous_hash '' = "was unindexable/absent, now indexed") — paired
        // with the H1→'' row above, the real H1→H2 change stays reconstructable.
        if ($existing !== null && $existing['content_hash'] !== $read['hash']) {
            $db->prepare(
                'INSERT INTO content_change_log (file_id, previous_hash, new_hash, previous_size, new_size, detected_at, index_run_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $file['id'], $existing['content_hash'], $read['hash'],
                (int)$existing['content_size'], strlen($content), $nowStr, $runId,
            ]);
            $result['changed'] = true;
        }

        $db->prepare('DELETE FROM file_links WHERE source_file_id = ?')->execute([$file['id']]);
        $insertLink = $db->prepare(
            'INSERT INTO file_links (source_file_id, raw_target, normalized_target, target_file_id, link_type, context, is_external, is_broken, byte_offset, line_number, extracted_at, resolved_source, resolved_path)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        foreach ($links as $link) {
            if (contentIndexShouldSkipTarget($link['raw_target'])) {
                continue;
            }
            // HTML-sourced targets are entity-encoded as written; the
            // comparison/resolution form works on the decoded text.
            $decoded = $isHtmlFamily
                ? html_entity_decode($link['raw_target'], ENT_QUOTES | ENT_HTML5)
                : $link['raw_target'];
            $normalized = contentIndexNormalizeTarget($decoded);
            $resolved = contentIndexResolveTarget($db, $file, $normalized, $config);
            // JS/JSON string literals are hints, not authored assertions: an
            // unresolved one is "unverifiable" (NULL), never "broken" — AMD
            // module IDs and token names in vendored course players would
            // otherwise flood the broken-link report (#307).
            if ($resolved['is_broken'] === 1 && $link['context'] === 'js.string') {
                $resolved['is_broken'] = null;
            }
            $insertLink->execute([
                $file['id'], $link['raw_target'], $normalized, $resolved['target_file_id'],
                $link['link_type'], $link['context'], $resolved['is_external'], $resolved['is_broken'],
                $link['byte_offset'], $link['line_number'], $nowStr,
                $resolved['resolved_source'], $resolved['resolved_path'],
            ]);
            $result['links']++;
        }

        $db->commit();
        $result['status'] = $existing !== null ? 'updated' : 'indexed';
        $result['bytes'] = strlen($content);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $result['status'] = 'error';
        $result['error'] = $e->getMessage();
    }

    return $result;
}

/**
 * Whether the source has at least one completed scan run — the indexer only
 * trusts `files` once the scanner has fully inventoried the source.
 */
function contentIndexScanCompleted(PDO $db, string $source): bool
{
    $hasTable = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='scan_runs'")->fetchColumn();
    if (!$hasTable) {
        return false;
    }
    $stmt = $db->prepare("SELECT 1 FROM scan_runs WHERE source = ? AND status = 'completed' LIMIT 1");
    $stmt->execute([$source]);
    return $stmt->fetchColumn() !== false;
}

/**
 * Run one budgeted indexing invocation for a source. Processes worklist files
 * until the time budget is reached or the worklist drains. Trivially
 * resumable: there is no run state to recover — the next invocation derives
 * the remaining work from the same worklist query.
 *
 * @param array<string,mixed> $config raw config (see contentIndexNormalizeConfig)
 * @return array<string,mixed>
 */
function contentIndexRunOnce(PDO $db, array $config): array
{
    $config = contentIndexNormalizeConfig($config);
    contentIndexEnsureSchema($db);

    $source = $config['source'];
    $nowStr = $config['now']->format('Y-m-d H:i:s');

    if (!contentIndexScanCompleted($db, $source)) {
        return [
            'action'  => 'noop',
            'source'  => $source,
            'message' => "No completed scan run for source '$source' yet; indexing waits for the scanner.",
            'stats'   => ['indexed' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0, 'links' => 0, 'changes' => 0],
        ];
    }

    if ($config['dry_run']) {
        $params = [];
        $where = contentIndexWorklistWhere($config, $params, $nowStr);
        $stmt = $db->prepare(
            "SELECT COUNT(*), COALESCE(SUM(f.size_bytes), 0)
             FROM files f LEFT JOIN file_contents fc ON fc.file_id = f.id WHERE $where"
        );
        $stmt->execute($params);
        [$count, $bytes] = $stmt->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return [
            'action'     => 'dry_run',
            'source'     => $source,
            'candidates' => (int)$count,
            'bytes'      => (int)$bytes,
            'message'    => sprintf('%s file(s), %s bytes due for indexing (no changes written).', number_format((int)$count), number_format((int)$bytes)),
        ];
    }

    // Belt-and-braces orphan sweep: SQLite foreign keys are per-connection,
    // and not every writer that deletes files rows is guaranteed to run with
    // foreign_keys = ON (the standalone NonSSO scanner, ad-hoc sqlite3
    // sessions). Sweeping here keeps the index — and, via the delete trigger,
    // the FTS table — consistent regardless of who deleted what.
    $sweptContents = $db->exec('DELETE FROM file_contents WHERE file_id NOT IN (SELECT id FROM files)');
    $sweptLinks = $db->exec('DELETE FROM file_links WHERE source_file_id NOT IN (SELECT id FROM files)');
    $sweptTargets = $db->exec(
        'UPDATE file_links SET target_file_id = NULL,
             is_broken = CASE WHEN is_external = 0 THEN 1 ELSE is_broken END
         WHERE target_file_id IS NOT NULL AND target_file_id NOT IN (SELECT id FROM files)'
    );
    if (($sweptContents > 0 || $sweptLinks > 0 || $sweptTargets > 0) && $config['logger'] !== null) {
        ($config['logger'])(sprintf(
            "  orphan sweep: %d content row(s), %d link row(s) removed, %d dangling target(s) re-flagged\n",
            (int)$sweptContents,
            (int)$sweptLinks,
            (int)$sweptTargets
        ));
    }

    $db->prepare(
        'INSERT INTO content_index_runs (source, run_type, started_at, status) VALUES (?, ?, ?, ?)'
    )->execute([$source, $config['full'] ? 'full' : 'incremental', $nowStr, 'running']);
    $runId = (int)$db->lastInsertId();

    $deadline = microtime(true) + $config['max_seconds'];
    $stats = ['indexed' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => 0, 'links' => 0, 'changes' => 0];
    $contentBytes = 0;
    $attempted = [];
    $budgetReached = false;

    while (!$budgetReached) {
        // Widen the fetch window by the attempted count: errored files keep
        // their file_contents-less worklist position, and a fixed LIMIT window
        // full of them would starve every row behind it.
        $chunk = contentIndexWorklist($db, $config, $config['batch'] + count($attempted), $nowStr);
        // A file that errored without recording a file_contents row would be
        // re-selected forever within this invocation — attempt each id once.
        $chunk = array_values(array_filter($chunk, static fn (array $f): bool => !isset($attempted[$f['id']])));
        if ($chunk === []) {
            break;
        }
        foreach ($chunk as $file) {
            if (microtime(true) >= $deadline) {
                $budgetReached = true;
                break;
            }
            $attempted[$file['id']] = true;
            $r = contentIndexIndexFile($db, $file, $config, $runId);
            switch ($r['status']) {
                case 'indexed':
                    $stats['indexed']++;
                    break;
                case 'updated':
                    $stats['updated']++;
                    break;
                case 'unchanged':
                    $stats['unchanged']++;
                    break;
                case 'error':
                    $stats['errors']++;
                    break;
                default:
                    $stats['skipped']++;
                    break;
            }
            $stats['links'] += $r['links'];
            $stats['changes'] += $r['changed'] ? 1 : 0;
            $contentBytes += $r['bytes'];
            if ($r['error'] !== null && $config['logger'] !== null) {
                ($config['logger'])(sprintf("  %s: %s (%s)\n", $r['status'], $file['full_path'], $r['error']));
            }
            $processed = $stats['indexed'] + $stats['updated'] + $stats['unchanged'] + $stats['skipped'] + $stats['errors'];
            if ($config['logger'] !== null && $processed % 200 === 0) {
                ($config['logger'])(sprintf("  %s files processed…\r", number_format($processed)));
            }
        }
    }

    $remaining = contentIndexWorklistCount($db, $config, $nowStr);
    // Files attempted-but-errored this invocation still match the worklist
    // predicate; they are retried next invocation, not "remaining" surprises.
    $db->prepare(
        "UPDATE content_index_runs
         SET completed_at = ?, status = 'completed', files_indexed = ?, files_updated = ?, files_unchanged = ?,
             files_skipped = ?, links_extracted = ?, content_changes = ?, total_content_size = ?,
             worklist_remaining = ?, error_message = ?
         WHERE id = ?"
    )->execute([
        // Real clock, not the (possibly pinned) config timestamp — a long
        // full-reindex invocation's completed_at should reflect when it ended.
        date('Y-m-d H:i:s'), $stats['indexed'], $stats['updated'], $stats['unchanged'],
        $stats['skipped'] + $stats['errors'], $stats['links'], $stats['changes'], $contentBytes,
        $remaining, $stats['errors'] > 0 ? $stats['errors'] . ' file(s) errored; retried next run' : null,
        $runId,
    ]);

    return [
        'action'    => 'completed',
        'run_id'    => $runId,
        'source'    => $source,
        'stats'     => $stats,
        'remaining' => $remaining,
        'message'   => $remaining > 0
            ? sprintf('Budget reached; %s file(s) remaining for the next invocation.', number_format($remaining))
            : null,
    ];
}

/**
 * FTS5 maintenance: run the external-content integrity check, optionally
 * rebuilding the index and re-checking when it fails.
 *
 * @return array{ok:bool, rebuilt:bool, error:?string}
 */
function contentIndexVerifyFts(PDO $db, bool $rebuild = true): array
{
    try {
        $db->exec("INSERT INTO file_contents_fts(file_contents_fts, rank) VALUES('integrity-check', 1)");
        return ['ok' => true, 'rebuilt' => false, 'error' => null];
    } catch (Throwable $e) {
        if (!$rebuild) {
            return ['ok' => false, 'rebuilt' => false, 'error' => $e->getMessage()];
        }
    }
    try {
        $db->exec("INSERT INTO file_contents_fts(file_contents_fts) VALUES('rebuild')");
        $db->exec("INSERT INTO file_contents_fts(file_contents_fts, rank) VALUES('integrity-check', 1)");
        return ['ok' => true, 'rebuilt' => true, 'error' => null];
    } catch (Throwable $e) {
        return ['ok' => false, 'rebuilt' => true, 'error' => $e->getMessage()];
    }
}

/**
 * Phase-0 preflight probe: verify the current process identity can READ file
 * content under a source's scan root (the scanner only ever stat()s, so
 * content readability is otherwise unproven). Picks the smallest indexable
 * candidate from the inventory and times one full read.
 *
 * @param array<string,mixed> $config normalized config
 * @return array{ok:bool, path:?string, bytes:int, ms:float, error:?string}
 */
function contentIndexProbe(PDO $db, array $config): array
{
    $params = [];
    $placeholders = [];
    foreach (array_values($config['extensions']) as $i => $ext) {
        $key = ":ext$i";
        $placeholders[] = $key;
        $params[$key] = $ext;
    }
    $params[':source'] = $config['source'];

    // Prefer the smallest NON-empty candidate: a zero-byte file still proves
    // the ACL check at open(), but an actual content read is stronger proof.
    $stmt = $db->prepare(
        'SELECT full_path FROM files
         WHERE source = :source AND queue_status IS NULL AND size_bytes > 0
           AND lower(extension) IN (' . implode(', ', $placeholders) . ')
         ORDER BY size_bytes ASC, id LIMIT 1'
    );
    $stmt->execute($params);
    $path = $stmt->fetchColumn();
    if ($path === false) {
        $stmt = $db->prepare(
            'SELECT full_path FROM files
             WHERE source = :source AND queue_status IS NULL AND lower(extension) IN (' . implode(', ', $placeholders) . ')
             ORDER BY size_bytes ASC, id LIMIT 1'
        );
        $stmt->execute($params);
        $path = $stmt->fetchColumn();
    }
    if ($path === false) {
        return ['ok' => false, 'path' => null, 'bytes' => 0, 'ms' => 0.0,
            'error' => "no indexable files recorded for source '{$config['source']}' — run the scanner first"];
    }

    $start = microtime(true);
    $data = @file_get_contents((string)$path);
    $ms = (microtime(true) - $start) * 1000;
    if ($data === false) {
        return ['ok' => false, 'path' => (string)$path, 'bytes' => 0, 'ms' => round($ms, 1),
            'error' => error_get_last()['message'] ?? 'read failed'];
    }
    return ['ok' => true, 'path' => (string)$path, 'bytes' => strlen($data), 'ms' => round($ms, 1), 'error' => null];
}

// ---------------------------------------------------------------------------
// Query layer (Phase 2 UI — content-inventory/search.php, links.php)
// ---------------------------------------------------------------------------

/**
 * Turn a user-typed query into safe FTS5 MATCH syntax: each whitespace token
 * becomes a quoted string (implicit AND), with a trailing * preserved as a
 * prefix query. FTS5 operators (AND/OR/NOT/NEAR, parens, columns) are
 * deliberately neutralized — a stray quote or paren from a user must never
 * become a syntax error.
 */
function contentIndexFtsQuery(string $userQuery): string
{
    $tokens = preg_split('/\s+/', trim($userQuery)) ?: [];
    $parts = [];
    foreach ($tokens as $token) {
        $prefix = str_ends_with($token, '*');
        $token = trim($token, '*');
        if ($token === '') {
            continue;
        }
        $quoted = '"' . str_replace('"', '""', $token) . '"';
        $parts[] = $prefix ? $quoted . '*' : $quoted;
    }
    return implode(' ', $parts);
}

/**
 * Search indexed content. Two modes:
 *   'fts'   — ranked FTS5 match over name + content, with highlighted snippets
 *   'exact' — case-sensitive byte match (instr) over content and file name;
 *             context windows are sliced in SQL, never whole documents
 *
 * @param array{query:string, mode?:string, source?:string, extension?:string, page?:int, per_page?:int} $opts
 * @return array{total:int, rows:list<array<string,mixed>>, error:?string}
 */
function contentIndexSearch(PDO $db, array $opts): array
{
    $query = trim($opts['query']);
    $mode = ($opts['mode'] ?? 'fts') === 'exact' ? 'exact' : 'fts';
    $source = trim($opts['source'] ?? '');
    $extension = strtolower(trim($opts['extension'] ?? ''));
    $perPage = max(1, min(200, (int)($opts['per_page'] ?? 50)));
    $offset = (max(1, (int)($opts['page'] ?? 1)) - 1) * $perPage;

    $empty = ['total' => 0, 'rows' => [], 'error' => null];
    if ($query === '') {
        return $empty;
    }

    $filters = '';
    $params = [];
    if ($source !== '') {
        $filters .= ' AND f.source = :source';
        $params[':source'] = $source;
    }
    if ($extension !== '') {
        $filters .= ' AND lower(f.extension) = :ext';
        $params[':ext'] = str_starts_with($extension, '.') ? $extension : '.' . $extension;
    }

    try {
        if ($mode === 'fts') {
            $match = contentIndexFtsQuery($query);
            if ($match === '') {
                return $empty;
            }
            $params[':match'] = $match;
            $from = 'FROM file_contents_fts
                JOIN file_contents fc ON fc.id = file_contents_fts.rowid
                JOIN files f ON f.id = fc.file_id
                WHERE file_contents_fts MATCH :match' . $filters;
            $countStmt = $db->prepare("SELECT COUNT(*) $from");
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();

            $stmt = $db->prepare(
                "SELECT f.id, f.name, f.full_path, f.directory, f.extension, f.size_bytes, f.modified_at,
                        f.source, f.root_folder, fc.encoding, fc.content_size, fc.indexed_at,
                        snippet(file_contents_fts, 2, '[MARK]', '[/MARK]', ' … ', 14) AS context
                 $from
                 ORDER BY bm25(file_contents_fts)
                 LIMIT $perPage OFFSET $offset"
            );
            $stmt->execute($params);
        } else {
            $params[':needle'] = $query;
            $from = 'FROM file_contents fc
                JOIN files f ON f.id = fc.file_id
                WHERE (instr(fc.content, :needle) > 0 OR instr(f.name, :needle) > 0)' . $filters;
            $countStmt = $db->prepare("SELECT COUNT(*) $from");
            $countStmt->execute($params);
            $total = (int)$countStmt->fetchColumn();

            // Context sliced in SQL — pulling whole documents for a result
            // page could be hundreds of MB.
            $stmt = $db->prepare(
                "SELECT f.id, f.name, f.full_path, f.directory, f.extension, f.size_bytes, f.modified_at,
                        f.source, f.root_folder, fc.encoding, fc.content_size, fc.indexed_at,
                        CASE WHEN instr(fc.content, :needle) > 0
                             THEN substr(fc.content, max(1, instr(fc.content, :needle) - 80), 240)
                             ELSE '' END AS context
                 $from
                 ORDER BY f.full_path
                 LIMIT $perPage OFFSET $offset"
            );
            $stmt->execute($params);
        }
    } catch (Throwable $e) {
        return ['total' => 0, 'rows' => [], 'error' => $e->getMessage()];
    }

    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = $row;
    }
    return ['total' => $total, 'rows' => $rows, 'error' => null];
}

/**
 * Headline numbers for the dashboard card and the links page.
 *
 * @return array{indexed_files:int, content_bytes:int, links:int, broken:int, broken_urls:int, broken_files:int, external:int, last_run:array<string,mixed>|null}
 */
function contentIndexStats(PDO $db, string $source = ''): array
{
    $hasIndex = (bool)$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='file_contents'")->fetchColumn();
    if (!$hasIndex) {
        return ['indexed_files' => 0, 'content_bytes' => 0, 'links' => 0, 'broken' => 0, 'broken_urls' => 0, 'broken_files' => 0, 'external' => 0, 'last_run' => null];
    }

    $fileWhere = $source !== '' ? ' WHERE f.source = :source' : '';
    $params = $source !== '' ? [':source' => $source] : [];

    $fcStmt = $db->prepare(
        "SELECT COUNT(*), COALESCE(SUM(fc.content_size), 0)
         FROM file_contents fc JOIN files f ON f.id = fc.file_id" . $fileWhere
    );
    $fcStmt->execute($params);
    [$indexedFiles, $contentBytes] = $fcStmt->fetch(PDO::FETCH_NUM) ?: [0, 0];

    $urlShaped = "(l.normalized_target LIKE 'http://%' OR l.normalized_target LIKE 'https://%' OR l.normalized_target LIKE '/%')";
    $linkStmt = $db->prepare(
        "SELECT COUNT(*),
                COALESCE(SUM(CASE WHEN l.is_broken = 1 THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN l.is_broken = 1 AND $urlShaped THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(CASE WHEN l.is_broken = 1 AND NOT $urlShaped THEN 1 ELSE 0 END), 0),
                COALESCE(SUM(l.is_external), 0)
         FROM file_links l JOIN files f ON f.id = l.source_file_id" . $fileWhere
    );
    $linkStmt->execute($params);
    [$links, $broken, $brokenUrls, $brokenFiles, $external] = $linkStmt->fetch(PDO::FETCH_NUM) ?: [0, 0, 0, 0, 0];

    $runSql = 'SELECT * FROM content_index_runs' . ($source !== '' ? ' WHERE source = :source' : '') . ' ORDER BY id DESC LIMIT 1';
    $runStmt = $db->prepare($runSql);
    $runStmt->execute($params);
    $lastRun = $runStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    return [
        'indexed_files' => (int)$indexedFiles,
        'content_bytes' => (int)$contentBytes,
        'links'         => (int)$links,
        'broken'        => (int)$broken,
        'broken_urls'   => (int)$brokenUrls,
        'broken_files'  => (int)$brokenFiles,
        'external'      => (int)$external,
        'last_run'      => $lastRun,
    ];
}

/**
 * SQL fragment narrowing broken-link rows to one kind:
 *   'urls'  — address-shaped targets (absolute http(s), protocol-relative, or
 *             root-relative): dead URLs a person authored into content — the
 *             report most people mean by "broken links"
 *   'files' — document-relative paths: in-package integrity breakage
 *   'all'   — no narrowing
 */
function contentIndexBrokenKindPredicate(string $kind): string
{
    $urlShaped = "(l.normalized_target LIKE 'http://%' OR l.normalized_target LIKE 'https://%' OR l.normalized_target LIKE '/%')";
    if ($kind === 'urls') {
        return ' AND ' . $urlShaped;
    }
    if ($kind === 'files') {
        return ' AND NOT ' . $urlShaped;
    }
    return '';
}

/**
 * Broken link targets, most-referenced first (the fix-first worklist).
 * Grouped by the CANONICAL resolved identity when available, so different
 * spellings of one dead target ('../embc/x.pdf', '/learning/a/embc/x.pdf')
 * collapse into a single row; unresolved rows group by normalized_target.
 *
 * @return array{total:int, rows:list<array{normalized_target:string, resolved_source:?string, resolved_path:?string, occurrences:int, files:int}>}
 */
function contentIndexBrokenLinkTargets(PDO $db, string $source, int $limit, int $offset, string $kind = 'all'): array
{
    $where = 'WHERE l.is_broken = 1' . contentIndexBrokenKindPredicate($kind)
        . ($source !== '' ? ' AND f.source = :source' : '');
    $params = $source !== '' ? [':source' => $source] : [];
    $groupKey = "COALESCE(l.resolved_source || '|' || l.resolved_path, l.normalized_target)";

    $countStmt = $db->prepare(
        "SELECT COUNT(DISTINCT $groupKey)
         FROM file_links l JOIN files f ON f.id = l.source_file_id $where"
    );
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT MIN(l.normalized_target) AS normalized_target,
                l.resolved_source, l.resolved_path,
                COUNT(*) AS occurrences, COUNT(DISTINCT l.source_file_id) AS files
         FROM file_links l JOIN files f ON f.id = l.source_file_id
         $where
         GROUP BY $groupKey
         ORDER BY occurrences DESC, $groupKey
         LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset)
    );
    $stmt->execute($params);

    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'normalized_target' => (string)$row['normalized_target'],
            'resolved_source'   => $row['resolved_source'] !== null ? (string)$row['resolved_source'] : null,
            'resolved_path'     => $row['resolved_path'] !== null ? (string)$row['resolved_path'] : null,
            'occurrences'       => (int)$row['occurrences'],
            'files'             => (int)$row['files'],
        ];
    }
    return ['total' => $total, 'rows' => $rows];
}

/**
 * Flat broken-link occurrences (optionally drilled into one target, by
 * canonical resolved identity or by normalized spelling).
 *
 * @param array{source?:string, target?:string, resolved_source?:string, resolved_path?:string, kind?:string, page?:int, per_page?:int} $opts
 * @return array{total:int, rows:list<array<string,mixed>>}
 */
function contentIndexBrokenLinks(PDO $db, array $opts): array
{
    $source = trim($opts['source'] ?? '');
    $target = trim($opts['target'] ?? '');
    $resolvedSource = trim($opts['resolved_source'] ?? '');
    $resolvedPath = trim($opts['resolved_path'] ?? '');
    $perPage = max(1, min(200, (int)($opts['per_page'] ?? 50)));
    $offset = (max(1, (int)($opts['page'] ?? 1)) - 1) * $perPage;

    $where = 'WHERE l.is_broken = 1' . contentIndexBrokenKindPredicate(trim($opts['kind'] ?? 'all'));
    $params = [];
    if ($source !== '') {
        $where .= ' AND f.source = :source';
        $params[':source'] = $source;
    }
    if ($resolvedPath !== '') {
        $where .= ' AND l.resolved_source = :rsrc AND l.resolved_path = :rpath';
        $params[':rsrc'] = $resolvedSource;
        $params[':rpath'] = $resolvedPath;
    } elseif ($target !== '') {
        $where .= ' AND l.normalized_target = :target';
        $params[':target'] = $target;
    }

    $countStmt = $db->prepare("SELECT COUNT(*) FROM file_links l JOIN files f ON f.id = l.source_file_id $where");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT l.raw_target, l.normalized_target, l.link_type, l.context, l.line_number, l.byte_offset,
                f.id AS file_id, f.name, f.full_path, f.directory, f.source, f.root_folder
         FROM file_links l JOIN files f ON f.id = l.source_file_id
         $where
         ORDER BY f.full_path, l.byte_offset
         LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($params);

    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = $row;
    }
    return ['total' => $total, 'rows' => $rows];
}

/**
 * External link targets aggregated by host (mailto:/tel: grouped by scheme),
 * most-linked first. Distinct-target aggregation happens in SQL; host
 * extraction on the (much smaller) distinct set happens here.
 *
 * @return list<array{host:string, links:int, targets:int}>
 */
function contentIndexExternalDomains(PDO $db, string $source = ''): array
{
    $where = 'WHERE l.is_external = 1' . ($source !== '' ? ' AND f.source = :source' : '');
    $params = $source !== '' ? [':source' => $source] : [];

    $stmt = $db->prepare(
        "SELECT l.normalized_target, COUNT(*) AS n
         FROM file_links l JOIN files f ON f.id = l.source_file_id
         $where GROUP BY l.normalized_target"
    );
    $stmt->execute($params);

    $domains = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $target = (string)$row['normalized_target'];
        if (preg_match('#^(?:[a-z][a-z0-9+.-]*:)?//([^/?]+)#i', $target, $m)) {
            $host = strtolower($m[1]);
        } elseif (preg_match('#^([a-z][a-z0-9+.-]*):#i', $target, $m)) {
            $host = strtolower($m[1]) . ':';
        } else {
            $host = '(other)';
        }
        $domains[$host] ??= ['host' => $host, 'links' => 0, 'targets' => 0];
        $domains[$host]['links'] += (int)$row['n'];
        $domains[$host]['targets']++;
    }
    usort($domains, static fn (array $a, array $b): int => $b['links'] <=> $a['links']);
    return $domains;
}

/**
 * "Who links to this URL?" — the cross-reference lookup.
 *
 * The pasted URL is resolved against the inventory first: when it maps to a
 * known file, inbound links are found via target_file_id, which catches every
 * spelling (relative, root-relative, absolute, default-document). Otherwise
 * it is treated as an external target and matched on normalized_target.
 *
 * @param array<string,array{scan_root:string, base_url:string}> $sources
 * @param array{page?:int, per_page?:int} $opts
 * @return array{kind:string, file:array<string,mixed>|null, total:int, rows:list<array<string,mixed>>, resolved_source?:string, resolved_path?:string}
 */
function contentIndexUrlLookup(PDO $db, string $url, array $sources, array $opts = []): array
{
    $perPage = max(1, min(200, (int)($opts['per_page'] ?? 50)));
    $offset = (max(1, (int)($opts['page'] ?? 1)) - 1) * $perPage;

    $norm = contentIndexNormalizeTarget($url);
    if ($norm === '') {
        return ['kind' => 'none', 'file' => null, 'total' => 0, 'rows' => []];
    }

    // Resolve to an inventory file if possible (per source; a synthetic
    // root-level source file makes bare relative paths resolve too). Even
    // when no file exists, keep the canonical identity the URL WOULD have —
    // that is how inbound links to a DEAD location are found.
    $targetFileId = null;
    $canonSource = null;
    $canonPath = null;
    foreach ($sources as $key => $cfg) {
        if ($cfg['scan_root'] === '' || $cfg['base_url'] === '') {
            continue;
        }
        $pseudo = ['full_path' => rtrim($cfg['scan_root'], '/\\') . '/lookup.html', 'source' => (string)$key];
        $resolved = contentIndexResolveTarget($db, $pseudo, $norm, [
            'sources' => $sources, 'scan_root' => $cfg['scan_root'], 'base_url' => $cfg['base_url'],
        ]);
        if ($resolved['target_file_id'] !== null) {
            $targetFileId = $resolved['target_file_id'];
            $canonSource = $resolved['resolved_source'];
            $canonPath = $resolved['resolved_path'];
            break;
        }
        if ($canonPath === null && $resolved['resolved_path'] !== null && $resolved['resolved_path'] !== '') {
            $canonSource = $resolved['resolved_source'];
            $canonPath = $resolved['resolved_path'];
        }
    }

    if ($targetFileId !== null) {
        $fileStmt = $db->prepare('SELECT * FROM files WHERE id = ?');
        $fileStmt->execute([$targetFileId]);
        $file = $fileStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // target_file_id catches links resolved when indexed; the canonical
        // identity additionally catches links recorded while the target was
        // missing and not re-extracted since it came back.
        $where = 'l.target_file_id = :id OR (l.resolved_source = :rs AND l.resolved_path = :rp)';
        $params = [':id' => $targetFileId, ':rs' => (string)$canonSource, ':rp' => (string)$canonPath];

        $countStmt = $db->prepare("SELECT COUNT(*) FROM file_links l WHERE $where");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT l.raw_target, l.normalized_target, l.link_type, l.context, l.line_number, l.byte_offset, l.is_broken,
                    f.id AS file_id, f.name, f.full_path, f.directory, f.source, f.root_folder
             FROM file_links l JOIN files f ON f.id = l.source_file_id
             WHERE $where
             ORDER BY f.full_path, l.byte_offset
             LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute($params);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $row;
        }
        return ['kind' => 'internal', 'file' => $file, 'total' => $total, 'rows' => $rows];
    }

    // No such file, but the URL maps to a location INSIDE the inventory:
    // find everyone linking to that dead location via the canonical identity
    // (the paste-a-404 migration workflow).
    if ($canonPath !== null) {
        $countStmt = $db->prepare('SELECT COUNT(*) FROM file_links WHERE resolved_source = ? AND resolved_path = ?');
        $countStmt->execute([$canonSource, $canonPath]);
        $total = (int)$countStmt->fetchColumn();

        $stmt = $db->prepare(
            "SELECT l.raw_target, l.normalized_target, l.link_type, l.context, l.line_number, l.byte_offset, l.is_broken,
                    f.id AS file_id, f.name, f.full_path, f.directory, f.source, f.root_folder
             FROM file_links l JOIN files f ON f.id = l.source_file_id
             WHERE l.resolved_source = ? AND l.resolved_path = ?
             ORDER BY f.full_path, l.byte_offset
             LIMIT $perPage OFFSET $offset"
        );
        $stmt->execute([$canonSource, $canonPath]);
        $rows = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rows[] = $row;
        }
        return ['kind' => 'missing', 'file' => null, 'total' => $total, 'rows' => $rows,
            'resolved_source' => (string)$canonSource, 'resolved_path' => (string)$canonPath];
    }

    $countStmt = $db->prepare('SELECT COUNT(*) FROM file_links WHERE normalized_target = ?');
    $countStmt->execute([$norm]);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $db->prepare(
        "SELECT l.raw_target, l.normalized_target, l.link_type, l.context, l.line_number, l.byte_offset, l.is_broken,
                f.id AS file_id, f.name, f.full_path, f.directory, f.source, f.root_folder
         FROM file_links l JOIN files f ON f.id = l.source_file_id
         WHERE l.normalized_target = ?
         ORDER BY f.full_path, l.byte_offset
         LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute([$norm]);
    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = $row;
    }
    return ['kind' => 'external', 'file' => null, 'total' => $total, 'rows' => $rows];
}
