<?php

/**
 * Partners API Endpoint
 *
 * GET and PUT only for learning partners (LearningHUB partners).
 *
 * GET            — List partners with course counts and search
 * GET ?id=X      — Single partner with contacts and course count
 * PUT/PATCH ?id= — Update partner (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'PUT', 'PATCH');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getPartner($id);
        } else {
            listPartners();
        }
        break;
    case 'PUT':
        apiRequireAuth(true);
        updatePartner($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updatePartner($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listPartners(): void
{
    global $db;

    $isSuper = isSuperUser();

    $pagination = apiPagination();

    $conditions = ['1=1'];
    $params = [];

    $search = trim($_GET['search'] ?? '');
    if ($search !== '') {
        $conditions[] = "(p.name LIKE :search OR p.description LIKE :search)";
        $params[':search'] = "%$search%";
    }

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        if ($isSuper) {
            $conditions[] = "p.status = :status";
            $params[':status'] = $status;
        }
    }

    if (!$isSuper) {
        $conditions[] = "p.status = :active_status";
        $params[':active_status'] = 'active';
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM partners p $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT p.id, p.name, p.slug, p.description, p.link, p.status, p.employee_facing_contact,
               (SELECT COUNT(*) FROM courses c WHERE c.LearningHubPartner = p.id) AS course_count
        FROM partners p
        $whereSql
        ORDER BY p.name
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

function getPartner(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT p.*,
               (SELECT COUNT(*) FROM courses c WHERE c.LearningHubPartner = p.id) AS course_count
        FROM partners p WHERE p.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $partner = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$partner) {
        apiError('Partner not found', 404);
    }

    if (!isSuperUser() && ($partner['status'] ?? '') !== 'active') {
        apiError('Partner not found', 404);
    }

    // Contacts
    $contactStmt = $db->prepare("
        SELECT id, idir, email, name, title, role, added_at
        FROM partner_contacts
        WHERE partner_id = :id
        ORDER BY name
    ");
    $contactStmt->execute([':id' => $id]);
    $partner['contacts'] = $contactStmt->fetchAll(PDO::FETCH_ASSOC);

    apiSuccess($partner);
}

function updatePartner(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Partner id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM partners WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Partner not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = ['name', 'slug', 'description', 'link', 'employee_facing_contact', 'status'];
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

    $sql = "UPDATE partners SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getPartner($id);
}
