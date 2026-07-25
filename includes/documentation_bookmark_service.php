<?php

/**
 * Per-user documentation bookmarks.
 *
 * Callers pass the person's IDIR (every entry point already has it); the
 * numeric person_id is resolved with the COLLATE NOCASE subquery pattern used
 * across the app. doc_path is a soft reference to github_docs.path — listing
 * LEFT JOINs to pick up the live title and flags stale bookmarks (exists=false).
 * A doc rename cascades here via renameDocumentationBookmarks().
 */

require_once __DIR__ . '/config.php';

function documentationBookmarkResolvePersonId(PDO $db, string $idir): ?int
{
    $idir = trim($idir);
    if ($idir === '') {
        return null;
    }
    $stmt = $db->prepare('SELECT id FROM people WHERE idir = ? COLLATE NOCASE');
    $stmt->execute([$idir]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

function isDocumentationBookmarked(PDO $db, string $idir, string $path): bool
{
    $personId = documentationBookmarkResolvePersonId($db, $idir);
    if ($personId === null) {
        return false;
    }
    $stmt = $db->prepare('SELECT 1 FROM documentation_bookmarks WHERE person_id = ? AND doc_path = ?');
    $stmt->execute([$personId, trim($path)]);
    return $stmt->fetchColumn() !== false;
}

/**
 * @return array{ok:bool,error?:string,message?:string,bookmarked?:bool}
 */
function addDocumentationBookmark(PDO $db, string $idir, string $path): array
{
    $personId = documentationBookmarkResolvePersonId($db, $idir);
    if ($personId === null) {
        return ['ok' => false, 'error' => 'unknown_user', 'message' => 'User not found.'];
    }
    $path = trim($path);
    if ($path === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'A documentation page is required.'];
    }
    $stmt = $db->prepare('INSERT OR IGNORE INTO documentation_bookmarks (person_id, doc_path) VALUES (?, ?)');
    $stmt->execute([$personId, $path]);
    return ['ok' => true, 'bookmarked' => true, 'message' => 'Bookmarked.'];
}

/**
 * @return array{ok:bool,error?:string,message?:string,bookmarked?:bool}
 */
function removeDocumentationBookmark(PDO $db, string $idir, string $path): array
{
    $personId = documentationBookmarkResolvePersonId($db, $idir);
    if ($personId === null) {
        return ['ok' => false, 'error' => 'unknown_user', 'message' => 'User not found.'];
    }
    $stmt = $db->prepare('DELETE FROM documentation_bookmarks WHERE person_id = ? AND doc_path = ?');
    $stmt->execute([$personId, trim($path)]);
    return ['ok' => true, 'bookmarked' => false, 'message' => 'Bookmark removed.'];
}

/**
 * @return array{ok:bool,error?:string,message?:string,bookmarked?:bool}
 */
function toggleDocumentationBookmark(PDO $db, string $idir, string $path): array
{
    if (isDocumentationBookmarked($db, $idir, $path)) {
        return removeDocumentationBookmark($db, $idir, $path);
    }
    return addDocumentationBookmark($db, $idir, $path);
}

/**
 * @return list<array{doc_path:string,title:string,directory:string,created_at:string,exists:bool}>
 */
function listDocumentationBookmarks(PDO $db, string $idir): array
{
    $personId = documentationBookmarkResolvePersonId($db, $idir);
    if ($personId === null) {
        return [];
    }
    // rowid DESC is the tiebreaker: created_at has one-second resolution, so two
    // bookmarks added in the same second would otherwise sort ambiguously.
    $stmt = $db->prepare(
        'SELECT b.doc_path, b.created_at, d.title, d.directory
         FROM documentation_bookmarks b
         LEFT JOIN github_docs d ON d.path = b.doc_path
         WHERE b.person_id = ?
         ORDER BY b.created_at DESC, b.rowid DESC'
    );
    $stmt->execute([$personId]);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $exists = $row['title'] !== null;
        $out[] = [
            'doc_path'   => (string)$row['doc_path'],
            'title'      => $exists
                ? (string)$row['title']
                : documentationBookmarkTitleFromPath((string)$row['doc_path']),
            'directory'  => (string)($row['directory'] ?? ''),
            'created_at' => (string)$row['created_at'],
            'exists'     => $exists,
        ];
    }
    return $out;
}

function documentationBookmarkTitleFromPath(string $path): string
{
    $name = basename($path);
    $name = preg_replace('/\.md$/i', '', $name) ?? $name;
    $name = trim(str_replace(['-', '_'], ' ', $name));
    return $name !== '' ? ucwords($name) : $path;
}

/**
 * Move all bookmarks from one doc path to another (called when a doc is
 * renamed in the hub). Rows whose owner already bookmarked the new path are
 * dropped first to avoid a (person_id, doc_path) primary-key collision, so the
 * pre-existing target bookmark survives. Returns the number of rows moved.
 */
function renameDocumentationBookmarks(PDO $db, string $oldPath, string $newPath): int
{
    $oldPath = trim($oldPath);
    $newPath = trim($newPath);
    if ($oldPath === '' || $newPath === '' || $oldPath === $newPath) {
        return 0;
    }
    $drop = $db->prepare(
        'DELETE FROM documentation_bookmarks
         WHERE doc_path = ?
           AND person_id IN (SELECT person_id FROM documentation_bookmarks WHERE doc_path = ?)'
    );
    $drop->execute([$oldPath, $newPath]);

    $move = $db->prepare('UPDATE documentation_bookmarks SET doc_path = ? WHERE doc_path = ?');
    $move->execute([$newPath, $oldPath]);
    return $move->rowCount();
}
