<?php

/**
 * Teams API Endpoint
 *
 * Full CRUD for teams with member counts and hierarchy.
 *
 * GET            — List teams with member counts (filter: is_branch)
 * GET ?id=X      — Single team with members list
 * POST           — Create team (superadmin)
 * PUT/PATCH ?id= — Update team (superadmin)
 * DELETE ?id=    — Delete team (superadmin, blocked if active members exist)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getTeam($id);
        } else {
            listTeams();
        }
        break;
    case 'POST':
        apiRequireAuth(true);
        createTeam();
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateTeam($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateTeam($id);
        break;
    case 'DELETE':
        apiRequireAuth(true);
        deleteTeam($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listTeams(): void
{
    global $db;

    $conditions = ['1=1'];
    $params = [];

    $isBranch = $_GET['is_branch'] ?? '';
    if ($isBranch !== '') {
        $conditions[] = "t.is_branch = :is_branch";
        $params[':is_branch'] = (int) $isBranch;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $sql = "
        SELECT t.id, t.name, t.description, t.is_branch, t.sort_order,
               t.level3_branch, t.parent_team_id,
               (SELECT COUNT(*) FROM people p WHERE p.Role = t.id AND p.Status = 'Active') AS member_count
        FROM teams t
        $whereSql
        ORDER BY t.sort_order, t.name
    ";
    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    $teams = $stmt->fetchAll(PDO::FETCH_ASSOC);
    apiSuccess($teams);
}

function getTeam(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT t.*,
               (SELECT COUNT(*) FROM people p WHERE p.Role = t.id AND p.Status = 'Active') AS member_count
        FROM teams t
        WHERE t.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $team = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$team) {
        apiError('Team not found', 404);
    }

    // Members
    $membersStmt = $db->prepare("
        SELECT IDIR, Name, preferred_name, last_name, Email, Title, Status
        FROM people
        WHERE Role = :id
        ORDER BY Status, Name
    ");
    $membersStmt->execute([':id' => $id]);
    $team['members'] = $membersStmt->fetchAll(PDO::FETCH_ASSOC);

    // Child teams
    $childStmt = $db->prepare("
        SELECT id, name, sort_order,
               (SELECT COUNT(*) FROM people WHERE Role = teams.id AND Status = 'Active') AS member_count
        FROM teams
        WHERE parent_team_id = :id
        ORDER BY sort_order
    ");
    $childStmt->execute([':id' => $id]);
    $team['child_teams'] = $childStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($team);
}

function createTeam(): void
{
    global $db;

    $body = apiJsonBody();
    $id = trim($body['id'] ?? '');
    $name = sanitizeText($body['name'] ?? '');

    if ($id === '' || $name === '') {
        apiError('id and name are required', 422);
    }

    // Check for duplicate
    $exists = $db->prepare("SELECT 1 FROM teams WHERE id = :id");
    $exists->execute([':id' => $id]);
    if ($exists->fetch()) {
        apiError('Team ID already exists', 409);
    }

    $stmt = $db->prepare("
        INSERT INTO teams (id, name, description, is_branch, sort_order, level3_branch, parent_team_id)
        VALUES (:id, :name, :description, :is_branch, :sort_order, :level3_branch, :parent_team_id)
    ");
    $stmt->execute([
        ':id' => $id,
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':is_branch' => isset($body['is_branch']) ? (int) $body['is_branch'] : 1,
        ':sort_order' => isset($body['sort_order']) ? (int) $body['sort_order'] : 0,
        ':level3_branch' => trim($body['level3_branch'] ?? '') ?: null,
        ':parent_team_id' => trim($body['parent_team_id'] ?? '') ?: null,
    ]);

    getTeam($id);
}

function updateTeam(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Team id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM teams WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Team not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = ['name', 'description', 'is_branch', 'sort_order', 'level3_branch', 'parent_team_id'];
    $textFields = ['name', 'description'];

    $sets = [];
    $values = [':id' => $id];

    foreach ($body as $field => $val) {
        if (!in_array($field, $allowedFields, true)) {
            continue;
        }
        $sets[] = "$field = :$field";
        if (is_string($val)) {
            $val = in_array($field, $textFields, true) ? sanitizeText($val) : trim($val);
        }
        $values[":$field"] = $val;
    }

    if (empty($sets)) {
        apiError('No fields to update', 422);
    }

    $sql = "UPDATE teams SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getTeam($id);
}

function deleteTeam(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Team id is required (?id=X)', 422);
    }

    // Check for active members
    $memberStmt = $db->prepare("SELECT COUNT(*) FROM people WHERE Role = :id AND Status = 'Active'");
    $memberStmt->execute([':id' => $id]);
    $count = (int) $memberStmt->fetchColumn();

    if ($count > 0) {
        apiError("Cannot delete team: $count active member(s) still assigned", 409);
    }

    $stmt = $db->prepare("DELETE FROM teams WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Team not found', 404);
    }

    apiSuccess(['message' => 'Team deleted', 'id' => $id]);
}
