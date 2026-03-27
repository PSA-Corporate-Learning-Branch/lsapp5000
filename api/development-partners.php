<?php

/**
 * Development Partners API Endpoint
 *
 * Full CRUD for development partners (distinct from LearningHUB partners).
 *
 * GET            — List development partners (filters: status, type, search)
 * GET ?id=X      — Single development partner with linked courses
 * POST           — Create development partner (superadmin)
 * PUT/PATCH ?id= — Update development partner (superadmin)
 * DELETE ?id=    — Delete development partner (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getDevPartner($id);
        } else {
            listDevPartners();
        }
        break;
    case 'POST':
        apiRequireAuth(true);
        createDevPartner();
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateDevPartner($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateDevPartner($id);
        break;
    case 'DELETE':
        apiRequireAuth(true);
        deleteDevPartner($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listDevPartners(): void
{
    global $db;

    $pagination = apiPagination();

    $conditions = ['1=1'];
    $params = [];

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $conditions[] = "dp.status = :status";
        $params[':status'] = $status;
    }

    $type = $_GET['type'] ?? '';
    if ($type !== '') {
        $conditions[] = "dp.type = :type";
        $params[':type'] = $type;
    }

    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
        $conditions[] = "(dp.name LIKE :search OR dp.description LIKE :search OR dp.contact_name LIKE :search)";
        $params[':search'] = "%$search%";
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM development_partners dp $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT dp.*,
               (SELECT COUNT(*) FROM courses_development_partners cdp WHERE cdp.development_partner_id = dp.id) AS course_count
        FROM development_partners dp
        $whereSql
        ORDER BY dp.name
        LIMIT :limit OFFSET :offset
    ";
    $stmt = $db->prepare($sql);
    foreach ($params as $k => $v) {
        $stmt->bindValue($k, $v);
    }
    $stmt->bindValue(':limit', $pagination['limit'], PDO::PARAM_INT);
    $stmt->bindValue(':offset', $pagination['offset'], PDO::PARAM_INT);
    $stmt->execute();

    apiList($stmt->fetchAll(PDO::FETCH_ASSOC), $total, $pagination['page'], $pagination['per_page']);
}

function getDevPartner(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM development_partners WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $partner = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$partner) {
        apiError('Development partner not found', 404);
    }

    // Linked courses
    $courseStmt = $db->prepare("
        SELECT c.CourseID, c.CourseName, c.Status
        FROM courses c
        JOIN courses_development_partners cdp ON cdp.course_id = c.CourseID
        WHERE cdp.development_partner_id = :id
        ORDER BY c.CourseName
    ");
    $courseStmt->execute([':id' => $id]);
    $partner['courses'] = $courseStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($partner);
}

function createDevPartner(): void
{
    global $db;

    $body = apiJsonBody();
    $name = sanitizeText($body['name'] ?? '');
    if ($name === '') {
        apiError('name is required', 422);
    }

    $stmt = $db->prepare("
        INSERT INTO development_partners (name, description, status, type, url, contact_name, contact_email)
        VALUES (:name, :description, :status, :type, :url, :contact_name, :contact_email)
    ");
    $stmt->execute([
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':status' => trim($body['status'] ?? 'active'),
        ':type' => trim($body['type'] ?? 'development'),
        ':url' => trim($body['url'] ?? ''),
        ':contact_name' => sanitizeText($body['contact_name'] ?? ''),
        ':contact_email' => trim($body['contact_email'] ?? ''),
    ]);

    $newId = $db->lastInsertId();
    getDevPartner($newId);
}

function updateDevPartner(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Development partner id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM development_partners WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Development partner not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = ['name', 'description', 'status', 'type', 'url', 'contact_name', 'contact_email'];
    $textFields = ['name', 'description', 'contact_name'];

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

    $sql = "UPDATE development_partners SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getDevPartner($id);
}

function deleteDevPartner(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Development partner id is required (?id=X)', 422);
    }

    $stmt = $db->prepare("DELETE FROM development_partners WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Development partner not found', 404);
    }

    apiSuccess(['message' => 'Development partner deleted', 'id' => (int) $id]);
}
