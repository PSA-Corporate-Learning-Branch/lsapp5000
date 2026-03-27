<?php

/**
 * Access Requests API Endpoint
 *
 * GET and PUT for onboarding access requests.
 *
 * GET            — List access requests (filter: status)
 * GET ?id=X      — Single access request
 * PUT/PATCH ?id= — Approve or deny (superadmin)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'PUT', 'PATCH');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getRequest($id);
        } else {
            listRequests();
        }
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateRequest($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateRequest($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listRequests(): void
{
    global $db;

    $pagination = apiPagination();

    $conditions = ['1=1'];
    $params = [];

    $status = $_GET['status'] ?? '';
    if ($status !== '') {
        $conditions[] = "ar.status = :status";
        $params[':status'] = $status;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $conditions);

    $countStmt = $db->prepare("SELECT COUNT(*) FROM access_requests ar $whereSql");
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT ar.id, ar.idir, ar.name, ar.email, ar.title, ar.department,
               ar.division, ar.branch, ar.status, ar.reviewed_by, ar.reviewed_at, ar.created_at
        FROM access_requests ar
        $whereSql
        ORDER BY ar.created_at DESC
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

function getRequest(string $id): void
{
    global $db;

    $stmt = $db->prepare("SELECT * FROM access_requests WHERE id = :id");
    $stmt->execute([':id' => $id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$request) {
        apiError('Access request not found', 404);
    }

    apiSuccess($request);
}

function updateRequest(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Access request id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM access_requests WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Access request not found', 404);
    }

    $body = apiJsonBody();
    $status = trim($body['status'] ?? '');

    if (!in_array($status, ['Approved', 'Denied'], true)) {
        apiError('status must be "Approved" or "Denied"', 422);
    }

    $stmt = $db->prepare("
        UPDATE access_requests
        SET status = :status, reviewed_by = :reviewed_by, reviewed_at = datetime('now')
        WHERE id = :id
    ");
    $stmt->execute([
        ':id' => $id,
        ':status' => $status,
        ':reviewed_by' => $apiAuthUser,
    ]);

    getRequest($id);
}
