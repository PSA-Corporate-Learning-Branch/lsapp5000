<?php

/**
 * Hosting Platform Service
 *
 * CRUD and validation for the data-driven `hosting_platforms` lookup — WHERE a
 * course's content lives/runs (Moodle, a standalone website, GitHub Pages…).
 * MULTI-select: a course links to zero or more hosting platforms via the
 * `courses_hosting_platforms` junction — a course can be hosted in more than one
 * place at once (e.g. in Moodle for a SCORM component AND on a standalone server).
 *
 * Replaces the former boolean `courses.is_moodle` ("is it a Moodle course?" ==
 * the course is linked to the 'moodle' hosting platform). DISTINCT from the
 * `platforms` taxonomy, which is the *registration* platform / system of record
 * (e.g. PSA Learning System / ELM). The junction links by id, so a platform's
 * slug can be renamed freely without orphaning courses; slug uniqueness is still
 * enforced.
 *
 * Service functions return a result array and never redirect or exit.
 */

/**
 * @return array<int, array<string, mixed>>
 */
function listHostingPlatforms(PDO $db, bool $activeOnly = false): array
{
    $sql = $activeOnly
        ? "SELECT * FROM hosting_platforms WHERE is_active = 1 ORDER BY display_order, name"
        : "SELECT * FROM hosting_platforms ORDER BY display_order, name";
    return $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

/** @return array<string, mixed>|null */
function getHostingPlatform(PDO $db, int $id): ?array
{
    $stmt = $db->prepare("SELECT * FROM hosting_platforms WHERE id = ?");
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @return array<string, mixed>|null */
function getHostingPlatformBySlug(PDO $db, string $slug): ?array
{
    $stmt = $db->prepare("SELECT * FROM hosting_platforms WHERE slug = ?");
    $stmt->execute([$slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/** @return string[] */
function validHostingPlatformSlugs(PDO $db, bool $activeOnly = true): array
{
    $sql = $activeOnly
        ? "SELECT slug FROM hosting_platforms WHERE is_active = 1"
        : "SELECT slug FROM hosting_platforms";
    return $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
}

function hostingPlatformSlugify(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

/** Count of courses linked to this platform id via the junction. */
function hostingPlatformUsageCount(PDO $db, int $id): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM courses_hosting_platforms WHERE hosting_platform_id = ?");
    $stmt->execute([$id]);
    return (int)$stmt->fetchColumn();
}

// ── Junction helpers (course <-> hosting platforms) ─────────────────────────

/**
 * Platforms linked to a course, joined for display (ordered).
 *
 * @return array<int, array<string, mixed>>
 */
function getHostingPlatformsForCourse(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("
        SELECT hp.*
        FROM courses_hosting_platforms j
        JOIN hosting_platforms hp ON hp.id = j.hosting_platform_id
        WHERE j.course_id = ?
        ORDER BY hp.display_order, hp.name
    ");
    $stmt->execute([$courseId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Linked platform ids for a course (for pre-selecting checkboxes).
 *
 * @return int[]
 */
function getHostingPlatformIdsForCourse(PDO $db, string $courseId): array
{
    $stmt = $db->prepare("SELECT hosting_platform_id FROM courses_hosting_platforms WHERE course_id = ?");
    $stmt->execute([$courseId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Replace a course's hosting-platform links with the given set of ids. Unknown
 * ids are silently dropped. Runs in a transaction so the junction is never left
 * partial; joins an existing transaction if one is open.
 *
 * @param int[] $platformIds
 */
function setHostingPlatformsForCourse(PDO $db, string $courseId, array $platformIds): void
{
    $valid = array_map('intval', $db->query("SELECT id FROM hosting_platforms")->fetchAll(PDO::FETCH_COLUMN));
    $ids = array_values(array_unique(array_filter(array_map('intval', $platformIds), static fn($id) => in_array($id, $valid, true))));

    $ownTransaction = !$db->inTransaction();
    if ($ownTransaction) {
        $db->beginTransaction();
    }
    try {
        $del = $db->prepare("DELETE FROM courses_hosting_platforms WHERE course_id = ?");
        $del->execute([$courseId]);
        if ($ids) {
            $ins = $db->prepare("INSERT INTO courses_hosting_platforms (course_id, hosting_platform_id) VALUES (?, ?)");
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
function validateHostingPlatformForm(PDO $db, array $data, ?int $id): array
{
    $errors = requireFields($data, ['name' => 'Name']);

    $slug = hostingPlatformSlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? ''));
    if ($slug === '') {
        $errors[] = 'A valid slug is required (letters, numbers, and hyphens).';
        return $errors;
    }
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) {
        $errors[] = 'Slug may contain only lowercase letters, numbers, and single hyphens.';
    }

    $dupStmt = $db->prepare("SELECT COUNT(*) FROM hosting_platforms WHERE slug = ? AND id IS NOT ?");
    $dupStmt->execute([$slug, $id]);
    if ((int)$dupStmt->fetchColumn() > 0) {
        $errors[] = "A hosting platform with the slug \"{$slug}\" already exists.";
    }

    return $errors;
}

/**
 * @param array<string, mixed> $data
 * @return array{message: string, type: string, id?: int}
 */
function saveHostingPlatform(PDO $db, array $data, ?int $id): array
{
    $params = [
        ':slug' => hostingPlatformSlugify((string)($data['slug'] ?? '') ?: (string)($data['name'] ?? '')),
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
                UPDATE hosting_platforms SET
                    slug = :slug, name = :name, description = :description, badge_class = :badge_class,
                    display_order = :display_order, is_active = :is_active,
                    updated_at = datetime('now', 'localtime')
                WHERE id = :id
            ");
            $stmt->execute($params);
            return ['message' => 'Hosting platform updated.', 'type' => 'success', 'id' => $id];
        }

        $stmt = $db->prepare("
            INSERT INTO hosting_platforms (slug, name, description, badge_class, display_order, is_active)
            VALUES (:slug, :name, :description, :badge_class, :display_order, :is_active)
        ");
        $stmt->execute($params);
        return ['message' => 'Hosting platform created.', 'type' => 'success', 'id' => (int)$db->lastInsertId()];
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE constraint')) {
            return ['message' => 'A hosting platform with that slug already exists.', 'type' => 'danger'];
        }
        return ['message' => 'Error saving hosting platform: ' . $e->getMessage(), 'type' => 'danger'];
    }
}

/**
 * Hard-delete a platform. Blocked while any course is linked to it (deactivate
 * instead). The junction's ON DELETE CASCADE is a backstop, not the intended path.
 *
 * @return array{message: string, type: string}
 */
function deleteHostingPlatform(PDO $db, int $id): array
{
    $platform = getHostingPlatform($db, $id);
    if (!$platform) {
        return ['message' => 'Hosting platform not found.', 'type' => 'danger'];
    }
    $usage = hostingPlatformUsageCount($db, $id);
    if ($usage > 0) {
        return [
            'message' => "Cannot delete \"{$platform['name']}\": {$usage} course(s) use it. Deactivate it instead.",
            'type' => 'danger',
        ];
    }
    $stmt = $db->prepare("DELETE FROM hosting_platforms WHERE id = ?");
    $stmt->execute([$id]);
    return ['message' => 'Hosting platform deleted.', 'type' => 'success'];
}
