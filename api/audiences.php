<?php

/**
 * Audiences Taxonomy API Endpoint
 *
 * Full CRUD for learner audiences.
 *
 * GET            — List audiences with course_count
 * GET ?id=X      — Single audience
 * POST           — Create audience (superadmin)
 * PUT/PATCH ?id= — Update audience (superadmin)
 * DELETE ?id=    — Delete audience (superadmin, blocked if linked to courses)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getAudience($id);
        } else {
            listAudiences();
        }
        break;
    case 'POST':
        apiRequireAuth(true);
        createAudience();
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateAudience($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateAudience($id);
        break;
    case 'DELETE':
        apiRequireAuth(true);
        deleteAudience($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listAudiences(): void
{
    global $db;

    $sql = "
        SELECT a.id, a.name, a.description, a.slug, a.display_order, a.created_at,
               (SELECT COUNT(*) FROM courses c WHERE c.audience_id = a.id) AS course_count
        FROM audiences a
        ORDER BY a.display_order, a.name
    ";
    $audiences = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    apiSuccess($audiences);
}

function getAudience(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT a.*, (SELECT COUNT(*) FROM courses c WHERE c.audience_id = a.id) AS course_count
        FROM audiences a WHERE a.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $audience = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$audience) {
        apiError('Audience not found', 404);
    }

    apiSuccess($audience);
}

function createAudience(): void
{
    global $db;

    $body = apiJsonBody();
    $name = sanitizeText($body['name'] ?? '');
    if ($name === '') {
        apiError('name is required', 422);
    }

    $slug = trim($body['slug'] ?? '');
    if ($slug === '') {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name));
        $slug = trim($slug, '-');
    }

    $stmt = $db->prepare("
        INSERT INTO audiences (name, description, slug, display_order)
        VALUES (:name, :description, :slug, :display_order)
    ");
    $stmt->execute([
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':slug' => $slug,
        ':display_order' => isset($body['display_order']) ? (int) $body['display_order'] : 0,
    ]);

    $newId = $db->lastInsertId();
    getAudience($newId);
}

function updateAudience(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Audience id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM audiences WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Audience not found', 404);
    }

    $body = apiJsonBody();
    $allowedFields = ['name', 'description', 'slug', 'display_order'];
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

    $sql = "UPDATE audiences SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getAudience($id);
}

function deleteAudience(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Audience id is required (?id=X)', 422);
    }

    $courseStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE audience_id = :id");
    $courseStmt->execute([':id' => $id]);
    $count = (int) $courseStmt->fetchColumn();

    if ($count > 0) {
        apiError("Cannot delete audience: $count course(s) still linked", 409);
    }

    $stmt = $db->prepare("DELETE FROM audiences WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Audience not found', 404);
    }

    apiSuccess(['message' => 'Audience deleted', 'id' => (int) $id]);
}
