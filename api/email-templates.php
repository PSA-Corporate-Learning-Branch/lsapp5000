<?php

/**
 * Email Templates API Endpoint
 *
 * Superadmin only. GET and PUT for email templates.
 * Supports lookup by id or slug.
 *
 * GET            — List email templates
 * GET ?id=X      — Single template (by id or slug)
 * PUT/PATCH ?id= — Update template (by id or slug)
 */

require_once __DIR__ . '/bootstrap.php';

apiRequireMethod('GET', 'PUT', 'PATCH');
apiRequireAuth(1); // admin

$method = apiMethod();
$id = apiId();

switch ($method) {
    case 'GET':
        if ($id) {
            getTemplate($id);
        } else {
            listTemplates();
        }
        break;
    case 'PUT':
        updateTemplate($id);
        break;
    case 'PATCH':
        updateTemplate($id);
        break;
}

// ── Handlers ────────────────────────────────────────────────────────────────

function listTemplates(): void
{
    global $db;

    $sql = "
        SELECT id, slug, event_trigger, name, description, subject, recipient_type,
               from_email, is_active, created_at, updated_at
        FROM email_templates
        ORDER BY event_trigger, name
    ";
    $templates = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    apiSuccess($templates);
}

function getTemplate(string $id): void
{
    global $db;

    // Try by id first, then by slug
    if (ctype_digit($id)) {
        $stmt = $db->prepare("SELECT * FROM email_templates WHERE id = :id");
        $stmt->execute([':id' => (int) $id]);
    } else {
        $stmt = $db->prepare("SELECT * FROM email_templates WHERE slug = :slug");
        $stmt->execute([':slug' => $id]);
    }

    $template = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$template) {
        apiError('Email template not found', 404);
    }

    apiSuccess($template);
}

function updateTemplate(?string $id): void
{
    global $db;

    if (!$id) {
        apiError('Template id or slug is required (?id=X)', 422);
    }

    // Resolve to actual row
    if (ctype_digit($id)) {
        $exists = $db->prepare("SELECT id FROM email_templates WHERE id = :id");
        $exists->execute([':id' => (int) $id]);
    } else {
        $exists = $db->prepare("SELECT id FROM email_templates WHERE slug = :slug");
        $exists->execute([':slug' => $id]);
    }

    $row = $exists->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        apiError('Email template not found', 404);
    }
    $realId = $row['id'];

    $body = apiJsonBody();
    $textFields = ['name', 'description', 'subject', 'body_html', 'body_text'];

    $allowedFields = [
        'name', 'description', 'subject', 'body_html', 'body_text',
        'recipient_type', 'recipient_function_id', 'from_email', 'is_active',
    ];

    $sets = [];
    $values = [':id' => $realId];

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
        apiError('No valid fields to update', 422);
    }

    $sets[] = "updated_at = datetime('now', 'localtime')";

    $sql = "UPDATE email_templates SET " . implode(', ', $sets) . " WHERE id = :id";
    $db->prepare($sql)->execute($values);

    getTemplate((string) $realId);
}
