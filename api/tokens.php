<?php

/**
 * API Tokens Endpoint
 *
 * Manage API bearer tokens for programmatic access.
 * Superadmins see all tokens; regular users see only their own.
 *
 * GET          — List tokens (no secret shown)
 * POST         — Create a new token (returns the secret once)
 * DELETE ?id=X — Revoke a token
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        listTokens();
        break;
    case 'POST':
        createToken();
        break;
    case 'DELETE':
        deleteToken($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listTokens(): void
{
    global $db, $apiAuthUser;

    $isSuper = isSuperUser();
    $where = $isSuper ? '' : 'WHERE p.IDIR = :idir COLLATE NOCASE';
    $params = $isSuper ? [] : [':idir' => $apiAuthUser];

    $pagination = apiPagination();

    $countSql = "SELECT COUNT(*) FROM api_tokens t JOIN people p ON p.id = t.person_id $where";
    $countStmt = $db->prepare($countSql);
    $countStmt->execute($params);
    $total = (int) $countStmt->fetchColumn();

    $sql = "
        SELECT t.id, p.IDIR AS idir, t.name, t.created_at, t.last_used_at, t.expires_at, t.rate_limit,
               p.Name AS person_name
        FROM api_tokens t
        JOIN people p ON p.id = t.person_id
        $where
        ORDER BY t.created_at DESC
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

function createToken(): void
{
    global $db, $apiAuthUser;

    $body = apiJsonBody();
    $name = sanitizeText($body['name'] ?? '');
    if ($name === '') {
        apiError('Token name is required', 422);
    }

    $expiresAt = trim($body['expires_at'] ?? '');
    $rateLimit = isset($body['rate_limit']) ? (int) $body['rate_limit'] : 60;

    // Generate a 64-character hex token
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);

    $personId = $db->prepare("SELECT id FROM people WHERE IDIR = :idir COLLATE NOCASE");
    $personId->execute([':idir' => $apiAuthUser]);
    $personIdValue = $personId->fetchColumn();
    if ($personIdValue === false) {
        apiError('Authenticated user has no people record', 422);
    }

    $stmt = $db->prepare("
        INSERT INTO api_tokens (token_hash, person_id, name, expires_at, rate_limit)
        VALUES (:hash, :person_id, :name, :expires_at, :rate_limit)
    ");
    $stmt->execute([
        ':hash' => $hash,
        ':person_id' => (int)$personIdValue,
        ':name' => $name,
        ':expires_at' => $expiresAt ?: null,
        ':rate_limit' => $rateLimit,
    ]);

    apiSuccess([
        'id' => (int) $db->lastInsertId(),
        'token' => $token,
        'name' => $name,
        'expires_at' => $expiresAt ?: null,
        'rate_limit' => $rateLimit,
        'message' => 'Store this token securely — it will not be shown again.',
    ], 201);
}

function deleteToken(?string $id): void
{
    global $db, $apiAuthUser;

    if (!$id) {
        apiError('Token id is required (?id=X)', 422);
    }

    $isSuper = isSuperUser();

    // Non-superadmins can only revoke their own tokens
    $params = [':id' => $id];
    if ($isSuper) {
        $sql = "DELETE FROM api_tokens WHERE id = :id";
    } else {
        $sql = "DELETE FROM api_tokens
                WHERE id = :id
                  AND person_id = (SELECT id FROM people WHERE IDIR = :idir COLLATE NOCASE)";
        $params[':idir'] = $apiAuthUser;
    }

    $stmt = $db->prepare($sql);
    $stmt->execute($params);

    if ($stmt->rowCount() === 0) {
        apiError('Token not found or access denied', 404);
    }

    apiSuccess(['message' => 'Token revoked']);
}
