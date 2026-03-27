<?php

/**
 * Delivery Methods Taxonomy API Endpoint
 *
 * Full CRUD for delivery methods.
 *
 * GET            — List delivery methods with course_count
 * GET ?id=X      — Single delivery method
 * POST           — Create delivery method (superadmin)
 * PUT/PATCH ?id= — Update delivery method (superadmin)
 * DELETE ?id=    — Delete delivery method (superadmin, blocked if linked to courses)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'POST', 'PUT', 'PATCH', 'DELETE');
apiRequireAuth();

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getDeliveryMethod($id);
        } else {
            listDeliveryMethods();
        }
        break;
    case 'POST':
        apiRequireAuth(true);
        createDeliveryMethod();
        break;
    case 'PUT':
        apiRequireAuth(true);
        updateDeliveryMethod($id);
        break;
    case 'PATCH':
        apiRequireAuth(true);
        updateDeliveryMethod($id);
        break;
    case 'DELETE':
        apiRequireAuth(true);
        deleteDeliveryMethod($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listDeliveryMethods(): void
{
    global $db;

    $sql = "
        SELECT dm.id, dm.name, dm.description, dm.slug, dm.display_order, dm.created_at,
               (SELECT COUNT(*) FROM courses c WHERE c.delivery_method_id = dm.id) AS course_count
        FROM delivery_methods dm
        ORDER BY dm.display_order, dm.name
    ";
    $methods = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    apiSuccess($methods);
}

function getDeliveryMethod(string $id): void
{
    global $db;

    $stmt = $db->prepare("
        SELECT dm.*, (SELECT COUNT(*) FROM courses c WHERE c.delivery_method_id = dm.id) AS course_count
        FROM delivery_methods dm WHERE dm.id = :id
    ");
    $stmt->execute([':id' => $id]);
    $method = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$method) {
        apiError('Delivery method not found', 404);
    }

    apiSuccess($method);
}

function createDeliveryMethod(): void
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
        INSERT INTO delivery_methods (name, description, slug, display_order)
        VALUES (:name, :description, :slug, :display_order)
    ");
    $stmt->execute([
        ':name' => $name,
        ':description' => sanitizeText($body['description'] ?? ''),
        ':slug' => $slug,
        ':display_order' => isset($body['display_order']) ? (int) $body['display_order'] : 0,
    ]);

    $newId = $db->lastInsertId();
    getDeliveryMethod($newId);
}

function updateDeliveryMethod(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Delivery method id is required (?id=X)', 422);
    }

    $exists = $db->prepare("SELECT 1 FROM delivery_methods WHERE id = :id");
    $exists->execute([':id' => $id]);
    if (!$exists->fetch()) {
        apiError('Delivery method not found', 404);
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

    $sql = "UPDATE delivery_methods SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getDeliveryMethod($id);
}

function deleteDeliveryMethod(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Delivery method id is required (?id=X)', 422);
    }

    $courseStmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE delivery_method_id = :id");
    $courseStmt->execute([':id' => $id]);
    $count = (int) $courseStmt->fetchColumn();

    if ($count > 0) {
        apiError("Cannot delete delivery method: $count course(s) still linked", 409);
    }

    $stmt = $db->prepare("DELETE FROM delivery_methods WHERE id = :id");
    $stmt->execute([':id' => $id]);

    if ($stmt->rowCount() === 0) {
        apiError('Delivery method not found', 404);
    }

    apiSuccess(['message' => 'Delivery method deleted', 'id' => (int) $id]);
}
