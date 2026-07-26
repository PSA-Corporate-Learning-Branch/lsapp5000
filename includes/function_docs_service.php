<?php

/**
 * Documentation pages linked to an organizational function (#328).
 *
 * A function can point at one or more docs pages so its members (and anyone
 * viewing the function map) can find the documentation that governs its work.
 * doc_path is a soft reference to github_docs.path; adds are validated against
 * a real mirrored page, listing LEFT JOINs for the live title, and a doc rename
 * cascades via renameFunctionDocumentation(). INSERT/DELETE fire audit triggers.
 */

require_once __DIR__ . '/config.php';

/**
 * @return array{ok:bool,error?:string,message?:string}
 */
function addFunctionDocumentation(PDO $db, int $functionId, string $path): array
{
    $path = trim($path);
    if ($functionId <= 0 || $path === '') {
        return ['ok' => false, 'error' => 'invalid_input', 'message' => 'A function and a documentation page are required.'];
    }
    $check = $db->prepare('SELECT 1 FROM github_docs WHERE path = ?');
    $check->execute([$path]);
    if ($check->fetchColumn() === false) {
        return ['ok' => false, 'error' => 'unknown_doc', 'message' => 'That documentation page was not found.'];
    }
    $stmt = $db->prepare('INSERT OR IGNORE INTO functions_documentation (function_id, doc_path) VALUES (?, ?)');
    $stmt->execute([$functionId, $path]);
    return ['ok' => true, 'message' => 'Documentation linked.'];
}

/**
 * @return array{ok:bool,message?:string}
 */
function removeFunctionDocumentation(PDO $db, int $functionId, string $path): array
{
    $stmt = $db->prepare('DELETE FROM functions_documentation WHERE function_id = ? AND doc_path = ?');
    $stmt->execute([$functionId, trim($path)]);
    return ['ok' => true, 'message' => 'Documentation unlinked.'];
}

/**
 * @return list<array{doc_path:string,title:string,directory:string,exists:bool}>
 */
function listFunctionDocumentation(PDO $db, int $functionId): array
{
    $stmt = $db->prepare(
        'SELECT fd.doc_path, d.title, d.directory
         FROM functions_documentation fd
         LEFT JOIN github_docs d ON d.path = fd.doc_path
         WHERE fd.function_id = ?
         ORDER BY COALESCE(d.title, fd.doc_path) COLLATE NOCASE'
    );
    $stmt->execute([$functionId]);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $exists = $row['title'] !== null;
        $out[] = [
            'doc_path'  => (string)$row['doc_path'],
            'title'     => $exists
                ? (string)$row['title']
                : functionDocTitleFromPath((string)$row['doc_path']),
            'directory' => (string)($row['directory'] ?? ''),
            'exists'    => $exists,
        ];
    }
    return $out;
}

/**
 * The functions a documentation page is linked to (reverse of
 * listFunctionDocumentation), ordered by category then name.
 *
 * @return list<array{id:int,category:string,name:string}>
 */
function listDocumentationFunctions(PDO $db, string $path): array
{
    $stmt = $db->prepare(
        'SELECT f.id, f.category, f.name
         FROM functions_documentation fd
         JOIN functions f ON f.id = fd.function_id
         WHERE fd.doc_path = ?
         ORDER BY f.category, f.name'
    );
    $stmt->execute([$path]);
    return array_map(
        static fn (array $r): array => [
            'id' => (int)$r['id'],
            'category' => (string)$r['category'],
            'name' => (string)$r['name'],
        ],
        $stmt->fetchAll(PDO::FETCH_ASSOC)
    );
}

function functionDocTitleFromPath(string $path): string
{
    $name = basename($path);
    $name = preg_replace('/\.md$/i', '', $name) ?? $name;
    $name = trim(str_replace(['-', '_'], ' ', $name));
    return $name !== '' ? ucwords($name) : $path;
}

/**
 * Move all function links from one doc path to another (doc rename). Rows whose
 * function already links the new path are dropped first to avoid a
 * (function_id, doc_path) collision. Returns the number of rows moved.
 */
function renameFunctionDocumentation(PDO $db, string $oldPath, string $newPath): int
{
    $oldPath = trim($oldPath);
    $newPath = trim($newPath);
    if ($oldPath === '' || $newPath === '' || $oldPath === $newPath) {
        return 0;
    }
    $drop = $db->prepare(
        'DELETE FROM functions_documentation
         WHERE doc_path = ?
           AND function_id IN (SELECT function_id FROM functions_documentation WHERE doc_path = ?)'
    );
    $drop->execute([$oldPath, $newPath]);

    $move = $db->prepare('UPDATE functions_documentation SET doc_path = ? WHERE doc_path = ?');
    $move->execute([$newPath, $oldPath]);
    return $move->rowCount();
}

/**
 * The functions a person is assigned to (via functions_people) that have at least
 * one active linked doc, each with those docs (archived excluded). Functions with
 * no active doc are omitted entirely. Ordered by category then name; docs by title.
 * Powers the docs landing's "Your functions" column (#363).
 *
 * @return array<int,array{id:int,category:string,name:string,docs:array<int,array{path:string,title:string}>}>
 */
function listPersonFunctionsWithDocs(PDO $db, int $personId): array
{
    $stmt = $db->prepare(
        "SELECT f.id, f.category, f.name, gd.path AS doc_path, gd.title AS doc_title
         FROM functions f
         JOIN functions_people fp ON fp.function_id = f.id AND fp.person_id = :pid
         JOIN functions_documentation fd ON fd.function_id = f.id
         JOIN github_docs gd ON gd.path = fd.doc_path
         WHERE gd.path NOT LIKE 'docs/archive/%'
         ORDER BY f.category, f.name, gd.title"
    );
    $stmt->execute([':pid' => $personId]);

    $functions = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $id = (int)$row['id'];
        if (!isset($functions[$id])) {
            $functions[$id] = [
                'id' => $id,
                'category' => (string)$row['category'],
                'name' => (string)$row['name'],
                'docs' => [],
            ];
        }
        $functions[$id]['docs'][] = ['path' => (string)$row['doc_path'], 'title' => (string)$row['doc_title']];
    }

    return array_values($functions);
}
