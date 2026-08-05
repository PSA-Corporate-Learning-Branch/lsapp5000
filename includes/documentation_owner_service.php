<?php

/**
 * Documentation page ownership (#330).
 *
 * One person may own a page (doc_path PK) so readers know who is responsible
 * for the content. When the page is edited in-app by someone else, the owner is
 * emailed. doc_path is a soft reference to github_docs.path; a rename cascades.
 *
 * email_service.php is loaded lazily (closure-scoped) inside the notify function
 * only — requiring it at file scope would run db_connection.php's top-level
 * `$db = new PDO(...)` and clobber a caller's $db.
 */

require_once __DIR__ . '/config.php';

function documentationOwnerResolvePersonId(PDO $db, string $idir): ?int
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

/**
 * @return array{person_id:int,idir:string,name:string,email:string,title:string,profile_image:?string,claimed_at:string}|null
 */
function getDocumentationOwner(PDO $db, string $path): ?array
{
    $stmt = $db->prepare(
        'SELECT o.person_id, o.claimed_at, p.idir, p.name, p.email, p.title, p.profile_image
         FROM documentation_page_owners o
         JOIN people p ON p.id = o.person_id
         WHERE o.doc_path = ?'
    );
    $stmt->execute([trim($path)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        return null;
    }
    return [
        'person_id'     => (int)$row['person_id'],
        'idir'          => (string)$row['idir'],
        'name'          => (string)($row['name'] ?? ''),
        'email'         => (string)($row['email'] ?? ''),
        'title'         => (string)($row['title'] ?? ''),
        'profile_image' => $row['profile_image'] ?? null,
        'claimed_at'    => (string)$row['claimed_at'],
    ];
}

/**
 * Claim an unowned page for a person. Self-service: refuses if the page is
 * already owned by someone else (release first). Idempotent for the same owner.
 *
 * @return array{ok:bool,error?:string,message?:string}
 */
function claimDocumentationOwner(PDO $db, string $path, string $idir): array
{
    $path = trim($path);
    if ($path === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'A documentation page is required.'];
    }
    $personId = documentationOwnerResolvePersonId($db, $idir);
    if ($personId === null) {
        return ['ok' => false, 'error' => 'unknown_user', 'message' => 'User not found.'];
    }
    $existing = getDocumentationOwner($db, $path);
    if ($existing !== null && strcasecmp($existing['idir'], trim($idir)) !== 0) {
        return ['ok' => false, 'error' => 'already_owned', 'message' => 'This page already has an owner.'];
    }
    $stmt = $db->prepare('INSERT OR IGNORE INTO documentation_page_owners (doc_path, person_id) VALUES (?, ?)');
    $stmt->execute([$path, $personId]);
    return ['ok' => true, 'message' => 'You now own this page.'];
}

/**
 * Admin action: set (or reassign) a page's owner to a specific person,
 * overriding any current owner. A reassignment produces a release audit row
 * for the old owner and a claim row for the new one.
 *
 * @return array{ok:bool,error?:string,message?:string}
 */
function assignDocumentationOwner(PDO $db, string $path, int $personId): array
{
    $path = trim($path);
    if ($path === '') {
        return ['ok' => false, 'error' => 'invalid_path', 'message' => 'A documentation page is required.'];
    }
    $check = $db->prepare('SELECT 1 FROM people WHERE id = ?');
    $check->execute([$personId]);
    if ($check->fetchColumn() === false) {
        return ['ok' => false, 'error' => 'unknown_user', 'message' => 'Person not found.'];
    }
    $existing = getDocumentationOwner($db, $path);
    if ($existing !== null && $existing['person_id'] === $personId) {
        return ['ok' => true, 'message' => 'That person already owns this page.'];
    }
    if ($existing !== null) {
        $db->prepare('DELETE FROM documentation_page_owners WHERE doc_path = ?')->execute([$path]);
    }
    $db->prepare('INSERT INTO documentation_page_owners (doc_path, person_id) VALUES (?, ?)')
        ->execute([$path, $personId]);
    return ['ok' => true, 'message' => 'Owner assigned.'];
}

/**
 * @return array{ok:bool,message?:string}
 */
function releaseDocumentationOwner(PDO $db, string $path): array
{
    $stmt = $db->prepare('DELETE FROM documentation_page_owners WHERE doc_path = ?');
    $stmt->execute([trim($path)]);
    return ['ok' => true, 'message' => 'Ownership released.'];
}

/**
 * Documentation pages a person owns, alphabetical by title. LEFT JOIN
 * github_docs for the live title; a page removed since it was claimed is
 * flagged exists=false.
 *
 * @return list<array{doc_path:string,title:string,exists:bool,claimed_at:string}>
 */
function listDocumentationOwnedBy(PDO $db, string $idir): array
{
    $personId = documentationOwnerResolvePersonId($db, $idir);
    if ($personId === null) {
        return [];
    }
    $stmt = $db->prepare(
        'SELECT o.doc_path, o.claimed_at, d.title
         FROM documentation_page_owners o
         LEFT JOIN github_docs d ON d.path = o.doc_path
         WHERE o.person_id = ?
         ORDER BY COALESCE(d.title, o.doc_path) COLLATE NOCASE'
    );
    $stmt->execute([$personId]);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $exists = $row['title'] !== null;
        $out[] = [
            'doc_path'   => (string)$row['doc_path'],
            'title'      => $exists
                ? (string)$row['title']
                : documentationOwnerTitleFromPath((string)$row['doc_path']),
            'exists'     => $exists,
            'claimed_at' => (string)$row['claimed_at'],
        ];
    }
    return $out;
}

function documentationOwnerTitleFromPath(string $path): string
{
    $name = basename($path);
    $name = preg_replace('/\.md$/i', '', $name) ?? $name;
    $name = trim(str_replace(['-', '_'], ' ', $name));
    return $name !== '' ? ucwords($name) : $path;
}

/**
 * Move ownership from one path to another on a doc rename. If the new path is
 * already owned, the existing owner wins (drop the old row) to respect the PK.
 * Returns the number of rows moved.
 */
function renameDocumentationOwner(PDO $db, string $oldPath, string $newPath): int
{
    $oldPath = trim($oldPath);
    $newPath = trim($newPath);
    if ($oldPath === '' || $newPath === '' || $oldPath === $newPath) {
        return 0;
    }
    // If the new path already has an owner, keep it and drop the old row.
    $target = $db->prepare('SELECT 1 FROM documentation_page_owners WHERE doc_path = ?');
    $target->execute([$newPath]);
    if ($target->fetchColumn() !== false) {
        $db->prepare('DELETE FROM documentation_page_owners WHERE doc_path = ?')->execute([$oldPath]);
        return 0;
    }
    $move = $db->prepare('UPDATE documentation_page_owners SET doc_path = ? WHERE doc_path = ?');
    $move->execute([$newPath, $oldPath]);
    return $move->rowCount();
}

/**
 * Email the page owner that their page was edited in-app. No-op when the page
 * is unowned, the owner has no email, or the editor IS the owner (they know).
 *
 * @return array{notified:int,reason?:string}
 */
function notifyDocumentationOwnerOfUpdate(PDO $db, string $path, string $editorIdir): array
{
    $owner = getDocumentationOwner($db, $path);
    if ($owner === null) {
        return ['notified' => 0, 'reason' => 'no_owner'];
    }
    if (strcasecmp(trim($owner['idir']), trim($editorIdir)) === 0) {
        return ['notified' => 0, 'reason' => 'self_edit'];
    }
    $email = trim($owner['email']);
    if ($email === '') {
        return ['notified' => 0, 'reason' => 'no_email'];
    }

    $titleStmt = $db->prepare('SELECT title FROM github_docs WHERE path = ?');
    $titleStmt->execute([$path]);
    $title = (string)($titleStmt->fetchColumn() ?: basename($path));

    $editorName = $editorIdir;
    if (trim($editorIdir) !== '') {
        $nameStmt = $db->prepare('SELECT name FROM people WHERE idir = ? COLLATE NOCASE');
        $nameStmt->execute([trim($editorIdir)]);
        $found = $nameStmt->fetchColumn();
        if ($found !== false && (string)$found !== '') {
            $editorName = (string)$found;
        }
    }

    if (!function_exists('triggerEmailEvent')) {
        (static function (): void {
            require_once __DIR__ . '/email_service.php';
        })();
    }

    triggerEmailEvent('documentation.page_updated', [
        'page_title'  => $title,
        'page_path'   => $path,
        'view_url'    => absoluteUrl('/documentation/github-doc.php?path=' . urlencode($path)),
        'editor_name' => $editorName,
        'updated_at'  => date('M j, Y g:ia'),
    ], [$email], $db);

    return ['notified' => 1];
}
