<?php

/**
 * Hosting Platform Service
 *
 * CRUD and validation for the data-driven `hosting_platforms` lookup — WHERE a
 * course's content lives/runs (Moodle, a standalone website, GitHub Pages…).
 * The `slug` is the soft foreign key joined to `courses.hosting_platform`
 * (single-select); validity is enforced here, not by a DB CHECK.
 *
 * This replaces the former boolean `courses.is_moodle` ("is it a Moodle course?"
 * == hosting_platform = 'moodle'). It is DISTINCT from the `platforms` taxonomy,
 * which is the *registration* platform / system of record (e.g. PSA Learning
 * System / ELM).
 *
 * Business rules mirror completion_model_service: slug locks once referenced;
 * a referenced platform cannot be hard-deleted (deactivate instead).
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

function hostingPlatformSlugIsValid(PDO $db, string $slug, bool $activeOnly = true): bool
{
    return in_array($slug, validHostingPlatformSlugs($db, $activeOnly), true);
}

/** Count of courses referencing $slug via courses.hosting_platform. */
function hostingPlatformSlugUsageCount(PDO $db, string $slug): int
{
    $stmt = $db->prepare("SELECT COUNT(*) FROM courses WHERE hosting_platform = ?");
    $stmt->execute([$slug]);
    return (int)$stmt->fetchColumn();
}

function hostingPlatformSlugify(string $value): string
{
    $slug = strtolower(trim($value));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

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

    if ($id !== null) {
        $current = getHostingPlatform($db, $id);
        if ($current && $current['slug'] !== $slug && hostingPlatformSlugUsageCount($db, (string)$current['slug']) > 0) {
            $count = hostingPlatformSlugUsageCount($db, (string)$current['slug']);
            $errors[] = "The slug is locked: {$count} course(s) use \"{$current['slug']}\". Renaming would orphan them.";
        }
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
            $current = getHostingPlatform($db, $id);
            if ($current && $current['slug'] !== $params[':slug'] && hostingPlatformSlugUsageCount($db, (string)$current['slug']) > 0) {
                $params[':slug'] = $current['slug'];
            }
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
 * @return array{message: string, type: string}
 */
function deleteHostingPlatform(PDO $db, int $id): array
{
    $platform = getHostingPlatform($db, $id);
    if (!$platform) {
        return ['message' => 'Hosting platform not found.', 'type' => 'danger'];
    }
    $usage = hostingPlatformSlugUsageCount($db, (string)$platform['slug']);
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
