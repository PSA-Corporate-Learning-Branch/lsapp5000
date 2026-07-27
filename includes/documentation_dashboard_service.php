<?php

/**
 * Read-only query layer for the Documentation Dashboard (#332).
 *
 * All figures are for *active* pages — archived pages (under docs/archive/) are
 * excluded from the activity/coverage widgets and reported only as a stat.
 * github_docs.synced_at is a reliable last-real-change timestamp: the bulk sync
 * skips unchanged files by sha, so it moves only when content actually changes.
 */

require_once __DIR__ . '/config.php';

const DOC_DASHBOARD_ACTIVE = "path NOT LIKE 'docs/archive/%'";

/**
 * @return array{total:int,folders:int,owned:int,unowned:int,bookmarks:int,function_linked:int,archived:int}
 */
function documentationDashboardStats(PDO $db): array
{
    $active = DOC_DASHBOARD_ACTIVE;
    $one = static fn (string $sql): int => (int)$db->query($sql)->fetchColumn();

    $total = $one("SELECT COUNT(*) FROM github_docs WHERE $active");
    $owned = $one(
        "SELECT COUNT(*) FROM documentation_page_owners o
         JOIN github_docs d ON d.path = o.doc_path WHERE d.$active"
    );

    return [
        'total'           => $total,
        'folders'         => $one("SELECT COUNT(DISTINCT directory) FROM github_docs WHERE $active"),
        'owned'           => $owned,
        'unowned'         => max(0, $total - $owned),
        'bookmarks'       => $one('SELECT COUNT(*) FROM documentation_bookmarks'),
        'function_linked' => $one('SELECT COUNT(DISTINCT doc_path) FROM functions_documentation'),
        'archived'        => $one("SELECT COUNT(*) FROM github_docs WHERE path LIKE 'docs/archive/%'"),
    ];
}

/**
 * @return list<array{path:string,title:string,directory:string,synced_at:string}>
 */
function documentationDashboardRecentlyUpdated(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT path, title, directory, synced_at FROM github_docs
         WHERE " . DOC_DASHBOARD_ACTIVE . "
         ORDER BY synced_at DESC, path ASC LIMIT ?"
    );
    $stmt->execute([$limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return list<array{path:string,title:string,synced_at:string}>
 */
function documentationDashboardStalest(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        "SELECT path, title, synced_at FROM github_docs
         WHERE " . DOC_DASHBOARD_ACTIVE . "
         ORDER BY synced_at ASC, path ASC LIMIT ?"
    );
    $stmt->execute([$limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return list<array{doc_path:string,title:string,owner_name:string,owner_idir:string,claimed_at:string}>
 */
function documentationDashboardRecentClaims(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        'SELECT o.doc_path, o.claimed_at, p.idir AS owner_idir,
                COALESCE(p.name, p.idir) AS owner_name, d.title
         FROM documentation_page_owners o
         JOIN people p ON p.id = o.person_id
         LEFT JOIN github_docs d ON d.path = o.doc_path
         ORDER BY o.claimed_at DESC, o.doc_path ASC LIMIT ?'
    );
    $stmt->execute([$limit]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'doc_path'    => (string)$row['doc_path'],
            'title'       => $row['title'] !== null ? (string)$row['title'] : (string)$row['doc_path'],
            'owner_name'  => (string)$row['owner_name'],
            'owner_idir'  => (string)$row['owner_idir'],
            'claimed_at'  => (string)$row['claimed_at'],
        ];
    }
    return $out;
}

/**
 * @return list<array{idir:string,name:string,count:int}>
 */
function documentationDashboardOwnersLeaderboard(PDO $db, int $limit = 15): array
{
    $stmt = $db->prepare(
        'SELECT p.idir, COALESCE(p.name, p.idir) AS name, COUNT(*) AS cnt
         FROM documentation_page_owners o
         JOIN people p ON p.id = o.person_id
         GROUP BY o.person_id
         ORDER BY cnt DESC, name ASC LIMIT ?'
    );
    $stmt->execute([$limit]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = ['idir' => (string)$row['idir'], 'name' => (string)$row['name'], 'count' => (int)$row['cnt']];
    }
    return $out;
}

/**
 * Active pages with no owner — the coverage worklist.
 *
 * @return list<array{path:string,title:string,directory:string}>
 */
function documentationDashboardUnownedPages(PDO $db, int $limit = 100): array
{
    $stmt = $db->prepare(
        "SELECT d.path, d.title, d.directory FROM github_docs d
         LEFT JOIN documentation_page_owners o ON o.doc_path = d.path
         WHERE o.doc_path IS NULL AND d." . DOC_DASHBOARD_ACTIVE . "
         ORDER BY d.title COLLATE NOCASE LIMIT ?"
    );
    $stmt->execute([$limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * @return list<array{doc_path:string,title:string,count:int}>
 */
function documentationDashboardMostBookmarked(PDO $db, int $limit = 10): array
{
    $stmt = $db->prepare(
        'SELECT b.doc_path, COUNT(*) AS cnt, d.title
         FROM documentation_bookmarks b
         LEFT JOIN github_docs d ON d.path = b.doc_path
         GROUP BY b.doc_path
         ORDER BY cnt DESC, b.doc_path ASC LIMIT ?'
    );
    $stmt->execute([$limit]);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'doc_path' => (string)$row['doc_path'],
            'title'    => $row['title'] !== null ? (string)$row['title'] : (string)$row['doc_path'],
            'count'    => (int)$row['cnt'],
        ];
    }
    return $out;
}

/**
 * @return list<array{directory:string,count:int}>
 */
function documentationDashboardByFolder(PDO $db): array
{
    $rows = $db->query(
        "SELECT directory, COUNT(*) AS cnt FROM github_docs
         WHERE " . DOC_DASHBOARD_ACTIVE . "
         GROUP BY directory ORDER BY cnt DESC, directory ASC"
    )->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $row) {
        $out[] = ['directory' => (string)$row['directory'], 'count' => (int)$row['cnt']];
    }
    return $out;
}

/**
 * Functions that have at least one active (existing, non-archived) linked doc,
 * with those docs — ordered by category then function name. Powers the
 * "Docs by function" coverage card.
 *
 * @return array<int,array{id:int,category:string,name:string,docs:array<int,array{path:string,title:string}>}>
 */
function documentationDashboardDocsByFunction(PDO $db): array
{
    $rows = $db->query(
        "SELECT f.id, f.category, f.name, gd.path AS doc_path, gd.title AS doc_title
         FROM functions f
         JOIN functions_documentation fd ON fd.function_id = f.id
         JOIN github_docs gd ON gd.path = fd.doc_path
         WHERE gd.path NOT LIKE 'docs/archive/%'
         ORDER BY f.category, f.name, gd.title COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    $byFunction = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (!isset($byFunction[$id])) {
            $byFunction[$id] = [
                'id' => $id,
                'category' => (string)$row['category'],
                'name' => (string)$row['name'],
                'docs' => [],
            ];
        }
        $byFunction[$id]['docs'][] = ['path' => (string)$row['doc_path'], 'title' => (string)$row['doc_title']];
    }
    return array_values($byFunction);
}

/**
 * Functions with no active linked doc — a coverage worklist mirroring the
 * unowned-pages card. Ordered by category then name.
 *
 * @return array<int,array{id:int,category:string,name:string}>
 */
function documentationDashboardFunctionsWithoutDocs(PDO $db): array
{
    $rows = $db->query(
        "SELECT f.id, f.category, f.name
         FROM functions f
         WHERE NOT EXISTS (
             SELECT 1 FROM functions_documentation fd
             JOIN github_docs gd ON gd.path = fd.doc_path
             WHERE fd.function_id = f.id AND gd.path NOT LIKE 'docs/archive/%'
         )
         ORDER BY f.category, f.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_map(
        static fn (array $r): array => ['id' => (int)$r['id'], 'category' => (string)$r['category'], 'name' => (string)$r['name']],
        $rows
    );
}

/**
 * Each team scoped to at least one documentation section, with its section count
 * and distinct active-doc count (via section→team). Ordered by doc count desc.
 *
 * @return array<int,array{team_id:string,team_name:string,section_count:int,doc_count:int}>
 */
function documentationDashboardDocsByTeam(PDO $db): array
{
    $rows = $db->query(
        "SELECT t.id AS team_id, t.name AS team_name,
                COUNT(DISTINCT st.section_id) AS section_count,
                COUNT(DISTINCT CASE WHEN gd.path NOT LIKE 'docs/archive/%' THEN sp.doc_path END) AS doc_count
         FROM doc_section_teams st
         JOIN teams t ON t.id = st.team_id
         LEFT JOIN doc_section_pages sp ON sp.section_id = st.section_id
         LEFT JOIN github_docs gd ON gd.path = sp.doc_path
         GROUP BY t.id
         ORDER BY doc_count DESC, t.name"
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_map(
        static fn (array $r): array => [
            'team_id' => (string)$r['team_id'],
            'team_name' => (string)$r['team_name'],
            'section_count' => (int)$r['section_count'],
            'doc_count' => (int)$r['doc_count'],
        ],
        $rows
    );
}

/**
 * Active docs with no app-side label — not linked to any function and in no section
 * (so in no team either, since team scope is via sections). These are the landing's
 * "Unfiled" bucket (#367 Phase 2): reachable, but a nudge to organise them. Archived
 * pages and the root README are excluded. Ordered by title.
 *
 * @return array<int,array{path:string,title:string}>
 */
function documentationUnfiledPages(PDO $db): array
{
    $rows = $db->query(
        "SELECT gd.path, gd.title
         FROM github_docs gd
         WHERE gd.path NOT LIKE 'docs/archive/%'
           AND gd.path != 'docs/README.md'
           AND NOT EXISTS (SELECT 1 FROM functions_documentation fd WHERE fd.doc_path = gd.path)
           AND NOT EXISTS (SELECT 1 FROM doc_section_pages sp WHERE sp.doc_path = gd.path)
         ORDER BY gd.title COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    return array_map(
        static fn (array $r): array => ['path' => (string)$r['path'], 'title' => (string)$r['title']],
        $rows
    );
}

/**
 * Every active doc with its app-side linkages flattened for the landing's
 * "Browse by type" sortable table (#372): the section names, team names (via
 * section→team), and function names it carries, each as a sorted list of distinct
 * names. Archived pages and the root README are excluded; ordered by title. Group
 * the result with documentationGroupByType() to split it per type — the linkage
 * fields ride through and become the table's Section/Team and Function columns.
 *
 * @return list<array{path:string,title:string,sections:list<string>,teams:list<string>,functions:list<string>}>
 */
function documentationDocsWithLinkages(PDO $db): array
{
    // Distinct names are concatenated with a unit-separator (char(31)) rather than
    // a comma so a name containing a comma can't split into phantom entries. Each
    // list is sorted for stable display; the joined string is also the sort key.
    $rows = $db->query(
        "SELECT gd.path, gd.title,
            (SELECT GROUP_CONCAT(name, char(31)) FROM (
                SELECT DISTINCT s.name AS name
                FROM doc_section_pages sp JOIN doc_sections s ON s.id = sp.section_id
                WHERE sp.doc_path = gd.path
            )) AS sections,
            (SELECT GROUP_CONCAT(name, char(31)) FROM (
                SELECT DISTINCT t.name AS name
                FROM doc_section_pages sp
                JOIN doc_section_teams st ON st.section_id = sp.section_id
                JOIN teams t ON t.id = st.team_id
                WHERE sp.doc_path = gd.path
            )) AS teams,
            (SELECT GROUP_CONCAT(name, char(31)) FROM (
                SELECT DISTINCT f.name AS name
                FROM functions_documentation fd JOIN functions f ON f.id = fd.function_id
                WHERE fd.doc_path = gd.path
            )) AS functions
         FROM github_docs gd
         WHERE gd.path NOT LIKE 'docs/archive/%'
           AND gd.path != 'docs/README.md'
         ORDER BY gd.title COLLATE NOCASE"
    )->fetchAll(PDO::FETCH_ASSOC);

    $split = static function ($csv): array {
        if (!is_string($csv) || $csv === '') {
            return [];
        }
        $parts = array_values(array_filter(
            array_map('trim', explode("\x1f", $csv)),
            static fn (string $v): bool => $v !== ''
        ));
        sort($parts, SORT_NATURAL | SORT_FLAG_CASE);
        return $parts;
    };

    return array_map(
        static fn (array $r): array => [
            'path' => (string)$r['path'],
            'title' => (string)$r['title'],
            'sections' => $split($r['sections'] ?? null),
            'teams' => $split($r['teams'] ?? null),
            'functions' => $split($r['functions'] ?? null),
        ],
        $rows
    );
}

/**
 * Progressive-disclosure section registry (#357) — pure, DB-free. The docs
 * dashboard renders one section at a time; these keys drive the ?section= route,
 * the sidebar nav, and the per-section loader below.
 *
 * @return array<string,array{label:string,icon:string,description:string}>
 */
function documentationDashboardSections(): array
{
    return [
        'overview' => [
            'label' => 'Overview',
            'icon' => 'bi-speedometer2',
            'description' => 'Totals at a glance and how pages spread across folders.',
        ],
        'ownership' => [
            'label' => 'Ownership',
            'icon' => 'bi-person-check',
            'description' => 'Who owns what, recent claims, and the pages still needing an owner.',
        ],
        'activity' => [
            'label' => 'Activity',
            'icon' => 'bi-clock-history',
            'description' => 'Freshly updated pages, the stalest ones, and what readers bookmark most.',
        ],
        'linkages' => [
            'label' => 'Linkages',
            'icon' => 'bi-diagram-3',
            'description' => 'How docs connect to org functions and teams, and where coverage is thin.',
        ],
    ];
}

/**
 * Load only the datasets the given section renders (#357), so the dashboard never
 * runs all of the per-widget queries for a single view. The Overview stat tiles
 * come from documentationDashboardStats(), loaded separately as they also feed the
 * nav badges. Returns [] for an unrecognised section.
 *
 * @return array<string,mixed>
 */
function documentationDashboardLoadSection(PDO $db, string $section): array
{
    switch ($section) {
        case 'overview':
            return ['byFolder' => documentationDashboardByFolder($db)];
        case 'ownership':
            return [
                'owners' => documentationDashboardOwnersLeaderboard($db, 15),
                'claims' => documentationDashboardRecentClaims($db, 10),
                'unowned' => documentationDashboardUnownedPages($db, 100),
            ];
        case 'activity':
            return [
                'recentlyUpdated' => documentationDashboardRecentlyUpdated($db, 10),
                'stalest' => documentationDashboardStalest($db, 10),
                'mostBookmarked' => documentationDashboardMostBookmarked($db, 10),
            ];
        case 'linkages':
            return [
                'docsByFunction' => documentationDashboardDocsByFunction($db),
                'functionsWithoutDocs' => documentationDashboardFunctionsWithoutDocs($db),
                'docsByTeam' => documentationDashboardDocsByTeam($db),
            ];
        default:
            return [];
    }
}
