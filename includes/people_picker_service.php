<?php

/**
 * Shared people-assignment service (issue #108).
 *
 * One place to (a) resolve a submitted picker token to a people.id, (b) search
 * assignable people with scope filters for the typeahead, and (c) create shell
 * rows for external assignees who are not in the directory.
 *
 * Relational keys are people.id (issue #78). The picker submits a hidden
 * people.id (htmx path) or, without JS, a people.id from a <noscript> <select>;
 * a typed idir is still accepted as a legacy/bookmarked-post convenience and
 * always re-resolved here. Depends on displayName() (includes/auth.php) and
 * validateEmail() (includes/validation.php), both auto-loaded via config.php.
 */

/**
 * Resolve a submitted assignment token to a people.id.
 *
 * Accepts either a numeric people.id (the picker's hidden value) or a legacy
 * idir string (no-JS datalist / bookmarked posts). Real IDIRs are non-numeric
 * (`IDIR\name`), so a purely-digit token is unambiguously an id.
 *
 * @return int|null people.id, or null if the token matches no person.
 */
function resolvePersonId(PDO $db, string $value): ?int
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }

    if (ctype_digit($value)) {
        $stmt = $db->prepare("SELECT id FROM people WHERE id = ?");
        $stmt->execute([(int)$value]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    $stmt = $db->prepare("SELECT id FROM people WHERE idir = ? COLLATE NOCASE");
    $stmt->execute([$value]);
    $id = $stmt->fetchColumn();
    return $id === false ? null : (int)$id;
}

/**
 * Resolve a people.id to a display name (the inverse of the picker).
 *
 * Used where an assignment FK needs to render or be logged as a human name —
 * e.g. the change-request assignee timeline and email context. Returns null for
 * a null/zero id or an id that matches no person, so callers can fall back to
 * "Unassigned".
 */
function personDisplayName(PDO $db, ?int $id): ?string
{
    if (!$id) {
        return null;
    }
    $stmt = $db->prepare('SELECT name, preferred_name, last_name FROM people WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ? displayName($row) : null;
}

/**
 * Search assignable people for the picker typeahead.
 *
 * @param string $q     Free-text fragment matched against name, preferred_name,
 *                       idir and email (case-insensitive substring).
 * @param string $scope One of: 'active' (Active staff only), 'all' (any status),
 *                       or 'branch:<level3_branch>' (Active staff in one branch).
 *                       Externals are excluded from every scope unless
 *                       $includeExternal is true.
 * @param bool   $includeExternal Include is_external shell rows (ranked last).
 * @return list<array{id:int,idir:string,name:string,title:?string,is_external:int}>
 */
function searchAssignablePeople(
    PDO $db,
    string $q,
    string $scope = 'active',
    bool $includeExternal = false,
    int $limit = 10
): array {
    $where = [];
    $params = [];

    if (!$includeExternal) {
        $where[] = 'is_external = 0';
    }

    if (str_starts_with($scope, 'branch:')) {
        $branch = substr($scope, strlen('branch:'));
        $where[] = "status = 'Active'";
        $where[] = 'level3_branch = ?';
        $params[] = $branch;
    } elseif ($scope === 'all') {
        // no status filter
    } else { // 'active' (default)
        $where[] = "status = 'Active'";
    }

    $q = trim($q);
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = '(name LIKE ? COLLATE NOCASE OR preferred_name LIKE ? COLLATE NOCASE '
                 . 'OR idir LIKE ? COLLATE NOCASE OR email LIKE ? COLLATE NOCASE)';
        array_push($params, $like, $like, $like, $like);
    }

    $sql = 'SELECT id, idir, name, preferred_name, last_name, title, is_external FROM people';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY is_external, name COLLATE NOCASE LIMIT ?';
    $params[] = max(1, $limit);

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $out[] = [
            'id' => (int)$row['id'],
            'idir' => (string)$row['idir'],
            'name' => displayName($row),
            'title' => $row['title'] !== null ? (string)$row['title'] : null,
            'is_external' => (int)$row['is_external'],
        ];
    }
    return $out;
}

/**
 * Find (by email) or create a shell people row for an external assignee.
 *
 * External people get a real people.id so they reuse every person_id junction
 * and display path. They are keyed by email so repeated assignments of the same
 * person reuse one row. The synthetic idir is deterministic
 * (`ext-<sha1(email)[0:10]>`), with a numeric suffix on the rare collision.
 *
 * @param string $assignedBy idir of the actor, for context (audit attribution is
 *                           handled by the people insert trigger via audit_actor()).
 * @return int people.id of the existing or newly-created shell row.
 * @throws InvalidArgumentException when name is empty or email is invalid.
 */
function findOrCreateExternalPerson(PDO $db, string $name, string $email, string $assignedBy): int
{
    $name = sanitizeText($name);
    $email = validateEmail($email);
    if ($name === '') {
        throw new InvalidArgumentException('External person name is required.');
    }
    if ($email === null) {
        throw new InvalidArgumentException('A valid external person email is required.');
    }

    $existing = $db->prepare("SELECT id FROM people WHERE email = ? COLLATE NOCASE AND is_external = 1");
    $existing->execute([$email]);
    $found = $existing->fetchColumn();
    if ($found !== false) {
        return (int)$found;
    }

    $base = 'ext-' . substr(sha1(strtolower($email)), 0, 10);
    $idir = $base;
    $suffix = 1;
    $check = $db->prepare("SELECT 1 FROM people WHERE idir = ? COLLATE NOCASE");
    while (true) {
        $check->execute([$idir]);
        if ($check->fetchColumn() === false) {
            break;
        }
        $idir = $base . '-' . $suffix;
        $suffix++;
    }

    $insert = $db->prepare(
        "INSERT INTO people (idir, name, email, status, is_external) VALUES (?, ?, ?, 'Active', 1)"
    );
    $insert->execute([$idir, $name, $email]);
    return (int)$db->lastInsertId();
}
