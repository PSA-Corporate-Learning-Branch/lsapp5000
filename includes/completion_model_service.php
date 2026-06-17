<?php

/**
 * Completion Model Service
 *
 * CRUD and validation for the data-driven `completion_models` lookup (formerly
 * `course_models` / "delivery model"). The model `slug` is the soft foreign key
 * joined to `courses.completion_model`; there is no DB CHECK constraint, so slug
 * validity is enforced here.
 *
 * A "completion model" classifies HOW a course's completion is determined
 * (undefined -> self-paced -> requirements -> cohort -> resource). NB: this is a
 * DIFFERENT axis from `cohorts.completion_mode` (content/attendance/hybrid, the
 * evidence basis for a cohort completion). The names look alike; do not conflate
 * them.
 *
 * Business rules:
 *  - A slug is locked once any course references it (rename would orphan those
 *    courses). Other fields stay editable.
 *  - A model cannot be hard-deleted while referenced; deactivate it instead.
 *
 * Service functions return a result array (['message' => ..., 'type' => ...])
 * and never redirect or exit.
 */

/** Columns persisted by save, in a stable order. */
const COMPLETION_MODEL_FLAG_FIELDS = [
    'is_active', 'is_public', 'enables_enrollment', 'enables_completion_tracking', 'enables_cohorts',
];

/**
 * List models. Pass $activeOnly to restrict to selectable (active) models.
 *
 * @return array<int, array<string, mixed>>
 */
function listCompletionModels(PDO $db, bool $activeOnly = false): array
{
    $sql = $activeOnly
        ? "SELECT * FROM completion_models WHERE is_active = 1 ORDER BY display_order, name"
        : "SELECT * FROM completion_models ORDER BY display_order, name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Fetch a single model by id, or null.
 *
 * @return array<string, mixed>|null
 */
function getCompletionModel(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM completion_models WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Fetch a single model by slug, or null.
 *
 * @return array<string, mixed>|null
 */
function getCompletionModelBySlug(PDO $db, string $slug): ?array
{
    $stmt = $db->prepare("SELECT * FROM completion_models WHERE slug = ?");
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Valid model slugs for app-layer validation of courses.completion_model.
 *
 * @return string[]
 */
function validCompletionModelSlugs(PDO $db, bool $activeOnly = true): array
{
    $sql = $activeOnly
        ? "SELECT slug FROM completion_models WHERE is_active = 1"
        : "SELECT slug FROM completion_models";
    return $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

/** True if $slug names an (optionally active) model. */
function completionModelSlugIsValid(PDO $db, string $slug, bool $activeOnly = true): bool
{
    return in_array($slug, validCompletionModelSlugs($db, $activeOnly), true);
}

/** Count of courses currently referencing $slug via courses.completion_model. */
function completionModelSlugUsageCount(PDO $db, string $slug): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE completion_model = ?");
    $stmt->execute([$slug]);
    return (int)$stmt->fetchColumn();
}

/** Normalize a free-text name into a slug (lowercase, hyphenated). */
function completionModelSlugify(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

/**
 * Validate a completion-model create/update payload.
 *
 * @param array<string, mixed> $data
 * @param int|null $id      Existing model id on update, null on create
 * @return string[] Error messages (empty = valid)
 */
function validateCompletionModelForm(PDO $db, array $data, ?int $id): array
{
    $errors = requireFields($data, ['name' => 'Name']);

    $slug = completionModelSlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? ''));
    if ($slug === '') {
        $errors[] = 'A valid slug is required (letters, numbers, and hyphens).';
        return $errors;
    }
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        $errors[] = 'Slug may contain only lowercase letters, numbers, and single hyphens.';
    }

    // Uniqueness (excluding self on update).
    $dupStmt = $db->prepare("SELECT COUNT(*) FROM completion_models WHERE slug = ? AND id IS NOT ?");
    $dupStmt->execute([$slug, $id]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $errors[] = "A completion model with the slug \"{$slug}\" already exists.";
    }

    // Slug is locked once referenced by any course.
    if ($id !== null) {
        $current = getCompletionModel($db, $id);
        if ($current && $current['slug'] !== $slug && completionModelSlugUsageCount($db, (string)$current['slug']) > 0) {
            $count = completionModelSlugUsageCount($db, (string)$current['slug']);
            $errors[] = "The slug is locked: {$count} course(s) use \"{$current['slug']}\". Renaming would orphan them.";
        }
    }

    foreach (['default_completion_mode' => ['content', 'attendance', 'hybrid'], 'default_publish_target' => ['private', 'public']] as $field => $allowed) {
        $val = trim((string)($data[$field] ?? ''));
        if ($val !== '' && !in_array($val, $allowed, true)) {
            $errors[] = ucfirst(str_replace('_', ' ', $field)) . ' is invalid.';
        }
    }

    return $errors;
}

/**
 * Create or update a completion model. Assumes validateCompletionModelForm() passed.
 *
 * @param array<string, mixed> $data
 * @param int|null $id  Existing model id on update, null on create
 * @return array{message: string, type: string, id?: int}
 */
function saveCompletionModel(PDO $db, array $data, ?int $id): array
{
    $params = [
        ':slug' => completionModelSlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? '')),
        ':name' => sanitizeText((string)($data['name'] ?? '')),
        ':description' => sanitizeText((string)($data['description'] ?? '')) ?: null,
        ':badge_class' => trim((string)($data['badge_class'] ?? '')) ?: null,
        ':display_order' => (int)($data['display_order'] ?? 0),
        ':is_active' => !empty($data['is_active']) ? 1 : 0,
        ':is_public' => !empty($data['is_public']) ? 1 : 0,
        ':enables_enrollment' => !empty($data['enables_enrollment']) ? 1 : 0,
        ':enables_completion_tracking' => !empty($data['enables_completion_tracking']) ? 1 : 0,
        ':enables_cohorts' => !empty($data['enables_cohorts']) ? 1 : 0,
        ':default_completion_mode' => in_array($data['default_completion_mode'] ?? '', ['content', 'attendance', 'hybrid'], true) ? $data['default_completion_mode'] : null,
        ':default_publish_target' => in_array($data['default_publish_target'] ?? '', ['private', 'public'], true) ? $data['default_publish_target'] : null,
        ':repo_template' => trim((string)($data['repo_template'] ?? '')) ?: null,
    ];

    try {
        if ($id !== null) {
            // Preserve the locked slug when the model is already referenced.
            $current = getCompletionModel($db, $id);
            if ($current && $current['slug'] !== $params[':slug'] && completionModelSlugUsageCount($db, (string)$current['slug']) > 0) {
                $params[':slug'] = $current['slug'];
            }
            $params[':id'] = $id;
            $stmt = $db->prepare("
                UPDATE completion_models SET
                    slug = :slug, name = :name, description = :description, badge_class = :badge_class,
                    display_order = :display_order, is_active = :is_active, is_public = :is_public,
                    enables_enrollment = :enables_enrollment, enables_completion_tracking = :enables_completion_tracking,
                    enables_cohorts = :enables_cohorts, default_completion_mode = :default_completion_mode,
                    default_publish_target = :default_publish_target, repo_template = :repo_template,
                    updated_at = datetime('now', 'localtime')
                WHERE id = :id
            ");
            $stmt->execute($params);
            return ['message' => 'Completion model updated.', 'type' => 'success', 'id' => $id];
        }

        $stmt = $db->prepare("
            INSERT INTO completion_models
                (slug, name, description, badge_class, display_order, is_active, is_public,
                 enables_enrollment, enables_completion_tracking, enables_cohorts,
                 default_completion_mode, default_publish_target, repo_template)
            VALUES
                (:slug, :name, :description, :badge_class, :display_order, :is_active, :is_public,
                 :enables_enrollment, :enables_completion_tracking, :enables_cohorts,
                 :default_completion_mode, :default_publish_target, :repo_template)
        ");
        $stmt->execute($params);
        return ['message' => 'Completion model created.', 'type' => 'success', 'id' => (int)$db->lastInsertId()];
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
            return ['message' => 'A completion model with that slug already exists.', 'type' => 'danger'];
        }
        return ['message' => 'Error saving completion model: ' . $e->getMessage(), 'type' => 'danger'];
    }
}

/**
 * Hard-delete a model. Blocked while any course references its slug; the caller
 * should deactivate (is_active = 0) instead in that case.
 *
 * @return array{message: string, type: string}
 */
function deleteCompletionModel(PDO $db, int $id): array
{
    $model = getCompletionModel($db, $id);
    if (!$model) {
        return ['message' => 'Completion model not found.', 'type' => 'danger'];
    }
    $usage = completionModelSlugUsageCount($db, (string)$model['slug']);
    if ($usage > 0) {
        return [
            'message' => "Cannot delete \"{$model['name']}\": {$usage} course(s) use it. Deactivate it instead.",
            'type' => 'danger',
        ];
    }
    $stmt = $db->prepare("DELETE FROM completion_models WHERE id = ?");
    $stmt->execute([$id]);
    return ['message' => 'Completion model deleted.', 'type' => 'success'];
}
