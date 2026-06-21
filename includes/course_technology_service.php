<?php

/**
 * Course Technology Service
 *
 * CRUD and validation for the data-driven `course_technologies` lookup — WHAT a
 * course is built with (H5P, Articulate Storyline/Rise, SCORM package, custom
 * JavaScript…). MULTI-select: a course links to zero or more technologies via
 * the `courses_course_technologies` junction.
 *
 * Orthogonal to hosting_platform (where it runs) and completion_model (how
 * completion is determined): a single H5P package can be SCORM-wrapped and
 * hosted in Moodle at once. The junction links by id, so a technology's slug can
 * be renamed freely without orphaning courses; slug uniqueness is still enforced.
 *
 * Service functions return a result array and never redirect or exit.
 */

/**
 * @return array<int, array<string, mixed>>
 */
function listCourseTechnologies(PDO $db, bool $activeOnly = false): array
{
    $sql = $activeOnly
        ? "SELECT * FROM course_technologies WHERE is_active = 1 ORDER BY display_order, name"
        : "SELECT * FROM course_technologies ORDER BY display_order, name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function getCourseTechnology(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM course_technologies WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @return array<string, mixed>|null */
function getCourseTechnologyBySlug(PDO $db, string $slug): ?array
{
    $stmt = $db->prepare("SELECT * FROM course_technologies WHERE slug = ?");
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @return string[] */
function validCourseTechnologySlugs(PDO $db, bool $activeOnly = true): array
{
    $sql = $activeOnly
        ? "SELECT slug FROM course_technologies WHERE is_active = 1"
        : "SELECT slug FROM course_technologies";
    return $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

function courseTechnologySlugify(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

/** Count of courses linked to this technology id via the junction. */
function courseTechnologyUsageCount(PDO $db, int $id): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM courses_course_technologies WHERE course_technology_id = ?");
    $stmt->execute([$id]);
    return (int)$stmt->fetchColumn();
}

// ── Junction helpers (course <-> technologies) ──────────────────────────────

/**
 * Technologies linked to a course, joined for display (ordered).
 *
 * @return array<int, array<string, mixed>>
 */
function getCourseTechnologiesForCourse(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT ct.*
        FROM courses_course_technologies j
        JOIN course_technologies ct ON ct.id = j.course_technology_id
        WHERE j.course_id = ?
        ORDER BY ct.display_order, ct.name
    ");
    $stmt->execute([$courseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Linked technology ids for a course (for pre-selecting checkboxes).
 *
 * @return int[]
 */
function getCourseTechnologyIdsForCourse(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("SELECT course_technology_id FROM courses_course_technologies WHERE course_id = ?");
    $stmt->execute([$courseId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Replace a course's technology links with the given set of ids. Unknown ids are
 * silently dropped. Runs in a transaction so the junction is never left partial.
 *
 * @param int[] $technologyIds
 */
function setCourseTechnologiesForCourse(PDO $db, string $courseId, array $technologyIds): void
{
    $valid = array_map('intval', $db->query("SELECT id FROM course_technologies")->fetchAll(PDO::FETCH_COLUMN));
    $ids = array_values(array_unique(array_filter(array_map('intval', $technologyIds), static fn($id) => in_array($id, $valid, true))));

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $del = $db->prepare("DELETE FROM courses_course_technologies WHERE course_id = ?");
        $del->execute([$courseId]);
        if ($ids) {
            $ins = $db->prepare("INSERT INTO courses_course_technologies (course_id, course_technology_id) VALUES (?, ?)");
            foreach ($ids as $id) {
                $ins->execute([$courseId, $id]);
            }
        }
        if ($ownTransaction) {
            $db->commit();
        }
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }
}

// ── Taxonomy CRUD ───────────────────────────────────────────────────────────

/**
 * @param array<string, mixed> $data
 * @return string[] Error messages (empty = valid)
 */
function validateCourseTechnologyForm(PDO $db, array $data, ?int $id): array
{
    $errors = requireFields($data, ['name' => 'Name']);

    $slug = courseTechnologySlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? ''));
    if ($slug === '') {
        $errors[] = 'A valid slug is required (letters, numbers, and hyphens).';
        return $errors;
    }
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        $errors[] = 'Slug may contain only lowercase letters, numbers, and single hyphens.';
    }

    $dupStmt = $db->prepare("SELECT COUNT(*) FROM course_technologies WHERE slug = ? AND id IS NOT ?");
    $dupStmt->execute([$slug, $id]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $errors[] = "A course technology with the slug \"{$slug}\" already exists.";
    }

    return $errors;
}

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string, id?: int}
 */
function saveCourseTechnology(PDO $db, array $data, ?int $id): array
{
    $params = [
        ':slug' => courseTechnologySlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? '')),
        ':name' => sanitizeText((string)($data['name'] ?? '')),
        ':description' => sanitizeText((string)($data['description'] ?? '')) ?: null,
        ':badge_class' => trim((string)($data['badge_class'] ?? '')) ?: null,
        ':display_order' => (int)($data['display_order'] ?? 0),
        ':is_active' => !empty($data['is_active']) ? 1 : 0,
    ];

    try {
        if ($id !== null) {
            $params[':id'] = $id;
            $stmt = $db->prepare("
                UPDATE course_technologies SET
                    slug = :slug, name = :name, description = :description, badge_class = :badge_class,
                    display_order = :display_order, is_active = :is_active,
                    updated_at = datetime('now', 'localtime')
                WHERE id = :id
            ");
            $stmt->execute($params);
            return ['message' => 'Course technology updated.', 'type' => 'success', 'id' => $id];
        }

        $stmt = $db->prepare("
            INSERT INTO course_technologies (slug, name, description, badge_class, display_order, is_active)
            VALUES (:slug, :name, :description, :badge_class, :display_order, :is_active)
        ");
        $stmt->execute($params);
        return ['message' => 'Course technology created.', 'type' => 'success', 'id' => (int)$db->lastInsertId()];
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
            return ['message' => 'A course technology with that slug already exists.', 'type' => 'danger'];
        }
        return ['message' => 'Error saving course technology: ' . $e->getMessage(), 'type' => 'danger'];
    }
}

/**
 * Hard-delete a technology. Blocked while any course is linked to it (deactivate
 * instead). The junction's ON DELETE CASCADE is a backstop, not the intended path.
 *
 * @return array{message: string, type: string}
 */
function deleteCourseTechnology(PDO $db, int $id): array
{
    $tech = getCourseTechnology($db, $id);
    if (!$tech) {
        return ['message' => 'Course technology not found.', 'type' => 'danger'];
    }
    $usage = courseTechnologyUsageCount($db, $id);
    if ($usage > 0) {
        return [
            'message' => "Cannot delete \"{$tech['name']}\": {$usage} course(s) use it. Deactivate it instead.",
            'type' => 'danger',
        ];
    }
    $stmt = $db->prepare("DELETE FROM course_technologies WHERE id = ?");
    $stmt->execute([$id]);
    return ['message' => 'Course technology deleted.', 'type' => 'success'];
}
