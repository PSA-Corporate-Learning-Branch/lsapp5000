<?php

/**
 * Unified Link Search (#307 Phase 4)
 *
 * One question, both planes: "who links to this URL?" answered across the
 * production filesystem index (file_links, content_inventory.db) AND the
 * course-repo index (repo_links, main DB) — a service-layer merge over two
 * PDO handles, per the getSecondaryDb() convention (no ATTACH).
 *
 * The two planes match differently, on purpose:
 *   - Filesystem: the pasted URL is RESOLVED to an inventory file when
 *     possible, and inbound links are found via target_file_id — catching
 *     every spelling (relative, root-relative, absolute, default-document).
 *     Delegates to contentIndexUrlLookup().
 *   - Repos: repo content references the production sites by URL, so the
 *     match is normalized_target equality against a SET of spellings derived
 *     from the pasted URL (scheme variants, root-relative path form,
 *     protocol-relative) — see linkSearchNormalizedForms().
 *
 * All functions are prefixed linkSearch*. Guarded against either plane's
 * tables being absent (fresh installs, partial deploys): a missing plane
 * contributes zero rows, never an error.
 */

require_once __DIR__ . '/content_index_service.php';

/**
 * The set of normalized spellings a link to $url could carry in stored
 * content. Always includes the normalized input itself; absolute URLs on a
 * configured source host gain scheme-variant, protocol-relative, and
 * root-relative path forms; root-relative inputs under a source's base path
 * gain the absolute forms.
 *
 * @param array<string,array{scan_root:string, base_url:string}> $sources
 * @return list<string>
 */
function linkSearchNormalizedForms(string $url, array $sources): array
{
    $n = contentIndexNormalizeTarget(trim($url));
    if ($n === '') {
        return [];
    }
    $forms = [$n => true];

    if (str_starts_with($n, 'https://')) {
        $forms['http://' . substr($n, 8)] = true;
    } elseif (str_starts_with($n, 'http://')) {
        $forms['https://' . substr($n, 7)] = true;
    }

    if (preg_match('#^https?://([^/]+)(/.*)?$#', $n, $m)) {
        $host = strtolower($m[1]);
        $path = ($m[2] ?? '') !== '' ? $m[2] : '/';
        foreach ($sources as $src) {
            $base = contentIndexBaseUrlParts($src['base_url']);
            if ($base['host'] !== '' && $base['host'] === $host) {
                $forms[$path] = true;
                $forms['//' . $host . $path] = true;
                break;
            }
        }
    } elseif (str_starts_with($n, '/') && !str_starts_with($n, '//')) {
        foreach ($sources as $src) {
            $base = contentIndexBaseUrlParts($src['base_url']);
            $prefix = rtrim($base['path'], '/') . '/';
            if ($base['host'] !== '' && stripos($n, $prefix) === 0) {
                $forms['https://' . $base['host'] . $n] = true;
                $forms['http://' . $base['host'] . $n] = true;
                $forms['//' . $base['host'] . $n] = true;
            }
        }
    }

    return array_keys($forms);
}

/**
 * Occurrences of any of the given normalized spellings in the course-repo
 * link index. Zero rows when the repo index tables are absent.
 *
 * @param list<string> $forms
 * @param array{page?:int, per_page?:int} $opts
 * @return array{total:int, rows:list<array<string,mixed>>}
 */
function linkSearchRepoOccurrences(PDO $mainDb, array $forms, array $opts = []): array
{
    $empty = ['total' => 0, 'rows' => []];
    if ($forms === []) {
        return $empty;
    }
    $hasTable = (bool)$mainDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='repo_links'")->fetchColumn();
    if (!$hasTable) {
        return $empty;
    }

    $perPage = max(1, min(200, (int)($opts['per_page'] ?? 50)));
    $offset = (max(1, (int)($opts['page'] ?? 1)) - 1) * $perPage;

    $placeholders = implode(', ', array_fill(0, count($forms), '?'));

    $countStmt = $mainDb->prepare("SELECT COUNT(*) FROM repo_links WHERE normalized_target IN ($placeholders)");
    $countStmt->execute($forms);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $mainDb->prepare(
        "SELECT l.raw_target, l.normalized_target, l.link_type, l.context, l.line_number, l.byte_offset,
                l.is_broken, l.path, r.full_name, r.default_branch
         FROM repo_links l
         JOIN github_repos r ON r.id = l.repo_id
         WHERE l.normalized_target IN ($placeholders)
         ORDER BY r.full_name, l.path, l.byte_offset
         LIMIT $perPage OFFSET $offset"
    );
    $stmt->execute($forms);
    $rows = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = $row;
    }
    return ['total' => $total, 'rows' => $rows];
}

/**
 * The unified lookup: filesystem occurrences (resolution-based) plus
 * course-repo occurrences (spelling-set match), independently paginated.
 *
 * @param array<string,array{scan_root:string, base_url:string}> $sources
 * @param array{fs_page?:int, repo_page?:int, per_page?:int} $opts
 * @return array{forms:list<string>, fs:array{kind:string, file:array<string,mixed>|null, total:int, rows:list<array<string,mixed>>, resolved_source?:string, resolved_path?:string}, repos:array{total:int, rows:list<array<string,mixed>>}}
 */
function linkSearchLookup(PDO $mainDb, PDO $contentDb, string $url, array $sources, array $opts = []): array
{
    $perPage = max(1, min(200, (int)($opts['per_page'] ?? 50)));
    $forms = linkSearchNormalizedForms($url, $sources);

    $fsHasTables = (bool)$contentDb->query("SELECT name FROM sqlite_master WHERE type='table' AND name='file_links'")->fetchColumn();
    $fs = $fsHasTables
        ? contentIndexUrlLookup($contentDb, $url, $sources, ['page' => (int)($opts['fs_page'] ?? 1), 'per_page' => $perPage])
        : ['kind' => 'none', 'file' => null, 'total' => 0, 'rows' => []];

    $repos = linkSearchRepoOccurrences($mainDb, $forms, ['page' => (int)($opts['repo_page'] ?? 1), 'per_page' => $perPage]);

    return ['forms' => $forms, 'fs' => $fs, 'repos' => $repos];
}

/**
 * GitHub blob URL for a repo occurrence row (file at the indexed line).
 *
 * @param array<string,mixed> $row linkSearchRepoOccurrences row
 */
function linkSearchRepoBlobUrl(array $row): string
{
    $url = 'https://github.com/' . $row['full_name'] . '/blob/'
        . rawurlencode((string)($row['default_branch'] ?? 'main')) . '/'
        . str_replace('%2F', '/', rawurlencode((string)$row['path']));
    if ((int)($row['line_number'] ?? 0) > 0) {
        $url .= '#L' . (int)$row['line_number'];
    }
    return $url;
}
