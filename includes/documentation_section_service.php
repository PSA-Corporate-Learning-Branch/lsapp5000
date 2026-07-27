<?php

/**
 * Documentation sections (#344) — admin-curated, team-scoped groups of doc pages
 * surfaced on the documentation landing.
 *
 * Scoping is *surfacing*, not access control: every page stays viewable and
 * searchable by any authenticated user. A section with no team rows is global
 * (shown to everyone); a section with team rows is featured to members of those
 * teams and their descendants (team match rolls up teams.parent_team_id, so a
 * Coaching member also sees Leaders sections). doc_path is a soft reference to
 * github_docs.path — a page missing from github_docs simply drops out.
 */

require_once __DIR__ . '/config.php';

/**
 * @return array<int,array<string,mixed>>
 */
function listDocumentationSections(PDO $db): array
{
    $sections = $db->query(
        'SELECT id, name, description, sort_order FROM doc_sections ORDER BY sort_order, id'
    )->fetchAll(PDO::FETCH_ASSOC);

    $pageCount = $db->prepare('SELECT COUNT(*) FROM doc_section_pages WHERE section_id = ?');
    $teamNames = $db->prepare(
        'SELECT t.name FROM doc_section_teams st JOIN teams t ON t.id = st.team_id
         WHERE st.section_id = ? ORDER BY t.sort_order, t.name'
    );

    foreach ($sections as &$section) {
        $pageCount->execute([$section['id']]);
        $section['page_count'] = (int)$pageCount->fetchColumn();
        $teamNames->execute([$section['id']]);
        $section['teams'] = $teamNames->fetchAll(PDO::FETCH_COLUMN);
    }
    unset($section);

    return $sections;
}

/**
 * @return array{ok:bool,id?:int,error?:string,message?:string}
 */
function createDocumentationSection(PDO $db, string $name, string $description = ''): array
{
    $name = sanitizeText(trim($name));
    if ($name === '') {
        return ['ok' => false, 'error' => 'name_required', 'message' => 'A section name is required.'];
    }
    $description = sanitizeText(trim($description));
    $order = (int)$db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM doc_sections')->fetchColumn();

    $stmt = $db->prepare('INSERT INTO doc_sections (name, description, sort_order) VALUES (?, ?, ?)');
    $stmt->execute([$name, $description, $order]);

    return ['ok' => true, 'id' => (int)$db->lastInsertId()];
}

/**
 * @return array{ok:bool,error?:string,message?:string}
 */
function updateDocumentationSection(PDO $db, int $id, string $name, string $description = ''): array
{
    $name = sanitizeText(trim($name));
    if ($name === '') {
        return ['ok' => false, 'error' => 'name_required', 'message' => 'A section name is required.'];
    }
    $description = sanitizeText(trim($description));

    $stmt = $db->prepare(
        "UPDATE doc_sections SET name = ?, description = ?, updated_at = datetime('now', 'localtime') WHERE id = ?"
    );
    $stmt->execute([$name, $description, $id]);
    if ($stmt->rowCount() === 0) {
        return ['ok' => false, 'error' => 'not_found', 'message' => 'That section no longer exists.'];
    }

    return ['ok' => true];
}

function deleteDocumentationSection(PDO $db, int $id): void
{
    // Explicit child deletes so cleanup does not depend on PRAGMA foreign_keys.
    $db->prepare('DELETE FROM doc_section_pages WHERE section_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM doc_section_teams WHERE section_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM doc_sections WHERE id = ?')->execute([$id]);
}

/**
 * @param array<int,int|string> $orderedIds section ids in the desired order
 */
function reorderDocumentationSections(PDO $db, array $orderedIds): void
{
    $stmt = $db->prepare('UPDATE doc_sections SET sort_order = ? WHERE id = ?');
    $order = 0;
    foreach ($orderedIds as $id) {
        $stmt->execute([$order++, (int)$id]);
    }
}

/**
 * Pages assigned to a section, in order, joined to github_docs for the title.
 * Pages whose github_docs row is gone are dropped.
 *
 * @return array<int,array{path:string,title:string}>
 */
function getDocumentationSectionPages(PDO $db, int $sectionId): array
{
    // Archived pages (docs/archive/…) are invisible in-app; never feature them.
    $stmt = $db->prepare(
        "SELECT sp.doc_path AS path, gd.title AS title
         FROM doc_section_pages sp
         JOIN github_docs gd ON gd.path = sp.doc_path
         WHERE sp.section_id = ? AND gd.path NOT LIKE 'docs/archive/%'
         ORDER BY sp.sort_order, gd.title"
    );
    $stmt->execute([$sectionId]);
    /** @var array<int,array{path:string,title:string}> $rows */
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return $rows;
}

/**
 * Replace the full ordered set of pages for a section.
 *
 * @param array<int,string> $paths
 */
function setDocumentationSectionPages(PDO $db, int $sectionId, array $paths): void
{
    $db->prepare('DELETE FROM doc_section_pages WHERE section_id = ?')->execute([$sectionId]);
    $insert = $db->prepare(
        'INSERT OR IGNORE INTO doc_section_pages (section_id, doc_path, sort_order) VALUES (?, ?, ?)'
    );
    $order = 0;
    foreach ($paths as $path) {
        $path = trim((string)$path);
        if ($path === '') {
            continue;
        }
        $insert->execute([$sectionId, $path, $order++]);
    }
}

function addDocumentationSectionPage(PDO $db, int $sectionId, string $path): void
{
    $path = trim($path);
    if ($path === '') {
        return;
    }
    $orderStmt = $db->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM doc_section_pages WHERE section_id = ?');
    $orderStmt->execute([$sectionId]);
    $order = (int)$orderStmt->fetchColumn();
    $db->prepare('INSERT OR IGNORE INTO doc_section_pages (section_id, doc_path, sort_order) VALUES (?, ?, ?)')
        ->execute([$sectionId, $path, $order]);
}

function removeDocumentationSectionPage(PDO $db, int $sectionId, string $path): void
{
    $db->prepare('DELETE FROM doc_section_pages WHERE section_id = ? AND doc_path = ?')
        ->execute([$sectionId, trim($path)]);
}

/**
 * The sections that contain a given page, with whether each is team-scoped.
 * Ordered by section sort order. Powers the doc-page linkage badges.
 *
 * @return array<int,array{id:int,name:string,team_scoped:bool}>
 */
function listDocumentationSectionsForPage(PDO $db, string $path): array
{
    $stmt = $db->prepare(
        'SELECT s.id, s.name,
                EXISTS (SELECT 1 FROM doc_section_teams st WHERE st.section_id = s.id) AS team_scoped
         FROM doc_section_pages sp
         JOIN doc_sections s ON s.id = sp.section_id
         WHERE sp.doc_path = ?
         ORDER BY s.sort_order, s.name'
    );
    $stmt->execute([$path]);
    return array_map(
        static fn (array $r): array => [
            'id' => (int)$r['id'],
            'name' => (string)$r['name'],
            'team_scoped' => (bool)$r['team_scoped'],
        ],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

/**
 * The distinct teams a page is tied to — the union of the team scopes across every
 * section the page belongs to. A page in only global sections returns []. Ordered
 * by team name. Powers the doc-page header's "Team" line (#370).
 *
 * @return array<int,array{id:string,name:string}>
 */
function listDocumentationTeamsForPage(PDO $db, string $path): array
{
    $stmt = $db->prepare(
        'SELECT DISTINCT t.id, t.name
         FROM doc_section_pages sp
         JOIN doc_section_teams st ON st.section_id = sp.section_id
         JOIN teams t ON t.id = st.team_id
         WHERE sp.doc_path = ?
         ORDER BY t.name COLLATE NOCASE'
    );
    $stmt->execute([$path]);
    return array_map(
        static fn (array $r): array => ['id' => (string)$r['id'], 'name' => (string)$r['name']],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

/**
 * @return array<int,string> team ids the section is scoped to (empty = global)
 */
function getDocumentationSectionTeams(PDO $db, int $sectionId): array
{
    $stmt = $db->prepare('SELECT team_id FROM doc_section_teams WHERE section_id = ?');
    $stmt->execute([$sectionId]);
    return $stmt->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Replace the set of teams a section is scoped to. Only ids that exist in teams
 * are kept, so a stale checkbox can't create a dangling scope.
 *
 * @param array<int,string> $teamIds
 */
function setDocumentationSectionTeams(PDO $db, int $sectionId, array $teamIds): void
{
    $db->prepare('DELETE FROM doc_section_teams WHERE section_id = ?')->execute([$sectionId]);
    $exists = $db->prepare('SELECT 1 FROM teams WHERE id = ?');
    $insert = $db->prepare('INSERT OR IGNORE INTO doc_section_teams (section_id, team_id) VALUES (?, ?)');
    foreach ($teamIds as $teamId) {
        $teamId = trim((string)$teamId);
        if ($teamId === '') {
            continue;
        }
        $exists->execute([$teamId]);
        if ($exists->fetchColumn() !== false) {
            $insert->execute([$sectionId, $teamId]);
        }
    }
}

/**
 * A team plus its ancestors, walking teams.parent_team_id upward. Cycle- and
 * depth-guarded. Empty for a null/blank team.
 *
 * @return array<int,string>
 */
function resolveTeamAndAncestors(PDO $db, ?string $teamId): array
{
    $teamId = $teamId !== null ? trim($teamId) : '';
    if ($teamId === '') {
        return [];
    }

    $ids = [];
    $seen = [];
    $stmt = $db->prepare('SELECT parent_team_id FROM teams WHERE id = ?');
    $current = $teamId;
    for ($depth = 0; $depth < 20 && $current !== '' && !isset($seen[$current]); $depth++) {
        $stmt->execute([$current]);
        $parent = $stmt->fetchColumn();
        if ($parent === false) {
            // Not a real team; include the id anyway (harmless — matches nothing).
            $ids[] = $current;
            break;
        }
        $seen[$current] = true;
        $ids[] = $current;
        $current = ($parent === null) ? '' : trim((string)$parent);
    }

    return $ids;
}

/**
 * Sections to feature for a viewer, each with its pages. Returns global sections
 * (no team rows) plus sections scoped to the viewer's team or any ancestor team.
 * $seeAll (admins/super, or a preview) returns every section.
 *
 * @return array<int,array{id:int,name:string,description:string,team_scoped:bool,
 *     pages:array<int,array{path:string,title:string}>}>
 */
function getDocumentationSectionsForViewer(PDO $db, ?string $teamId, bool $seeAll = false): array
{
    $ancestors = $seeAll ? [] : resolveTeamAndAncestors($db, $teamId);

    if ($seeAll) {
        $where = '1 = 1';
        $params = [];
    } else {
        $clauses = ['NOT EXISTS (SELECT 1 FROM doc_section_teams st WHERE st.section_id = s.id)'];
        $params = [];
        if ($ancestors !== []) {
            $placeholders = implode(',', array_fill(0, count($ancestors), '?'));
            $clauses[] = 'EXISTS (SELECT 1 FROM doc_section_teams st WHERE st.section_id = s.id'
                . ' AND st.team_id IN (' . $placeholders . '))';
            $params = $ancestors;
        }
        $where = '(' . implode(' OR ', $clauses) . ')';
    }

    $stmt = $db->prepare(
        'SELECT s.id, s.name, s.description,
                EXISTS (SELECT 1 FROM doc_section_teams st WHERE st.section_id = s.id) AS team_scoped
         FROM doc_sections s
         WHERE ' . $where . '
         ORDER BY s.sort_order, s.id'
    );
    $stmt->execute($params);
    $sections = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $result = [];
    foreach ($sections as $section) {
        $pages = getDocumentationSectionPages($db, (int)$section['id']);
        if ($pages === []) {
            continue; // an empty section has nothing to feature
        }
        $result[] = [
            'id' => (int)$section['id'],
            'name' => (string)$section['name'],
            'description' => (string)($section['description'] ?? ''),
            'team_scoped' => (bool)$section['team_scoped'],
            'pages' => $pages,
        ];
    }

    return $result;
}
